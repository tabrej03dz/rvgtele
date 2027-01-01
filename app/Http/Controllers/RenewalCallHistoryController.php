<?php

namespace App\Http\Controllers;

use App\Models\RenewalCallHistory;
use App\Models\RenewalLead;
use App\Services\MobileCallService;
use App\Models\Team;
use App\Models\User;
use App\Support\RenewalLeadHistoryData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\LeadController;

class RenewalCallHistoryController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Company Access
    |--------------------------------------------------------------------------
    */

    private function companyId(Request $request): int
    {
        $user = $request->user();

        $companyId = $user->hasRole('super_admin')
            ? (int) config('postimage_renewals.company_id')
            : (int) $user->company_id;

        abort_if($companyId < 1, 403);

        return $companyId;
    }

    /*
    |--------------------------------------------------------------------------
    | Team Employee Access
    |--------------------------------------------------------------------------
    */

    private function visibleUserIds(Request $request): ?array
    {
        $user = $request->user();

        if ($user->hasAnyRole([
            'super_admin',
            'owner',
            'admin',
        ])) {
            return null;
        }

        $teamIds = Team::query()
            ->where('company_id', $user->company_id)
            ->where('leader_id', $user->id)
            ->where('is_active', true)
            ->select('id');

        $memberIds = User::query()
            ->where('company_id', $user->company_id)
            ->whereIn('team_id', $teamIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge(
            [(int) $user->id],
            $memberIds
        )));
    }

    /*
    |--------------------------------------------------------------------------
    | Authorized Call History
    |--------------------------------------------------------------------------
    */

    private function historyQuery(Request $request): Builder
    {
        abort_unless(
            $request->user()->can('leads.view'),
            403
        );

        abort_unless($request->user()->is_active, 403);

        $query = RenewalCallHistory::query()
            ->where(
                'renewal_call_histories.company_id',
                $this->companyId($request)
            );

        $visibleUserIds = $this->visibleUserIds($request);

        if ($visibleUserIds !== null) {

            $query->whereIn(
                'renewal_call_histories.user_id',
                $visibleUserIds
            );
        }

        return $query;
    }


    public function apiIndex(Request $request): JsonResponse
    {
        $query = $this->historyQuery($request);
        $companyId = $this->companyId($request);

        $filters = $request->validate([
            'renewal_lead_id' => 'nullable|integer|min:1',
            'call_status' => 'nullable|string|max:255',
            'direction' => 'nullable|in:incoming,outgoing',
            'call_type' => 'nullable|in:incoming,outgoing,missed,rejected,dialed,dial',
            'no_leads' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        foreach (['renewal_lead_id', 'call_status', 'direction'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (!empty($filters['no_leads'])) {
            $query->whereNull('renewal_call_histories.renewal_lead_id');
        }

        $this->filterCallType($query, $filters['call_type'] ?? null);

        $histories = $query
            ->with([
                'user:id,name',
                'renewalLead' => fn ($leads) => $leads
                    ->where('company_id', $companyId)
                    ->with(RenewalLeadHistoryData::relations()),
            ])
            ->orderByRaw('COALESCE(call_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        $histories->through(function (RenewalCallHistory $call): array {
            $lead = $call->renewalLead;

            return [
                'id' => $call->id,
                'renewal_lead_id' => $call->renewal_lead_id,
                'lead_type' => 'renewal',
                'name' => $lead?->name,
                'business_name' => $lead?->business_name,
                'is_hot' => $lead?->is_hot,
                'employee' => $call->user?->name,
                'mobile' => $call->mobile,
                'call_status' => $call->call_status,
                'direction' => $call->direction,
                'call_type' => $call->call_type,
                'call_duration' => $call->call_duration,
                'call_at' => ($call->call_at ?? $call->created_at)?->toISOString(),
                'remarks' => $call->remarks,
                'client_call_id' => $call->client_call_id,
                'recording_url' => $call->recording
                    ? route('api.renewal-call-history.recording', [
                        'history' => $call->id,
                    ])
                    : null,
                'renewal_lead' => $lead === null
                    ? null
                    : RenewalLeadHistoryData::from($lead),
            ];
        });

        return response()->json($histories)
            ->header('Cache-Control', 'private, no-store');
    }

    private function filterCallType(Builder $query, ?string $type): void
    {
        if ($type === 'missed') {
            $query->where(function (Builder $calls) {
                $calls->where('call_type', 'missed')
                    ->orWhere('call_status', 'missed');
            });
        } elseif (in_array($type, ['dialed', 'dial'], true)) {
            $query->whereIn('call_type', ['dialed', 'dial']);
        } elseif ($type !== null) {
            $query->where('call_type', $type);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Calling Overview Count
    |--------------------------------------------------------------------------
    */

    private function overview(Builder $query): array
    {
        $counts = (clone $query)
            ->selectRaw('call_status, COUNT(*) AS total')
            ->groupBy('call_status')
            ->pluck('total', 'call_status');

        $dialedCalls = clone $query;
        $this->filterCallType($dialedCalls, 'dialed');

        return [

            'total' => (int) $counts->sum(),

            'dialed' => $dialedCalls->count(),

            'demo_sent' => (int) $counts->get(
                'demo_sent',
                0
            ),

            'interested' => (int) $counts->only(['interested', 'intrested'])->sum(),

            'not_interested' => (int) $counts->get(
                'not_interested',
                0
            ),

            'not_answered' => (int) $counts->only([
                'not_answered',
                'not_answer',
                'no_answer',
            ])->sum(),

            'missed' => (clone $query)
                ->where(function (Builder $calls) {

                    $calls->where('call_type', 'missed')
                        ->orWhere('call_status', 'missed');
                })
                ->count(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Actual Call Date Filter
    |--------------------------------------------------------------------------
    */

    private function withinDates(
        Builder $query,
        CarbonImmutable $start,
        CarbonImmutable $end
    ): void {

        $query->whereRaw(
            'COALESCE(
                renewal_call_histories.call_at,
                renewal_call_histories.created_at
            ) >= ?',
            [$start]
        );

        $query->whereRaw(
            'COALESCE(
                renewal_call_histories.call_at,
                renewal_call_histories.created_at
            ) < ?',
            [$end]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Renewal Call History Page
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $filters = $request->validate($this->reportFilterRules());

        $user = $request->user();

        $companyId = $this->companyId($request);

        $visibleUserIds = $this->visibleUserIds($request);

        $canFilterEmployees = $visibleUserIds === null
            || count($visibleUserIds) > 1;

        $search = trim($filters['search'] ?? '');

        $selectedStatus = $this->normalizeReportStatus($filters['status'] ?? '');

        $dateRange = $filters['date_range'] ?? 'all';

        $customerStatus = $filters['customer_status'] ?? '';

        $packageFilter = $filters['package'] ?? '';

        $perPage = (int) ($filters['per_page'] ?? 50);

        $selectedUserId = $this->selectedEmployeeId($request, $companyId, $visibleUserIds, $filters);

        $reportTimezone = 'Asia/Kolkata';

        $storageTimezone = config('app.timezone', 'UTC');

        /*
        |--------------------------------------------------------------------------
        | Base Call History Query
        |--------------------------------------------------------------------------
        */

        $baseQuery = $this->historyQuery($request);

        $inactiveCallers = $canFilterEmployees
            ? $this->inactiveCallers($baseQuery, $companyId, $visibleUserIds, $selectedUserId, $storageTimezone)
            : [];

        if ($request->boolean('activity_only')) {
            abort_unless($canFilterEmployees, 403);

            return response()->json(
                ['users' => $inactiveCallers],
                200,
                ['Cache-Control' => 'private, no-store']
            );
        }

        $showRenewedCard = $user->canWorkOnLeads('renewal');
        if ($request->boolean('renewed_only')) {
            return redirect()->route('renewal-call-history.renewed', array_merge(
                $this->reportCardFilters($filters),
                ['from_call_history' => 1]
            ));
        }

        $users = collect();

        if ($canFilterEmployees) {

            $users = User::query()
                ->whereIn(
                    'id',
                    (clone $baseQuery)
                        ->whereNotNull('user_id')
                        ->select('user_id')
                )
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        if ($selectedUserId !== null) {

            $baseQuery->where(
                'renewal_call_histories.user_id',
                $selectedUserId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Date Calculation
        |--------------------------------------------------------------------------
        */

        $today = CarbonImmutable::now(
            $reportTimezone
        )->startOfDay();

        $tomorrow = $today->addDay();

        if ($customerStatus !== '' || $packageFilter !== '') {
            $baseQuery->whereHas('renewalLead', fn (Builder $lead) => $this->applyRenewalLeadFilters(
                $lead,
                $customerStatus,
                $packageFilter,
                $today
            ));
        }

        $historyQuery = (clone $baseQuery)->whereDoesntHave(
            'renewalLead',
            fn (Builder $lead) => $lead->where('is_renewed', true)
        );
        // Keep dropdown options available even if a date/status filter has no results.
        $statuses = (clone $historyQuery)
            ->whereNotNull('call_status')
            ->distinct()
            ->orderBy('call_status')
            ->pluck('call_status')
            ->map(fn ($status) => $this->normalizeReportStatus((string) $status))
            ->push($selectedStatus)
            ->filter(fn ($status) => $status !== '')
            ->unique()
            ->sort()
            ->values();

        // Apply the same filters used by the table before computing any card counts.
        $query = clone $historyQuery;
        $this->applyReportFilters($query, $filters, $today, $reportTimezone, $storageTimezone);

        $filteredOverview = $this->overview($query);

        // Retain the two original overview sections only on the initial page.
        // An explicit date filter has a single overview for that exact period.
        $showTodayOverview = !$request->filled('date_range');
        $todayOverview = [];
        if ($showTodayOverview) {
            $todayQuery = clone $query;
            $this->withinDates(
                $todayQuery,
                $today->setTimezone($storageTimezone),
                $tomorrow->setTimezone($storageTimezone)
            );
            $todayOverview = $this->overview($todayQuery);
        }

        if ($showRenewedCard) {
            $filteredOverview['renewed'] = $this->filteredRenewedLeadsQuery(
                $request, $companyId, $visibleUserIds, $selectedUserId,
                $filters, true, $today, $reportTimezone, $storageTimezone
            )->count();
        }

        /*
        |--------------------------------------------------------------------------
        | Latest Call Status Independent Of Date And Status Filter
        |--------------------------------------------------------------------------
        */

        $latestHistory = RenewalCallHistory::query()

            ->from('renewal_call_histories as latest_history')

            ->whereColumn(
                'latest_history.renewal_lead_id',
                'renewal_call_histories.renewal_lead_id'
            )

            ->whereColumn(
                'latest_history.company_id',
                'renewal_call_histories.company_id'
            )

            ->when(
                $visibleUserIds !== null,
                fn (Builder $latest) => $latest->whereIn(
                    'latest_history.user_id',
                    $visibleUserIds
                )
            )

            ->orderByRaw(
                'COALESCE(
                    latest_history.call_at,
                    latest_history.created_at
                ) DESC'
            )

            ->orderByDesc('latest_history.id')

            ->limit(1);

        $query->select('renewal_call_histories.*')

            ->addSelect([

            'latest_reminder_remark' => DB::table('renewal_call_reminders')
                ->select('message')
                ->whereColumn(
                    'renewal_call_reminders.renewal_lead_id',
                    'renewal_call_histories.renewal_lead_id'
                )
                ->whereColumn(
                    'renewal_call_reminders.company_id',
                    'renewal_call_histories.company_id'
                )
                ->when($visibleUserIds !== null, fn ($reminders) => $reminders
                    ->whereIn('renewal_call_reminders.user_id', $visibleUserIds))
                ->orderByDesc('id')
                ->limit(1),

                'latest_call_status' => (clone $latestHistory)
                    ->select('latest_history.call_status'),

                'latest_call_type' => (clone $latestHistory)
                    ->select('latest_history.call_type'),
            ]);

        /*
        |--------------------------------------------------------------------------
        | Load Customer And All Packages
        |--------------------------------------------------------------------------
        */

        $query->with([

            'user:id,name',

            'renewalLead' => function ($lead) use (
                $visibleUserIds,
                $companyId
            ) {

                $lead->withCount([

                    'callHistories' => function ($calls) use (
                        $visibleUserIds,
                        $companyId
                    ) {

                        $calls->where(
                            'company_id',
                            $companyId
                        );

                        if ($visibleUserIds !== null) {

                            $calls->whereIn(
                                'user_id',
                                $visibleUserIds
                            );
                        }
                    },
                ]);

                $lead->with([

                    'packages' => function ($packages) {

                        $packages
                            ->whereNull('source_removed_at')
                            ->whereNull('source_package_deleted_at')
                            ->orderByDesc('expiry_date')
                            ->orderByDesc('id');
                    },
                ]);
            },
        ]);

        $histories = $query

            ->orderByRaw(
                'COALESCE(
                    renewal_call_histories.call_at,
                    renewal_call_histories.created_at
                ) DESC'
            )

            ->orderByDesc('renewal_call_histories.id')

            ->paginate($perPage)

            ->withQueryString();

        $cardFilters = $this->reportCardFilters($filters);
        $cardFilters['per_page'] = $perPage;

        return view('renewal-call-history.index', compact(

            'histories',

            'users',

            'statuses',

            'search',

            'selectedStatus',

            'selectedUserId',

            'canFilterEmployees',

            'inactiveCallers',

            'customerStatus',

            'packageFilter',

            'dateRange',

            'perPage',

            'filters',

            'today',

            'reportTimezone',

            'todayOverview',

            'filteredOverview',

            'showTodayOverview',

            'cardFilters',

            'showRenewedCard'
        ));
    }


    public function renewed(Request $request)
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->can('leads.view') && $user->canWorkOnLeads('renewal'), 403);

        $filters = $request->validate($this->reportFilterRules());

        $companyId = $this->companyId($request);
        $visibleUserIds = $this->visibleUserIds($request);
        $canFilterEmployees = $visibleUserIds === null || count($visibleUserIds) > 1;
        $selectedUserId = $this->selectedEmployeeId($request, $companyId, $visibleUserIds, $filters);
        $customerStatus = $filters['customer_status'] ?? '';
        $packageFilter = $filters['package'] ?? '';
        $renewalLeadId = $filters['renewal_lead_id'] ?? null;
        $search = trim($filters['search'] ?? '');

        $reportTimezone = 'Asia/Kolkata';
        $storageTimezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($reportTimezone)->startOfDay();
        $fromCallHistory = $request->boolean('from_call_history');
        $historyFilters = $this->reportCardFilters($filters);

        $query = $this->filteredRenewedLeadsQuery(
            $request, $companyId, $visibleUserIds, $selectedUserId,
            $filters, $fromCallHistory, $today, $reportTimezone, $storageTimezone
        );

        $users = $canFilterEmployees
            ? User::query()
                ->where(function (Builder $users) use ($companyId, $user): void {
                    $users->where('company_id', $companyId);

                    if ($user->hasRole('super_admin')) {
                        $users->orWhere('id', $user->id);
                    }
                })
                ->when($visibleUserIds !== null, fn (Builder $users) => $users->whereIn('id', $visibleUserIds))
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $leads = $query->with('assignedUser:id,name')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();

        $canUndoRenewed = $user->hasRole('super_admin');

        return view('renewal-call-history.renewed', compact(
            'leads',
            'users',
            'canFilterEmployees',
            'selectedUserId',
            'search',
            'customerStatus',
            'packageFilter',
            'renewalLeadId',
            'canUndoRenewed',
            'historyFilters',
            'fromCallHistory'
        ));
    }

    private function reportFilterRules(): array
    {
        return [

            'activity_only' => 'sometimes|boolean',
            'search' => 'nullable|string|max:255',
            'hot_only' => 'nullable|boolean',
            'renewed_only' => 'nullable|boolean',
            'from_call_history' => 'nullable|boolean',

            'user_id' => 'nullable|integer|min:1',

            'renewal_lead_id' => 'nullable|integer|min:1',

            'status' => 'nullable|string|max:100',

            'customer_status' => 'nullable|in:active,inactive',

            'package' => 'nullable|in:expiring_soon,expired_two_months',

            'direction' => 'nullable|in:incoming,outgoing',

            'call_type' => 'nullable|in:incoming,outgoing,missed,rejected,dialed,dial',
            'no_leads' => 'nullable|boolean',

            'date_range' => 'nullable|in:all,today,yesterday,last_7_days,last_30_days,custom',

            'date_from' => [
                'exclude_unless:date_range,custom',
                'required',
                'date_format:Y-m-d',
            ],

            'date_to' => [
                'exclude_unless:date_range,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],

            'per_page' => 'nullable|integer|min:1|max:500',
        ];
    }

    private function normalizeReportStatus(string $status): string
    {
        return match ($status) {
            'not_answer', 'no_answer' => 'not_answered',
            'intrested' => 'interested',
            default => $status,
        };
    }

    private function reportCardFilters(array $filters): array
    {
        $keys = [
            'search', 'hot_only', 'user_id', 'renewal_lead_id', 'status',
            'customer_status', 'package', 'direction', 'call_type', 'no_leads',
            'date_range', 'date_from', 'date_to', 'per_page',
        ];

        return array_filter(
            array_intersect_key($filters, array_flip($keys)),
            fn ($value) => $value !== null && $value !== ''
        );
    }

    private function applyReportFilters(
        Builder $query,
        array $filters,
        CarbonImmutable $today,
        string $reportTimezone,
        string $storageTimezone
    ): void {
        $search = trim($filters['search'] ?? '');
        $selectedStatus = $this->normalizeReportStatus($filters['status'] ?? '');
        $dateRange = $filters['date_range'] ?? 'all';

        if (!empty($filters['no_leads'])) {
            $query->whereNull('renewal_call_histories.renewal_lead_id');
        }

        if (!empty($filters['hot_only'])) {
            $query->whereHas('renewalLead', fn (Builder $lead) => $lead->where('is_hot', true));
        }

        if (!empty($filters['renewal_lead_id'])) {

            $query->where(
                'renewal_call_histories.renewal_lead_id',
                $filters['renewal_lead_id']
            );
        }

        if ($search !== '') {

            $term = "%{$search}%";

            $query->where(
                function (Builder $calls) use ($term, $search) {

                    $calls->where('mobile', 'like', $term)

                        ->orWhereHas(
                            'renewalLead',
                            function (Builder $lead) use ($term) {

                                $lead->where('name', 'like', $term)
                                    ->orWhere('business_name', 'like', $term)
                                    ->orWhere('phone', 'like', $term)
                                    ->orWhere('phone1', 'like', $term)
                                    ->orWhere('change_number', 'like', $term);
                            }
                        )

                        ->orWhereHas(
                            'user',
                            fn (Builder $employee) =>
                                $employee->where('name', 'like', $term)
                        );

                    if (ctype_digit($search)) {

                        $calls->orWhere(
                            'renewal_lead_id',
                            (int) $search
                        );
                    }
                }
            );
        }

        if ($selectedStatus === 'not_answered') {

            $query->whereIn('call_status', [
                'not_answered',
                'not_answer',
                'no_answer',
            ]);

        } elseif ($selectedStatus === 'interested') {

            $query->whereIn('call_status', ['interested', 'intrested']);

        } elseif ($selectedStatus !== '') {

            $query->where(
                'call_status',
                $selectedStatus
            );
        }

        if (!empty($filters['direction'])) {

            $query->where(
                'direction',
                $filters['direction']
            );
        }

        $this->filterCallType($query, $filters['call_type'] ?? null);

        /*
        |--------------------------------------------------------------------------
        | Date Range
        |--------------------------------------------------------------------------
        */

        $tomorrow = $today->addDay();

        $dates = match ($dateRange) {

            'today' => [
                $today,
                $tomorrow,
            ],

            'yesterday' => [
                $today->subDay(),
                $today,
            ],

            'last_7_days' => [
                $today->subDays(6),
                $tomorrow,
            ],

            'last_30_days' => [
                $today->subDays(29),
                $tomorrow,
            ],

            'custom' => [

                CarbonImmutable::parse(
                    $filters['date_from'],
                    $reportTimezone
                )->startOfDay(),

                CarbonImmutable::parse(
                    $filters['date_to'],
                    $reportTimezone
                )->startOfDay()->addDay(),
            ],

            default => null,
        };

        if ($dates !== null) {

            $this->withinDates(
                $query,
                $dates[0]->setTimezone($storageTimezone),
                $dates[1]->setTimezone($storageTimezone)
            );
        }
    }

    /**
     * No dedicated renewed_at timestamp exists in this database. For a
     * date-filtered history report, count currently marked renewed leads
     * having a matching call in that period, once per lead.
     */
    private function filteredRenewedLeadsQuery(
        Request $request,
        int $companyId,
        ?array $visibleUserIds,
        ?int $selectedUserId,
        array $filters,
        bool $fromCallHistory,
        CarbonImmutable $today,
        string $reportTimezone,
        string $storageTimezone
    ): Builder {
        $leads = $this->renewedLeadsQuery($request, $companyId, $visibleUserIds, $selectedUserId);
        $this->applyRenewalLeadFilters(
            $leads,
            $filters['customer_status'] ?? '',
            $filters['package'] ?? '',
            $today
        );

        if (!empty($filters['no_leads'])) {
            // A call without a linked lead cannot represent a renewed lead.
            return $leads->whereRaw('1 = 0');
        }

        if (!empty($filters['hot_only'])) {
            $leads->where('renewal_leads.is_hot', true);
        }

        if (!empty($filters['renewal_lead_id'])) {
            $leads->whereKey((int) $filters['renewal_lead_id']);
        }

        $search = trim($filters['search'] ?? '');
        // Retain the existing standalone Renewed Leads search.
        if (!$fromCallHistory && $search !== '') {
            $term = '%' . $search . '%';
            $leads->where(function (Builder $query) use ($term, $search): void {
                $query->where('name', 'like', $term)
                    ->orWhere('business_name', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('phone1', 'like', $term)
                    ->orWhere('change_number', 'like', $term);

                if (ctype_digit($search) && strlen($search) <= strlen((string) PHP_INT_MAX)) {
                    $query->orWhere('renewal_leads.id', (int) $search);
                }
            });
        }

        $needsHistory = ($filters['date_range'] ?? 'all') !== 'all'
            || ($filters['status'] ?? '') !== ''
            || !empty($filters['direction'])
            || !empty($filters['call_type'])
            || ($fromCallHistory && $search !== '');

        if ($needsHistory) {
            $calls = $this->historyQuery($request)
                ->whereNotNull('renewal_call_histories.renewal_lead_id');

            if ($selectedUserId !== null) {
                $calls->where('renewal_call_histories.user_id', $selectedUserId);
            }

            $callFilters = $filters;
            if (!$fromCallHistory) {
                unset($callFilters['search']);
            }

            $this->applyReportFilters($calls, $callFilters, $today, $reportTimezone, $storageTimezone);

            $leads->whereIn('renewal_leads.id', $calls->select('renewal_call_histories.renewal_lead_id'));
        }

        return $leads;
    }

    private function selectedEmployeeId(
        Request $request,
        int $companyId,
        ?array $visibleUserIds,
        array $filters
    ): ?int {
        $user = $request->user();
        $requestedUserId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if ($visibleUserIds !== null && $requestedUserId !== null) {
            abort_unless(in_array($requestedUserId, $visibleUserIds, true), 403);
        }

        $selectedUserId = $visibleUserIds !== null && count($visibleUserIds) === 1
            ? (int) $user->id
            : $requestedUserId;

        if ($selectedUserId !== null) {
            abort_unless(
                User::query()->where('company_id', $companyId)->whereKey($selectedUserId)->exists()
                    || ($user->hasRole('super_admin') && $selectedUserId === (int) $user->id),
                403
            );
        }

        return $selectedUserId;
    }

    private function renewedLeadsQuery(
        Request $request,
        int $companyId,
        ?array $visibleUserIds,
        ?int $selectedUserId
    ): Builder {
        $leads = RenewalLead::query()
            ->where('company_id', $companyId)
            ->whereNull('source_archived_at')
            ->where('is_renewed', true);

        if ($visibleUserIds === null && $selectedUserId === null) {
            return $leads;
        }

        $histories = $this->historyQuery($request)
            ->whereNotNull('renewal_lead_id')
            ->select('renewal_lead_id');
        if ($selectedUserId !== null) {
            $histories->where('renewal_call_histories.user_id', $selectedUserId);
        }
        $assigneeIds = $selectedUserId !== null ? [$selectedUserId] : $visibleUserIds;

        return $leads->where(fn (Builder $scope) => $scope
            ->whereIn('assigned_to', $assigneeIds)
            ->orWhereIn('renewal_leads.id', $histories));
    }

    private function applyRenewalLeadFilters(
        Builder $lead,
        string $customerStatus,
        string $packageFilter,
        CarbonImmutable $today
    ): Builder {
        if ($customerStatus === 'active') {
            $lead->where('customer_status', '1');
        } elseif ($customerStatus === 'inactive') {
            $lead->whereIn('customer_status', ['0', 'inactive']);
        }

        if ($packageFilter === 'expiring_soon') {
            $lead->whereHas('packages', fn (Builder $packages) => $packages
                ->whereNull('source_removed_at')
                ->whereNull('source_package_deleted_at')
                ->where('package_status', '1')
                ->where('start_date', '<=', $today->toDateString())
                ->whereBetween('expiry_date', [$today->toDateString(), $today->addDays(30)->toDateString()]));
        } elseif ($packageFilter === 'expired_two_months') {
            $cutoff = $today->subMonthsNoOverflow(2)->toDateString();

            $lead->whereHas('packages', fn (Builder $packages) => $packages
                ->whereNull('source_removed_at')
                ->whereNull('source_package_deleted_at')
                ->where('expiry_date', '<=', $cutoff))
                ->whereDoesntHave('packages', fn (Builder $packages) => $packages
                    ->whereNull('source_removed_at')
                    ->whereNull('source_package_deleted_at')
                    ->where(fn (Builder $dates) => $dates
                        ->whereNull('expiry_date')
                        ->orWhere('expiry_date', '>', $cutoff)));
        }

        return $lead;
    }

    private function inactiveCallers(
        Builder $historyQuery,
        int $companyId,
        ?array $visibleUserIds,
        ?int $selectedUserId,
        string $storageTimezone
    ): array {
        $now = CarbonImmutable::now($storageTimezone)->startOfSecond();
        $callTime = 'COALESCE(renewal_call_histories.call_at, renewal_call_histories.created_at)';

        $lastCalls = (clone $historyQuery)
            ->select('renewal_call_histories.user_id')
            ->selectRaw("MAX({$callTime}) AS last_call_at")
            ->whereRaw("{$callTime} <= ?", [$now])
            ->when($selectedUserId !== null, fn (Builder $calls) => $calls
                ->where('renewal_call_histories.user_id', $selectedUserId))
            ->groupBy('renewal_call_histories.user_id');

        $assignedEmployees = RenewalLead::query()
            ->where('company_id', $companyId)
            ->whereNull('source_archived_at')
            ->whereNotNull('assigned_to')
            ->select('assigned_to');

        return User::query()
            ->where('users.company_id', $companyId)
            ->where('users.is_active', true)
            ->whereIn('users.lead_work_type', ['renewal', 'both'])
            ->whereIn('users.id', $assignedEmployees)
            ->when($visibleUserIds !== null, fn (Builder $users) => $users
                ->whereIn('users.id', $visibleUserIds))
            ->when($selectedUserId !== null, fn (Builder $users) => $users
                ->whereKey($selectedUserId))
            ->leftJoinSub($lastCalls, 'renewal_activity', 'renewal_activity.user_id', '=', 'users.id')
            ->where(fn (Builder $users) => $users
                ->whereNull('renewal_activity.last_call_at')
                ->orWhere('renewal_activity.last_call_at', '<', $now->subMinutes(10)))
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->toBase()
            ->get(['users.id', 'users.name', 'users.lead_work_type', 'renewal_activity.last_call_at'])
            ->map(function (object $employee) use ($now, $storageTimezone): ?array {
                if ($employee->lead_work_type === 'both') {
                    $latest = app(\App\Services\CallingActivityService::class)
                        ->latestRecordedCall((int) $employee->id, $now);
                    if ($latest !== null) {
                        if ($latest->greaterThan($now->subMinutes(10))) {
                            return null;
                        }
                        if ($employee->last_call_at === null || $latest->greaterThan(CarbonImmutable::parse($employee->last_call_at, $storageTimezone))) {
                            $employee->last_call_at = $latest;
                        }
                    }
                }
                $duration = 'No call logged yet';

                if ($employee->last_call_at !== null) {
                    $lastCall = CarbonImmutable::parse($employee->last_call_at, $storageTimezone);
                    $totalMinutes = intdiv($now->getTimestamp() - $lastCall->getTimestamp(), 60);
                    $hours = intdiv($totalMinutes, 60);
                    $minutes = $totalMinutes % 60;

                    $duration = $hours > 0
                        ? "{$hours} hr {$minutes} min"
                        : "{$minutes} min";
                }

                return [
                    'name' => $employee->name,
                    'duration' => $duration,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public function markAsRenewed(Request $request, int $renewalLead): RedirectResponse
    {
        return $this->setRenewalMark($request, $renewalLead, true);
    }

    public function unmarkAsRenewed(Request $request, int $renewalLead): RedirectResponse
    {
        return $this->setRenewalMark($request, $renewalLead, false);
    }

    private function setRenewalMark(
        Request $request,
        int $renewalLead,
        bool $renewed
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($user->is_active, 403);

        if ($renewed) {
            abort_unless(
                $user->can('leads.update') && $user->canWorkOnLeads('renewal'),
                403
            );
        } else {
            abort_unless($user->hasRole('super_admin'), 403);
        }

        $companyId = $this->companyId($request);

        DB::transaction(function () use ($user, $companyId, $renewalLead, $renewed): void {
            $query = RenewalLead::query()
                ->where('company_id', $companyId)
                ->whereNull('source_archived_at');

            if (!$user->hasAnyRole(['super_admin', 'owner', 'admin'])) {
                $query->where('assigned_to', $user->id);
            }

            $lead = $query->lockForUpdate()->findOrFail($renewalLead);

            // if ($lead->is_renewed !== $renewed) {
            //     $lead->is_renewed = $renewed;
            //     $lead->save();
            // }

            if ($lead->is_renewed !== $renewed) {

                $lead->is_renewed = $renewed;

                $lead->renewal_marked_on = $renewed
                    ? now('Asia/Kolkata')->toDateString()
                    : null;

                $lead->save();
            }
        }, 3);

        return back()->with(
            'renewal_mark_success',
            $renewed ? 'Lead marked as renewed.' : 'Renewal mark removed.'
        );
    }

    public function updateHot(Request $request, int $renewalLead)
    {
        $user = $request->user();

        abort_unless($user->is_active, 403);

        $validated = $request->validate([
            'is_hot' => ['required', 'boolean'],
        ]);

        $companyId = $this->companyId($request);

        DB::transaction(function () use ($user, $companyId, $renewalLead, $validated): void {
            $query = RenewalLead::query()
                ->where('company_id', $companyId)
                ->whereNull('source_archived_at');

            if (!$user->hasRole('super_admin')) {
                $query->where('assigned_to', $user->id);
            }

            $lead = $query->lockForUpdate()->findOrFail($renewalLead);
            $lead->is_hot = (bool) $validated['is_hot'];
            $lead->save();
        }, 5);

        return back();
    }


        public function callOnMobile(Request $request, int $history): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canWorkOnLeads('renewal'), 403);

        $call = $this->historyQuery($request)
            ->with('renewalLead')
            ->findOrFail($history);

        $lead = $call->renewalLead;

        abort_unless(
            $lead
                && (int) $lead->company_id === (int) $call->company_id
                && $lead->source_archived_at === null
                && $lead->frozen_at === null,
            404
        );

        abort_unless(
            $user->hasAnyRole(['super_admin', 'owner', 'admin'])
                || (int) $lead->assigned_to === (int) $user->id,
            403
        );

        $mobile = preg_replace('/[^0-9]/', '', (string) $lead->phone);

        if (strlen($mobile) === 12 && str_starts_with($mobile, '91')) {
            $mobile = substr($mobile, 2);
        } elseif (strlen($mobile) === 11 && str_starts_with($mobile, '0')) {
            $mobile = substr($mobile, 1);
        }

        if (!preg_match('/^[6-9][0-9]{9}$/', $mobile)) {
            return response()->json([
                'status' => false,
                'message' => 'Renewal lead does not have a valid mobile number.',
            ], 422);
        }

        try {
            app(MobileCallService::class)->sendRenewal($user, $lead, $mobile);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => false,
                'message' => 'Unable to send the call request. Check that your mobile is registered.',
            ], 502);
        }

        return response()->json([
            'status' => true,
            'message' => 'Call request sent to your mobile.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | View Renewal Customer Call History
    |--------------------------------------------------------------------------
    */

    public function historyDetails(
        Request $request,
        int $history
    ) {

        $query = $this->historyQuery($request);

        $anchor = (clone $query)->findOrFail($history);

        if ($anchor->renewal_lead_id) {

            $query->where(
                'renewal_lead_id',
                $anchor->renewal_lead_id
            );

        } else {

            $query->whereKey($anchor->id);
        }

        $histories = $query

            ->with('user:id,name')

            ->orderByRaw(
                'COALESCE(call_at, created_at) DESC'
            )

            ->orderByDesc('id')

            ->paginate(50);

        $histories->through(
            fn (RenewalCallHistory $call) => [

                'id' => $call->id,

                'employee' => $call->user?->name
                    ?? 'Unknown User',

                'mobile' => $call->mobile,

                'call_status' => $call->call_status,

                'direction' => $call->direction,

                'call_type' => $call->call_type,

                'duration' => $call->call_duration,

                'remarks' => $call->remarks,

                'date' => (
                    $call->call_at ?? $call->created_at
                )?->copy()
                    ->setTimezone('Asia/Kolkata')
                    ->format('d M Y, h:i:s A'),

                'recording_url' => $call->recording
                    ? route('renewal-call-history.recording', [
                        'history' => $call->id,
                    ])
                    : null,
            ]
        );

        return response()
            ->json($histories)
            ->header('Cache-Control', 'private, no-store');
    }

    /*
    |--------------------------------------------------------------------------
    | Play Renewal Call Recording
    |--------------------------------------------------------------------------
    */

    public function recording(
        Request $request,
        int $history
    ) {

        $call = $this->historyQuery($request)
            ->findOrFail($history);

        $path = (string) $call->recording;

        abort_unless(

            str_starts_with(
                $path,
                'renewal_call_recordings/'
            )

            && !str_contains($path, '..')

            && !str_contains($path, '\\')

            && !str_contains($path, ':'),

            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($path), 404);

        $mime = match (
            strtolower(pathinfo(
                $path,
                PATHINFO_EXTENSION
            ))
        ) {

            'mp3' => 'audio/mpeg',

            'm4a' => 'audio/mp4',

            'mp4' => 'audio/mp4',

            'wav' => 'audio/wav',

            'ogg' => 'audio/ogg',

            'webm' => 'audio/webm',

            '3gp' => 'audio/3gpp',

            'amr' => 'audio/amr',

            default => 'application/octet-stream',
        };

        return response()->file(
            $disk->path($path),
            [
                'Content-Type' => $mime,

                'Cache-Control' => 'private, no-store',

                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }
}