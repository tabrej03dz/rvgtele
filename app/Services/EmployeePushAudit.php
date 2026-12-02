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
    public function record(int $notificationId, int $employeeId, string $body): void
    {
        try {
            $employee = User::query()->find($employeeId, ['id', 'name']);

            if (!$employee) {
                return;
            }

            $adminIds = User::role('super_admin')
                ->where('users.is_active', 1)
                ->where('users.id', '!=', $employeeId)
                ->pluck('users.id');

            if ($adminIds->isEmpty()) {
                return;
            }

            DB::transaction(function () use ($notificationId, $employee, $adminIds, $body): void {
                $now = now();

                $claimed = DB::table('employee_push_recipients')
                    ->where('notification_id', $notificationId)
                    ->where('user_id', $employee->id)
                    ->whereNull('admin_copied_at')
                    ->update(['admin_copied_at' => $now]);

                if ($claimed === 0) {
                    return;
                }

                $adminNotificationId = DB::table('employee_push_notifications')->insertGetId([
                    'created_by' => null,
                    'is_admin_copy' => true,
                    'message' => "{$employee->name} (ID {$employee->id}) ko yeh notification bheja gaya:\n\n{$body}",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('employee_push_recipients')->insert(
                    $adminIds->map(fn ($adminId) => [
                        'notification_id' => $adminNotificationId,
                        'user_id' => $adminId,
                    ])->all()
                );

                $devices = DeviceToken::query()
                    ->whereIn('user_id', $adminIds)
                    ->whereIn('platform', ['android', 'ios'])
                    ->whereNotNull('token')
                    ->where('token', '<>', '')
                    ->get(['id', 'user_id']);

                foreach ($devices as $device) {
                    $job = new SendEmployeePush(
                        notificationId: (int) $adminNotificationId,
                        deviceId: (int) $device->id,
                        userId: (int) $device->user_id,
                    );

                    $job->tries = 3;

                    Bus::dispatch(
                        $job->onConnection('database')
                            ->onQueue('notifications')
                            ->afterCommit()
                    );
                }
            }, 3);
        } catch (Throwable $exception) {
            Log::warning('Could not create or queue the employee push admin copy.', [
                'notification_id' => $notificationId,
                'employee_id' => $employeeId,
                'exception' => $exception::class,
            ]);

            report($exception);
        }
    }
}