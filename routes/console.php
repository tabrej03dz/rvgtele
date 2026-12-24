<?php

use App\Services\PublishCallHistoryReminders;
use App\Services\PublishRenewalCallReminders;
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

Schedule::command('calling:send-idle-reminders --renewal')
    ->everyMinute()
    ->when(fn () => config('call_idle_reminders.enabled'))
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/renewal-call-idle-reminders.log'));

Schedule::call(fn () => app(PublishCallHistoryReminders::class)())
    ->name('calling-crm:publish-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::call(fn () => app(PublishRenewalCallReminders::class)())
    ->name('renewal-crm:publish-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('renewal-leads:recycle')
    ->everyMinute()
    ->withoutOverlapping(10);

Artisan::command('simple-leads:recycle', function () {
    \App\Models\Company::query()->select('id')->chunkById(100, function ($companies) {
        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            (static function (int $companyId): int {
                $now = now();
                $cutoff = $now->copy()->subHours(48);
        
                $latestHistoryCreatedAt = \App\Models\CallHistory::query()
                    ->selectRaw('MAX(call_histories.created_at)')
                    ->whereColumn('call_histories.lead_id', 'leads.id');
        
                return \App\Models\Lead::query()
                    ->where('leads.company_id', $companyId)
                    ->where('leads.call_status', 'not_answered')
                    ->has('callHistories', '=', 1)
                    ->where($latestHistoryCreatedAt, '<=', $cutoff)
                    ->update([
                        'assigned_to' => null,
                        'call_status' => 'pending',
                        'updated_at' => $now,
                    ]);
            })($companyId);
        }
    });
})->purpose('Recycle expired unanswered simple leads');

Schedule::command('simple-leads:recycle')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::call(function () {
    \App\Jobs\SyncDemoSentLeadsToMarketing::dispatch();
})->name('marketing-demo-sync')->everyFiveMinutes()
    ->when(fn () => config('marketing_demo_sync.enabled'))->withoutOverlapping(10);
