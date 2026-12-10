<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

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

        try {
            $response = $this->attendanceRequest(Http::acceptJson())
                ->get("{$baseUrl}/is-present/{$hrmsId}");
        } catch (ConnectionException $exception) {
            $response = $exception;
        }

        return $this->readWorkStatus($hrmsId, $response);
    }

    /** @return list<int> */
    public function workingIds(array $hrmsIds): array
    {
        $hrmsIds = array_unique(array_map('intval', $hrmsIds));
        $hrmsIds = array_filter($hrmsIds, fn (int $id) => $id > 0);

        if ($hrmsIds === []) {
            return [];
        }

        $baseUrl = rtrim((string) config('services.hrms.base_url'), '/');
        if ($baseUrl === '') {
            return [];
        }

        $responses = Http::pool(function (Pool $pool) use ($hrmsIds, $baseUrl): void {
            foreach ($hrmsIds as $hrmsId) {
                $this->attendanceRequest($pool->as((string) $hrmsId)->acceptJson())
                    ->get("{$baseUrl}/is-present/{$hrmsId}");
            }
        });

        $workingIds = [];
        foreach ($responses as $hrmsId => $response) {
            if ($this->readWorkStatus((int) $hrmsId, $response) === true) {
                $workingIds[] = (int) $hrmsId;
            }
        }

        return $workingIds;
    }

    private function attendanceRequest(PendingRequest $request): PendingRequest
    {
        $request->connectTimeout(2)->timeout(4);

        $token = config('services.hrms.token');
        if (is_string($token) && $token !== '') {
            $request->withToken($token);
        }

        return $request;
    }

    private function readWorkStatus(int $hrmsId, Response|Throwable $response): ?bool
    {
        if ($response instanceof Throwable) {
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
