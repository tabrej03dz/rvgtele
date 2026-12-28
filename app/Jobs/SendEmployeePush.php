<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\CallingActivityService;
use App\Services\EmployeePushAudit;
use App\Services\FirebasePushService;
use App\Services\HrmsAttendanceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendEmployeePush implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public ?array $activityGuard = null;

    public function __construct(
        public int $notificationId,
        public int $deviceId,
        public int $userId,
    ) {}

    public function handle(
        FirebasePushService $firebase,
        HrmsAttendanceService $attendance,
        CallingActivityService $activity,
        EmployeePushAudit $audit,
    ): void {
        $device = DeviceToken::query()
            ->whereKey($this->deviceId)
            ->where('user_id', $this->userId)
            ->whereIn('platform', ['android', 'ios'])
            ->first();

        if (!$device || blank($device->token)) {
            return;
        }

        $notification = DB::table('employee_push_notifications as n')
            ->join('employee_push_recipients as r', 'r.notification_id', '=', 'n.id')
            ->where('n.id', $this->notificationId)
            ->where('r.user_id', $this->userId)
            ->first([
                'n.message',
                'n.image_path',
                'n.video_path',
                'n.is_admin_copy',
                'n.created_by',
            ]);

        if (!$notification) {
            return;
        }

        $isAdminCopy = (bool) $notification->is_admin_copy;
        $body = $notification->message;

        if ($body === '') {
            $body = match (true) {
                $notification->image_path && $notification->video_path =>
                    'New image and video. Tap to open.',
                (bool) $notification->video_path => 'New video. Tap to open.',
                default => 'New image. Tap to open.',
            };
        }

        $isSuperAdmin = User::role('super_admin')
            ->whereKey($this->userId)
            ->where('users.is_active', 1)
            ->exists();

        /*
        |--------------------------------------------------------------------------
        | Notification Recipient Validation
        |--------------------------------------------------------------------------
        |
        | Super Admin does not require HRMS ID or working status.
        | Normal employees must pass existing attendance checks.
        |
        */

        if ($isAdminCopy && !$isSuperAdmin) {
            return;
        }

        // Old automatic employee jobs without a saved activity guard cannot
        // be safely revalidated. Do not deliver a stale warning from a backlog.
        // Manual notifications and admin copies keep their existing behavior.
        if (!$isAdminCopy && $notification->created_by === null && $this->activityGuard === null) {
            Log::info('Legacy automatic employee push skipped: missing activity guard.', [
                'notification_id' => $this->notificationId,
                'user_id' => $this->userId,
            ]);

            return;
        }

        if (!$isSuperAdmin && !$this->employeeCanReceive($attendance)) {
            return;
        }

        // Check after HRMS, as close to FCM sending as possible. This also
        // protects guarded jobs addressed to a user who has super-admin access.
        if (!$isAdminCopy && $this->activityGuard !== null
            && !$activity->pushIsCurrent($this->userId, $this->activityGuard)) {
            Log::info('Employee push skipped because reminder is no longer current.', [
                'notification_id' => $this->notificationId,
                'user_id' => $this->userId,
                'stage' => $this->activityGuard['stage'] ?? null,
            ]);

            return;
        }

        $result = $firebase->sendToToken(
            deviceToken: $device->token,
            title: $isAdminCopy
                ? 'TeleCRM · Employee Notification'
                : 'TeleCRM',
            body: $body,
            data: [
                'type' => 'employee_notification',
                'notification_id' => (string) $this->notificationId,
            ],
            androidChannel: 'employee_notifications',
            androidClickAction: null,
        );

        if ($result['success'] ?? false) {
            if (!$isAdminCopy && !$isSuperAdmin) {
            $audit->record(
                $this->notificationId,
                $this->userId,
                $body
            );
        }

            return;
        }

        if (!($result['invalid_token'] ?? false)) {
            throw new RuntimeException(sprintf(
                'Employee notification %d failed for device %d. FCM status: %s.',
                $this->notificationId,
                $this->deviceId,
                $result['status'] ?? 'unknown',
            ));
        }
    }

    private function employeeCanReceive(
        HrmsAttendanceService $attendance,
    ): bool {
        $hrmsId = User::query()
            ->whereKey($this->userId)
            ->where('is_active', 1)
            ->value('hrms_id');

        $working = $attendance->workStatus((int) $hrmsId);

        if ($working !== true) {
            Log::warning('Employee push skipped by attendance check.', [
                'notification_id' => $this->notificationId,
                'user_id' => $this->userId,
                'reason' => $working === null ? 'hrms_unavailable' : 'not_working',
            ]);

            return false;
        }

        return true;
    }
}