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

    /**
     * A saved manual dial belongs to the employee's configured calling lane,
     * even when an older dial pad submits it through the other API.
     * Never advance the timer to the time of a duplicate/retry.
     */
    public static function recordDialedActivity(int $userId, object $history): void
    {
        if ($history->direction !== 'outgoing') {
            return;
        }

        $user = DB::table('users')
            ->where('id', $userId)
            ->where('is_active', 1)
            ->where('company_id', '>', 0)
            ->first(['lead_work_type']);

        if (!$user || !in_array($user->lead_work_type, ['normal', 'renewal', 'both'], true)) {
            return;
        }

        $table = self::stateTable($user->lead_work_type === 'renewal');
        $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();
        $dayStart = $now->setTimezone('Asia/Kolkata')->startOfDay()->setTimezone($now->timezone);
        $at = CarbonImmutable::parse($history->call_at ?? $history->created_at, $now->timezone);

        if (!$at->betweenIncluded($dayStart, $now)) {
            return;
        }

        // If call_at is the call start, include its duration; never go past
        // the time the history was actually saved or the current time.
        $savedAt = CarbonImmutable::parse($history->updated_at ?? $history->created_at, $now->timezone);
        $end = $at->addSeconds(max(0, (int) ($history->call_duration ?? 0)));
        if ($savedAt->lessThan($end)) {
            $end = $savedAt;
        }
        if ($now->lessThan($end)) {
            $end = $now;
        }
        if ($end->greaterThan($at)) {
            $at = $end;
        }

        DB::table($table)->insertOrIgnore(['user_id' => $userId]);
        DB::table($table)->where('user_id', $userId)
            ->where(function ($query) use ($at) {
                $query->whereNull('last_call_activity_at')
                    ->orWhere('last_call_activity_at', '<', $at);
            })
            ->update(['last_call_activity_at' => $at]);
    }

    /**
     * Recover recognizable manual dial records saved in the other lane.
     * Do not count other-module CRM feedback or incoming calls.
     */
    public function latestOtherModuleDialedCall(
        int $userId,
        bool $renewal,
        CarbonImmutable $now
    ): ?string {
        $dayStart = $now->setTimezone('Asia/Kolkata')->startOfDay()->setTimezone($now->timezone);
        $otherRenewal = !$renewal;
        $table = $otherRenewal ? 'renewal_call_histories' : 'call_histories';
        $leadKey = $otherRenewal ? 'renewal_lead_id' : 'lead_id';
        $time = 'COALESCE(call_at, created_at)';

        $query = DB::table($table)
            ->where('user_id', $userId)
            ->whereRaw("$time BETWEEN ? AND ?", [$dayStart, $now])
            ->whereNotNull('mobile')
            ->where('mobile', '<>', '')
            ->where(function ($calls) use ($leadKey) {
                $calls->where(function ($dialed) {
                    $dialed->whereIn('call_type', ['dialed', 'dial'])
                        ->where(fn ($direction) => $direction
                            ->where('direction', 'outgoing')->orWhereNull('direction'));
                })->orWhere(function ($legacy) use ($leadKey) {
                    $legacy->whereNull($leadKey)
                        ->whereNotNull('client_call_id')
                        ->where('direction', 'outgoing')
                        ->where(fn ($type) => $type->whereNull('call_type')
                            ->orWhere('call_type', 'outgoing'));
                });
            });

        if ($otherRenewal) {
            $query->whereIn('company_id', DB::table('users')->where('id', $userId)->select('company_id'));
        }

        return $query->max(DB::raw($time));
    }

    /**
     * The recording lane is not the employee's work lane. Search the actual
     * CRM histories by user_id, regardless of lead assignment, phone number,
     * direction or client_call_id. A status-only web edit is not a call.
     *
     * A newly inserted record also resets the CRM inactivity timer on its
     * original created_at (for late sync or an inaccurate device clock).
     * Never use updated_at alone: retrying or editing an old record must not
     * keep an employee active. Future timestamps do not extend the timer.
     */
    public function latestRecordedCall(int $userId, CarbonImmutable $now): ?CarbonImmutable
    {
        $dayStart = $now->setTimezone('Asia/Kolkata')
            ->startOfDay()
            ->setTimezone($now->timezone);

        $company = DB::table('users')->where('id', $userId)->select('company_id');

        $normal = DB::table('call_histories as h')
            ->where('h.user_id', $userId)
            ->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status']);

        $renewal = DB::table('renewal_call_histories as h')
            ->where('h.user_id', $userId)
            ->whereIn('h.company_id', clone $company)
            ->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status']);

        $logs = DB::table('call_logs as l')
            ->leftJoin('call_dispositions as d', 'd.id', '=', 'l.call_disposition_id')
            ->where('l.user_id', $userId)
            ->whereIn('l.company_id', clone $company)
            // A manually marked demo without evidence of a call is not activity.
            ->whereRaw("NOT (
                COALESCE(LOWER(TRIM(d.name)), '') = 'demo'
                AND l.device_call_key IS NULL
                AND COALESCE(l.duration_seconds, 0) = 0
                AND COALESCE(l.started_at, '') = COALESCE(l.ended_at, '')
            )");

        $latest = null;
        foreach ([
            [$normal, 'h', 'h.call_at', 'h.call_duration', 'NULL'],
            [$renewal, 'h', 'h.call_at', 'h.call_duration', 'NULL'],
            [$logs, 'l', 'l.started_at', 'l.duration_seconds', 'l.ended_at'],
        ] as [$query, $alias, $startedColumn, $durationColumn, $endedColumn]) {
            // A completed long call can have started before the idle threshold.
            // Include recently updated rows to recover its end from duration,
            // but never treat updated_at itself as evidence of a new call.
            $rows = $query
                ->where(function ($q) use ($alias, $startedColumn, $endedColumn, $dayStart, $now) {
                    $q->whereBetween($startedColumn, [$dayStart, $now])
                        ->orWhereBetween("{$alias}.created_at", [$dayStart, $now])
                        ->orWhereBetween("{$alias}.updated_at", [$dayStart, $now]);
                    if ($endedColumn !== 'NULL') {
                        $q->orWhereBetween($endedColumn, [$dayStart, $now]);
                    }
                })
                ->selectRaw(
                    "{$startedColumn} AS started_at, {$endedColumn} AS ended_at, "
                    . "{$durationColumn} AS duration_seconds, "
                    . "{$alias}.created_at, {$alias}.updated_at"
                )
                ->cursor();

            foreach ($rows as $row) {
                $at = $this->recordedActivityTime($row, $dayStart, $now);
                if ($at !== null && ($latest === null || $at->greaterThan($latest))) {
                    $latest = $at;
                }
            }
        }

        return $latest;
    }

    /**
     * Compute a call's actual completion / first CRM save time, bounded to
     * today and now. The save timestamp caps a computed end; retries must
     * not move the timer just because updated_at changed.
     */
    private function recordedActivityTime(
        object $row,
        CarbonImmutable $dayStart,
        CarbonImmutable $now
    ): ?CarbonImmutable {
        $parse = static fn ($value) => $value === null
            ? null
            : CarbonImmutable::parse($value, $now->timezone);

        $created = $parse($row->created_at);
        $saved = $parse($row->updated_at) ?? $created;
        $started = $parse($row->started_at) ?? $created;
        $ended = $parse($row->ended_at);

        $candidates = [$created, $started];

        if ($started !== null && $started->lessThanOrEqualTo($now)) {
            $duration = max(0, min(86400, (int) $row->duration_seconds));
            $completion = $ended ?? $started->addSeconds($duration);

            // A call end cannot be later than the time its evidence was
            // actually saved, nor later than now, even with a bad device clock.
            if ($saved !== null && $completion->greaterThan($saved)) {
                $completion = $saved;
            }

            if ($completion->lessThanOrEqualTo($now) && $completion->greaterThanOrEqualTo($started)) {
                $candidates[] = $completion;
            }
        }

        $latest = null;
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate->betweenIncluded($dayStart, $now)
                && ($latest === null || $candidate->greaterThan($latest))) {
                $latest = $candidate;
            }
        }

        return $latest;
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

        // Both workers are monitored once by the normal schedule, using both histories.
        $both = !$renewal && DB::table('users')->where('id', $userId)
            ->where('lead_work_type', 'both')->exists();

        $otherHistory = null;
        if ($both) {
            $otherHistory = DB::table('renewal_call_histories as h')
                ->where('h.user_id', $userId)
                ->whereIn('h.company_id', DB::table('users')->where('id', $userId)->select('company_id'))
                ->whereRaw("$historyTime BETWEEN ? AND ?", $bounds)
                ->where(fn ($query) => $query->where('h.direction', 'outgoing')
                    ->orWhere(fn ($legacy) => $legacy->whereNull('h.direction')
                        ->whereIn('h.call_type', ['dialed', 'dial'])))
                ->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status']);
        }

        $historyTable = $renewal ? 'renewal_call_histories' : 'call_histories';

        $history = DB::table($historyTable . ' as h')
            ->where('h.user_id', $userId)
            ->whereRaw("$historyTime BETWEEN ? AND ?", $bounds);

        if ($renewal) {
            $history->where(function ($query) {
                $query->where('h.direction', 'outgoing')
                    ->orWhere(fn ($legacy) => $legacy->whereNull('h.direction')
                        ->whereIn('h.call_type', ['dialed', 'dial']));
            })->whereIn('h.company_id', DB::table('users')
                    ->where('id', $userId)
                    ->select('company_id'));
        } else {
            $history->where(function ($query) {
                $query->where('h.direction', 'outgoing')
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('h.direction')
                            ->where(function ($types) {
                                $types->whereNull('h.call_type')
                                    ->orWhereIn('h.call_type', ['outgoing', 'dialed', 'dial']);
                            });
                    });
            });
        }

        $history->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status']);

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
                ->selectRaw("COALESCE(NULLIF(l.mobile, ''), demo_lead.mobile) AS mobile")
                ->selectRaw("'normal' AS lead_type");
        }

        $lastCall = $workStart;
        $hasCall = false;

        foreach ([
            $state->last_call_activity_at ?? null,
            (clone $history)->max(DB::raw($historyTime)),
            $otherHistory === null ? null : (clone $otherHistory)->max(DB::raw($historyTime)),
            $latestLogCall,
            $this->latestOtherModuleDialedCall($userId, $renewal, $now),
        ] as $time) {
            if ($time === null) {
                continue;
            }

            $at = CarbonImmutable::parse($time, $now->timezone);

            if (!$at->betweenIncluded($dayStart, $now)) {
                continue;
            }

            if ($at->greaterThanOrEqualTo($workStart)) {
                $hasCall = true;

                if ($at->greaterThan($lastCall)) {
                    $lastCall = $at;
                }
            }
        }

        // Keep the existing outgoing-only signal for the early-demo rule.
        // Calling inactivity, on the other hand, uses ALL recorded calls.
        $outgoingCall = $lastCall;
        $lastRecordedCall = $this->latestRecordedCall($userId, $now);
        if ($lastRecordedCall !== null && $lastRecordedCall->greaterThan($lastCall)) {
            $lastCall = $lastRecordedCall;
        }

        $leadTable = $renewal ? 'renewal_leads' : 'leads';
        $leadKey = $renewal ? 'h.renewal_lead_id' : 'h.lead_id';
        $leadMobile = $renewal ? 'demo_lead.phone' : 'demo_lead.mobile';

        $historyDemos = (clone $history)
            ->where('h.call_status', 'demo_sent')
            ->leftJoin($leadTable . ' as demo_lead', 'demo_lead.id', '=', $leadKey)
            ->selectRaw("$historyTime AS activity_at, $leadKey AS lead_id")
            ->selectRaw("COALESCE(NULLIF(h.mobile, ''), $leadMobile) AS mobile")
            ->selectRaw("'".($renewal ? 'renewal' : 'normal')."' AS lead_type");

        if ($logDemos !== null) {
            $historyDemos->unionAll($logDemos);
        }

        if ($otherHistory !== null) {
            $renewalDemos = (clone $otherHistory)
                ->where('h.call_status', 'demo_sent')
                ->leftJoin('renewal_leads as demo_lead', 'demo_lead.id', '=', 'h.renewal_lead_id')
                ->selectRaw("$historyTime AS activity_at, h.renewal_lead_id AS lead_id")
                ->selectRaw("COALESCE(NULLIF(h.mobile, ''), demo_lead.phone) AS mobile")
                ->selectRaw("'renewal' AS lead_type");
            $historyDemos->unionAll($renewalDemos);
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

                $key = 'lead:' . $demo->lead_type . ':' . $demo->lead_id;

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
                && $outgoingCall->greaterThan($lastDemo)
                && $now->getTimestamp() - $outgoingCall->getTimestamp() < 900,
            'demo_count' => count($recipients),

            'daily_demo_count' => count($dailyRecipients),
        ];
    }

    public function pushIsCurrent(int $userId, array $guard): bool
    {
        if (!isset($guard['lane'], $guard['stage'], $guard['sent_at'], $guard['work_started_at'])
            || !in_array($guard['lane'], ['call', 'demo', 'praise'], true)
            || ($guard['lane'] !== 'praise' && !isset($guard['anchor']))) {
            return false;
        }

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
            ->whereIn('users.lead_work_type', $renewal ? ['renewal'] : ['normal', 'both']);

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

        if ($guard['lane'] === 'call') {
            $idle = $activity['call_seconds'];
            // Never deliver a queued no-call warning if recent activity
            // means its stage is no longer due (even if its old anchor matches).
            if ($guard['stage'] === 'call_15') {
                if ($idle < 900 || $idle >= 1800) {
                    return false;
                }
            } elseif (!in_array($guard['stage'], ['call_30', 'call_repeat'], true) || $idle < 1800) {
                return false;
            }

            // The activity anchor below must also match. Any newly saved call
            // since generation invalidates the old reminder, rather than
            // delivering an inaccurate duration after the queue catches up.
        }

        return $activity[$guard['lane']]->toDateTimeString() === $guard['anchor']
            && ($guard['stage'] !== 'demo_early' || $activity['calling_without_demo']);
    }
}
