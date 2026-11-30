<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HrmsAttendanceService
{
    public function isWorking(int $hrmsId): bool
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
            Log::warning('HRMS attendance request failed to connect.', [
                'hrms_id' => $hrmsId,
            ]);

            return false;
        }

        if ($response->status() !== 200) {
            Log::warning('HRMS attendance returned an unexpected status.', [
                'hrms_id' => $hrmsId,
                'status' => $response->status(),
            ]);

            return false;
        }

        return $response->json('is_working') === true;
    }
}