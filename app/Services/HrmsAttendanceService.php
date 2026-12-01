<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HrmsAttendanceService
{
    public function isWorking(int $hrmsId): bool
    {
        return $this->workStatus($hrmsId) === true;
    }

    public function workStatus(int $hrmsId): ?bool
    {
        if ($hrmsId <= 0) {
            return false;
        }

        $baseUrl = rtrim((string) config('services.hrms.base_url'), '/');

        $request = Http::acceptJson()
            ->connectTimeout(2)
            ->timeout(4);

        $token = config('services.hrms.token');

        if (is_string($token) && $token !== '') {
            $request->withToken($token);
        }

        try {
            $response = $request->get("{$baseUrl}/is-present/{$hrmsId}");
        } catch (ConnectionException) {
            Log::warning('HRMS attendance connection failed.', [
                'hrms_id' => $hrmsId,
            ]);

            return null;
        }

        if (!$response->ok()) {
            Log::warning('HRMS attendance returned an unexpected status.', [
                'hrms_id' => $hrmsId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $working = $response->json('is_working');

        if (!is_bool($working)) {
            Log::warning('HRMS response is missing a boolean is_working value.', [
                'hrms_id' => $hrmsId,
            ]);

            return null;
        }

        return $working;
    }
}