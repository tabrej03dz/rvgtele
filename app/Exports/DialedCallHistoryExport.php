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
    public function __construct(private Builder $query)
    {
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

        foreach ($histories as $call) {
            $callAt = $call->call_at ?? $call->created_at;

            yield [
                $call->id,
                $call->mobile ?: $call->lead?->mobile,
                $call->lead_id,
                $call->lead?->name,
                $call->user_id,
                $call->user?->name,
                $call->direction,
                $call->call_type,
                $call->call_status,
                $call->call_duration,
                $callAt?->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                $call->remarks,
            ];
        }
    }
}