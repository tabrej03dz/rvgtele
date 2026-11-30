<?php

namespace App\Exports;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

class DialedCallHistoryExport extends StringValueBinder implements
    FromGenerator,
    WithCustomValueBinder,
    WithHeadings,
    WithStrictNullComparison
{
    public function __construct(
        private Builder $query,
        private string $reportTimezone
    ) {
    }

    public function headings(): array
    {
        return [
            'call_history_id',
            'mobile',
            'lead_id',
            'lead_name',
            'employee_id',
            'employee_name',
            'direction',
            'call_type',
            'call_status',
            'duration_seconds',
            'call_at_ist',
            'remarks',
        ];
    }

    public function generator(): Generator
    {
        $histories = (clone $this->query)->reorder()->lazyByIdDesc(500);

        foreach ($histories as $history) {
            yield [
                $history->id,
                $history->mobile,
                $history->lead_id,
                $history->lead?->name,
                $history->user_id,
                $history->user?->name,
                $history->direction,
                $history->call_type,
                $history->call_status,
                $history->call_duration,
                $history->call_at?->copy()->setTimezone($this->reportTimezone)->format('Y-m-d H:i:s'),
                $history->remarks,
            ];
        }
    }
}