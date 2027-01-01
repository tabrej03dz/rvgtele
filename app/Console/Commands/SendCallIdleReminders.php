<?php

namespace App\Console\Commands;

use App\Jobs\SendEmployeePush;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\CallingActivityService;
use App\Services\HrmsAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;
use App\Services\CallingReminderMessages;
use App\Services\EmployeePushAudit;

class SendCallIdleReminders extends Command
{
    protected $signature = 'calling:send-idle-reminders
        {--dry-run : Show due messages without saving or sending them}
        {--renewal : Check renewal calling activity}
        {--user= : Check a single users.id}';

    protected $description = 'Send employee calling and demo activity notifications';

    public function handle(
        CallingActivityService $activity,
        HrmsAttendanceService $attendance,
        CallingReminderMessages $messages,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $renewal = (bool) $this->option('renewal');
        $leadWorkType = $renewal ? 'renewal' : 'normal';
        $stateTable = CallingActivityService::stateTable($renewal);
        $userId = $this->option('user');

        if ($userId !== null && !preg_match('/^[1-9][0-9]*$/D', $userId)) {
            $this->error('Use a positive users.id with --user.');

            return self::FAILURE;
        }

        if (!$dryRun && !config('call_idle_reminders.enabled')) {
            return self::SUCCESS;
        }

        $defaultConnection = DB::getDefaultConnection();
        $queueConnection = config('queue.connections.database.connection') ?: $defaultConnection;

        if (!$dryRun && $queueConnection !== $defaultConnection) {
            $this->error('The database queue must use the same connection as the CRM.');

            return self::FAILURE;
        }

        $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();
        [$shiftStart, $shiftEnd] = $activity->shift($now);

        if ($dryRun) {
            $this->line(sprintf(
                'IST now: %s | shift: %s–%s',
                $now->setTimezone('Asia/Kolkata')->format('H:i:s'),
                $shiftStart->setTimezone('Asia/Kolkata')->format('H:i'),
                $shiftEnd->setTimezone('Asia/Kolkata')->format('H:i'),
            ));
        }

        if ($now->lessThan($shiftStart) || $now->greaterThanOrEqualTo($shiftEnd)) {
            $this->info('Outside configured calling hours.');

            return self::SUCCESS;
        }

        if ($activity->isLunch($now)) {
            if ($dryRun) {
                $this->info('Lunch break. Automatic notifications are paused.');
            }

            return self::SUCCESS;
        }

        $employees = User::query()
            // Both workers use one combined reminder state (normal schedule).
            ->whereIn('users.lead_work_type', $renewal ? ['renewal'] : ['normal', 'both'])
            ->where('is_active', 1)
            ->whereNotNull('company_id')
            ->where('hrms_id', '>', 0)
            ->whereHas('roles', fn (Builder $roles) =>
                $roles->whereIn('name', config('call_idle_reminders.roles'))
            );

        if ($renewal) {
            $employees->whereExists(CallingActivityService::renewalAssignments());
        }
        if ($dryRun && $userId !== null) {
            $target = User::query()->find((int) $userId);

            if (!$target) {
                $this->error("CRM user #{$userId} was not found.");

                return self::FAILURE;
            }

            $devices = $target->deviceTokens()
                ->whereIn('platform', ['android', 'ios'])
                ->whereNotNull('token')
                ->where('token', '<>', '')
                ->count();

            $this->line(sprintf(
                '#%d | active: %s | company: %s | HRMS ID: %s | roles: %s | mobile devices: %d | Lead Work Type: %s | checking: %s',
                $target->id,
                $target->is_active ? 'yes' : 'no',
                $target->company_id ?? 'missing',
                $target->hrms_id ?? 'missing',
                $target->getRoleNames()->implode(', '),
                $devices,
                $target->lead_work_type ?? 'not configured',
                $leadWorkType,
            ));

            if (!(clone $employees)->whereKey($target->id)->exists()) {
                $this->warn('Employee is excluded by the Lead Work Type, active, company, HRMS ID or role filter, or (for renewal) has no assigned eligible renewal leads.');

                return self::SUCCESS;
            }
        }

        $failed = 0;
        $total = 0;

        foreach ((clone $employees)->when($userId, fn ($q) => $q->whereKey((int) $userId))
            ->lazyById(100) as $employee) {
            try {
                $working = $attendance->workStatus((int) $employee->hrms_id);

                if ($dryRun) {
                    $this->line(sprintf(
                        '#%d HRMS: %s',
                        $employee->id,
                        match ($working) {
                            true => 'working',
                            false => 'checked out or not checked in',
                            null => 'unavailable or invalid response',
                        },
                    ));
                }

                if ($working === null) {
                    continue;
                }

                $drafts = [];

                if ($working && !$dryRun) {
                    $drafts = $this->prepareDrafts(
                        (int) $employee->id,
                        $activity,
                        $messages,
                        $shiftStart,
                        $shiftEnd,
                        $renewal,
                    );
                }

                $total += DB::transaction(function () use (
                    $employees, $employee, $working, $dryRun, $activity,
                    $shiftStart, $shiftEnd, $messages, $drafts, $renewal, $stateTable,
                ): int {
                    $user = (clone $employees)->whereKey($employee->id)->lockForUpdate()->first();

                    if (!$user || (int) $user->hrms_id !== (int) $employee->hrms_id) {
                        return 0;
                    }

                    $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();

                    if ($now->greaterThanOrEqualTo($shiftEnd) || $activity->isLunch($now)) {
                        return 0;
                    }

                    $stateQuery = DB::table($stateTable)->where('user_id', $user->id);
                    $state = $stateQuery->first();

                    if (!$working) {
                        if (!$dryRun && $state && $state->work_started_at !== null) {
                            $stateQuery->update(['work_started_at' => null, 'sent' => null]);
                        }

                        return 0;
                    }

                    if (!$state || !$state->work_started_at
                        || $shiftStart->greaterThan(
                            CarbonImmutable::parse($state->work_started_at, $now->timezone)
                        )) {
                        if ($dryRun) {
                            $this->line("#{$user->id} {$user->name} | working session would start now");
                        } else {
                            DB::table($stateTable)->updateOrInsert(
                                ['user_id' => $user->id],
                                ['work_started_at' => $now, 'sent' => null],
                            );
                        }

                        return 0;
                    }

                    $sent = json_decode($state->sent ?? '{}', true);
                    $snapshot = $activity->snapshot((int) $user->id, $state, $now, renewal: $renewal);
                    if ($dryRun) {
                        $this->line(sprintf(
                            '#%d | session call idle: %d min | last recorded call: %s | actual call idle: %s | demo idle: %d min | demos: %d',
                            $user->id,
                            intdiv($snapshot['call_seconds'], 60),
                            $snapshot['last_recorded_call']?->toDateTimeString() ?? 'none today',
                            $snapshot['recorded_call_seconds'] === null
                                ? 'none today'
                                : intdiv($snapshot['recorded_call_seconds'], 60).' min',
                            intdiv($snapshot['demo_seconds'], 60),
                            $snapshot['demo_count'],
                        ));
                    }

                    if ($dryRun) {

                        $dailyTarget = (int) config(
                            'call_idle_reminders.daily_demo_target',
                            30
                        );

                        $dailyCount = (int) $snapshot['daily_demo_count'];

                        $this->line(sprintf(
                            '#%d | %s | Today Demos: %d/%d | Demo Reminder: %s',
                            $user->id,
                            $user->name,
                            $dailyCount,
                            $dailyTarget,
                            $dailyCount >= $dailyTarget
                                ? 'DISABLED - Target Completed'
                                : 'ENABLED'
                        ));
                    }
                    $due = $this->due($snapshot, $sent, $now, $activity);

                    foreach ($due as $lane => $stage) {
                        $previous = (string) ($sent[$lane]['wording'] ?? '');
                        $draft = ($drafts[$lane]['stage'] ?? null) === $stage
                            ? $drafts[$lane]['text']
                            : null;

                        [$message, $wording] = $messages->build(
                            $stage,
                            $user->name,
                            $snapshot,
                            $draft,
                            $previous,
                        );
                        if ($renewal) {
                            $message = "Renewal Calling\n\n{$message}";
                        }
                        if ($dryRun) {
                            $this->line("#{$user->id} [{$stage}] {$message}");
                            continue;
                        }

                        $record = [
                            'stage' => $stage,
                            'anchor' => $lane === 'praise' ? null : $snapshot[$lane]->toDateTimeString(),
                            'sent_at' => $now->toDateTimeString(),
                            'wording' => $wording,
                        ];

                        $this->queueNotification((int) $user->id, $message, $now, $record + [
                            'lane' => $lane,
                            'renewal' => $renewal,
                            'work_started_at' => $state->work_started_at,
                        ]);

                        $sent[$lane] = $record;
                    }

                    if (!$dryRun && $due !== []) {
                        $stateQuery->update(['sent' => json_encode($sent, JSON_THROW_ON_ERROR)]);
                    }

                    return count($due);
                }, 3);
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->error("Could not process employee #{$employee->id}.");
            }
        }

        $this->info(($dryRun ? 'Due' : 'Created').": {$total}. Failed: {$failed}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function due(
        array $activity,
        array $sent,
        CarbonImmutable $now,
        CallingActivityService $callingActivity,
    ): array
    {
        $due = [];

        /*
        |--------------------------------------------------------------------------
        | Calling Reminder
        |--------------------------------------------------------------------------
        */

        $call = ($sent['call']['anchor'] ?? null)
            === $activity['call']->toDateTimeString()
            ? $sent['call']
            : [];

        if ($activity['call_seconds'] >= 1800) {

            if (!in_array(
                $call['stage'] ?? null,
                ['call_30', 'call_repeat'],
                true
            )) {
                $due['call'] = 'call_30';

            } elseif (
                !isset($call['sent_at'])
                || $callingActivity->callIdleSeconds(
                    CarbonImmutable::parse($call['sent_at'], $now->timezone),
                    $now,
                ) >= 600
            ) {

                $due['call'] = 'call_repeat';
            }

        } elseif (
            $activity['call_seconds'] >= 900
            && $call === []
        ) {

            $due['call'] = 'call_15';
        }

        /*
        |--------------------------------------------------------------------------
        | Daily Demo Target
        |--------------------------------------------------------------------------
        */

        $dailyDemoTarget = (int) config(
            'call_idle_reminders.daily_demo_target',
            30
        );

        $dailyDemoCount = (int) (
            $activity['daily_demo_count'] ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Demo Reminder
        | Send only when daily target is not completed
        |--------------------------------------------------------------------------
        */

        if ($dailyDemoCount < $dailyDemoTarget) {

            $demo = ($sent['demo']['anchor'] ?? null)
                === $activity['demo']->toDateTimeString()
                ? $sent['demo']
                : [];

            if ($activity['demo_seconds'] >= 3000) {

                if (!in_array(
                    $demo['stage'] ?? null,
                    ['demo_50', 'demo_repeat'],
                    true
                )) {

                    $due['demo'] = 'demo_50';

                } elseif ($this->elapsed($demo, $now, 10)) {

                    $due['demo'] = 'demo_repeat';
                }

            } elseif (
                $demo === []
                && $activity['calling_without_demo']
                && $activity['demo_seconds'] >= 60 * config(
                    'call_idle_reminders.early_demo_minutes'
                )
            ) {

                $due['demo'] = 'demo_early';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Praise Notification
        |--------------------------------------------------------------------------
        */

        if (
            $activity['demo_count'] >= 10
            && $this->elapsed(
                $sent['praise'] ?? [],
                $now,
                60
            )
        ) {

            $due['praise'] = 'praise';
        }

        return $due;
    }

    private function elapsed(array $record, CarbonImmutable $now, int $minutes): bool
    {
        return !isset($record['sent_at'])
            || CarbonImmutable::parse($record['sent_at'], $now->timezone)
                ->addMinutes($minutes)->lessThanOrEqualTo($now);
    }

    // private function message(string $stage, string $name): string
    // {
    //     return match ($stage) {
    //         'call_15' => "नमस्ते {$name}, आपने पिछले 15 मिनट से कोई कॉल नहीं की है। कृपया समय का ध्यान रखें और अधिक से अधिक कॉल करें, ताकि आपका टारगेट पूरा हो सके।",
    //         'demo_early' => "नमस्ते {$name}, आप पैनल का सही तरीके से उपयोग नहीं कर रहे हैं, इसीलिए आपके डेमो नहीं जा रहे हैं। कृपया सही तरीके से कॉल करें और अधिक से अधिक डेमो भेजें।",
    //         'call_30' => "{$name}, आप पिछले 30 मिनट से कॉलिंग नहीं कर रहे हैं। कृपया हमारे मैसेज को अनदेखा न करें। अपना समय बर्बाद न करें और तुरंत कॉल करना शुरू करें।",
    //         'call_repeat' => "{$name}, अभी भी आपकी तरफ से कोई कॉलिंग नहीं की जा रही है। कृपया काम को गंभीरता से लें और तुरंत कॉल करें व डेमो भेजें।",
    //         'praise' => "वाह {$name}! आपने पिछले 1 घंटे में 10 डेमो भेजे हैं। आप बहुत अच्छा काम कर रहे हैं। अगर आप इसी तरह मेहनत करते रहेंगे, तो आपकी सेल होने से कोई नहीं रोक सकता। Good Job! 👏🔥",
    //         'demo_50' => "{$name}, पिछले 50 मिनट से आपने पैनल के माध्यम से कोई डेमो नहीं भेजा है। आपका काम बहुत खराब चल रहा है। कृपया अपने काम करने के तरीके में सुधार करें और तुरंत डेमो भेजना शुरू करें।",
    //         'demo_repeat' => "{$name}, आपको पहले भी डेमो नहीं भेजने के संबंध में सूचित किया गया था, लेकिन अभी तक आपने कोई डेमो नहीं भेजा है। कृपया काम को गंभीरता से लें। तुरंत कॉलिंग करें और डेमो भेजना शुरू करें।",
    //     };
    // }

    private function prepareDrafts(
        int $userId,
        CallingActivityService $activity,
        CallingReminderMessages $messages,
        CarbonImmutable $shiftStart,
        CarbonImmutable $shiftEnd,
        bool $renewal,
    ): array {
        $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();

        if ($now->greaterThanOrEqualTo($shiftEnd) || $activity->isLunch($now)) {
            return [];
        }

        $state = DB::table(CallingActivityService::stateTable($renewal))
            ->where('user_id', $userId)
            ->first();

        if (
            !$state?->work_started_at
            || CarbonImmutable::parse($state->work_started_at, $now->timezone)->lessThan($shiftStart)
        ) {
            return [];
        }

        $sent = json_decode($state->sent ?? '{}', true);
        $snapshot = $activity->snapshot($userId, $state, $now, renewal: $renewal);
        $drafts = [];

        foreach ($this->due($snapshot, $sent, $now, $activity) as $lane => $stage) {
            $drafts[$lane] = [
                'stage' => $stage,
                'text' => $messages->draft($stage, (string) ($sent[$lane]['wording'] ?? '')),
            ];
        }

        return $drafts;
    }

    private function queueNotification(
        int $userId,
        string $message,
        CarbonImmutable $now,
        array $guard,
    ): void {

        $id = DB::table(
            'employee_push_notifications'
        )->insertGetId([
            'created_by' => null,
            'message' => $message,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('employee_push_recipients')->insert([
            'notification_id' => $id,
            'user_id' => $userId,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Send Super Admin Copy
        |--------------------------------------------------------------------------
        |
        | Admin notification does not depend on employee
        | Firebase delivery or admin attendance.
        |
        */

        app(EmployeePushAudit::class)->record(
            (int) $id,
            $userId,
            $message,
            false
        );

        /*
        |--------------------------------------------------------------------------
        | Existing Employee Notification
        |--------------------------------------------------------------------------
        */

        $deviceIds = DeviceToken::query()
            ->where('user_id', $userId)
            ->whereIn('platform', [
                'android',
                'ios',
            ])
            ->whereNotNull('token')
            ->where('token', '<>', '')
            ->pluck('id');

        foreach ($deviceIds as $deviceId) {

            $job = new SendEmployeePush(
                (int) $id,
                (int) $deviceId,
                $userId
            );

            $job->activityGuard = $guard;

            Bus::dispatch(
                $job->onConnection('database')
                    ->beforeCommit()
            );
        }
    }
}
