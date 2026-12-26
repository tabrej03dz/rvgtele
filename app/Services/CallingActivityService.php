<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CallingActivityService
{
    public function shift(CarbonImmutable $now): array
    {
        $india = $now->setTimezone('Asia/Kolkata');

        return [
            $india->setTimeFromTimeString(config('call_idle_reminders.start'))
                ->setTimezone($now->timezone),
            $india->setTimeFromTimeString(config('call_idle_reminders.end'))
                ->setTimezone($now->timezone),
        ];
    }

    public function isLunch(CarbonImmutable $now): bool
    {
        [$start, $end] = $this->lunchWindow($now);

        return $now->greaterThanOrEqualTo($start) && $now->lessThan($end);
    }

    public function callIdleSeconds(CarbonImmutable $from, CarbonImmutable $now): int
    {
        [$lunchStart, $lunchEnd] = $this->lunchWindow($now);

        $fromTimestamp = $from->getTimestamp();
        $nowTimestamp = $now->getTimestamp();
        $lunchOverlap = max(0, min($nowTimestamp, $lunchEnd->getTimestamp())
            - max($fromTimestamp, $lunchStart->getTimestamp()));

        return max(0, $nowTimestamp - $fromTimestamp - $lunchOverlap);
    }

    private function lunchWindow(CarbonImmutable $now): array
    {
        $india = $now->setTimezone('Asia/Kolkata');

        return [
            $india->setTimeFromTimeString(config('call_idle_reminders.lunch_start')),
            $india->setTimeFromTimeString(config('call_idle_reminders.lunch_end')),
        ];
    }

    public static function stateTable(bool $renewal): string
    {
        return $renewal
            ? 'renewal_calling_activity_states'
            : 'calling_activity_states';
    }

    public static function renewalAssignments(): \Illuminate\Database\Query\Builder
    {
        return DB::table('renewal_leads')
            ->selectRaw('1')
            ->whereColumn('renewal_leads.assigned_to', 'users.id')
            ->whereColumn('renewal_leads.company_id', 'users.company_id')
            ->whereNull('renewal_leads.source_archived_at');
    }

    public function snapshot(
        int $userId,
        object $state,
        CarbonImmutable $now,
        bool $countDemos = true,
        bool $renewal = false,
    ): array {
        $workStart = CarbonImmutable::parse($state->work_started_at, $now->timezone);
        $dayStart = $now->setTimezone('Asia/Kolkata')
            ->startOfDay()
            ->setTimezone($now->timezone);

        $bounds = [$dayStart, $now];

        $historyTime = 'COALESCE(h.call_at, h.created_at)';
        $logTime = 'COALESCE(l.ended_at, l.started_at, l.created_at)';

        $historyTable = $renewal ? 'renewal_call_histories' : 'call_histories';

        $history = DB::table($historyTable . ' as h')
            ->where('h.user_id', $userId)
            ->whereRaw("$historyTime BETWEEN ? AND ?", $bounds);

        if ($renewal) {
            $history->where('h.direction', 'outgoing')
                ->whereIn('h.company_id', DB::table('users')
                    ->where('id', $userId)
                    ->select('company_id'));
        } else {
            $history->where(function ($query) {
                $query->where('h.direction', 'outgoing')
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('h.direction')
                            ->where(function ($types) {
                                $types->whereNull('h.call_type')
                                    ->orWhere('h.call_type', 'outgoing');
                            });
                    });
            });
        }

        $latestLogCall = null;
        $logDemos = null;

        if (!$renewal) {
            $logs = DB::table('call_logs as l')
                ->leftJoin('call_dispositions as d', 'd.id', '=', 'l.call_disposition_id')
                ->where('l.user_id', $userId)
                ->where('l.direction', 'outgoing')
                ->whereRaw("$logTime BETWEEN ? AND ?", $bounds);

            $demoDisposition = "COALESCE(LOWER(TRIM(d.name)), '') = 'demo'";

            $latestLogCall = (clone $logs)
                ->whereRaw("NOT (
                    $demoDisposition
                    AND l.device_call_key IS NULL
                    AND COALESCE(l.duration_seconds, 0) = 0
                    AND COALESCE(l.started_at, '') = COALESCE(l.ended_at, '')
                )")
                ->max(DB::raw($logTime));

            $logDemos = (clone $logs)
                ->whereRaw($demoDisposition)
                ->leftJoin('leads as demo_lead', 'demo_lead.id', '=', 'l.lead_id')
                ->selectRaw("$logTime AS activity_at, l.lead_id AS lead_id")
                ->selectRaw("COALESCE(NULLIF(l.mobile, ''), demo_lead.mobile) AS mobile");
        }

        $lastCall = $workStart;
        $lastRecordedCall = null;
        $hasCall = false;

        foreach ([
            $state->last_call_activity_at,
            (clone $history)->max(DB::raw($historyTime)),
            $latestLogCall,
        ] as $time) {
            if ($time === null) {
                continue;
            }

            $at = CarbonImmutable::parse($time, $now->timezone);

            if (!$at->betweenIncluded($dayStart, $now)) {
                continue;
            }

            if ($lastRecordedCall === null || $at->greaterThan($lastRecordedCall)) {
                $lastRecordedCall = $at;
            }

            if ($at->greaterThanOrEqualTo($workStart)) {
                $hasCall = true;

                if ($at->greaterThan($lastCall)) {
                    $lastCall = $at;
                }
            }
        }

        // $historyDemos = (clone $history)
        //     ->whereRaw("$historyTime >= ?", [$workStart])
        //     ->where('h.call_status', 'demo_sent')
        //     ->leftJoin('leads as demo_lead', 'demo_lead.id', '=', 'h.lead_id')
        //     ->selectRaw("$historyTime AS activity_at, h.lead_id AS lead_id")
        //     ->selectRaw("COALESCE(NULLIF(h.mobile, ''), demo_lead.mobile) AS mobile");

        $historyDemos = (clone $history)
            ->where('h.call_status', 'demo_sent')
            ->leftJoin('leads as demo_lead', 'demo_lead.id', '=', 'h.lead_id')
            ->selectRaw("$historyTime AS activity_at, h.lead_id AS lead_id")
            ->selectRaw("COALESCE(NULLIF(h.mobile, ''), demo_lead.mobile) AS mobile");

        $leadTable = $renewal ? 'renewal_leads' : 'leads';
        $leadKey = $renewal ? 'h.renewal_lead_id' : 'h.lead_id';
        $leadMobile = $renewal ? 'demo_lead.phone' : 'demo_lead.mobile';

        $historyDemos = (clone $history)
            ->where('h.call_status', 'demo_sent')
            ->leftJoin($leadTable . ' as demo_lead', 'demo_lead.id', '=', $leadKey)
            ->selectRaw("$historyTime AS activity_at, $leadKey AS lead_id")
            ->selectRaw("COALESCE(NULLIF(h.mobile, ''), $leadMobile) AS mobile");

        if ($logDemos !== null) {
            $historyDemos->unionAll($logDemos);
        }

        $demos = DB::query()->fromSub($historyDemos, 'demos');

        // Existing working session demo activity
        $latestDemo = (clone $demos)
            ->where('activity_at', '>=', $workStart)
            ->max('activity_at');

        $lastDemo = $latestDemo === null
            ? $workStart
            : CarbonImmutable::parse($latestDemo, $now->timezone);

        // Last 1 hour unique demo recipients
        $recipients = [];

        // Full day unique demo recipients
        $dailyRecipients = [];

        $hourStart = $now->subHour();

        foreach ((clone $demos)->cursor() as $demo) {

            $mobile = preg_replace(
                '/[^0-9]/',
                '',
                (string) $demo->mobile
            );

            if (
                strlen($mobile) === 12
                && str_starts_with($mobile, '91')
            ) {
                $mobile = substr($mobile, 2);

            } elseif (
                strlen($mobile) === 11
                && str_starts_with($mobile, '0')
            ) {
                $mobile = substr($mobile, 1);
            }

            // Create unique recipient key
            if ($mobile !== '') {

                $key = 'mobile:' . $mobile;

            } elseif ($demo->lead_id !== null) {

                $key = 'lead:' . $demo->lead_id;

            } else {

                continue;
            }

            // Count full day demos
            $dailyRecipients[$key] = true;

            // Keep existing last 1 hour praise logic
            if ($countDemos) {

                $demoAt = CarbonImmutable::parse(
                    $demo->activity_at,
                    $now->timezone
                );

                if (
                    $demoAt->greaterThan($hourStart)
                    && $demoAt->greaterThanOrEqualTo($workStart)
                ) {
                    $recipients[$key] = true;
                }
            }
        }

        return [
            'call' => $lastCall,
            'last_recorded_call' => $lastRecordedCall,
            'recorded_call_seconds' => $lastRecordedCall === null
                ? null
                : $this->callIdleSeconds($lastRecordedCall, $now),
            'demo' => $lastDemo,
            'call_seconds' => $this->callIdleSeconds($lastCall, $now),
            'demo_seconds' => $now->getTimestamp() - $lastDemo->getTimestamp(),
            'calling_without_demo' => $hasCall
                && $lastCall->greaterThan($lastDemo)
                && $now->getTimestamp() - $lastCall->getTimestamp() < 900,
            'demo_count' => count($recipients),

            'daily_demo_count' => count($dailyRecipients),
        ];
    }

    public function pushIsCurrent(int $userId, array $guard): bool
    {
        if (!config('call_idle_reminders.enabled')) {
            return false;
        }

        $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();
        [$start, $end] = $this->shift($now);

        if (
            $now->lessThan($start)
            || $now->greaterThanOrEqualTo($end)
            || $this->isLunch($now)
        ) {
            return false;
        }

        $renewal = (bool) ($guard['renewal'] ?? false);

        // The employee may have changed work type while this push was queued.
        $employee = DB::table('users')
            ->where('users.id', $userId)
            ->where('users.is_active', 1)
            ->where('users.lead_work_type', $renewal ? 'renewal' : 'normal');

        if ($renewal) {
            $employee->whereExists(self::renewalAssignments());
        }

        if (!$employee->exists()) {
            return false;
        }

        $state = DB::table(self::stateTable($renewal))
            ->where('user_id', $userId)
            ->first();

        if (!$state || $state->work_started_at !== $guard['work_started_at']) {
            return false;
        }

        $sent = json_decode($state->sent ?? '{}', true);
        $last = $sent[$guard['lane']] ?? [];

        if (($last['stage'] ?? null) !== $guard['stage']
            || ($last['sent_at'] ?? null) !== $guard['sent_at']) {
            return false;
        }

        if ($guard['lane'] === 'praise') {
            return true;
        }

        $activity = $this->snapshot($userId, $state, $now, false, $renewal);

        // Stop queued demo reminder if daily target is completed
        if (
            $guard['lane'] === 'demo'
            && $activity['daily_demo_count'] >= (int) config(
                'call_idle_reminders.daily_demo_target',
                30
            )
        ) {
            return false;
        }

        if ($guard['stage'] === 'call_15' && $activity['call_seconds'] >= 1800) {
            return false;
        }

        return $activity[$guard['lane']]->toDateTimeString() === $guard['anchor']
            && ($guard['stage'] !== 'demo_early' || $activity['calling_without_demo']);
    }
}
