<?php

use App\Services\PublishCallHistoryReminders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('followups:send-reminder-notifications')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/followup-reminder.log'));

Schedule::call(function () {
    Log::info('HOSTINGER AUTOMATIC CRON WORKING', [
        'server_time' => now()->toDateTimeString(),
    ]);
})
    ->name('hostinger-automatic-cron-test')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('calling:send-idle-reminders')
    ->everyMinute()
    ->when(fn () => config('call_idle_reminders.enabled'))
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/call-idle-reminders.log'));

Schedule::call(fn () => app(PublishCallHistoryReminders::class)())
    ->name('calling-crm:publish-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);