<?php

namespace App\Services;

use App\Jobs\SendEmployeePush;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmployeePushAudit
{
    /**
     * Get all active Super Admin IDs.
     *
     * No HRMS or attendance validation.
     */
    public function adminIds(?int $excludeUserId = null)
    {
        return User::role('super_admin')
            ->where('users.is_active', 1)
            ->when(
                $excludeUserId !== null,
                fn ($query) => $query->where(
                    'users.id',
                    '!=',
                    $excludeUserId
                )
            )
            ->pluck('users.id');
    }

    public function record(
        int $notificationId,
        int $employeeId,
        string $body,
        bool $delivered = true
    ): void {
        try {

            $employee = User::query()->find($employeeId);

            if (!$employee) {
                return;
            }

            if ($employee->hasRole('super_admin')) {
                return;
            }

            $adminIds = $this->adminIds($employeeId);

            if ($adminIds->isEmpty()) {
                return;
            }

            DB::transaction(function () use (
                $notificationId,
                $employee,
                $adminIds,
                $body,
                $delivered
            ): void {

                $now = now();

                $source = DB::table(
                    'employee_push_notifications'
                )
                    ->where('id', $notificationId)
                    ->first();

                if (!$source || $source->is_admin_copy) {
                    return;
                }

                /*
                | Prevent duplicate Super Admin copies.
                */

                $claimed = DB::table(
                    'employee_push_recipients'
                )
                    ->where(
                        'notification_id',
                        $notificationId
                    )
                    ->where('user_id', $employee->id)
                    ->whereNull('admin_copied_at')
                    ->update([
                        'admin_copied_at' => $now,
                    ]);

                if ($claimed === 0) {
                    return;
                }

                $status = $delivered
                    ? 'notification Firebase ne accept kiya:'
                    : 'notification generate hua:';

                $adminNotificationId = DB::table(
                    'employee_push_notifications'
                )->insertGetId([
                    'created_by' => null,

                    'is_admin_copy' => true,

                    'message' =>
                        "{$employee->name} "
                        . "(ID {$employee->id}) ke liye "
                        . "{$status}\n\n{$body}",

                    'image_path' => $source->image_path,

                    'video_path' => $source->video_path,

                    'created_at' => $now,

                    'updated_at' => $now,
                ]);

                DB::table(
                    'employee_push_recipients'
                )->insert(
                    $adminIds->map(fn ($adminId) => [
                        'notification_id' =>
                            $adminNotificationId,

                        'user_id' => $adminId,
                    ])->all()
                );

                $devices = DeviceToken::query()
                    ->whereIn('user_id', $adminIds)
                    ->whereIn('platform', [
                        'android',
                        'ios',
                    ])
                    ->whereNotNull('token')
                    ->where('token', '<>', '')
                    ->get(['id', 'user_id']);

                foreach ($devices as $device) {

                    $job = new SendEmployeePush(
                        notificationId:
                            (int) $adminNotificationId,

                        deviceId:
                            (int) $device->id,

                        userId:
                            (int) $device->user_id,
                    );

                    $job->tries = 3;

                    Bus::dispatch(
                        $job->onConnection('database')
                            ->onQueue('notifications')
                            ->afterCommit()
                    );
                }

                Log::info(
                    'SUPER ADMIN NOTIFICATION CREATED',
                    [
                        'notification_id' =>
                            $adminNotificationId,

                        'employee_id' =>
                            $employee->id,

                        'admin_ids' =>
                            $adminIds->all(),

                        'devices' =>
                            $devices->count(),
                    ]
                );

            }, 3);

        } catch (Throwable $exception) {

            Log::error(
                'SUPER ADMIN NOTIFICATION FAILED',
                [
                    'notification_id' =>
                        $notificationId,

                    'employee_id' =>
                        $employeeId,

                    'error' =>
                        $exception->getMessage(),
                ]
            );

            report($exception);
        }
    }
}