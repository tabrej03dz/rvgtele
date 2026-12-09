<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RenewalLead;
use App\Support\RenewalLeadHistoryData;
use App\Models\RenewalCallHistory;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;



class RenewalCallingController extends Controller
{


public function nextLead(Request $request)
{
    return $this->nextMatchingLead($request);
}

public function nextExpiringSoon(Request $request)
{
    return $this->nextMatchingLead($request, 'expiring_soon');
}

public function nextExpiredTwoMonths(Request $request)
{
    return $this->nextMatchingLead($request, 'expired_two_months');
}

public function counts(Request $request)
{
    $user = $request->user();

    abort_if(
        !$user->company_id,
        403,
        'Employee company is not configured.'
    );

    $now = now('Asia/Kolkata');

    $count = function (string $status, ?string $expiryFilter = null) use ($user, $now): int {
        return $this->pendingRenewalQueueQuery(
            (int) $user->company_id,
            $status,
            $expiryFilter,
            $now
        )
            ->where(function ($query) use ($user) {
                $query->where('assigned_to', $user->id)
                    ->orWhereNull('assigned_to');
            })
            ->count();
    };

    return response()->json([
        'success' => true,
        'data' => [
            'active' => $count('active'),
            'inactive' => $count('inactive'),
            'expiring_in_30_days' => $count('active', 'expiring_soon'),
            'expired_two_months' => $count('inactive', 'expired_two_months'),
        ],
    ])->header('Cache-Control', 'private, no-store');
}

