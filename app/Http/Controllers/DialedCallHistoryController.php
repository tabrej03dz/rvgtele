<?php

namespace App\Http\Controllers;

use App\Exports\DialedCallHistoryExport;
use App\Models\CallHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class DialedCallHistoryController extends Controller
{
    private const REPORT_TIMEZONE = 'Asia/Kolkata';
    private const DEFAULT_PER_PAGE = 100;
    private const MAX_PER_PAGE = 500;
    private const DIRECTIONS = ['incoming', 'outgoing'];
    private const CALL_TYPES = ['incoming', 'outgoing', 'missed', 'rejected'];

    public function index(Request $request)
    {
        return redirect()->route('calling-crm.index', ['tab' => 'dialed'] + $request->only([
            'search', 'direction', 'call_type', 'call_status', 'user_id',
            'from_date', 'to_date', 'per_page', 'without_lead', 'page',
        ]));
    }

    public function report(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('calling-crm.view'), 403);

        $isSuperAdmin = $user->hasRole('super_admin');
        $canFilterEmployees = $isSuperAdmin || $user->hasAnyRole(['owner', 'admin']);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'direction' => ['nullable', Rule::in(self::DIRECTIONS)],
            'call_type' => ['nullable', Rule::in(self::CALL_TYPES)],
            'call_status' => ['nullable', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when($request->filled('from_date'), ['after_or_equal:from_date']),
            ],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'without_lead' => ['nullable', 'boolean'],
        ]);

        $filters['search'] = trim($filters['search'] ?? '');
        $filters['call_status'] = trim($filters['call_status'] ?? '');
        $filters['per_page'] = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);

        if (!$canFilterEmployees) {
            unset($filters['user_id']);
        }

        $filters = array_filter(
            $filters,
            static fn ($value) => $value !== null && $value !== ''
        );

        $storageTimezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now(self::REPORT_TIMEZONE)->startOfDay();

        $baseQuery = CallHistory::query()
            ->whereNotNull('mobile')
            ->where('mobile', '!=', '')
            ->whereIn('direction', self::DIRECTIONS);

        if (!$isSuperAdmin) {
            $baseQuery->whereHas('user', fn (Builder $query) => $query
                ->where('company_id', $user->company_id));
        }

        if (!$canFilterEmployees) {
            $baseQuery->where('user_id', $user->id);
        }

        $scope = clone $baseQuery;

        if (isset($filters['search'])) {
            $term = '%' . $filters['search'] . '%';

            $scope->where(function (Builder $query) use ($term) {
                $query->where('mobile', 'like', $term)
                    ->orWhereHas('lead', fn (Builder $leadQuery) => $leadQuery
                        ->withTrashed()
                        ->where('name', 'like', $term));
            });
        }

        if (isset($filters['user_id'])) {
            $scope->where('user_id', $filters['user_id']);
        }

        if (isset($filters['call_status'])) {
            $scope->where('call_status', $filters['call_status']);
        }

        $query = clone $scope;

        foreach (['direction', 'call_type'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (!empty($filters['without_lead'])) {
            $query->whereNull('lead_id');
        }

        if (isset($filters['from_date'])) {
            $start = CarbonImmutable::parse($filters['from_date'], self::REPORT_TIMEZONE)
                ->startOfDay()
                ->setTimezone($storageTimezone);

            $query->where('call_at', '>=', $start->toDateTimeString());
        }

        if (isset($filters['to_date'])) {
            $end = CarbonImmutable::parse($filters['to_date'], self::REPORT_TIMEZONE)
                ->startOfDay()
                ->addDay()
                ->setTimezone($storageTimezone);

            $query->where('call_at', '<', $end->toDateTimeString());
        }

        $query->with([
            'lead' => fn ($leadQuery) => $leadQuery->withTrashed()->select('id', 'name'),
            'user:id,name',
        ]);

        if ($request->boolean('export_dialed')) {
            $filename = 'dialed-call-history-' . now(self::REPORT_TIMEZONE)->format('Y-m-d-His') . '.xlsx';
            $download = Excel::download(
                new DialedCallHistoryExport($query, self::REPORT_TIMEZONE),
                $filename
            );
            $download->headers->set('Cache-Control', 'private, no-store');

            return $download;
        }

        $employees = collect();

        if ($canFilterEmployees) {
            $employees = User::query()
                ->whereIn('id', (clone $baseQuery)->select('user_id'))
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $todayQuery = (clone $scope)
            ->where('call_at', '>=', $today->setTimezone($storageTimezone)->toDateTimeString())
            ->where('call_at', '<', $today->addDay()->setTimezone($storageTimezone)->toDateTimeString());

        $urlParams = ['tab' => 'dialed'] + $filters;

        $histories = $query
            ->orderByDesc('call_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'])
            ->appends($urlParams)
            ->fragment('dialed-call-records');

        return view('calling-crm.history', [
            'isDialed' => true,
            'histories' => $histories,
            'employees' => $employees,
            'canFilterEmployees' => $canFilterEmployees,
            'filters' => $filters,
            'directions' => self::DIRECTIONS,
            'callTypes' => self::CALL_TYPES,
            'maxPerPage' => self::MAX_PER_PAGE,
            'reportTimezone' => self::REPORT_TIMEZONE,
            'today' => $today,
            'todayCounts' => $this->countCalls($todayQuery),
            'totalCounts' => $this->countCalls($scope),
            'cardFilters' => Arr::except($urlParams, [
                'direction', 'call_type', 'from_date', 'to_date', 'without_lead',
            ]),
        ]);
    }

    private function countCalls(Builder $query): array
    {
        $counts = $query->toBase()
            ->selectRaw(
                'COUNT(*) AS total,
                 COUNT(CASE WHEN direction = ? THEN 1 END) AS incoming,
                 COUNT(CASE WHEN direction = ? THEN 1 END) AS outgoing,
                 COUNT(CASE WHEN call_type = ? THEN 1 END) AS missed,
                 COUNT(CASE WHEN lead_id IS NULL THEN 1 END) AS without_lead',
                ['incoming', 'outgoing', 'missed']
            )
            ->first();

        return [
            'total' => (int) $counts->total,
            'incoming' => (int) $counts->incoming,
            'outgoing' => (int) $counts->outgoing,
            'missed' => (int) $counts->missed,
            'without_lead' => (int) $counts->without_lead,
        ];
    }
}