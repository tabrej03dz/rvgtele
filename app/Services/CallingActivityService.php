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
        $india = $now->setTimezone('Asia/Kolkata');

        $start = $india->setTimeFromTimeString(config('call_idle_reminders.lunch_start'));
        $end = $india->setTimeFromTimeString(config('call_idle_reminders.lunch_end'));

        return $india->greaterThanOrEqualTo($start) && $india->lessThan($end);
    }

    public function snapshot(
        int $userId,
        object $state,
        CarbonImmutable $now,
        bool $countDemos = true,
    ): array {
        $workStart = CarbonImmutable::parse($state->work_started_at, $now->timezone);
        $dayStart = $now->setTimezone('Asia/Kolkata')
            ->startOfDay()
            ->setTimezone($now->timezone);

        $bounds = [$dayStart, $now];

        $historyTime = 'COALESCE(h.call_at, h.created_at)';
        $logTime = 'COALESCE(l.ended_at, l.started_at, l.created_at)';

        $history = DB::table('call_histories as h')
            ->where('h.user_id', $userId)
            ->whereRaw("$historyTime BETWEEN ? AND ?", $bounds)
            ->where(function ($query) {
                $query->where('h.direction', 'outgoing')
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('h.direction')
                            ->where(function ($types) {
                                $types->whereNull('h.call_type')
                                    ->orWhere('h.call_type', 'outgoing');
                            });
                    });
            });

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

        // $logDemos = (clone $logs)
        //     ->whereRaw("$logTime >= ?", [$workStart])
        //     ->whereRaw($demoDisposition)
        //     ->leftJoin('leads as demo_lead', 'demo_lead.id', '=', 'l.lead_id')
        //     ->selectRaw("$logTime AS activity_at, l.lead_id AS lead_id")
        //     ->selectRaw("COALESCE(NULLIF(l.mobile, ''), demo_lead.mobile) AS mobile");

        $logDemos = (clone $logs)
            ->whereRaw($demoDisposition)
            ->leftJoin('leads as demo_lead', 'demo_lead.id', '=', 'l.lead_id')
            ->selectRaw("$logTime AS activity_at, l.lead_id AS lead_id")
            ->selectRaw("COALESCE(NULLIF(l.mobile, ''), demo_lead.mobile) AS mobile");

        $demos = DB::query()->fromSub($historyDemos->unionAll($logDemos), 'demos');
        $demos = DB::query()->fromSub(
            $historyDemos->unionAll($logDemos),
            'demos'
        );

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
                : $now->getTimestamp() - $lastRecordedCall->getTimestamp(),
            'demo' => $lastDemo,
            'call_seconds' => $now->getTimestamp() - $lastCall->getTimestamp(),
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

        $state = DB::table('calling_activity_states')->where('user_id', $userId)->first();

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

        $activity = $this->snapshot($userId, $state, $now, false);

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