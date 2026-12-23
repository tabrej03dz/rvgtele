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
        return array_keys(array_filter(
            $this->workStatuses($hrmsIds),
            static fn (?bool $working): bool => $working === true
        ));
    }

    /**
     * Get attendance in parallel. True = working, false = not working,
     * null = attendance could not be verified.
     *
     * @return array<int, bool|null>
     */
    public function workStatuses(array $hrmsIds): array
    {
        $hrmsIds = array_values(array_unique(array_filter(
            array_map('intval', $hrmsIds),
            static fn (int $id): bool => $id > 0
        )));

        $statuses = array_fill_keys($hrmsIds, null);

        $baseUrl = rtrim((string) config('services.hrms.base_url'), '/');
        if ($hrmsIds === [] || $baseUrl === '') {
            return $statuses;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($hrmsIds, $baseUrl): void {
                foreach ($hrmsIds as $hrmsId) {
                    $this->attendanceRequest($pool->as((string) $hrmsId)->acceptJson())
                        ->get("{$baseUrl}/is-present/{$hrmsId}");
                }
            });
        } catch (ConnectionException $exception) {
            Log::warning('HRMS attendance pool connection failed.');

            return $statuses;
        }

        foreach ($hrmsIds as $hrmsId) {
            if (isset($responses[$hrmsId])) {
                $statuses[$hrmsId] = $this->readWorkStatus($hrmsId, $responses[$hrmsId]);
            }
        }

        return $statuses;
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
