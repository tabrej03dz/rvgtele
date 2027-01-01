<?php

namespace App\Http\Controllers;

use App\Exports\CallingCrmLeadsExport;
use App\Models\CallHistory;
use App\Models\Category;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class CallingCrmController extends Controller
{
    private const DEFAULT_PER_PAGE = 50;

    private const MAX_PER_PAGE = 2000;

    // This is a virtual report filter, not a value stored in call_histories.
    private const NOT_INTERESTED_AFTER_DEMO = 'not_interested_after_demo';

    private const NOT_ANSWERED_STATUSES = [
        'not_answered',
        'not_answer',
        'no_answer',
    ];

    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->can('calling-crm.view'), 403);

        $isSuperAdmin = $user->hasRole('super_admin');
        $visibleUserIds = $isSuperAdmin ? null : $this->visibleUserIds($user);
        $canFilterEmployees = $isSuperAdmin || count($visibleUserIds) > 1;

        $reportTimezone = 'Asia/Kolkata';

        $storageTimezone = config('app.timezone', 'UTC');

        $filters = $request->validate($this->reportFilterRules());

        $withoutLead = $request->routeIs('calling-crm.without-lead');
        $reportRoute = $withoutLead ? 'calling-crm.without-lead' : 'calling-crm.index';

        if (!$withoutLead && $request->boolean('without_lead')) {
            return redirect()->route(
                'calling-crm.without-lead',
                $request->only([
                    'search', 'status', 'user_id', 'date_range', 'date_from', 'date_to',
                    'call_source', 'direction', 'call_type', 'per_page',
                ])
            );
        }

        if ($request->routeIs('calling-crm.index') && $request->boolean('sales_only')) {
            return redirect()->route('calling-crm.sales', array_merge(
                $this->reportCardFilters($filters),
                ['from_call_history' => 1]
            ));
        }

        $showSalesCard = !$withoutLead && $user->canWorkOnLeads('normal');
        $search = trim($filters['search'] ?? '');

        $categoryId = $withoutLead ? null : ($filters['category'] ?? null);

        $selectedStatus = $this->normalizeStatus(
            $filters['status'] ?? null
        );

        // This report requires a linked lead, so it is not offered for unlinked calls.
        if ($withoutLead && $selectedStatus === self::NOT_INTERESTED_AFTER_DEMO) {
            unset($filters['status']);
            $selectedStatus = null;
        }

        $dateRange = $filters['date_range'] ?? 'all';

        $callSource = $filters['call_source'] ?? 'all';


        $perPage = (int) (
            $filters['per_page'] ?? self::DEFAULT_PER_PAGE
        );

        $selectedUserId = $canFilterEmployees
            ? (isset($filters['user_id']) ? (int) $filters['user_id'] : null)
            : (int) $user->id;

        if (!$isSuperAdmin && isset($filters['user_id'])) {
            abort_unless(in_array((int) $filters['user_id'], $visibleUserIds, true), 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Inactive Employees
        |--------------------------------------------------------------------------
        */

        $inactiveCallers = $canFilterEmployees
            ? $this->inactiveCallers(
                $selectedUserId !== null
                    ? (int) $selectedUserId
                    : null,
                $storageTimezone,
                $visibleUserIds
            )
            : [];

        if ($request->boolean('activity_only')) {

            abort_unless($canFilterEmployees, 403);

            return response()->json(
                ['users' => $inactiveCallers],
                200,
                ['Cache-Control' => 'private, no-store']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Unified Call History
        |--------------------------------------------------------------------------
        |
        | Normal CRM calls and Dialed calls are stored
        | in the same call_histories table.
        |
        | Each record will be displayed only once.
        |
        */

        $baseQuery = CallHistory::query();

        if ($withoutLead) {
            $baseQuery->whereNull('call_histories.lead_id');
        } else {
            $baseQuery->whereNotNull('call_histories.lead_id');
        }

        /*
        |--------------------------------------------------------------------------
        | Employee Access
        |--------------------------------------------------------------------------
        */

        $this->scopeCallHistory($baseQuery, $user, $visibleUserIds);

        /*
        |--------------------------------------------------------------------------
        | Employees Dropdown
        |--------------------------------------------------------------------------
        */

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
                'call_histories.user_id',
                $selectedUserId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Categories Dropdown
        |--------------------------------------------------------------------------
        */

        $categories = Category::query()
            ->whereIn(
                'id',
                Lead::query()
                    ->withTrashed()
                    ->whereNotNull('category_id')
                    ->whereIn(
                        'id',
                        (clone $baseQuery)
                            ->whereNotNull('lead_id')
                            ->select('lead_id')
                    )
                    ->select('category_id')
            )
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($categoryId !== null) {

            $baseQuery->whereHas(
                'lead',
                function (Builder $query) use ($categoryId) {

                    $query->withTrashed()
                        ->where('category_id', $categoryId);
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Call History and Filtered Overview
        |--------------------------------------------------------------------------
        */

        $today = CarbonImmutable::now($reportTimezone)->startOfDay();

        // Sold leads stay out of the normal Call History report.
        $historyQuery = clone $baseQuery;
        if (!$withoutLead) {
            $historyQuery->whereDoesntHave('lead', fn (Builder $lead) => $lead
                ->withTrashed()
                ->whereHas('status', fn (Builder $status) => $status->where('is_converted', true)));
        }

        // Populate the status dropdown independently of the selected status/date,
        // so users can always switch filters or recover from an empty result.
        $statuses = (clone $historyQuery)
            ->reorder()
            ->select('call_histories.call_status')
            ->distinct()
            ->pluck('call_status')
            ->map(fn ($status) => $this->normalizeStatus((string) $status))
            ->push($selectedStatus)
            ->when(!$withoutLead, fn (Collection $statuses) => $statuses->push(self::NOT_INTERESTED_AFTER_DEMO))
            ->filter(fn ($status) => $status !== null && $status !== '')
            ->unique()
            ->sort()
            ->values();

        // The table and export use all selected filters, including the active card.
        $query = clone $historyQuery;
        $this->applyReportFilters(
            $query, $filters, $withoutLead, $today, $reportTimezone, $storageTimezone
        );

        /*
        |--------------------------------------------------------------------------
        | Existing Importable Leads Export
        |--------------------------------------------------------------------------
        */

        if (!$withoutLead && $request->boolean('export_leads')) {

            $contactsQuery = Lead::query()
                ->whereIn(
                    'leads.id',
                    (clone $query)
                        ->whereNotNull('lead_id')
                        ->select('lead_id')
                );

            if (!$isSuperAdmin) {

                $contactsQuery->where(
                    'assigned_to',
                    $user->id
                );
            }

            $filename = 'call-history-leads-'
                . now($reportTimezone)->format('Y-m-d-His')
                . '.xlsx';

            $download = Excel::download(
                new CallingCrmLeadsExport($contactsQuery),
                $filename
            );

            $download->headers->set(
                'Cache-Control',
                'private, no-store'
            );

            return $download;
        }

        /*
        |--------------------------------------------------------------------------
        | Overview Counts (all matching calls, before pagination)
        |--------------------------------------------------------------------------
        */

        // The overview is independent of the currently selected status card.
        // Keep the shared report filters and clear only the card-specific filters.
        $overviewFilters = $this->overviewCardFilters($filters);
        $overviewQuery = clone $historyQuery;
        $this->applyReportFilters(
            $overviewQuery, $overviewFilters, $withoutLead, $today, $reportTimezone, $storageTimezone
        );

        // Total calls include every actual call record, even if the lead
        // was subsequently marked as sold. Other cards keep their existing scope.
        $totalCallsQuery = clone $baseQuery;
        $this->applyReportFilters(
            $totalCallsQuery, $overviewFilters, $withoutLead, $today, $reportTimezone, $storageTimezone
        );
        $totalCallsQuery->whereRaw("COALESCE(call_histories.call_type, '') <> ?", ['manual_status']);

        $filteredOverview = $this->overview($this->countCallsByStatus(clone $overviewQuery));
        // Manual refusal outcomes count toward Not Interested, not phone calls.
        $filteredOverview['total'] = (clone $totalCallsQuery)->count('call_histories.id');
        $filteredOverview['missed'] = $this->missedCalls(clone $overviewQuery)->count();

        // Preserve the original two overviews on the initial page only.
        // When a date range is explicitly selected, show only that range.
        $showTodayOverview = !$request->filled('date_range');
        $todayOverview = [];
        if ($showTodayOverview) {
            $todayQuery = clone $overviewQuery;
            $this->withinCallDates(
                $todayQuery,
                $today->setTimezone($storageTimezone),
                $today->addDay()->setTimezone($storageTimezone)
            );
            $todayOverview = $this->overview($this->countCallsByStatus(clone $todayQuery));
            $todayTotalCallsQuery = clone $totalCallsQuery;
            $this->withinCallDates(
                $todayTotalCallsQuery,
                $today->setTimezone($storageTimezone),
                $today->addDay()->setTimezone($storageTimezone)
            );
            $todayOverview['total'] = $todayTotalCallsQuery->count('call_histories.id');
            $todayOverview['missed'] = $this->missedCalls(clone $todayQuery)->count();
        }

        // Count unique lead IDs, not the number of refusal calls. The table
        // uses one row per lead too, so the new card and its results agree.
        // The selected date range applies to the refusal, not the earlier demo.
        if (!$withoutLead) {
            $filteredOverview[self::NOT_INTERESTED_AFTER_DEMO] =
                $this->countNotInterestedAfterDemo(clone $overviewQuery);

            if ($showTodayOverview) {
                $todayOverview[self::NOT_INTERESTED_AFTER_DEMO] =
                    $this->countNotInterestedAfterDemo(clone $todayQuery);
            }
        }

        if ($showSalesCard) {
            $filteredOverview['sales'] = $this->filteredSaleLeadsQuery(
                $user,
                $visibleUserIds,
                $selectedUserId,
                $categoryId !== null ? (int) $categoryId : null,
                $overviewFilters,
                true,
                $today,
                $reportTimezone,
                $storageTimezone
            )->count();
        }

        /*
        |--------------------------------------------------------------------------
        | Load Relations
        |--------------------------------------------------------------------------
        */

        if (!$withoutLead) {
            $rankedCalls = (clone $query)
                ->reorder()
                ->select('call_histories.id')
                ->selectRaw(
                    'ROW_NUMBER() OVER (
                        PARTITION BY call_histories.lead_id
                        ORDER BY COALESCE(call_histories.call_at, call_histories.created_at) DESC,
                            call_histories.id DESC
                    ) AS lead_row_number'
                );

            $query = CallHistory::query()->whereIn(
                'call_histories.id',
                DB::query()
                    ->fromSub($rankedCalls->toBase(), 'ranked_calls')
                    ->select('ranked_calls.id')
                    ->where('ranked_calls.lead_row_number', 1)
            );
        }

        $query->with([

            'lead' => function ($leadQuery) use ($user, $visibleUserIds) {

                $leadQuery->withTrashed()
                    ->withCount(['callHistories' => function ($calls) use ($user, $visibleUserIds) {
                        $this->scopeCallHistory($calls, $user, $visibleUserIds);
                        $calls->whereRaw("COALESCE(call_histories.call_type, '') <> ?", ['manual_status']);
                    }])
                    ->with([
                        'leadCategory:id,name',
                        'status:id,is_converted',
                    ]);
            },

            'user:id,name',

        ]);

        /*
        |--------------------------------------------------------------------------
        | Actual Call Time Sorting
        |--------------------------------------------------------------------------
        |
        | Latest actual call first.
        | If call_at is null, created_at will be used.
        | Same time records are sorted by ID.
        |
        */

        // Latest history for the same lead, independent of report filters.
        // Preserve employee access restrictions for non-super-admin users.
        $latestHistory = CallHistory::query()
            ->from('call_histories as latest_history')
            ->whereColumn('latest_history.lead_id', 'call_histories.lead_id')
            ->orderByRaw('COALESCE(latest_history.call_at, latest_history.created_at) DESC')
            ->orderByDesc('latest_history.id')
            ->limit(1);

        $this->scopeCallHistory($latestHistory, $user, $visibleUserIds, 'latest_history');

        $query->select('call_histories.*')->addSelect([
            'latest_follow_up_note' => $this->visibleFollowUps($user)
                ->select('notes')
                ->whereColumn('follow_ups.lead_id', 'call_histories.lead_id')
                ->orderByDesc('follow_ups.created_at')
                ->orderByDesc('follow_ups.id')
                ->limit(1),
            'latest_call_status' => (clone $latestHistory)->select('latest_history.call_status'),
            'latest_call_type' => (clone $latestHistory)->select('latest_history.call_type'),
        ]);

        $histories = $query
            ->orderByRaw(
                'COALESCE(
                    call_histories.call_at,
                    call_histories.created_at
                ) DESC'
            )
            ->orderByDesc('call_histories.id')
            ->paginate($perPage)
            ->withQueryString();

        $cardFilters = $this->reportCardFilters($overviewFilters);
        $cardFilters['per_page'] = $perPage;

        return view('calling-crm.index', [

            'title' => $withoutLead ? 'Calls Without Lead' : 'Calling Leads',
            'reportRoute' => $reportRoute,
            'showSalesCard' => $showSalesCard,
            'canDeleteHistory' => $isSuperAdmin && $user->is_active,

            'histories' => $histories,

            'categories' => $categories,

            'statuses' => $statuses,

            'users' => $users,

            'isSuperAdmin' => $isSuperAdmin,
            'visibleUserIds' => $visibleUserIds,

            'canFilterEmployees' => $canFilterEmployees,

            'selectedUserId' => $selectedUserId,

            'selectedStatus' => $selectedStatus,

            'dateRange' => $dateRange,

            'search' => $search,

            'callSource' => $callSource,

            'withoutLead' => $withoutLead,

            'filters' => $filters,

            'perPage' => $perPage,

            'maxPerPage' => self::MAX_PER_PAGE,

            'cardFilters' => $cardFilters,

            'today' => $today,

            'reportTimezone' => $reportTimezone,

            'storageTimezone' => $storageTimezone,

            'todayOverview' => $todayOverview,

            'filteredOverview' => $filteredOverview,
            'showTodayOverview' => $showTodayOverview,

            'inactiveCallers' => $inactiveCallers,

        ]);
    }

    public function sales(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('calling-crm.view') && $user->canWorkOnLeads('normal'), 403);

        $filters = $request->validate($this->reportFilterRules());

        $visibleUserIds = $user->hasRole('super_admin') ? null : $this->visibleUserIds($user);
        $canFilterEmployees = $visibleUserIds === null || count($visibleUserIds) > 1;
        $selectedUserId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if ($visibleUserIds !== null && $selectedUserId !== null) {
            abort_unless(in_array($selectedUserId, $visibleUserIds, true), 403);
        }
        if (!$canFilterEmployees) {
            $selectedUserId = (int) $user->id;
        }

        $categoryId = isset($filters['category']) ? (int) $filters['category'] : null;
        $search = trim($filters['search'] ?? '');
        $reportTimezone = 'Asia/Kolkata';
        $storageTimezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($reportTimezone)->startOfDay();
        $fromCallHistory = $request->boolean('from_call_history');

        $query = $this->filteredSaleLeadsQuery(
            $user, $visibleUserIds, $selectedUserId, $categoryId,
            $filters, $fromCallHistory, $today, $reportTimezone, $storageTimezone
        );

        $categories = Category::query()
            ->whereIn('id', $this->saleLeadsQuery($user, $visibleUserIds, $selectedUserId, null)
                ->whereNotNull('category_id')
                ->select('category_id'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $users = $canFilterEmployees
            ? User::query()
                ->when($visibleUserIds !== null, fn (Builder $users) => $users->whereIn('id', $visibleUserIds))
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        return view('calling-crm.sales', [
            'leads' => $query->with(['assignedUser:id,name', 'leadCategory:id,name'])
                ->orderByDesc('leads.updated_at')
                ->orderByDesc('leads.id')
                ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE))
                ->withQueryString(),
            'categories' => $categories,
            'categoryId' => $categoryId,
            'users' => $users,
            'canFilterEmployees' => $canFilterEmployees,
            'selectedUserId' => $selectedUserId,
            'search' => $search,
            'canUndoSale' => $visibleUserIds === null && $user->is_active,
            'historyFilters' => $this->reportCardFilters($filters),
            'fromCallHistory' => $fromCallHistory,
        ]);
    }

    private function reportFilterRules(): array
    {
        return [
            'search' => 'nullable|string|max:255',
            
            'hot_only' => 'nullable|boolean',
            'sales_only' => 'nullable|boolean',
            'from_call_history' => 'nullable|boolean',
            'lead_id' => 'nullable|integer|min:1',
            'category' => 'nullable|integer|min:1',
            'status' => 'nullable|string|max:255',
            'user_id' => 'nullable|integer|min:1',

            'date_range' => [
                'nullable',
                'in:all,today,yesterday,last_7_days,last_30_days,custom',
            ],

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

            'status_source' => 'nullable|in:lead,history',

            'call_source' => 'nullable|in:all,crm,dialed',

            'direction' => 'nullable|in:incoming,outgoing',

            'call_type' => [
                'nullable',
                'in:incoming,outgoing,missed,rejected',
            ],

            'without_lead' => 'nullable|boolean',

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:' . self::MAX_PER_PAGE,
            ],
        ];
    }

    private function reportCardFilters(array $filters): array
    {
        $keys = [
            'search', 'hot_only', 'lead_id', 'category', 'status', 'user_id',
            'date_range', 'date_from', 'date_to', 'status_source', 'call_source',
            'direction', 'call_type', 'per_page',
        ];

        return array_filter(
            array_intersect_key($filters, array_flip($keys)),
            fn ($value) => $value !== null && $value !== ''
        );
    }

    private function overviewCardFilters(array $filters): array
    {
        // Status cards replace one another; Total and Sales clear the status.
        unset($filters['status']);

        // The Missed Calls card uses call_type=missed when no other call type
        // is selected. Remove that card filter when navigating to another card.
        if (($filters['call_type'] ?? null) === 'missed') {
            unset($filters['call_type']);
        }

        return $filters;
    }

    private function applyReportFilters(
        Builder $query,
        array $filters,
        bool $withoutLead,
        CarbonImmutable $today,
        string $reportTimezone,
        string $storageTimezone
    ): void {
        $search = trim($filters['search'] ?? '');
        $selectedStatus = $this->normalizeStatus($filters['status'] ?? null);
        $callSource = $filters['call_source'] ?? 'all';
        $dateRange = $filters['date_range'] ?? 'all';

        if (!$withoutLead && !empty($filters['hot_only'])) {
            $query->whereHas('lead', fn (Builder $lead) => $lead->where('temperature', 'hot'));
        }

        if (!$withoutLead && !empty($filters['lead_id'])) {

            $query->where(
                'call_histories.lead_id',
                $filters['lead_id']
            );
        }

        if ($search !== '') {

            $term = "%{$search}%";

            $query->where(
                function (Builder $searchQuery) use (
                    $search,
                    $term
                ) {

                    $searchQuery
                        ->where(
                            'call_histories.mobile',
                            'like',
                            $term
                        )
                        ->orWhereHas(
                            'lead',
                            function (Builder $leadQuery) use ($term) {

                                $leadQuery->withTrashed()
                                    ->where(
                                        function (Builder $q) use ($term) {

                                            $q->where(
                                                'name',
                                                'like',
                                                $term
                                            )
                                            ->orWhere(
                                                'mobile',
                                                'like',
                                                $term
                                            );
                                        }
                                    );
                            }
                        )
                        ->orWhereHas(
                            'user',
                            fn (Builder $q) => $q->where(
                                'name',
                                'like',
                                $term
                            )
                        );

                    if (ctype_digit($search)) {

                        $searchQuery->orWhere(
                            'call_histories.lead_id',
                            (int) $search
                        );
                    }
                }
            );
        }

        $this->applyStatus(
            $query,
            $selectedStatus
        );

        /*
        |--------------------------------------------------------------------------
        | Call Source
        |--------------------------------------------------------------------------
        */

        if ($callSource === 'dialed') {

            $this->dialedCalls($query);
        }

        if ($callSource === 'crm') {

            $query->where(
                function (Builder $q) {

                    $q->whereNull('direction')
                        ->orWhereNotIn(
                            'direction',
                            ['incoming', 'outgoing']
                        )
                        ->orWhereNull('mobile')
                        ->orWhere('mobile', '');
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Direction / Type
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['direction'])) {

            $query->where(
                'call_histories.direction',
                $filters['direction']
            );
        }

        if (!empty($filters['call_type'])) {

            if ($filters['call_type'] === 'missed') {
                $this->missedCalls($query);
            } else {
                $query->where('call_histories.call_type', $filters['call_type']);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Date Range Filter
        |--------------------------------------------------------------------------
        */

        $tomorrow = $today->addDay();

        $callDates = match ($dateRange) {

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

        if ($callDates !== null) {

            [$start, $end] = $callDates;

            $this->withinCallDates(
                $query,
                $start->setTimezone($storageTimezone),
                $end->setTimezone($storageTimezone)
            );
        }
    }

    /**
     * Sales have no dedicated conversion timestamp in this database.
     * Date-based Sales counts therefore mean currently sold leads with at
     * least one call matching the selected call date and call filters.
     * All-time Sales still includes sold leads without call history.
     */
    private function filteredSaleLeadsQuery(
        User $user,
        ?array $visibleUserIds,
        ?int $selectedUserId,
        ?int $categoryId,
        array $filters,
        bool $fromCallHistory,
        CarbonImmutable $today,
        string $reportTimezone,
        string $storageTimezone
    ): Builder {
        $leads = $this->saleLeadsQuery($user, $visibleUserIds, $selectedUserId, $categoryId);
        $search = trim($filters['search'] ?? '');

        if (!empty($filters['hot_only'])) {
            $leads->where('leads.temperature', 'hot');
        }

        if (!empty($filters['lead_id'])) {
            $leads->where('leads.id', $filters['lead_id']);
        }

        // Preserve the Sale Leads menu's existing standalone lead search.
        if (!$fromCallHistory && $search !== '') {
            $term = '%' . $search . '%';
            $leads->where(fn (Builder $query) => $query
                ->where('leads.name', 'like', $term)
                ->orWhere('leads.company_name', 'like', $term)
                ->orWhere('leads.mobile', 'like', $term)
                ->orWhere('leads.alternate_mobile', 'like', $term));
        }

        $needsHistory =
            ($filters['date_range'] ?? 'all') !== 'all'
            || ($filters['call_source'] ?? 'all') !== 'all'
            || !empty($filters['status'])
            || !empty($filters['direction'])
            || !empty($filters['call_type'])
            || ($fromCallHistory && $search !== '');

        if ($needsHistory) {
            $histories = CallHistory::query()->whereNotNull('call_histories.lead_id');
            $this->scopeCallHistory($histories, $user, $visibleUserIds);

            if ($selectedUserId !== null) {
                $histories->where('call_histories.user_id', $selectedUserId);
            }

            $callFilters = $filters;
            if (!$fromCallHistory) {
                unset($callFilters['search']);
            }

            $this->applyReportFilters(
                $histories, $callFilters, false, $today, $reportTimezone, $storageTimezone
            );

            $leads->whereIn('leads.id', $histories->select('call_histories.lead_id'));
        }

        return $leads;
    }

    private function saleLeadsQuery(
        User $user,
        ?array $visibleUserIds,
        ?int $selectedUserId,
        ?int $categoryId
    ): Builder {
        $leads = Lead::query()
            ->whereHas('status', fn (Builder $status) => $status->where('is_converted', true))
            ->when($categoryId !== null, fn (Builder $leads) => $leads->where('category_id', $categoryId));

        if ($visibleUserIds === null && $selectedUserId === null) {
            return $leads;
        }

        if ($visibleUserIds !== null) {
            $leads->where('leads.company_id', (int) $user->company_id);
        }

        $histories = CallHistory::query()->whereNotNull('lead_id')->select('lead_id');
        $this->scopeCallHistory($histories, $user, $visibleUserIds);

        $assigneeIds = $visibleUserIds;
        if ($selectedUserId !== null) {
            $histories->where('call_histories.user_id', $selectedUserId);
            $assigneeIds = [$selectedUserId];
        }

        // A converted lead can be assigned before its first call, for example through a CSV sale update.
        return $leads->where(fn (Builder $scope) => $scope
            ->whereIn('leads.assigned_to', $assigneeIds)
            ->orWhereIn('leads.id', $histories));
    }

    /*
    |--------------------------------------------------------------------------
    | Identify Dialed Calls
    |--------------------------------------------------------------------------
    */

    private function missedCalls(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('call_histories.call_type', 'missed')
                ->orWhere('call_histories.call_status', 'missed');
        });
    }

    /** User IDs allowed by actual team leadership, not merely a role name. */
    private function visibleUserIds(User $user): array
    {
        $ids = [(int) $user->id];

        if (!$user->company_id) {
            return $ids;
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

        return array_values(array_unique(array_merge($ids, $memberIds)));
    }

    private function scopeCallHistory(
        Builder $query,
        User $user,
        ?array $visibleUserIds,
        string $table = 'call_histories'
    ): void {
        if ($visibleUserIds === null) {
            return;
        }

        $companyLeads = Lead::withTrashed()
            ->where('company_id', (int) $user->company_id)
            ->select('id');

        $query->where(function (Builder $history) use ($table, $companyLeads): void {
            $history->whereNull($table . '.lead_id')
                ->orWhereIn($table . '.lead_id', $companyLeads);
        });

        $teamMemberIds = array_values(array_diff($visibleUserIds, [(int) $user->id]));

        $query->where(function (Builder $history) use ($table, $visibleUserIds, $teamMemberIds, $companyLeads): void {
            $history->whereIn($table . '.user_id', $visibleUserIds);

            if ($teamMemberIds !== []) {
                $history->orWhereIn(
                    $table . '.lead_id',
                    (clone $companyLeads)->whereNull('deleted_at')->whereIn('assigned_to', $teamMemberIds)
                );
            }
        });
    }

    private function visibleHistory(Request $request): Builder
    {
        $user = $request->user();
        abort_unless($user->can('calling-crm.view'), 403);

        $query = CallHistory::query();
        $visibleUserIds = $user->hasRole('super_admin') ? null : $this->visibleUserIds($user);
        $this->scopeCallHistory($query, $user, $visibleUserIds);

        return $query;
    }

    /**
     * Record a manual refusal without replacing or deleting prior call history.
     */
    public function markNotInterested(Request $request, int $lead)
    {
        $user = $request->user();

        abort_unless(
            $user->is_active
                && $user->can('calling-crm.view')
                && $user->can('leads.update')
                && $user->canWorkOnLeads('normal'),
            403
        );

        // The lead must be reachable through the caller's authorized report.
        abort_unless($this->visibleHistory($request)->where('call_histories.lead_id', $lead)->exists(), 404);

        $changed = DB::transaction(function () use ($user, $lead): bool {
            // Lock the lead so repeated clicks cannot create duplicate outcomes.
            $query = Lead::query();

            if (!$user->hasRole('super_admin')) {
                $query->where('company_id', $user->company_id);
                if (!$user->hasRole('admin')) {
                    $query->whereIn('assigned_to', $this->visibleUserIds($user));
                }
            }

            $item = $query->lockForUpdate()->findOrFail($lead);

            // Do not overwrite a sale, even when the report was opened earlier.
            if ($item->status?->is_converted
                || $item->call_status === Lead::SALE_CALL_STATUS) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'not_interested' => 'A sold lead cannot be marked Not Interested.',
                ]);
            }

            if ($this->normalizeStatus($item->call_status) === 'not_interested') {
                return false;
            }

            $item->update(['call_status' => 'not_interested']);

            // Keep the earlier Demo Sent entry intact. This is a new manual
            // outcome, not a fabricated dialed call or phone recording.
            CallHistory::create([
                'lead_id' => $item->id,
                'user_id' => $user->id,
                'mobile' => $item->mobile,
                'direction' => null,
                'call_type' => 'manual_status',
                'call_status' => 'not_interested',
                'call_at' => now(),
                'call_duration' => null,
                'recording' => null,
                'remarks' => 'Marked Not Interested manually from Call History (no new phone call).',
            ]);

            return true;
        }, 3);

        return back()->with(
            'calling_crm_not_interested_success',
            $changed ? 'Lead marked Not Interested successfully.' : 'Lead is already marked Not Interested.'
        );
    }

    public function updateHot(Request $request, int $lead)
    {
        $user = $request->user();

        abort_unless($user->is_active && $user->can('calling-crm.view'), 403);

        $validated = $request->validate([
            'is_hot' => ['required', 'boolean'],
        ]);

        $isHot = (bool) $validated['is_hot'];

        DB::transaction(function () use ($user, $lead, $isHot): void {
            $query = Lead::query();

            if (!$user->hasRole('super_admin')) {
                $query->where('company_id', $user->company_id)
                    ->whereIn('assigned_to', $this->visibleUserIds($user));
            }

            $item = $query->lockForUpdate()->findOrFail($lead);

            if ($isHot || $item->temperature === 'hot') {
                $item->temperature = $isHot ? 'hot' : 'cold';
                $item->save();
            }
        }, 5);

        return back();
    }

    public function bulkDeleteHistory(Request $request)
    {
        $user = $request->user();

        abort_unless($user->is_active && $user->hasRole('super_admin'), 403);

        $query = $this->visibleHistory($request);

        $validated = $request->validate([
            'history_ids' => ['required', 'array', 'min:1', 'max:500'],
            'history_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $deleted = $query->whereKey($validated['history_ids'])->delete();

        return back()->with(
            'call_history_delete_status',
            $deleted > 0
                ? "{$deleted} call history record(s) deleted."
                : 'The selected call records are no longer available.'
        );
    }

    private function visibleFollowUps(User $user): Builder
    {
        $query = FollowUp::query();

        if (!$user->hasRole('super_admin')) {
            $visibleUserIds = $this->visibleUserIds($user);

            $query->where('follow_ups.company_id', $user->company_id)
                ->where(function (Builder $followUps) use ($visibleUserIds) {
                    $followUps->whereIn('follow_ups.assigned_to', $visibleUserIds)
                        ->orWhereIn('follow_ups.created_by', $visibleUserIds);
                });
        }

        return $query;
    }

    public function historyDetails(Request $request, int $history)
    {
        $scope = $this->visibleHistory($request);
        $anchor = (clone $scope)->with(['lead' => fn ($q) => $q->withTrashed()])->findOrFail($history);
        if ($request->boolean('followups_only')) {
            $followUps = $this->visibleFollowUps($request->user())
                ->where('follow_ups.lead_id', $anchor->lead_id)
                ->with(['createdBy:id,name', 'assignedUser:id,name'])
                ->orderByDesc('follow_ups.created_at')
                ->orderByDesc('follow_ups.id')
                ->paginate(25, ['*'], 'followups_page')
                ->appends(['followups_only' => 1]);

            $followUps->through(fn (FollowUp $followUp) => [
                'id' => $followUp->id,
                'notes' => $followUp->notes,
                'status' => $followUp->status,
                'created_by' => $followUp->createdBy?->name,
                'assigned_to' => $followUp->assignedUser?->name,
                'created_at' => $followUp->created_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A'),
                'scheduled_at' => $followUp->scheduled_at?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i A'),
            ]);

            return response()->json($followUps)->header('Cache-Control', 'private, no-store');
        }

        $number = $anchor->mobile ?: $anchor->lead?->mobile;
        $digits = preg_replace('/[^0-9]/', '', (string) $number);
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        $variants = strlen($digits) === 10
            ? array_unique([$number, $digits, '91'.$digits, '+91'.$digits, '0'.$digits])
            : array_filter([$number]);
        if ($anchor->lead_id !== null) {
            $scope->where('lead_id', $anchor->lead_id);
        } else {
            $scope->whereNull('lead_id')
                ->where(function (Builder $calls) use ($anchor, $variants) {
                    $calls->whereKey($anchor->id);

                    if ($variants !== []) {
                        $calls->orWhereIn('mobile', $variants);
                    }
                });
        }

        $page = $scope->with('user:id,name')
            ->orderByRaw('COALESCE(call_at, created_at) DESC')->orderByDesc('id')
            ->paginate(50);
        $page->through(fn (CallHistory $call) => [
            'id' => $call->id,
            'employee' => $call->user?->name ?? 'Unknown User',
            'date' => ($call->call_at ?? $call->created_at)?->copy()->setTimezone('Asia/Kolkata')->format('d M Y, h:i:s A'),
            'direction' => $call->direction,
            'type' => $call->call_type,
            'status' => $call->call_status,
            'duration' => $call->call_duration,
            'remarks' => $call->remarks,
            'recording_url' => $call->recording ? route('calling-crm.recording', ['history' => $call->id]) : null,
        ]);
        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function recording(Request $request, int $history)
    {
        $call = $this->visibleHistory($request)->findOrFail($history);
        $path = (string) $call->recording;
        abort_unless($path !== '' && !str_contains($path, '..') && !str_contains($path, "\\") && !str_contains($path, ':'), 404);
        $path = ltrim($path, '/');
        $disk = Storage::disk('public');
        abort_unless($disk->exists($path), 404);
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'mp4' => 'video/mp4',
            'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'webm' => 'audio/webm',
            '3gp' => 'audio/3gpp', 'amr' => 'audio/amr', default => null,
        };
        abort_unless($mime !== null, 415);
        return response()->file($disk->path($path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function dialedCalls(
        Builder $query
    ): Builder {

        return $query
            ->whereNotNull('call_histories.mobile')
            ->where('call_histories.mobile', '!=', '')
            ->whereIn(
                'call_histories.direction',
                ['incoming', 'outgoing']
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Call Status
    |--------------------------------------------------------------------------
    */

    private function normalizeStatus(
        ?string $status
    ): ?string {

        if ($status !== null) {
            $normalized = str_replace([' ', '-'], '_', strtolower(trim($status)));

            if (in_array($normalized, ['demo_sent', 'demo_send'], true)) {
                return 'demo_sent';
            }

            if ($normalized === 'not_interested') {
                return 'not_interested';
            }
        }

        return in_array(
            $status,
            self::NOT_ANSWERED_STATUSES,
            true
        )
            ? 'not_answered'
            : $status;
    }

    /**
     * Normalize only internal SQL column names; status values are bound below.
     */
    private function normalizedStatusSql(string $column): string
    {
        return "LOWER(REPLACE(REPLACE(TRIM(COALESCE({$column}, '')), ' ', '_'), '-', '_'))";
    }

    /**
     * Match a Not Interested call only if the SAME lead already had a demo.
     * Other filters apply to the outer refusal, not the historical demo:
     * a demo sent yesterday (even by another employee) can qualify today.
     */
    private function scopeNotInterestedAfterDemo(Builder $query): void
    {
        $refusalTime = 'COALESCE(call_histories.call_at, call_histories.created_at)';
        $demoTime = 'COALESCE(demo_history.call_at, demo_history.created_at)';

        $query->whereNotNull('call_histories.lead_id')
            ->whereRaw($this->normalizedStatusSql('call_histories.call_status') . ' = ?', ['not_interested'])
            ->where(function (Builder $calls) use ($refusalTime, $demoTime): void {
                $calls->whereExists(function ($demo) use ($refusalTime, $demoTime): void {
                    $demo->selectRaw('1')
                        ->from('call_histories as demo_history')
                        ->whereColumn('demo_history.lead_id', 'call_histories.lead_id')
                        ->whereRaw(
                            $this->normalizedStatusSql('demo_history.call_status') . ' IN (?, ?)',
                            ['demo_sent', 'demo_send']
                        )
                        ->where(function ($order) use ($refusalTime, $demoTime): void {
                            $order->whereRaw("{$demoTime} < {$refusalTime}")
                                ->orWhere(function ($sameTime) use ($refusalTime, $demoTime): void {
                                    $sameTime->whereRaw("{$demoTime} = {$refusalTime}")
                                        ->whereColumn('demo_history.id', '<', 'call_histories.id');
                                });
                        });
                })
                // The web CRM also records the first manually sent demo
                // in leads.demo_sent_at. A timestamp must precede the refusal;
                // a bare demo_send flag is insufficient to establish order.
                ->orWhereHas('lead', function (Builder $lead) use ($refusalTime): void {
                    $lead->withTrashed()
                        ->whereNotNull('leads.demo_sent_at')
                        ->whereRaw("leads.demo_sent_at < {$refusalTime}");
                });
            });
    }

    private function countNotInterestedAfterDemo(Builder $query): int
    {
        $this->scopeNotInterestedAfterDemo($query);

        return $query->reorder()
            ->distinct()
            ->count('call_histories.lead_id');
    }

    private function applyStatus(
        Builder $query,
        ?string $status
    ): void {

        if ($status === null || $status === '') {

            return;
        }

        $column = $query->getModel()
            ->qualifyColumn('call_status');

        if ($status === self::NOT_INTERESTED_AFTER_DEMO) {
            $this->scopeNotInterestedAfterDemo($query);
            return;
        }

        if ($status === 'not_interested') {
            $query->whereRaw($this->normalizedStatusSql($column) . ' = ?', ['not_interested']);
            return;
        }

        if ($status === 'demo_sent') {
            $query->whereRaw(
                $this->normalizedStatusSql($column) . ' IN (?, ?)',
                ['demo_sent', 'demo_send']
            );
            return;
        }

        if ($status === 'not_answered') {

            $query->whereIn(
                $column,
                self::NOT_ANSWERED_STATUSES
            );

            return;
        }

        $query->where($column, $status);
    }

    /*
    |--------------------------------------------------------------------------
    | Actual Call Date Filter
    |--------------------------------------------------------------------------
    */

    private function withinCallDates(
        Builder $query,
        CarbonImmutable $start,
        CarbonImmutable $end
    ): void {

        $callAt = $query->getModel()
            ->qualifyColumn('call_at');

        $createdAt = $query->getModel()
            ->qualifyColumn('created_at');

        $query->where(
            function (Builder $dates) use (
                $callAt,
                $createdAt,
                $start,
                $end
            ) {

                $dates->where(
                    function (Builder $recorded) use (
                        $callAt,
                        $start,
                        $end
                    ) {

                        $recorded
                            ->where($callAt, '>=', $start)
                            ->where($callAt, '<', $end);
                    }
                )->orWhere(
                    function (Builder $fallback) use (
                        $callAt,
                        $createdAt,
                        $start,
                        $end
                    ) {

                        $fallback
                            ->whereNull($callAt)
                            ->where($createdAt, '>=', $start)
                            ->where($createdAt, '<', $end);
                    }
                );
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Count Calls By Status
    |--------------------------------------------------------------------------
    */

    private function countCallsByStatus(
        Builder $query
    ): Collection {

        $statusColumn = $query->getModel()
            ->qualifyColumn('call_status');

        return $query
            ->reorder()
            ->select($statusColumn)
            ->selectRaw('COUNT(*) AS call_count')
            ->groupBy($statusColumn)
            ->pluck('call_count', 'call_status');
    }

    private function overview(
        Collection $counts
    ): array {

        return [

            'demo_sent' => (int) $counts
                ->filter(fn ($count, $status) => $this->normalizeStatus((string) $status) === 'demo_sent')
                ->sum(),

            'total' => (int) $counts->sum(),

            'not_answered' => (int) $counts
                ->only(self::NOT_ANSWERED_STATUSES)
                ->sum(),

            'not_interested' => (int) $counts
                ->filter(fn ($count, $status) => $this->normalizeStatus((string) $status) === 'not_interested')
                ->sum(),

        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Inactive Employees
    |--------------------------------------------------------------------------
    */

    private function inactiveCallers(
        ?int $selectedUserId,
        string $storageTimezone,
        ?array $visibleUserIds = null
    ): array {

        $now = CarbonImmutable::now(
            $storageTimezone
        )->startOfSecond();

        $assignedUserIds = Lead::query()
            ->whereNotNull('assigned_to')
            ->select('assigned_to');

        $recentCallerIds = CallHistory::query()
            ->whereRaw("COALESCE(call_histories.call_type, '') <> ?", ['manual_status'])
            ->whereNotNull('user_id')
            ->select('user_id');

        $this->withinCallDates(
            $recentCallerIds,
            $now->subMinutes(10),
            $now->addSecond()
        );

        $inactiveUsers = User::query()
            ->where('users.is_active', 1)
            ->whereIn('users.lead_work_type', ['normal', 'both'])
            ->whereIn('id', $assignedUserIds)
            ->whereNotIn('id', $recentCallerIds)
            ->when(
                $visibleUserIds !== null,
                fn (Builder $query) => $query
                    ->whereIn('users.id', $visibleUserIds)
            )

            ->when(
                $selectedUserId !== null,
                fn (Builder $query) => $query
                    ->whereKey($selectedUserId)
            )

            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'lead_work_type']);

        if ($inactiveUsers->isEmpty()) {

            return [];
        }

        $lastCalls = CallHistory::query()
            ->whereRaw("COALESCE(call_histories.call_type, '') <> ?", ['manual_status'])

            ->whereIn(
                'user_id',
                $inactiveUsers->modelKeys()
            )

            ->whereRaw(
                'COALESCE(call_at, created_at) < ?',
                [$now->addSecond()]
            )

            ->select('user_id')

            ->selectRaw(
                'MAX(
                    COALESCE(call_at, created_at)
                ) AS last_call_at'
            )

            ->groupBy('user_id')

            ->pluck('last_call_at', 'user_id');

        return $inactiveUsers
            ->map(
                function (User $user) use (
                    $lastCalls,
                    $now,
                    $storageTimezone
                ): ?array {

                    $lastCallAt = $lastCalls->get(
                        $user->id
                    );

                    if ($user->lead_work_type === 'both') {
                        $latest = app(\App\Services\CallingActivityService::class)
                            ->latestRecordedCall((int) $user->id, $now);
                        if ($latest !== null) {
                            if ($latest->greaterThan($now->subMinutes(10))) {
                                return null;
                            }
                            if ($lastCallAt === null || $latest->greaterThan(CarbonImmutable::parse($lastCallAt, $storageTimezone))) {
                                $lastCallAt = $latest;
                            }
                        }
                    }

                    $duration = 'No call logged yet';

                    if ($lastCallAt !== null) {

                        $lastCall = CarbonImmutable::parse(
                            $lastCallAt,
                            $storageTimezone
                        );

                        $seconds = max(
                            0,
                            $now->getTimestamp()
                                - $lastCall->getTimestamp()
                        );

                        $totalMinutes = intdiv(
                            $seconds,
                            60
                        );

                        $hours = intdiv(
                            $totalMinutes,
                            60
                        );

                        $minutes = $totalMinutes % 60;

                        $duration = $hours > 0
                            ? "{$hours} hr {$minutes} min"
                            : "{$minutes} min";
                    }

                    return [

                        'name' => $user->name,

                        'duration' => $duration,

                    ];
                }
            )
            ->filter()
            ->values()
            ->all();
    }
}