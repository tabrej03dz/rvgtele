<?php

namespace App\Services;

use App\Jobs\SendCallHistoryReminderPush;
use App\Models\DeviceToken;
use App\Models\RenewalLead;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class PublishRenewalCallReminders
{
    public function __invoke(): void
    {
        $due = DB::table('renewal_call_reminders')

            ->whereNull('published_at')

            ->whereNull('dismissed_at')

            ->where(
                'due_at',
                '<=',
                now('UTC')->toDateTimeString()
            );

        foreach ($due->lazyById(100) as $reminder) {

            try {

                $this->publish($reminder);

            } catch (Throwable $exception) {

                report($exception);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Publish Reminder Notification
    |--------------------------------------------------------------------------
    */

    private function publish(object $reminder): void
    {
        DB::transaction(function () use ($reminder): void {

            $now = now();

            $user = User::query()
                ->whereKey($reminder->user_id)
                ->where('is_active', 1)
                ->first();

            if (!$user) {
                return;
            }

            $leadQuery = RenewalLead::query()

                ->whereKey($reminder->renewal_lead_id)

                ->where(
                    'company_id',
                    $reminder->company_id
                )

                ->whereNull('source_archived_at');

            if (!$user->hasRole('super_admin')) {

                $leadQuery
                    ->where('company_id', $user->company_id)
                    ->where('assigned_to', $user->id);

            } else {

                $leadQuery->where(
                    'company_id',
                    (int) config('postimage_renewals.company_id')
                );
            }

            $lead = $leadQuery->first();

            if (!$lead) {
                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Prevent Duplicate Reminder Publication
            |--------------------------------------------------------------------------
            */

            $claimed = DB::table('renewal_call_reminders')

                ->where('id', $reminder->id)

                ->whereNull('published_at')

                ->whereNull('dismissed_at')

                ->update([

                    'published_at' => now('UTC')
                        ->toDateTimeString(),

                    'updated_at' => $now,
                ]);

            if ($claimed === 0) {
                return;
            }

            $leadName = $lead->business_name
                ?: $lead->name
                ?: $reminder->lead_name;

            $mobile = $lead->phone ?: 'Not available';

            $body = "Renewal Call Reminder"
                . "\n\nCustomer: {$leadName}"
                . "\nMobile: {$mobile}"
                . "\n\n{$reminder->message}";

            /*
            |--------------------------------------------------------------------------
            | Save Employee Notification
            |--------------------------------------------------------------------------
            */

            $notificationId = DB::table(
                'employee_push_notifications'
            )->insertGetId([

                'created_by' => $reminder->user_id,

                'is_call_history_reminder' => true,

                'message' => $body,

                'created_at' => $now,

                'updated_at' => $now,
            ]);

            DB::table(
                'employee_push_recipients'
            )->insert([

                'notification_id' => $notificationId,

                'user_id' => $reminder->user_id,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Send Copy To All Active Super Admins
            |--------------------------------------------------------------------------
            */

            app(EmployeePushAudit::class)->record(

                (int) $notificationId,

                (int) $reminder->user_id,

                $body,

                false
            );

            /*
            |--------------------------------------------------------------------------
            | Get Registered Mobile Devices
            |--------------------------------------------------------------------------
            */

            $deviceIds = DeviceToken::query()

                ->where('user_id', $reminder->user_id)

                ->whereIn('platform', [

                    'android',

                    'ios',
                ])

                ->whereNotNull('token')

                ->where('token', '<>', '')

                ->pluck('id');

            $queueDatabase = config(
                'queue.connections.database.connection'
            ) ?: DB::getDefaultConnection();

            /*
            |--------------------------------------------------------------------------
            | Send Firebase Notification
            |--------------------------------------------------------------------------
            */

            foreach ($deviceIds as $deviceId) {

                $job = new SendCallHistoryReminderPush(

                    (int) $notificationId,

                    (int) $reminder->user_id,

                    (int) $deviceId,
                );

                $job->onConnection('database')
                    ->onQueue('notifications');

                Bus::dispatch(

                    $queueDatabase === DB::getDefaultConnection()

                        ? $job->beforeCommit()

                        : $job->afterCommit()
                );
            }

        }, 3);
    }
}