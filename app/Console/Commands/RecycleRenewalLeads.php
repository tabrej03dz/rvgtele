<?php

namespace App\Console\Commands;

use App\Services\RenewalLeadRecycling;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecycleRenewalLeads extends Command
{
    protected $signature = 'renewal-leads:recycle';

    protected $description = 'Release due renewal leads and freeze leads refused by every eligible employee';

    public function handle(RenewalLeadRecycling $recycling): int
    {
        $asOf = now();
        $candidates = $recycling->candidates($asOf);
        $totals = ['released' => 0, 'frozen' => 0];

        foreach ((clone $candidates)->select('id')->lazyById(200) as $candidate) {
            $result = DB::transaction(function () use ($candidates, $candidate, $recycling, $asOf): ?string {
                $lead = (clone $candidates)->lockForUpdate()->find($candidate->id);

                return $lead ? $recycling->process($lead, $asOf) : null;
            }, 3);

            if ($result !== null) {
                $totals[$result]++;
            }
        }

        $this->info("Renewal leads released: {$totals['released']}. Frozen: {$totals['frozen']}.");

        return self::SUCCESS;
    }
}