<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\Lead;
use App\Models\RenewalLead;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use RuntimeException;

class MobileCallService
{
    protected $messaging;

    public function __construct()
    {
        $credentials = config('services.firebase.credentials');

        if (!$credentials) {
            throw new RuntimeException(
                'Firebase credentials path is not configured.'
            );
        }

        if (
            !str_starts_with($credentials, '/')
            && !preg_match('~^[A-Za-z]:[\\\\/]~', $credentials)
        ) {
            $credentials = base_path($credentials);
        }

        if (!is_file($credentials) || !is_readable($credentials)) {
            throw new RuntimeException(
                'Firebase service account file not found.'
            );
        }

        $firebaseConfig = json_decode(file_get_contents($credentials), true);

        if (!is_array($firebaseConfig) || empty($firebaseConfig['project_id'])) {
            throw new RuntimeException(
                'Invalid Firebase service account JSON.'
            );
        }

        $projectId = $firebaseConfig['project_id'];
        $configuredProjectId = config('services.firebase.project_id');

        if ($configuredProjectId && $configuredProjectId !== $projectId) {
            throw new RuntimeException(
                'Firebase project ID does not match service account.'
            );
        }

        $this->messaging = (new Factory)
            ->withServiceAccount($credentials)
            ->withProjectId($projectId)
            ->createMessaging();
    }

    public function send(User $user, Lead $lead): array
    {
        return $this->sendCall(
            $user,
            (string) $lead->name,
            trim((string) $lead->mobile),
            [
                'type' => 'call_lead',
                'action' => 'open_lead_and_dial',
                'lead_id' => (string) $lead->id,
            ],
        );
    }

    public function sendRenewal(User $user, RenewalLead $lead, string $mobile): array
    {
        return $this->sendCall(
            $user,
            (string) ($lead->business_name ?: $lead->name ?: 'Renewal Lead'),
            trim($mobile),
            [
                'type' => 'call_renewal_lead',
                'action' => 'open_renewal_lead_and_dial',
                'renewal_lead_id' => (string) $lead->id,
            ],
        );
    }

    private function sendCall(
        User $user,
        string $name,
        string $mobile,
        array $destination,
    ): array {
        if ($mobile === '') {
            throw new RuntimeException('This lead does not have a mobile number.');
        }

        $device = DeviceToken::query()
            ->where('user_id', $user->id)
            ->whereNotNull('token')
            ->where('token', '<>', '')
            ->orderByRaw('last_used_at IS NULL')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->first();

        if (!$device) {
            throw new RuntimeException(
                'No mobile device is registered for this user.'
            );
        }

        $requestId = (string) Str::uuid();

        $message = CloudMessage::new()
            ->withToken($device->token)
            ->withNotification(Notification::create('Call ' . $name, $mobile))
            ->withData([
                ...$destination,
                'lead_name' => $name,
                'mobile' => $mobile,
                'request_id' => $requestId,
                'sent_at' => now()->toIso8601String(),
            ]);

        try {
            $this->messaging->send($message);
        } catch (NotFound $exception) {
            Log::warning('Mobile call Firebase device not registered.', [
                'user_id' => $user->id,
                'device_id' => $device->id,
                'firebase_project' => config('services.firebase.project_id'),
            ]);

            throw new RuntimeException(
                'Mobile device registration is invalid. '
                . 'Please register your device again using the mobile app.',
                0,
                $exception,
            );
        }

        $device->update([
            'last_used_at' => now(),
        ]);

        return [
            'device_id' => $device->id,
            'platform' => $device->platform,
            'mobile' => $mobile,
            'request_id' => $requestId,
        ];
    }
}