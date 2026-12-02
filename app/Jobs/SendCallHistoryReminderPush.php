<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\FirebasePushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SendCallHistoryReminderPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $backoff = 30;

    public function __construct(
        public int $notificationId,
        public int $userId,
        public int $deviceId,
    ) {}

    public function handle(FirebasePushService $firebase): void
    {
        $active = User::query()
            ->whereKey($this->userId)
            ->where('is_active', 1)
            ->exists();

        if (!$active) {
            return;
        }

        $device = DeviceToken::query()
            ->whereKey($this->deviceId)
            ->where('user_id', $this->userId)
            ->whereIn('platform', ['android', 'ios'])
            ->first();

        if (!$device || blank($device->token)) {
            return;
        }

        $body = DB::table('employee_push_notifications as n')
            ->join('employee_push_recipients as r', 'r.notification_id', '=', 'n.id')
            ->where('n.id', $this->notificationId)
            ->where('r.user_id', $this->userId)
            ->value('n.message');

        if ($body === null) {
            return;
        }

        $result = $firebase->sendToToken(
            deviceToken: $device->token,
            title: 'TeleCRM · Call Reminder',
            body: $body,
            data: [
                'type' => 'employee_notification',
                'notification_id' => (string) $this->notificationId,
            ],
            androidChannel: 'employee_notifications',
            androidClickAction: null,
        );

        if (empty($result['success']) && empty($result['invalid_token'])) {
            throw new RuntimeException(
                "Call reminder notification {$this->notificationId} failed for device {$this->deviceId}."
            );
        }
    }
}