<?php

namespace App\Http\Controllers;

use App\Models\CallDisposition;
use App\Models\CallHistory;
use App\Models\CallLog;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\RenewalCallHistory;
use App\Models\RenewalLead;
use App\Models\Team;
use App\Models\User;
use App\Services\HrmsAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, HrmsAttendanceService $attendance): View|JsonResponse
    {
        $user = $request->user();
        $companyId = (int) $user->company_id;
        $isSuperAdmin = $user->hasRole('super_admin');
        $allNormalCompanies = $isSuperAdmin && $companyId < 1;
        $renewalCompanyId = $isSuperAdmin
            ? (int) config('postimage_renewals.company_id')
            : $companyId;
        $now = CarbonImmutable::now(config('app.timezone'))->startOfSecond();
        $today = $now->setTimezone('Asia/Kolkata')->startOfDay();
        $start = $today->setTimezone($now->getTimezone());
        $end = $today->addDay()->setTimezone($now->getTimezone());

        $companyAccess = $isSuperAdmin || $user->hasRole('admin');
        $teamUsers = $companyAccess ? [] : $this->teamUsers($user);
        $renewalCompanyAccess = $companyAccess || $user->hasRole('owner');
        $normalWorkspaceAvailable = $companyId > 0 || $allNormalCompanies;
        $canSeeNormalCalls = $normalWorkspaceAvailable && $user->can('calling-crm.view');
        $canSeeRenewals = $renewalCompanyId > 0 && $user->is_active && $user->can('leads.view');
        $activityOnly = $request->boolean('activity_only');
        $statsOnly = $request->boolean('stats_only');
        $showNormalSection = $normalWorkspaceAvailable
            && ($user->can('leads.view') || $canSeeNormalCalls);
        $renewalSetupRequired = $renewalCompanyId < 1 && $isSuperAdmin && $user->can('leads.view');

        // Render the panel shells immediately. Stats and attendance are fetched
        // independently, so a slow stats query cannot hide the idle panels.
        $activity = [];
        $sections = [];

        if ($showNormalSection) {
            $links = [];
            if ($companyId > 0 && $companyAccess && $user->can('leads.view')) {
                $links['View leads'] = route('simple-leads.index', [], false);
            }
            if ($canSeeNormalCalls) {
                $links['Call history'] = route('calling-crm.index', ['date_range' => 'today'], false);
                $activity['normal'] = [];
            }

            $sections['normal'] = [
                'title' => 'Simple Leads',
                'scope' => $allNormalCompanies ? 'All companies' : null,
                'links' => $links,
                'metrics' => [],
                'queue' => [],
            ];
        }

        if ($canSeeRenewals) {
            $activity['renewal'] = [];
            $sections['renewal'] = [
                'title' => 'Renewal Leads',
                'scope' => null,
                'links' => [
                    'View leads' => route('renewal-leads.index', [], false),
                    'Call history' => route('renewal-call-history.index', ['date_range' => 'today'], false),
                ],
                'metrics' => [],
                'queue' => [],
            ];
        }

        if (!$activityOnly && !$statsOnly) {
            return view('dashboard', [
                'sections' => $sections,
                'activity' => $activity,
                'loading' => true,
                'renewalSetupRequired' => $renewalSetupRequired,
                'reportDate' => $today->format('d M Y'),
            ]);
        }

        $normalPeople = User::query()
            ->when(!$allNormalCompanies, fn (Builder $query) => $query->where('users.company_id', $companyId))
            ->when(!$companyAccess, fn (Builder $query) => $query->whereIn('users.id', $teamUsers));
        $renewalPeople = User::query()->where('users.company_id', $renewalCompanyId)
            ->when(!$renewalCompanyAccess, fn (Builder $query) => $query->whereIn('users.id', $teamUsers));

        $normalLeads = Lead::query()
            ->when(!$allNormalCompanies, fn (Builder $query) => $query->where('company_id', $companyId))
            ->when(!$companyAccess, fn (Builder $query) => $query->whereIn('assigned_to', $teamUsers));
        $renewalLeads = RenewalLead::query()
            ->where('company_id', $renewalCompanyId)
            ->whereNull('source_archived_at')
            ->when(!$renewalCompanyAccess, fn (Builder $query) => $query->whereIn('assigned_to', $teamUsers));

        $normalCalls = CallHistory::query()->whereIn('user_id', (clone $normalPeople)->select('users.id'))
            ->when(!$allNormalCompanies, fn (Builder $query) => $query->where(fn (Builder $companyCalls) =>
                $companyCalls->whereNull('lead_id')->orWhereHas('lead', fn (Builder $lead) =>
                    $lead->withTrashed()->where('company_id', $companyId))));
        $renewalCalls = RenewalCallHistory::query()
            ->where('company_id', $renewalCompanyId)
            ->when(!$renewalCompanyAccess, fn (Builder $query) => $query->whereIn('user_id', $teamUsers));

        if ($activityOnly) {
            $candidates = [];

            // Everyone sees only the employee scope already authorized above:
            // company-wide for the existing manager roles, otherwise self/team.
            if ($canSeeNormalCalls) {
                $candidates['normal'] = $this->inactiveCallerCandidates(
                    $normalPeople,
                    'normal',
                    $now
                );
            }

            if ($canSeeRenewals) {
                $candidates['renewal'] = $this->inactiveCallerCandidates(
                    $renewalPeople,
                    'renewal',
                    $now
                );
            }

            // Check each HRMS ID only once per refresh, even across both panels.
            $hrmsIds = [];
            foreach ($candidates as $employees) {
                foreach ($employees as $employee) {
                    if ((int) $employee->hrms_id > 0) {
                        $hrmsIds[] = (int) $employee->hrms_id;
                    }
                }
            }

            try {
                $workStatuses = $attendance->workStatuses($hrmsIds);
            } catch (\Throwable $exception) {
                report($exception);
                // Unknown attendance must never be counted as working.
                $workStatuses = [];
            }
            $activity = [];

            foreach ($candidates as $key => $employees) {
                $activity[$key] = array_map(
                    fn (object $employee): array => $this->inactiveCallerDetails(
                        $employee,
                        $now,
                        $workStatuses
                    ),
                    $employees
                );
            }

            return response()->json($activity)->header('Cache-Control', 'private, no-store');
        }

        if ($showNormalSection) {
            $metrics = [
                'Total leads' => (clone $normalLeads)->count(),
                'Pending leads' => (clone $normalLeads)->where('call_status', 'pending')->count(),
                'Unassigned leads' => $companyAccess ? (clone $normalLeads)->whereNull('assigned_to')->count() : null,
                'Hot leads' => (clone $normalLeads)->where('temperature', 'hot')->count(),
                'Total Marked as Sale' => (clone $normalLeads)
                    ->whereHas('status', function (Builder $status) {
                        $status->where('is_converted', true);
                    })
                    ->count(),
            ];

            if ($canSeeNormalCalls) {
                $metrics += $this->todayCalls((clone $normalCalls)->whereNotNull('lead_id'), $start, $end);
                $metrics['Due call reminders'] = DB::table('call_history_reminders')
                    ->whereIn('user_id', (clone $normalPeople)->select('users.id'))
                    ->whereIn('lead_id', (clone $normalLeads)->select('leads.id'))
                    ->whereNull('dismissed_at')
                    ->where('due_at', '<=', $now->setTimezone('UTC'))
                    ->count();
            }

            $sections['normal']['metrics'] = array_filter($metrics, fn ($count) => $count !== null);


            $sections['normal']['sales_trend'] = $this->salesTrend(

                (clone $normalLeads)
                    ->whereHas('status', function (Builder $status) {
                        $status->where('is_converted', true);
                    }),

                'sale_marked_on',

                $today
            );
        }

        if ($canSeeRenewals) {
            $pending = (clone $renewalLeads)->openForCalling()->where('call_status', 'pending');

            $sections['renewal']['metrics'] = [
                'Total leads' => (clone $renewalLeads)->count(),
                'Pending leads' => (clone $pending)->count(),
                ...($renewalCompanyAccess
                    ? ['Unassigned leads' => (clone $renewalLeads)->whereNull('assigned_to')->count()]
                    : []),
                'Hot leads' => (clone $renewalLeads)->where('is_hot', true)->count(),
                'Total Marked as Renew' => (clone $renewalLeads)
                    ->where('is_renewed', true)
                    ->count(),
                ...$this->todayCalls($renewalCalls, $start, $end, renewal: true),
                'Due call reminders' => DB::table('renewal_call_reminders')
                    ->where('company_id', $renewalCompanyId)
                    ->whereIn('user_id', (clone $renewalPeople)->select('users.id'))
                    ->whereIn('renewal_lead_id', (clone $renewalLeads)->select('renewal_leads.id'))
                    ->whereNull('dismissed_at')
                    ->where('due_at', '<=', $now->setTimezone('UTC'))
                    ->count(),
            ];
            $sections['renewal']['queue'] = $this->renewalCategories($pending, $today);
            $sections['renewal']['sales_trend'] = $this->salesTrend(

                (clone $renewalLeads)
                    ->where('is_renewed', true),

                'renewal_marked_on',

                $today
            );
        }

        return view('partials.dashboard-sections', [
            'sections' => $sections,
            'activity' => $activity,
            'loading' => false,
            'renewalSetupRequired' => $renewalSetupRequired,
            'reportDate' => $today->format('d M Y'),
        ]);
    }

    private function salesTrend(
        Builder $query,
        string $column,
        CarbonImmutable $today
    ): array {

        $from = $today->subDays(29);

        $counts = $query
            ->whereBetween($column, [
                $from->toDateString(),
                $today->toDateString(),
            ])
            ->toBase()
            ->select($column)
            ->selectRaw('COUNT(*) as total')
            ->groupBy($column)
            ->pluck('total', $column);

        $labels = [];
        $values = [];

        for ($i = 0; $i < 30; $i++) {

            $date = $from->addDays($i);

            $labels[] = $date->format('d M');

            $values[] = (int) (
                $counts[$date->toDateString()] ?? 0
            );
        }

        return [
            'labels' => $labels,
            'values' => $values,
            'total' => array_sum($values),
        ];
    }

    private function teamUsers(User $user): array
    {
        $teams = Team::query()->where('company_id', $user->company_id)
            ->where('leader_id', $user->id)
            ->where('is_active', true)
            ->select('id');

        return User::query()->where('company_id', $user->company_id)
            ->whereIn('team_id', $teams)
            ->pluck('id')
            ->push($user->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function todayCalls(
        Builder $calls,
        CarbonImmutable $start,
        CarbonImmutable $end,
        bool $renewal = false,
    ): array {
        // Match the call-history page's dialed-call definition for each module.
        $dialedCondition = $renewal
            ? 'call_type IN (?, ?)'
            : "mobile IS NOT NULL AND mobile <> '' AND direction IN (?, ?)";
        $dialedValues = $renewal ? ['dialed', 'dial'] : ['incoming', 'outgoing'];
        $totalExpression = $renewal
            ? 'COUNT(*)'
            : "COALESCE(SUM(CASE WHEN COALESCE(call_type, '') <> 'manual_status' THEN 1 ELSE 0 END), 0)";

        $totals = $calls->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('call_at', '>=', $start)->where('call_at', '<', $end))
                ->orWhere(fn (Builder $q) => $q->whereNull('call_at')->where('created_at', '>=', $start)->where('created_at', '<', $end)))
            ->selectRaw("{$totalExpression} AS total")
            ->selectRaw("SUM(CASE WHEN {$dialedCondition} THEN 1 ELSE 0 END) AS dialed", $dialedValues)
            ->selectRaw('SUM(CASE WHEN call_status = ? THEN 1 ELSE 0 END) AS demos', ['demo_sent'])
            ->selectRaw('SUM(CASE WHEN call_status = ? THEN 1 ELSE 0 END) AS not_interested', ['not_interested'])
            ->selectRaw(
                'SUM(CASE WHEN call_status IN (?, ?, ?) THEN 1 ELSE 0 END) AS unanswered',
                ['not_answered', 'not_answer', 'no_answer']
            )
            ->selectRaw(
                'SUM(CASE WHEN call_type = ? OR call_status = ? THEN 1 ELSE 0 END) AS missed',
                ['missed', 'missed']
            )
            ->toBase()
            ->first();

        return [
            'Calls today' => (int) $totals->total,
            'Dialed calls today' => (int) $totals->dialed,
            'Demos sent today' => (int) $totals->demos,
            'No answer today' => (int) $totals->unanswered,
            'Not interested today' => (int) $totals->not_interested,
            'Missed calls today' => (int) $totals->missed,
        ];
    }

    private function renewalCategories(Builder $pending, CarbonImmutable $today): array
    {
        $date = $today->toDateString();
        $expiryEnd = $today->addDays(30)->toDateString();
        $expiredCutoff = $today->subMonthsNoOverflow(2)->toDateString();

        $availablePackages = static fn (Builder $packages) =>
            $packages->whereNull('source_removed_at')->whereNull('source_package_deleted_at');

        $expiring = (clone $pending)->whereHas('packages', fn (Builder $packages) =>
            $availablePackages($packages)->where('package_status', '1')
                ->where('start_date', '<=', $date)
                ->whereBetween('expiry_date', [$date, $expiryEnd]));

        $expired = (clone $pending)
            ->whereHas('packages', fn (Builder $packages) =>
                $availablePackages($packages)->where('expiry_date', '<=', $expiredCutoff))
            ->whereDoesntHave('packages', fn (Builder $packages) =>
                $availablePackages($packages)->where(fn (Builder $dates) =>
                    $dates->where('expiry_date', '>', $expiredCutoff)->orWhereNull('expiry_date')));

        return [
            'Active customers' => (clone $pending)->where('customer_status', '1')->count(),
            'Inactive customers' => (clone $pending)->whereIn('customer_status', ['0', 'inactive'])->count(),
            'Expiring within 30 days' => $expiring->count(),
            'Expired 2+ months ago' => $expired->count(),
        ];
    }

    private function inactiveCallerCandidates(
        Builder $people,
        string $workType,
        CarbonImmutable $now,
    ): array {
        $employees = (clone $people)
            ->where('users.is_active', true)
            ->where('users.company_id', '>', 0)
            ->where('users.lead_work_type', $workType);

        // Do not depend on the current assigned lead or its mobile number.
        // A valid history row (including an unlinked/manual dial) is activity.
        // Use both history tables because dial-pad calls can be saved in either.
        $employeeIds = (clone $employees)->select('users.id');
        $normal = DB::table('call_histories as h')
            ->whereIn('h.user_id', clone $employeeIds)
            ->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status'])
            ->whereRaw('COALESCE(h.call_at, h.created_at) <= ?', [$now])
            ->select('h.user_id')
            ->selectRaw('MAX(COALESCE(h.call_at, h.created_at)) AS last_call_at')
            ->groupBy('h.user_id');

        $renewal = DB::table('renewal_call_histories as h')
            ->join('users as caller', 'caller.id', '=', 'h.user_id')
            ->whereColumn('h.company_id', 'caller.company_id')
            ->whereIn('h.user_id', clone $employeeIds)
            ->whereRaw("COALESCE(h.call_type, '') <> ?", ['manual_status'])
            ->whereRaw('COALESCE(h.call_at, h.created_at) <= ?', [$now])
            ->select('h.user_id')
            ->selectRaw('MAX(COALESCE(h.call_at, h.created_at)) AS last_call_at')
            ->groupBy('h.user_id');

        $lastCalls = DB::query()
            ->fromSub($normal->unionAll($renewal), 'call_activity')
            ->select('user_id')
            ->selectRaw('MAX(last_call_at) AS last_call_at')
            ->groupBy('user_id');

        return $employees
            ->leftJoinSub($lastCalls, 'activity', 'activity.user_id', '=', 'users.id')
            ->where(fn (Builder $query) => $query
                ->whereNull('activity.last_call_at')
                ->orWhere('activity.last_call_at', '<=', $now->subMinutes(10)))
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->toBase()
            ->get(['users.name', 'users.hrms_id', 'activity.last_call_at'])
            ->all();
    }

    private function inactiveCallerDetails(
        object $employee,
        CarbonImmutable $now,
        array $workStatuses,
    ): array {
        $hrmsId = (int) $employee->hrms_id;
        $working = $workStatuses[$hrmsId] ?? null;
        $caller = ['name' => $employee->name];

        if ($hrmsId <= 0) {
            return $caller + ['status' => 'unknown', 'duration' => 'HRMS ID missing'];
        }

        if ($working === false) {
            return $caller + ['status' => 'off', 'duration' => 'On Leave / Off'];
        }

        if ($working !== true) {
            return $caller + ['status' => 'unknown', 'duration' => 'HRMS unavailable'];
        }

        if ($employee->last_call_at === null) {
            return $caller + ['status' => 'working', 'duration' => 'No call logged yet'];
        }

        $lastCall = CarbonImmutable::parse($employee->last_call_at, $now->getTimezone());
        $minutes = intdiv($now->getTimestamp() - $lastCall->getTimestamp(), 60);
        $duration = $minutes < 60
            ? "{$minutes} min"
            : sprintf('%d hr %d min', intdiv($minutes, 60), $minutes % 60);

        return $caller + ['status' => 'working', 'duration' => $duration];
    }

    public function showEmployee(Request $request, User $employee): View
    {

        $authUser = $request->user();



        /*

        |--------------------------------------------------------------------------

        | Permission

        |--------------------------------------------------------------------------

        */



        abort_unless(

            $authUser->hasAnyRole(['super_admin', 'admin']),

            403

        );



        /*

        |--------------------------------------------------------------------------

        | Company Security

        |--------------------------------------------------------------------------

        |

        | Dusri company ka employee URL change karke open na ho.

        |

        */



        abort_unless(

            (int) $employee->company_id === (int) $authUser->company_id,

            404

        );



        $companyId = (int) $authUser->company_id;

        $employeeId = (int) $employee->id;



        /*

        |--------------------------------------------------------------------------

        | Filters

        |--------------------------------------------------------------------------

        */



        $validated = $request->validate([

            'period' => [

                'nullable',

                'in:today,month,all,custom',

            ],



            'from' => [

                'nullable',

                'date',

            ],



            'to' => [

                'nullable',

                'date',

                'after_or_equal:from',

            ],



            'search' => [

                'nullable',

                'string',

                'max:255',

            ],

        ]);



        $period = $validated['period'] ?? 'today';



        $from = $validated['from'] ?? null;

        $to = $validated['to'] ?? null;

        $search = trim($validated['search'] ?? '');



        /*

        |--------------------------------------------------------------------------

        | Date Range

        |--------------------------------------------------------------------------

        */



        if ($period === 'today') {



            $dateFrom = now()->startOfDay();

            $dateTo = now()->endOfDay();



            $periodLabel = 'Today';



        } elseif ($period === 'month') {



            $dateFrom = now()->startOfMonth();

            $dateTo = now()->endOfDay();



            $periodLabel = 'This Month';



        } elseif ($period === 'custom' && $from && $to) {



            $dateFrom = \Carbon\Carbon::parse($from)->startOfDay();

            $dateTo = \Carbon\Carbon::parse($to)->endOfDay();



            $periodLabel =

                $dateFrom->format('d M Y')

                . ' - '

                . $dateTo->format('d M Y');



        } else {



            $period = 'all';



            $dateFrom = null;

            $dateTo = null;



            $periodLabel = 'All Time';

        }



        /*

        |--------------------------------------------------------------------------

        | Employee Lead IDs

        |--------------------------------------------------------------------------

        */



        $employeeLeadIds = Lead::query()

            ->where('company_id', $companyId)

            ->where('assigned_to', $employeeId)

            ->pluck('id');



        /*

        |--------------------------------------------------------------------------

        | Total Assigned Leads

        |--------------------------------------------------------------------------

        */



        $totalAssignedLeads = $employeeLeadIds->count();



        /*

        |--------------------------------------------------------------------------

        | Calls

        |--------------------------------------------------------------------------

        */



        $callsQuery = CallLog::query()

            ->where('company_id', $companyId)

            ->whereIn('lead_id', $employeeLeadIds);



        if ($dateFrom && $dateTo) {

            $callsQuery->whereBetween(

                'created_at',

                [$dateFrom, $dateTo]

            );

        }



        /*

        |--------------------------------------------------------------------------

        | Search

        |--------------------------------------------------------------------------

        |

        | Search Lead Name / Mobile

        |

        */



        if ($search !== '') {



            $matchingLeadIds = Lead::query()

                ->where('company_id', $companyId)

                ->where('assigned_to', $employeeId)

                ->where(function ($query) use ($search) {



                    $query

                        ->where(

                            'name',

                            'like',

                            '%' . $search . '%'

                        )

                        ->orWhere(

                            'mobile',

                            'like',

                            '%' . $search . '%'

                        )

                        ->orWhere(

                            'company_name',

                            'like',

                            '%' . $search . '%'

                        );

                })

                ->pluck('id');



            $callsQuery->whereIn(

                'lead_id',

                $matchingLeadIds

            );

        }



        /*

        |--------------------------------------------------------------------------

        | Total Calls

        |--------------------------------------------------------------------------

        */



        $totalCalls = (clone $callsQuery)->count();



        /*

        |--------------------------------------------------------------------------

        | Connected Calls

        |--------------------------------------------------------------------------

        */



        $connectedCalls = (clone $callsQuery)

            ->whereHas(

                'disposition',

                function (Builder $query) {



                    $query->where(

                        'type',

                        'connected'

                    );

                }

            )

            ->count();



        /*

        |--------------------------------------------------------------------------

        | Calls Without Disposition

        |--------------------------------------------------------------------------

        */



        $withoutDisposition = (clone $callsQuery)

            ->whereNull('call_disposition_id')

            ->count();



        /*
        |--------------------------------------------------------------------------
        | Demo Sent
        |--------------------------------------------------------------------------
        |
        | Lead.demo_send se nahi.
        | Call disposition name = Demo ke unique leads.
        |
        */

        $demoQuery = (clone $callsQuery)
            ->whereHas(
                'disposition',
                function (Builder $query) {
                    $query->whereRaw(
                        "LOWER(TRIM(name)) = ?",
                        ['demo']
                    );
                }
            );

        $demoSent = $demoQuery
            ->distinct()
            ->count('lead_id');


        /*

        |--------------------------------------------------------------------------

        | Follow-ups

        |--------------------------------------------------------------------------

        */



        $followUpQuery = FollowUp::query()

            ->where('company_id', $companyId)

            ->whereIn('lead_id', $employeeLeadIds);



        if ($dateFrom && $dateTo) {

            $followUpQuery->whereBetween(

                'scheduled_at',

                [$dateFrom, $dateTo]

            );

        }



        $totalFollowUps = (clone $followUpQuery)->count();



        $pendingFollowUps = (clone $followUpQuery)

            ->where('status', 'pending')

            ->count();



        $completedFollowUps = (clone $followUpQuery)

            ->where('status', 'completed')

            ->count();



        $overdueFollowUps = (clone $followUpQuery)

            ->where('status', 'pending')

            ->where('scheduled_at', '<', now())

            ->count();



        /*

        |--------------------------------------------------------------------------

        | Disposition Statistics

        |--------------------------------------------------------------------------

        */



        $dispositionCounts = (clone $callsQuery)

            ->whereNotNull('call_disposition_id')

            ->select('call_disposition_id')

            ->selectRaw('COUNT(*) as total')

            ->groupBy('call_disposition_id')

            ->pluck(

                'total',

                'call_disposition_id'

            );



        $dispositions = CallDisposition::query()

            ->where('company_id', $companyId)

            ->orderBy('id')

            ->get()

            ->map(function ($disposition) use (

                $dispositionCounts

            ) {



                return [

                    'id' => $disposition->id,



                    'name' => $disposition->name,



                    'type' => $disposition->type,



                    'total' => (int) (

                        $dispositionCounts[

                            $disposition->id

                        ] ?? 0

                    ),

                ];

            });



        /*

        |--------------------------------------------------------------------------

        | Call Logs

        |--------------------------------------------------------------------------

        */



        $callLogs = (clone $callsQuery)

            ->with([

                'disposition',

            ])

            ->latest('created_at')

            ->paginate(25)

            ->withQueryString();



        /*

        |--------------------------------------------------------------------------

        | Lead Information For Call Table

        |--------------------------------------------------------------------------

        */



        $callLeadIds = $callLogs

            ->getCollection()

            ->pluck('lead_id')

            ->filter()

            ->unique();



        $callLeads = Lead::query()

            ->where('company_id', $companyId)

            ->whereIn('id', $callLeadIds)

            ->get([

                'id',

                'name',

                'mobile',

                'company_name',

            ])

            ->keyBy('id');



        /*

        |--------------------------------------------------------------------------

        | Return

        |--------------------------------------------------------------------------

        */



        return view(

            'employee',

            compact(

                'employee',

                'period',

                'periodLabel',

                'from',

                'to',

                'search',

                'totalAssignedLeads',

                'totalCalls',

                'connectedCalls',

                'withoutDisposition',

                'demoSent',

                'totalFollowUps',

                'pendingFollowUps',

                'completedFollowUps',

                'overdueFollowUps',

                'dispositions',

                'callLogs',

                'callLeads'

            )

        );

    }


}
