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

        // इसके नीचे मौजूदा $baseUrl, HTTP request और logging का कोड रखें।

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

           $status = $response->json('is_working');

            return is_bool($status) ? $status : null;
        }

        if ($response->status() !== 200) {
            Log::warning('HRMS attendance returned an unexpected status.', [
                'hrms_id' => $hrmsId,
                'status' => $response->status(),
            ]);

           $status = $response->json('is_working');

            return is_bool($status) ? $status : null;
        }

        return $response->json('is_working') === true;
    }
}