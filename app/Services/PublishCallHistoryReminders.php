<?php

namespace App\Services;

use App\Jobs\SendCallHistoryReminderPush;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class PublishCallHistoryReminders
{
    public function __invoke(): void
    {
        $due = DB::table('call_history_reminders')
            ->whereNull('published_at')
            ->where('due_at', '<=', now('UTC')->toDateTimeString());

        foreach ($due->lazyById(100) as $reminder) {
            try {
                $this->publish($reminder);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function publish(object $reminder): void
    {
        DB::transaction(function () use ($reminder): void {
            $now = now();

            $claimed = DB::table('call_history_reminders')
                ->where('id', $reminder->id)
                ->whereNull('published_at')
                ->update([
                    'published_at' => now('UTC')->toDateTimeString(),
                    'updated_at' => $now,
                ]);

            if ($claimed === 0) {
                return;
            }

            $active = User::query()
                ->whereKey($reminder->user_id)
                ->where('is_active', 1)
                ->exists();

            if (!$active) {
                return;
            }

            $notificationId = DB::table('employee_push_notifications')->insertGetId([
                'created_by' => $reminder->user_id,
                'is_call_history_reminder' => true,
                'message' => "Call reminder · {$reminder->lead_name}\n\n{$reminder->message}",
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('employee_push_recipients')->insert([
                'notification_id' => $notificationId,
                'user_id' => $reminder->user_id,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Notify All Active Super Admins
            |--------------------------------------------------------------------------
            */

            app(EmployeePushAudit::class)->record(
                (int) $notificationId,
                (int) $reminder->user_id,
                "Call reminder · {$reminder->lead_name}"
                    . "\n\n{$reminder->message}",
                false
            );

            $deviceIds = DeviceToken::query()
                ->where('user_id', $reminder->user_id)
                ->whereIn('platform', ['android', 'ios'])
                ->whereNotNull('token')
                ->where('token', '<>', '')
                ->pluck('id');

            $queueDatabase = config('queue.connections.database.connection')
                ?: DB::getDefaultConnection();

            foreach ($deviceIds as $deviceId) {
                $job = (new SendCallHistoryReminderPush(
                    (int) $notificationId,
                    (int) $reminder->user_id,
                    (int) $deviceId,
                ))->onConnection('database')->onQueue('notifications');

                Bus::dispatch(
                    $queueDatabase === DB::getDefaultConnection()
                        ? $job->beforeCommit()
                        : $job->afterCommit()
                );
            }
        }, 3);
    }
}