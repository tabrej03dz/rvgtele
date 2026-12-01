<?php

namespace App\Jobs;

use App\Models\Lead;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncDemoSentLeadsToMarketing implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 50;

    public int $uniqueFor = 3600;

    public array $backoff = [30, 90, 240];

    public function __construct(
        public int $companyId,
        public int $afterId = 0,
    ) {
        $this->onConnection('database');
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->companyId}:{$this->afterId}";
    }

    public function handle(): void
    {
        if (!config('marketing_demo_sync.enabled')
            || (int) config('marketing_demo_sync.company_id') !== $this->companyId) {
            return;
        }

        $baseUrl = rtrim((string) config('marketing_demo_sync.base_url'), '/');
        $token = (string) config('marketing_demo_sync.token');

        if (!str_starts_with($baseUrl, 'https://') || strlen($token) < 32) {
            throw new RuntimeException('Invalid Marketing demo sync URL or token.');
        }

        $leads = Lead::query()
            ->select([
                'id', 'name', 'email', 'mobile', 'company_name',
                'do_not_call', 'updated_at',
            ])
            ->where('company_id', $this->companyId)
            ->where('call_status', 'demo_sent')
            ->where('id', '>', $this->afterId)
            ->where(function ($query) {
                $query->whereNull('marketing_demo_synced_at')
                    ->orWhereColumn('updated_at', '>', 'marketing_demo_synced_at');
            })
            ->orderBy('id')
            ->limit(100)
            ->get();

        if ($leads->isEmpty()) {
            return;
        }

        $payload = $leads->map(fn (Lead $lead) => [
            'id' => $lead->id,
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => $lead->mobile,
            'company' => $lead->company_name,
            'do_not_call' => (bool) $lead->do_not_call,
        ])->all();

        $response = Http::acceptJson()
            ->asJson()
            ->withToken($token)
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(5)
            ->timeout(25)
            ->post($baseUrl . '/api/integrations/telecrm/demo-sent', [
                'leads' => $payload,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException(
                'Marketing demo sync returned HTTP ' . $response->status() . '.'
            );
        }

        $syncedIds = $response->json('synced_ids');
        $skipped = $response->json('skipped');

        if (!is_array($syncedIds) || !is_array($skipped)) {
            throw new RuntimeException('Invalid Marketing demo sync response.');
        }

        $accepted = array_fill_keys($syncedIds, true);

        foreach ($leads as $lead) {
            if (!isset($accepted[$lead->id])) {
                continue;
            }

            $sourceUpdatedAt = $lead->getRawOriginal('updated_at');

            DB::table('leads')
                ->where('id', $lead->id)
                ->where('company_id', $this->companyId)
                ->where('call_status', 'demo_sent')
                ->whereNull('deleted_at')
                ->where('updated_at', $sourceUpdatedAt)
                ->update([
                    'marketing_demo_synced_at' => $sourceUpdatedAt ?? now(),
                ]);
        }

        Log::info('Marketing demo sync batch completed', [
            'company_id' => $this->companyId,
            'synced' => count($syncedIds),
            'sms_queued' => (int) $response->json('sms_queued', 0),
            'skipped' => $skipped,
        ]);

        if ($leads->count() === 100) {
            self::dispatch($this->companyId, (int) $leads->last()->id);
        }
    }
}