    private function pendingRenewalQueueQuery(
        int $companyId,
        string $status,
        ?string $expiryFilter,
        \Carbon\CarbonInterface $now
    ): \Illuminate\Database\Eloquent\Builder {
        $today = $now->toDateString();
        $expiryEnd = $now->copy()->addDays(30)->toDateString();
        $expiredCutoff = $now->copy()->subMonthsNoOverflow(2)->toDateString();

        $dayStart = $now->copy()
            ->startOfDay()
            ->setTimezone(config('app.timezone'));

        $dayEnd = $now->copy()
            ->startOfDay()
            ->addDay()
            ->setTimezone(config('app.timezone'));

        $query = RenewalLead::query()
            ->where('company_id', $companyId)
            ->whereNull('source_archived_at')
            ->where('call_status', 'pending')
            ->whereDoesntHave('callHistories', function ($history) use ($dayStart, $dayEnd) {
                $history->where('call_at', '>=', $dayStart)
                    ->where('call_at', '<', $dayEnd)
                    ->where('direction', 'outgoing')
                    ->where(function ($calls) {
                        $calls->whereNull('call_type')
                            ->orWhereNotIn('call_type', ['dial', 'dialed']);
                    });
            });

        $availablePackages = static function ($packages) {
            $packages->whereNull('source_removed_at')
                ->whereNull('source_package_deleted_at');
        };

        if ($expiryFilter === 'expiring_soon') {
            return $query->whereHas(
                'packages',
                function ($packages) use ($availablePackages, $today, $expiryEnd) {
                    $availablePackages($packages);

                    $packages->where('package_status', '1')
                        ->where('start_date', '<=', $today)
                        ->whereBetween('expiry_date', [$today, $expiryEnd]);
                }
            );
        }

        if ($expiryFilter === 'expired_two_months') {
            return $query
                ->whereHas('packages', function ($packages) use ($availablePackages, $expiredCutoff) {
                    $availablePackages($packages);

                    $packages->where('expiry_date', '<=', $expiredCutoff);
                })
                ->whereDoesntHave('packages', function ($packages) use ($availablePackages, $expiredCutoff) {
                    $availablePackages($packages);

                    $packages->where(function ($dates) use ($expiredCutoff) {
                        $dates->where('expiry_date', '>', $expiredCutoff)
                            ->orWhereNull('expiry_date');
                    });
                });
        }

        return $status === 'active'
            ? $query->where('customer_status', '1')
            : $query->whereIn('customer_status', ['0', 'inactive']);
    }

private function nextMatchingLead(Request $request, ?string $expiryFilter = null)
{
    $user = $request->user();

    /*
    |--------------------------------------------------------------------------
    | Validate Status
    |--------------------------------------------------------------------------
    */

    $validated = $expiryFilter === null ? $request->validate([
        'status' => [
            'required',
            'string',
            'in:active,inactive',
        ],
    ]) : [];

    $status = $validated['status'] ?? ($expiryFilter === 'expiring_soon' ? 'active' : 'inactive');

    abort_if(
        !$user->company_id,
        403,
        'Employee company is not configured.'
    );

    /*
    |--------------------------------------------------------------------------
    | Today Date and Time
    |--------------------------------------------------------------------------
    */

    $now = now('Asia/Kolkata');
    $today = $now->toDateString();
    /*
    |--------------------------------------------------------------------------
    | Get Lead and Auto Assign
    |--------------------------------------------------------------------------
    */

    $result = DB::transaction(function () use (
        $user,
        $status,
        $today,
        $expiryFilter,
        $now
    ) {

        /*
        |--------------------------------------------------------------------------
        | Prevent simultaneous requests from the same employee
        |--------------------------------------------------------------------------
        */

        DB::table('users')
            ->where('id', $user->id)
            ->lockForUpdate()
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Base Renewal Lead Query
        |--------------------------------------------------------------------------
        */

        $query = $this->pendingRenewalQueueQuery(
            (int) $user->company_id,
            $status,
            $expiryFilter,
            $now
        );

        /*
        |--------------------------------------------------------------------------
        | First Check Employee's Already Assigned Lead
        |--------------------------------------------------------------------------
        */

        $lead = (clone $query)

            ->where('assigned_to', $user->id)

            ->orderByRaw(
                'CASE WHEN last_called_at IS NULL THEN 0 ELSE 1 END'
            )

            ->orderBy('last_called_at')

            ->orderBy('id')

            ->lockForUpdate()

            ->first();

        $newlyAssigned = false;

        /*
        |--------------------------------------------------------------------------
        | If No Assigned Lead, Get an Unassigned Lead
        |--------------------------------------------------------------------------
        */

        if (!$lead) {

            $lead = (clone $query)

                ->whereNull('assigned_to')

                ->orderByRaw(
                    'CASE WHEN last_called_at IS NULL THEN 0 ELSE 1 END'
                )

                ->orderBy('last_called_at')

                ->orderBy('id')

                ->lockForUpdate()

                ->first();

            /*
            |--------------------------------------------------------------------------
            | Auto Assign Lead to Current Employee
            |--------------------------------------------------------------------------
            */

            if ($lead) {

                $lead->update([

                    'assigned_to' => $user->id,

                    'assigned_by' => $user->id,

                    'assigned_at' => now(),

                ]);

                $newlyAssigned = true;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | No Renewal Lead Available
        |--------------------------------------------------------------------------
        */

        if (!$lead) {

            return [
                'lead' => null,
                'newly_assigned' => false,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Load Customer Packages
        |--------------------------------------------------------------------------
        */

        $lead->load([

            'packages' => function ($packages) use (
                $status,
                $today,
                $expiryFilter
            ) {

                $packages

                    ->whereNull('source_removed_at')

                    ->whereNull('source_package_deleted_at');

                /*
                |--------------------------------------------------------------------------
                | Active Customer: Only Active Packages
                |--------------------------------------------------------------------------
                */

                if ($expiryFilter === null && $status === 'active') {

                    $packages

                        ->where('package_status', '1')

                        ->whereDate(
                            'start_date',
                            '<=',
                            $today
                        )

                        ->whereDate(
                            'expiry_date',
                            '>=',
                            $today
                        );
                }

                /*
                |--------------------------------------------------------------------------
                | Inactive Customer: All Available Packages
                |--------------------------------------------------------------------------
                */

                $packages

                    ->orderByDesc('expiry_date')

                    ->orderByDesc('id');
            },

        ]);

        return [

            'lead' => $lead,

            'newly_assigned' => $newlyAssigned,

        ];

    }, 5);

    $lead = $result['lead'];

    $newlyAssigned = $result['newly_assigned'];

    /*
    |--------------------------------------------------------------------------
    | No Lead Available Response
    |--------------------------------------------------------------------------
    */

    if (!$lead) {

        return response()->json([

            'success' => true,

            'has_lead' => false,

            'newly_assigned' => false,

            'status' => $status,
            ...($expiryFilter !== null ? ['expiry_filter' => $expiryFilter] : []),

            'message' =>
                'No more '.($expiryFilter ?? $status).' renewal leads available.',

            'data' => null,

        ], 200)->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Format Packages
    |--------------------------------------------------------------------------
    */

    $packages = $lead->packages->map(
        function ($package) use ($today) {

            $startDate = $package->start_date
                ?->toDateString();

            $expiryDate = $package->expiry_date
                ?->toDateString();

            $packageStatus = match (true) {

                $expiryDate !== null
                    && $expiryDate < $today
                        => 'expired',

                (string) $package->package_status !== '1'
                        => 'inactive',

                $startDate !== null
                    && $startDate > $today
                        => 'upcoming',

                $startDate === null
                    || $expiryDate === null
                        => 'unknown',

                default => 'active',
            };

            return [

                'id' => $package->id,

                'postimage_package_id' =>
                    $package->postimage_package_id,

                'package_name' =>
                    $package->package_name,

                'package_description' =>
                    $package->package_description,

                'package_price' =>
                    $package->package_price,

                'selling_price' =>
                    $package->selling_price,

                'package_duration' =>
                    $package->package_duration,

                'start_date' => $startDate,

                'expiry_date' => $expiryDate,

                'package_status' => $packageStatus,

                'source_package_status' =>
                    $package->package_status,

                'is_active' =>
                    $packageStatus === 'active',

                'invoice_url' =>
                    $package->invoice_url,

            ];
        }
    )->values();

    /*
    |--------------------------------------------------------------------------
    | Final API Response
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'success' => true,

        'has_lead' => true,

        'newly_assigned' => $newlyAssigned,

        'status' => $status,
        ...($expiryFilter !== null ? ['expiry_filter' => $expiryFilter] : []),

        'message' => $newlyAssigned

            ? 'Renewal lead assigned successfully.'

            : 'Assigned renewal lead fetched successfully.',

        'data' => [

            'id' => $lead->id,

            'renewal_lead_id' => $lead->id,

            'lead_type' => 'renewal',

            'postimage_user_id' =>
                $lead->postimage_user_id,

            'name' => $lead->name,

            'business_name' =>
                $lead->business_name,

            'mobile' => $lead->phone,

            'phone1' => $lead->phone1,

            'change_number' =>
                $lead->change_number,

            'email' => $lead->email,

            'city' => $lead->city,

            'state' => $lead->state,

            'country' => $lead->country,

            'address' => $lead->address,

            'customer_status' => $expiryFilter === null ? $status : match ((string) $lead->customer_status) {
                '1' => 'active',
                '0', 'inactive' => 'inactive',
                default => $lead->customer_status,
            },

            'source_customer_status' =>
                $lead->customer_status,

            'is_hot' => $lead->is_hot,

            'call_status' =>
                $lead->call_status,

            'assigned_to' =>
                $lead->assigned_to,

            'assigned_by' =>
                $lead->assigned_by,

            'assigned_at' =>
                $lead->assigned_at,

            'last_called_at' =>
                $lead->last_called_at,

            'total_packages' =>
                $packages->count(),

            'active_packages' =>
                $packages->where('is_active', true)->count(),

            'packages' => $packages,

        ],

    ], 200)->header(
        'Cache-Control',
        'private, no-store'
    );
}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            // 'call_status' => 'nullable|string|max:255',
            'is_hot' => 'sometimes|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = $this->assignedLeads($request)

            ->with([
                'packages' => fn ($query) =>
                    $query->whereNull('source_removed_at')
                        ->orderByDesc('expiry_date'),
            ])

            ->withCount('callHistories');

        if (!empty($filters['search'])) {

            $search = '%' . $filters['search'] . '%';

            $query->where(function ($q) use ($search) {

                $q->where('name', 'like', $search)
                    ->orWhere('business_name', 'like', $search)
                    ->orWhere('phone', 'like', $search)
                    ->orWhere('phone1', 'like', $search)
                    ->orWhere('change_number', 'like', $search);
            });
        }

        $query->where('renewal_leads.call_status', 'pending');

        if (array_key_exists('is_hot', $filters)) {
            $query->where('is_hot', (bool) $filters['is_hot']);
        }

        $leads = $query

            ->orderByRaw(
                "CASE WHEN call_status = 'pending' THEN 0 ELSE 1 END"
            )

            ->orderBy('id')

            ->paginate($filters['per_page'] ?? 25)

            ->withQueryString();

        $leads->through(function (RenewalLead $lead) {

            return [
                'id' => $lead->id,
                'renewal_lead_id' => $lead->id,
                'lead_type' => 'renewal',
                'name' => $lead->name,
                'business_name' => $lead->business_name,
                'mobile' => $lead->phone,
                'phone1' => $lead->phone1,
                'change_number' => $lead->change_number,
                'city' => $lead->city,
                'state' => $lead->state,
                'customer_status' => $lead->customer_status,
                'call_status' => $lead->call_status,
                'is_hot' => $lead->is_hot,
                'assigned_to' => $lead->assigned_to,
                'last_called_at' => $lead->last_called_at,
                'call_histories_count' => $lead->call_histories_count,
                'packages' => $lead->packages,
            ];
        });

        return response()->json($leads);
    }

    // public function callStatus(Request $request, ?int $renewalLead = null)
    // {
    //     $user = $request->user();
    //     $companyId = (int) $user->company_id;

    //     abort_unless($user->is_active && $companyId > 0, 403);

    //     $input = $request->validate([
    //         'mobile' => ['nullable', 'string', 'max:30'],
    //         'call_status' => ['nullable', 'string', 'max:255'],
    //         'direction' => ['nullable', 'in:incoming,outgoing'],
    //         'call_type' => ['nullable', 'in:incoming,outgoing,missed,rejected,dialed,dial'],
    //         'call_duration' => ['nullable', 'integer', 'min:0'],
    //         'call_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
    //         'remarks' => ['nullable', 'string', 'max:10000'],
    //         'client_call_id' => ['required', 'uuid'],
    //         'recording' => [
    //             'nullable',
    //             'file',
    //             'mimes:mp3,wav,m4a,ogg,webm,mp4,3gp,amr',
    //             'max:20480',
    //         ],
    //     ]);

    //     $callType = $input['call_type'] ?? null;
    //     $callType = $callType === 'dial' ? 'dialed' : $callType;

    //     $typeDirection = match ($callType) {
    //         'incoming', 'missed', 'rejected' => 'incoming',
    //         'outgoing', 'dialed' => 'outgoing',
    //         default => null,
    //     };

    //     $direction = $input['direction'] ?? $typeDirection ?? 'outgoing';

    //     if ($typeDirection !== null && $typeDirection !== $direction) {
    //         throw ValidationException::withMessages([
    //             'direction' => 'Direction does not match call type.',
    //         ]);
    //     }

    //     $callType ??= $direction;
    //     $lookupByNumber = $direction === 'incoming' || $callType === 'dialed';
    //     $mobile = $this->normalize($input['mobile'] ?? null);
    //     $status = strtolower(trim($input['call_status'] ?? ''));
    //     $missedOrRejected = in_array($callType, ['missed', 'rejected'], true);

    //     if ($lookupByNumber && $mobile === '') {
    //         throw ValidationException::withMessages([
    //             'mobile' => 'A valid mobile number is required for dialed and incoming calls.',
    //         ]);
    //     }

    //     if (!$lookupByNumber && ($renewalLead === null || $status === '')) {
    //         throw ValidationException::withMessages([
    //             'call_status' => 'Use the lead ID URL and send call_status for CRM call feedback.',
    //         ]);
    //     }

    //     $status = $missedOrRejected ? $callType : ($status ?: $callType);

    //     $callAt = isset($input['call_at'])
    //         ? Carbon::createFromFormat('Y-m-d H:i:s', $input['call_at'], 'Asia/Kolkata')
    //             ->setTimezone(config('app.timezone'))
    //         : null;

    //     if ($callAt && $callAt->greaterThan(now()->addMinutes(5))) {
    //         throw ValidationException::withMessages([
    //             'call_at' => 'Call time cannot be in the future.',
    //         ]);
    //     }

    //     $recordingPath = null;

    //     try {
    //         $result = DB::transaction(function () use (
    //             $request,
    //             $user,
    //             $companyId,
    //             $input,
    //             $renewalLead,
    //             $lookupByNumber,
    //             $mobile,
    //             $status,
    //             $direction,
    //             $callType,
    //             $callAt,
    //             $missedOrRejected,
    //             &$recordingPath
    //         ) {
    //             // Use the same per-employee lock as the renewal dialer queue.
    //             DB::table('users')
    //                 ->where('id', $user->id)
    //                 ->lockForUpdate()
    //                 ->first();

    //             $existing = RenewalCallHistory::query()
    //                 ->where('company_id', $companyId)
    //                 ->where('user_id', $user->id)
    //                 ->where('client_call_id', $input['client_call_id'])
    //                 ->first();

    //             if ($lookupByNumber && $existing) {
    //                 if (
    //                     $this->normalize($existing->mobile) !== $mobile
    //                     || $existing->direction !== $direction
    //                 ) {
    //                     throw ValidationException::withMessages([
    //                         'client_call_id' => 'This call ID is already used for another call.',
    //                     ]);
    //                 }

    //                 return ['history' => $existing, 'duplicate' => true];
    //             }

    //             if ($lookupByNumber) {
    //                 $lead = $this->findRenewalLeadByMobile(
    //                     $companyId,
    //                     (int) $user->id,
    //                     $mobile,
    //                     $renewalLead
    //                 );

    //                 if (!$lead) {
    //                     return null;
    //                 }
    //             } else {
    //                 $lead = $this->assignedLeads($request)
    //                     ->lockForUpdate()
    //                     ->findOrFail($renewalLead);

    //                 $mobile = $this->normalize($input['mobile'] ?? $lead->phone);

    //                 $allowedNumbers = [
    //                     $this->normalize($lead->phone),
    //                     $this->normalize($lead->phone1),
    //                     $this->normalize($lead->change_number),
    //                 ];

    //                 if ($mobile === '' || !in_array($mobile, $allowedNumbers, true)) {
    //                     throw ValidationException::withMessages([
    //                         'mobile' => 'Mobile number does not match renewal lead.',
    //                     ]);
    //                 }
    //             }

    //             if ($existing) {
    //                 if (
    //                     (int) $existing->renewal_lead_id !== (int) $lead->id
    //                     || $this->normalize($existing->mobile) !== $mobile
    //                     || $existing->direction !== $direction
    //                 ) {
    //                     throw ValidationException::withMessages([
    //                         'client_call_id' => 'This call ID is already used for another call.',
    //                     ]);
    //                 }

    //                 if (!in_array($existing->call_type, ['dial', 'dialed'], true)) {
    //                     return ['history' => $existing, 'duplicate' => true];
    //                 }
    //             }

    //             if (!$existing?->recording && $request->hasFile('recording')) {
    //                 $stored = $request->file('recording')
    //                     ->store('renewal_call_recordings', 'local');

    //                 if (!$stored) {
    //                     throw new \RuntimeException('Recording upload failed.');
    //                 }

    //                 $recordingPath = $stored;
    //             }

    //             $effectiveCallAt = $callAt ?? $existing?->call_at ?? now();
    //             $history = $existing ?? new RenewalCallHistory();

    //             $history->fill([
    //                 'company_id' => $companyId,
    //                 'renewal_lead_id' => $lead->id,
    //                 'user_id' => $user->id,
    //                 'mobile' => $mobile,
    //                 'call_status' => $status,
    //                 'direction' => $direction,
    //                 'call_type' => $callType,
    //                 'call_duration' => $missedOrRejected
    //                     ? 0
    //                     : (int) ($input['call_duration'] ?? $existing?->call_duration ?? 0),
    //                 'call_at' => $effectiveCallAt,
    //                 'recording' => $existing?->recording ?? $recordingPath,
    //                 'remarks' => $input['remarks'] ?? $existing?->remarks,
    //                 'client_call_id' => $input['client_call_id'],
    //             ])->save();

    //             if (
    //                 !$lookupByNumber
    //                 && (!$lead->last_called_at
    //                     || $effectiveCallAt->greaterThanOrEqualTo($lead->last_called_at))
    //             ) {
    //                 $lead->update([
    //                     'call_status' => $status,
    //                     'last_called_at' => $effectiveCallAt,
    //                 ]);
    //             }

    //             return ['history' => $history, 'duplicate' => false];
    //         });
    //     } catch (\Throwable $exception) {
    //         if ($recordingPath) {
    //             Storage::disk('local')->delete($recordingPath);
    //         }

    //         throw $exception;
    //     }

    //     if ($result === null) {
    //         return response()->json([
    //             'success' => true,
    //             'saved' => false,
    //             'duplicate' => false,
    //             'reason' => 'renewal_lead_not_found',
    //             'message' => 'Number was not found in renewal leads.',
    //             'data' => null,
    //         ]);
    //     }

    //     $history = $result['history'];
    //     $history->setRelation('user', $user);

    //     $data = $this->historyData($history);
    //     unset($data['employee']);

    //     $data['call_at'] = $history->call_at?->copy()
    //         ->setTimezone('Asia/Kolkata')
    //         ->format('Y-m-d H:i:s');

    //     return response()->json([
    //         'success' => true,
    //         'saved' => true,
    //         'duplicate' => $result['duplicate'],
    //         'message' => $result['duplicate']
    //             ? 'Renewal call already saved.'
    //             : 'Renewal call history saved successfully.',
    //         'data' => $data,
    //     ]);
    // }



    public function callStatus(Request $request, ?int $renewalLead = null)
{
    $user = $request->user();
    $companyId = (int) $user->company_id;

    abort_unless($user->is_active && $companyId > 0, 403);

    $input = $request->validate([
        'mobile' => ['nullable', 'string', 'max:30'],
        'call_status' => ['nullable', 'string', 'max:255'],
        'direction' => ['nullable', 'in:incoming,outgoing'],
        'call_type' => ['nullable', 'in:incoming,outgoing,missed,rejected,dialed,dial'],
        'call_duration' => ['nullable', 'integer', 'min:0'],
        'call_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
        'remarks' => ['nullable', 'string', 'max:10000'],
        'client_call_id' => ['required', 'uuid'],
        'save_unmatched' => ['sometimes', 'boolean'],
        'recording' => [
            'nullable',
            'file',
            'mimes:mp3,wav,m4a,ogg,webm,mp4,3gp,amr',
            'max:20480',
        ],
    ]);

    $callType = $input['call_type'] ?? null;
    $callType = $callType === 'dial' ? 'dialed' : $callType;

    $typeDirection = match ($callType) {
        'incoming', 'missed', 'rejected' => 'incoming',
        'outgoing', 'dialed' => 'outgoing',
        default => null,
    };

    $direction = $input['direction'] ?? $typeDirection ?? 'outgoing';

    if ($typeDirection !== null && $typeDirection !== $direction) {
        throw ValidationException::withMessages([
            'direction' => 'Direction does not match call type.',
        ]);
    }

    $callType ??= $direction;
    $lookupByNumber = $direction === 'incoming' || $callType === 'dialed';
    $mobile = $this->normalize($input['mobile'] ?? null);
    $status = strtolower(trim($input['call_status'] ?? ''));
    $missedOrRejected = in_array($callType, ['missed', 'rejected'], true);

    if ($lookupByNumber && $mobile === '') {
        throw ValidationException::withMessages([
            'mobile' => 'A valid mobile number is required for dialed and incoming calls.',
        ]);
    }

    if (!$lookupByNumber && ($renewalLead === null || $status === '')) {
        throw ValidationException::withMessages([
            'call_status' => 'Use the lead ID URL and send call_status for CRM call feedback.',
        ]);
    }

    $status = $missedOrRejected ? $callType : ($status ?: $callType);

    $callAt = isset($input['call_at'])
        ? Carbon::createFromFormat('Y-m-d H:i:s', $input['call_at'], 'Asia/Kolkata')
            ->setTimezone(config('app.timezone'))
        : null;

    if ($callAt && $callAt->greaterThan(now()->addMinutes(5))) {
        throw ValidationException::withMessages([
            'call_at' => 'Call time cannot be in the future.',
        ]);
    }

    $recordingPath = null;

    try {
        $result = DB::transaction(function () use (
            $request,
            $user,
            $companyId,
            $input,
            $renewalLead,
            $lookupByNumber,
            $mobile,
            $status,
            $direction,
            $callType,
            $callAt,
            $missedOrRejected,
            &$recordingPath
        ) {
            // Serialize call submissions from the same employee.
            DB::table('users')
                ->where('id', $user->id)
                ->lockForUpdate()
                ->first();

            $existing = RenewalCallHistory::query()
                ->where('company_id', $companyId)
                ->where('user_id', $user->id)
                ->where('client_call_id', $input['client_call_id'])
                ->first();

            if ($lookupByNumber && $existing) {
                if (
                    $this->normalize($existing->mobile) !== $mobile
                    || $existing->direction !== $direction
                ) {
                    throw ValidationException::withMessages([
                        'client_call_id' => 'This call ID is already used for another call.',
                    ]);
                }

                return ['history' => $existing, 'duplicate' => true];
            }

            if ($lookupByNumber) {
                $lead = $this->findRenewalLeadByMobile(
                    $companyId,
                    (int) $user->id,
                    $mobile,
                    $renewalLead
                );

                if (!$lead && empty($input['save_unmatched'])) {
                    return null;
                }
            } else {
                $lead = $this->assignedLeads($request)
                    ->lockForUpdate()
                    ->findOrFail($renewalLead);

                $mobile = $this->normalize($input['mobile'] ?? $lead->phone);

                $allowedNumbers = [
                    $this->normalize($lead->phone),
                    $this->normalize($lead->phone1),
                    $this->normalize($lead->change_number),
                ];

                if ($mobile === '' || !in_array($mobile, $allowedNumbers, true)) {
                    throw ValidationException::withMessages([
                        'mobile' => 'Mobile number does not match renewal lead.',
                    ]);
                }
            }

            if ($existing) {
                if (
                    ($existing->renewal_lead_id !== null
                        && (int) $existing->renewal_lead_id !== (int) $lead->id)
                    || $this->normalize($existing->mobile) !== $mobile
                    || $existing->direction !== $direction
                ) {
                    throw ValidationException::withMessages([
                        'client_call_id' => 'This call ID is already used for another call.',
                    ]);
                }

                if (!in_array($existing->call_type, ['dial', 'dialed'], true)) {
                    return ['history' => $existing, 'duplicate' => true];
                }
            }

            if (!$existing?->recording && $request->hasFile('recording')) {
                $stored = $request->file('recording')
                    ->store('renewal_call_recordings', 'local');

                if (!$stored) {
                    throw new \RuntimeException('Recording upload failed.');
                }

                $recordingPath = $stored;
            }

            $effectiveCallAt = $callAt ?? $existing?->call_at ?? now();
            $history = $existing ?? new RenewalCallHistory();

            $history->fill([
                'company_id' => $companyId,
                'renewal_lead_id' => $lead?->id,
                'user_id' => $user->id,
                'mobile' => $mobile,
                'call_status' => $status,
                'direction' => $direction,
                'call_type' => $callType,
                'call_duration' => $missedOrRejected
                    ? 0
                    : (int) ($input['call_duration'] ?? $existing?->call_duration ?? 0),
                'call_at' => $effectiveCallAt,
                'recording' => $existing?->recording ?? $recordingPath,
                'remarks' => $input['remarks'] ?? $existing?->remarks,
                'client_call_id' => $input['client_call_id'],
            ])->save();

            if (
                !$lookupByNumber
                && (!$lead->last_called_at
                    || $effectiveCallAt->greaterThanOrEqualTo($lead->last_called_at))
            ) {
                $lead->update([
                    'call_status' => $status,
                    'last_called_at' => $effectiveCallAt,
                ]);
            }

            return ['history' => $history, 'duplicate' => false];
        });
    } catch (\Throwable $exception) {
        if ($recordingPath) {
            Storage::disk('local')->delete($recordingPath);
        }

        throw $exception;
    }

    if ($result === null) {
        return response()->json([
            'success' => true,
            'saved' => false,
            'duplicate' => false,
            'reason' => 'renewal_lead_not_found',
            'message' => 'Number was not found in renewal leads.',
            'data' => null,
        ]);
    }

    $history = $result['history'];
    $history->setRelation('user', $user);

    $data = $this->historyData($history);
    unset($data['employee']);

    $data['call_at'] = $history->call_at?->copy()
        ->setTimezone('Asia/Kolkata')
        ->format('Y-m-d H:i:s');

    return response()->json([
        'success' => true,
        'saved' => true,
        'matched' => $history->renewal_lead_id !== null,
        'duplicate' => $result['duplicate'],
        'message' => $result['duplicate']
            ? 'Renewal call already saved.'
            : 'Renewal call history saved successfully.',
        'data' => $data,
    ]);
}
private function findRenewalLeadByMobile(
    int $companyId,
    int $userId,
    string $mobile,
    ?int $requestedLeadId
): ?RenewalLead {
    $variants = [$mobile, '91' . $mobile, '0' . $mobile];
    $separators = ['+', ' ', '-', '(', ')', '.', "\t", "\r", "\n"];

    return RenewalLead::query()
        ->where('company_id', $companyId)
        ->whereNull('source_archived_at')
        ->where(function ($numbers) use ($variants, $separators) {
            foreach (['phone', 'phone1', 'change_number'] as $column) {
                $expression = $column;

                foreach ($separators as $separator) {
                    $expression = "REPLACE({$expression}, ?, '')";
                }

                $numbers->orWhereRaw(
                    "{$expression} IN (?, ?, ?)",
                    [...$separators, ...$variants]
                );
            }
        })
        ->orderByRaw(
            'CASE WHEN assigned_to = ? THEN 0 WHEN assigned_to IS NULL THEN 1 ELSE 2 END',
            [$userId]
        )
        ->orderByRaw(
            'CASE WHEN id = ? THEN 0 ELSE 1 END',
            [$requestedLeadId]
        )
        ->orderBy('id')
        ->lockForUpdate()
        ->first();
}


    public function updateHot(Request $request, int $renewalLead)
    {
        abort_unless($request->user()->is_active, 403);

        $validated = $request->validate([
            'is_hot' => 'required|boolean',
        ]);

        $isHot = (bool) $validated['is_hot'];

        DB::transaction(function () use ($request, $renewalLead, $isHot): void {
            $lead = $this->assignedLeads($request)
                ->lockForUpdate()
                ->findOrFail($renewalLead);

            $lead->is_hot = $isHot;
            $lead->save();
        }, 5);

        return response()->json([
            'success' => true,
            'data' => [
                'renewal_lead_id' => $renewalLead,
                'is_hot' => $isHot,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, int $renewalLead)
    {
        $lead = $this->assignedLeads($request)
            ->with(RenewalLeadHistoryData::relations())
            ->findOrFail($renewalLead);

        $histories = $lead->callHistories()
            ->where('company_id', $lead->company_id)
            ->with('user:id,name')
            ->orderByDesc('call_at')
            ->orderByDesc('id')
            ->paginate(50);

        $histories->through(
            fn (RenewalCallHistory $call) => $this->historyData($call)
        );

        return response()->json([
            ...$histories->toArray(),
            'is_hot' => $lead->is_hot,
            'renewal_lead' => RenewalLeadHistoryData::from($lead),
        ])->header('Cache-Control', 'private, no-store');
    }

    // public function recording(
    //     Request $request,
    //     int $renewalLead,
    //     int $history
    // ) {
    //     $lead = $this->assignedLeads($request)
    //         ->findOrFail($renewalLead);

    //     $call = $lead->callHistories()

    //         ->where('company_id', $lead->company_id)

    //         ->findOrFail($history);

    //     $path = (string) $call->recording;

    //     abort_unless(
    //         str_starts_with($path, 'renewal_call_recordings/')

    //         && !str_contains($path, '..')

    //         && !str_contains($path, '\\'),

    //         404
    //     );

    //     $disk = Storage::disk('local');

    //     abort_unless($disk->exists($path), 404);

    //     $mime = match (
    //         strtolower(pathinfo($path, PATHINFO_EXTENSION))
    //     ) {
    //         'mp3' => 'audio/mpeg',
    //         'm4a' => 'audio/mp4',
    //         'mp4' => 'audio/mp4',
    //         'wav' => 'audio/wav',
    //         'ogg' => 'audio/ogg',
    //         'webm' => 'audio/webm',
    //         '3gp' => 'audio/3gpp',
    //         'amr' => 'audio/amr',
    //         default => 'application/octet-stream',
    //     };

    //     return response()->file($disk->path($path), [
    //         'Content-Type' => $mime,

    //         'Cache-Control' => 'private, no-store',

    //         'X-Content-Type-Options' => 'nosniff',
    //     ]);
    // }

public function recording(Request $request, int $renewalLead, int $history)
{
    $user = $request->user();

    $call = RenewalCallHistory::query()
        ->where('company_id', $user->company_id)
        ->where('renewal_lead_id', $renewalLead)
        ->whereHas('renewalLead', fn ($lead) => $lead
            ->where('company_id', $user->company_id)
            ->whereNull('source_archived_at'))
        ->where(function ($calls) use ($user) {
            $calls->where('user_id', $user->id)
                ->orWhereHas(
                    'renewalLead',
                    fn ($lead) => $lead->where('assigned_to', $user->id)
                );
        })
        ->findOrFail($history);

    $path = (string) $call->recording;

    abort_unless(
        str_starts_with($path, 'renewal_call_recordings/')
        && !str_contains($path, '..')
        && !str_contains($path, '\\'),
        404
    );

    $disk = Storage::disk('local');

    abort_unless($disk->exists($path), 404);

    $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'webm' => 'audio/webm',
        '3gp' => 'audio/3gpp',
        default => 'application/octet-stream',
    };

    return response()->file($disk->path($path), [
        'Content-Type' => $mime,
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
    ]);
}

    private function assignedLeads(Request $request)
    {
        $user = $request->user();

        return RenewalLead::query()

            ->where('company_id', $user->company_id)

            ->where('assigned_to', $user->id)

            ->whereNull('source_archived_at');
    }

    // private function historyData(
    //     RenewalCallHistory $call
    // ): array
    // {
    //     return [
    //         'id' => $call->id,

    //         'renewal_lead_id' => $call->renewal_lead_id,

    //         'lead_type' => 'renewal',

    //         'employee' => $call->user?->name,

    //         'mobile' => $call->mobile,

    //         'call_status' => $call->call_status,

    //         'direction' => $call->direction,

    //         'call_type' => $call->call_type,

    //         'call_duration' => $call->call_duration,

    //         'call_at' => $call->call_at?->format('Y-m-d H:i:s'),

    //         'remarks' => $call->remarks,

    //         'client_call_id' => $call->client_call_id,

    //         'recording_url' => $call->recording

    //             ? route('api.renewal-leads.recording', [
    //                 'renewalLead' => $call->renewal_lead_id,
    //                 'history' => $call->id,
    //             ])

    //             : null,
    //     ];
    // }

    private function historyData(RenewalCallHistory $call): array
{
    return [
        'id' => $call->id,
        'renewal_lead_id' => $call->renewal_lead_id,
        'lead_type' => 'renewal',
        'employee' => $call->user?->name,
        'mobile' => $call->mobile,
        'call_status' => $call->call_status,
        'direction' => $call->direction,
        'call_type' => $call->call_type,
        'call_duration' => $call->call_duration,
        'call_at' => $call->call_at?->format('Y-m-d H:i:s'),
        'remarks' => $call->remarks,
        'client_call_id' => $call->client_call_id,
        'recording_url' => $call->recording
            ? ($call->renewal_lead_id === null
                ? route('api.renewal-call-history.recording', [
                    'history' => $call->id,
                ])
                : route('api.renewal-leads.recording', [
                    'renewalLead' => $call->renewal_lead_id,
                    'history' => $call->id,
                ]))
            : null,
    ];
}

    private function normalize($number): string
    {
        $digits = preg_replace(
            '/[^0-9]/',
            '',
            (string) $number
        );

        if (
            strlen($digits) === 12
            && str_starts_with($digits, '91')
        ) {

            $digits = substr($digits, 2);

        } elseif (
            strlen($digits) === 11
            && str_starts_with($digits, '0')
        ) {

            $digits = substr($digits, 1);
        }

        return preg_match(
            '/^[6-9][0-9]{9}$/',
            $digits
        )

            ? $digits

            : '';
    }
}