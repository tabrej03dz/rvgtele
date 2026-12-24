<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CallHistory;
use App\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GetMoreLeadsController extends Controller
{
    private const BATCH_SIZE = 15;

    /*
    |--------------------------------------------------------------------------
    | COMPANY / USER CHECK
    |--------------------------------------------------------------------------
    */

    private function companyId(Request $request): int
    {
        $user = $request->user();

        abort_unless($user, 401, 'Unauthenticated.');

        abort_unless(
            (bool) $user->is_active,
            403,
            'Your account is inactive.'
        );

        $companyId = (int) $user->company_id;

        abort_if(
            $companyId <= 0,
            403,
            'Company not assigned.'
        );

        return $companyId;
    }

    /*
    |--------------------------------------------------------------------------
    | AVAILABLE LEADS
    |--------------------------------------------------------------------------
    |
    | Only leads:
    | - from logged-in user's company
    | - not assigned to anyone
    | - pending
    | - with mobile, state and city
    | - not marked do-not-call
    |--------------------------------------------------------------------------
    */

    // private function availableLeads(int $companyId)
    // {
    //     return Lead::query()
    //         ->where('company_id', $companyId)
    //         ->whereNull('assigned_to')
    //         ->whereRaw(
    //             "LOWER(TRIM(COALESCE(call_status, ''))) = ?",
    //             ['pending']
    //         )
    //         ->where(function ($query) {
    //             $query->where('do_not_call', false)
    //                 ->orWhereNull('do_not_call');
    //         })
    //         ->whereRaw(
    //             "TRIM(COALESCE(mobile, '')) <> ''"
    //         )
    //         ->whereRaw(
    //             "TRIM(COALESCE(state, '')) <> ''"
    //         )
    //         ->whereRaw(
    //             "TRIM(COALESCE(city, '')) <> ''"
    //         );
    // }

    private function availableLeads(int $companyId)
    {
        return Lead::query()
            ->withoutSale()
            ->where('leads.company_id', $companyId)
            ->whereNull('leads.assigned_to')
            ->whereNull('leads.deleted_at')
            ->whereRaw(
                "LOWER(TRIM(COALESCE(leads.call_status, ''))) = ?",
                ['pending']
            )
            ->where(function ($query) {
                $query->where('leads.do_not_call', false)
                    ->orWhereNull('leads.do_not_call');
            })
            ->whereRaw("TRIM(COALESCE(leads.mobile, '')) <> ''");
    }
    /*
    |--------------------------------------------------------------------------
    | GET STATES
    | GET /api/get-more-leads/states
    |--------------------------------------------------------------------------
    */

    // public function states(Request $request)
    // {
    //     $companyId = $this->companyId($request);
    //     $userId = (int) $request->user()->id;

    //     $available = $this->availableLeads($companyId)
    //         ->selectRaw('TRIM(state) AS state_name')
    //         ->distinct()
    //         ->pluck('state_name');

    //     /*
    //      | Include states where user already has
    //      | an existing batch.
    //      */

    //     $previous = DB::table('get_more_lead_batches')
    //         ->where('company_id', $companyId)
    //         ->where('user_id', $userId)
    //         ->pluck('state');

    //     $states = $available
    //         ->merge($previous)
    //         ->filter(fn ($v) => trim((string) $v) !== '')
    //         ->unique(
    //             fn ($v) => mb_strtolower(trim($v))
    //         )
    //         ->sort()
    //         ->values();

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'States fetched successfully.',
    //         'data' => $states,
    //     ]);
    // }


    public function states(Request $request)
    {
        $companyId = $this->companyId($request);

        $states = $this->availableLeads($companyId)

            // Only non-empty states
            ->whereRaw(
                "TRIM(COALESCE(leads.state, '')) <> ''"
            )

            // Get unique state names
            ->selectRaw('TRIM(leads.state) AS state_name')
            ->distinct()
            ->pluck('state_name')

            // Remove duplicate state names
            ->unique(fn ($v) => mb_strtolower(trim($v)))

            // Sort alphabetically
            ->sort()
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'States fetched successfully.',
            'data' => $states,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GET MORE LEADS
    | POST /api/get-more-leads
    | Body: {"state":"Bihar"}
    |--------------------------------------------------------------------------
    */

    // public function store(Request $request)
    // {
    //     $input = $request->validate([
    //         'state' => [
    //             'required',
    //             'string',
    //             'max:120',
    //         ],
    //     ]);

    //     $state = trim($input['state']);

    //     if ($state === '') {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Please select a state.',
    //         ], 422);
    //     }

    //     $companyId = $this->companyId($request);
    //     $userId = (int) $request->user()->id;

    //     return DB::transaction(function () use (
    //         $companyId,
    //         $userId,
    //         $state
    //     ) {

    //         /*
    //          | One assignment operation at a time
    //          | for this company.
    //          */

    //         DB::table('companies')
    //             ->where('id', $companyId)
    //             ->lockForUpdate()
    //             ->firstOrFail();

    //         /*
    //          | Existing active batch from ANY state
    //          | must be completed before a new batch.
    //          */

    //         $activeBatches = DB::table(
    //             'get_more_lead_batches'
    //         )
    //             ->where('company_id', $companyId)
    //             ->where('user_id', $userId)
    //             ->whereNull('history_end_id')
    //             ->orderBy('id')
    //             ->get();

    //         foreach ($activeBatches as $activeBatch) {

    //             $remaining = $this->pendingBatchLeads(
    //                 $activeBatch,
    //                 $companyId,
    //                 $userId
    //             );

    //             if ($remaining->isNotEmpty()) {
    //                 return $this->batchResponse(
    //                     'in_progress',
    //                     $activeBatch->id,
    //                     $remaining,
    //                     'Complete previous batch calls first.'
    //                 );
    //             }

    //             /*
    //              | Close completed batch and freeze
    //              | its history boundary.
    //              */

    //             $historyEndId = max(
    //                 (int) $activeBatch->history_start_id,
    //                 (int) (
    //                     $this->batchHistory($activeBatch)
    //                         ->max('id') ?? 0
    //                 )
    //             );

    //             DB::table('get_more_lead_batches')
    //                 ->where('id', $activeBatch->id)
    //                 ->whereNull('history_end_id')
    //                 ->update([
    //                     'history_end_id' => $historyEndId,
    //                     'updated_at' => now(),
    //                 ]);
    //         }

    //         /*
    //          | Latest batch for the selected state.
    //          */

    //         $previous = DB::table(
    //             'get_more_lead_batches'
    //         )
    //             ->where('company_id', $companyId)
    //             ->where('user_id', $userId)
    //             ->whereRaw(
    //                 'LOWER(TRIM(state)) = ?',
    //                 [mb_strtolower($state)]
    //             )
    //             ->orderByDesc('id')
    //             ->first();

    //         /*
    //          | Base pool for this state.
    //          */

    //         $pool = $this->availableLeads($companyId)
    //             ->whereRaw(
    //                 'LOWER(TRIM(state)) = ?',
    //                 [mb_strtolower($state)]
    //             );

    //         /*
    //          | First batch: all cities allowed.
    //          |
    //          | Next batch: only cities where
    //          | demo_sent occurred in the previous
    //          | completed batch.
    //          */

    //         if ($previous) {

    //             $demoCities = $this->demoCities(
    //                 $previous
    //             );

    //             if ($demoCities->isEmpty()) {

    //                 return $this->batchResponse(
    //                     'no_demo_city',
    //                     $previous->id,
    //                     collect(),
    //                     'No demo-sent city found in previous batch.'
    //                 );
    //             }

    //             $pool->whereIn(
    //                 DB::raw('LOWER(TRIM(city))'),
    //                 $demoCities->all()
    //             );
    //         }

    //         /*
    //          | Select up to 15 leads.
    //          | Prefer different cities.
    //          */

    //         $selected = $this->pickLeads($pool);

    //         if ($selected->isEmpty()) {

    //             return $this->batchResponse(
    //                 'no_stock',
    //                 $previous?->id,
    //                 collect(),
    //                 'No eligible unassigned leads available.'
    //             );
    //         }

    //         /*
    //          | The history boundary is the user's
    //          | latest history ID before this batch.
    //          */

    //         $historyStartId = (int) (
    //             CallHistory::query()
    //                 ->where('user_id', $userId)
    //                 ->max('id') ?? 0
    //         );

    //         $now = now();

    //         /*
    //          | Create batch.
    //          */

    //         $batchId = DB::table(
    //             'get_more_lead_batches'
    //         )->insertGetId([
    //             'company_id' => $companyId,
    //             'user_id' => $userId,
    //             'state' => $state,
    //             'history_start_id' => $historyStartId,
    //             'history_end_id' => null,
    //             'created_at' => $now,
    //             'updated_at' => $now,
    //         ]);

    //         /*
    //          | Assign leads to current user.
    //          |
    //          | All updates happen inside this
    //          | transaction under company lock.
    //          */

    //         $assigned = collect();

    //         foreach ($selected as $lead) {

    //             $updated = DB::table('leads')
    //                 ->where('id', $lead->id)
    //                 ->where('company_id', $companyId)
    //                 ->whereNull('assigned_to')
    //                 ->whereNull('deleted_at')
    //                 ->where('call_status', 'pending')
    //                 ->update([
    //                     'assigned_to' => $userId,
    //                     'updated_at' => $now,
    //                 ]);

    //             if ($updated !== 1) {
    //                 continue;
    //             }

    //             DB::table(
    //                 'get_more_lead_items'
    //             )->insert([
    //                 'batch_id' => $batchId,
    //                 'lead_id' => $lead->id,
    //                 'city' => mb_strtolower(
    //                     trim((string) $lead->city)
    //                 ),
    //             ]);

    //             DB::table(
    //                 'lead_assignments'
    //             )->insert([
    //                 'company_id' => $companyId,
    //                 'lead_id' => $lead->id,
    //                 'previous_user_id' => null,
    //                 'new_user_id' => $userId,
    //                 'assigned_by' => $userId,
    //                 'reason' => 'Get More Leads',
    //                 'assigned_at' => $now,
    //                 'created_at' => $now,
    //                 'updated_at' => $now,
    //             ]);

    //             $lead->assigned_to = $userId;

    //             $assigned->push($lead);
    //         }

    //         if ($assigned->isEmpty()) {

    //             DB::table('get_more_lead_batches')
    //                 ->where('id', $batchId)
    //                 ->delete();

    //             return $this->batchResponse(
    //                 'no_stock',
    //                 $previous?->id,
    //                 collect(),
    //                 'Leads were not available for assignment.'
    //             );
    //         }

    //         return $this->batchResponse(
    //             'assigned',
    //             $batchId,
    //             $assigned,
    //             'Leads assigned successfully.'
    //         );

    //     }, 3);
    // }


    // public function store(Request $request)
    // {
    //     $input = $request->validate([
    //         'state' => ['required', 'string', 'max:120'],
    //     ]);

    //     $state = trim($input['state']);

    //     if ($state === '') {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Please select a state.',
    //         ], 422);
    //     }

    //     $companyId = $this->companyId($request);
    //     $userId = (int) $request->user()->id;
    //     $stateKey = mb_strtolower($state);

    //     return DB::transaction(function () use ($companyId, $userId, $state, $stateKey) {
    //         DB::table('companies')
    //             ->where('id', $companyId)
    //             ->lockForUpdate()
    //             ->firstOrFail();

    //         $previous = DB::table('get_more_lead_batches')
    //             ->where('company_id', $companyId)
    //             ->where('user_id', $userId)
    //             ->whereRaw('LOWER(TRIM(state)) = ?', [$stateKey])
    //             ->orderByDesc('id')
    //             ->first();

    //         $pool = $this->availableLeads($companyId)
    //             ->whereRaw('LOWER(TRIM(state)) = ?', [$stateKey]);

    //         if ($previous) {
    //             $demoCities = $this->demoCities($previous);

    //             if ($demoCities->isEmpty()) {
    //                 return $this->batchResponse(
    //                     'no_demo_city',
    //                     $previous->id,
    //                     collect(),
    //                     'No demo-sent city found in previous batch.'
    //                 );
    //             }

    //             $pool->whereIn(
    //                 DB::raw('LOWER(TRIM(city))'),
    //                 $demoCities->all()
    //             );
    //         }

    //         // Lock fresh leads before releasing the user's current assignments.
    //         $selected = $this->pickLeads($pool);

    //         if ($selected->isEmpty()) {
    //             return $this->batchResponse(
    //                 'no_stock',
    //                 $previous?->id,
    //                 collect(),
    //                 'No eligible unassigned leads available.'
    //             );
    //         }

    //         $now = now();
    //         $pendingStatus = "LOWER(TRIM(COALESCE(call_status, ''))) = ?";

    //         DB::table('leads')
    //             ->where('company_id', $companyId)
    //             ->where('assigned_to', $userId)
    //             ->whereNull('deleted_at')
    //             ->whereRaw($pendingStatus, ['pending'])
    //             ->update([
    //                 'assigned_to' => null,
    //                 'updated_at' => $now,
    //             ]);

    //         $activeBatches = DB::table('get_more_lead_batches')
    //             ->where('company_id', $companyId)
    //             ->where('user_id', $userId)
    //             ->whereNull('history_end_id')
    //             ->orderBy('id')
    //             ->get();

    //         foreach ($activeBatches as $activeBatch) {
    //             $historyEndId = max(
    //                 (int) $activeBatch->history_start_id,
    //                 (int) ($this->batchHistory($activeBatch)->max('id') ?? 0)
    //             );

    //             DB::table('get_more_lead_batches')
    //                 ->where('id', $activeBatch->id)
    //                 ->whereNull('history_end_id')
    //                 ->update([
    //                     'history_end_id' => $historyEndId,
    //                     'updated_at' => $now,
    //                 ]);
    //         }

    //         $historyStartId = (int) (
    //             CallHistory::query()
    //                 ->where('user_id', $userId)
    //                 ->max('id') ?? 0
    //         );

    //         $batchId = DB::table('get_more_lead_batches')->insertGetId([
    //             'company_id' => $companyId,
    //             'user_id' => $userId,
    //             'state' => $state,
    //             'history_start_id' => $historyStartId,
    //             'history_end_id' => null,
    //             'created_at' => $now,
    //             'updated_at' => $now,
    //         ]);

    //         $updated = DB::table('leads')
    //             ->where('company_id', $companyId)
    //             ->whereIn('id', $selected->pluck('id')->all())
    //             ->whereNull('assigned_to')
    //             ->whereNull('deleted_at')
    //             ->whereRaw($pendingStatus, ['pending'])
    //             ->update([
    //                 'assigned_to' => $userId,
    //                 'updated_at' => $now,
    //             ]);

    //         if ($updated !== $selected->count()) {
    //             throw new \RuntimeException(
    //                 'Could not assign all selected leads.'
    //             );
    //         }

    //         foreach ($selected as $lead) {
    //             DB::table('get_more_lead_items')->insert([
    //                 'batch_id' => $batchId,
    //                 'lead_id' => $lead->id,
    //                 'city' => mb_strtolower(trim((string) $lead->city)),
    //             ]);

    //             DB::table('lead_assignments')->insert([
    //                 'company_id' => $companyId,
    //                 'lead_id' => $lead->id,
    //                 'previous_user_id' => null,
    //                 'new_user_id' => $userId,
    //                 'assigned_by' => $userId,
    //                 'reason' => 'Get More Leads',
    //                 'assigned_at' => $now,
    //                 'created_at' => $now,
    //                 'updated_at' => $now,
    //             ]);

    //             $lead->assigned_to = $userId;
    //         }

    //         return $this->batchResponse(
    //             'assigned',
    //             $batchId,
    //             $selected,
    //             'Leads assigned successfully.'
    //         );
    //     }, 3);
    // }


//     public function store(Request $request)
// {
//     $input = $request->validate([
//         'state' => ['nullable', 'string', 'max:120'],
//         'category' => ['nullable', 'string', 'max:120'],
//     ]);

//     // State and category both optional
//     $state = trim((string) ($input['state'] ?? ''));
//     $category = trim((string) ($input['category'] ?? ''));

//     $state = $state !== '' ? $state : null;
//     $category = $category !== '' ? $category : null;

//     $companyId = $this->companyId($request);
//     $userId = (int) $request->user()->id;

//     $stateKey = $state !== null
//         ? mb_strtolower($state)
//         : null;

//     $categoryKey = $category !== null
//         ? mb_strtolower($category)
//         : null;

//     return DB::transaction(function () use (
//         $companyId,
//         $userId,
//         $state,
//         $stateKey,
//         $category,
//         $categoryKey
//     ) {

//         // Lock company to prevent duplicate assignments
//         DB::table('companies')
//             ->where('id', $companyId)
//             ->lockForUpdate()
//             ->firstOrFail();

//         /*
//         |--------------------------------------------------------------------------
//         | Find previous batch with same filters
//         |--------------------------------------------------------------------------
//         */

//         $previousQuery = DB::table('get_more_lead_batches')
//             ->where('company_id', $companyId)
//             ->where('user_id', $userId);

//         // Match previous state filter
//         if ($stateKey !== null) {
//             $previousQuery->whereRaw(
//                 'LOWER(TRIM(state)) = ?',
//                 [$stateKey]
//             );
//         } else {
//             $previousQuery->where(function ($query) {
//                 $query->whereNull('state')
//                     ->orWhereRaw("TRIM(state) = ''");
//             });
//         }

//         // Match previous category filter
//         if ($categoryKey !== null) {
//             $previousQuery->whereRaw(
//                 'LOWER(TRIM(category)) = ?',
//                 [$categoryKey]
//             );
//         } else {
//             $previousQuery->where(function ($query) {
//                 $query->whereNull('category')
//                     ->orWhereRaw("TRIM(category) = ''");
//             });
//         }

//         $previous = $previousQuery
//             ->orderByDesc('id')
//             ->first();

//         /*
//         |--------------------------------------------------------------------------
//         | Available leads pool
//         |--------------------------------------------------------------------------
//         */

//         $pool = $this->availableLeads($companyId);

//         // Apply state filter only when provided
//         if ($stateKey !== null) {
//             $pool->whereRaw(
//                 'LOWER(TRIM(state)) = ?',
//                 [$stateKey]
//             );
//         }

//         // Apply category filter only when provided
//         if ($categoryKey !== null) {
//             $pool->whereRaw(
//                 'LOWER(TRIM(category)) = ?',
//                 [$categoryKey]
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Previous batch demo-sent city logic
//         |--------------------------------------------------------------------------
//         */

//         if ($previous) {

//             $demoCities = $this->demoCities($previous);

//             if ($demoCities->isEmpty()) {
//                 return $this->batchResponse(
//                     'no_demo_city',
//                     $previous->id,
//                     collect(),
//                     'No demo-sent city found in previous batch.'
//                 );
//             }

//             $pool->whereIn(
//                 DB::raw('LOWER(TRIM(city))'),
//                 $demoCities->all()
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Select fresh leads
//         |--------------------------------------------------------------------------
//         */

//         $selected = $this->pickLeads($pool);

//         if ($selected->isEmpty()) {
//             return $this->batchResponse(
//                 'no_stock',
//                 $previous?->id,
//                 collect(),
//                 'No eligible unassigned leads available.'
//             );
//         }

//         $now = now();

//         $pendingStatus =
//             "LOWER(TRIM(COALESCE(call_status, ''))) = ?";

//         /*
//         |--------------------------------------------------------------------------
//         | Release user's existing pending leads
//         |--------------------------------------------------------------------------
//         */

//         DB::table('leads')
//             ->where('company_id', $companyId)
//             ->where('assigned_to', $userId)
//             ->whereNull('deleted_at')
//             ->whereRaw($pendingStatus, ['pending'])
//             ->update([
//                 'assigned_to' => null,
//                 'updated_at' => $now,
//             ]);

//         /*
//         |--------------------------------------------------------------------------
//         | Close existing active batches
//         |--------------------------------------------------------------------------
//         */

//         $activeBatches = DB::table('get_more_lead_batches')
//             ->where('company_id', $companyId)
//             ->where('user_id', $userId)
//             ->whereNull('history_end_id')
//             ->orderBy('id')
//             ->get();

//         foreach ($activeBatches as $activeBatch) {

//             $historyEndId = max(
//                 (int) $activeBatch->history_start_id,
//                 (int) (
//                     $this->batchHistory($activeBatch)
//                         ->max('id') ?? 0
//                 )
//             );

//             DB::table('get_more_lead_batches')
//                 ->where('id', $activeBatch->id)
//                 ->whereNull('history_end_id')
//                 ->update([
//                     'history_end_id' => $historyEndId,
//                     'updated_at' => $now,
//                 ]);
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Get current call history ID
//         |--------------------------------------------------------------------------
//         */

//         $historyStartId = (int) (
//             CallHistory::query()
//                 ->where('user_id', $userId)
//                 ->max('id') ?? 0
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Create new lead batch
//         |--------------------------------------------------------------------------
//         */

//         $batchId = DB::table('get_more_lead_batches')
//             ->insertGetId([
//                 'company_id' => $companyId,
//                 'user_id' => $userId,

//                 // Both values can be null
//                 'state' => $state,
//                 'category' => $category,

//                 'history_start_id' => $historyStartId,
//                 'history_end_id' => null,
//                 'created_at' => $now,
//                 'updated_at' => $now,
//             ]);

//         /*
//         |--------------------------------------------------------------------------
//         | Assign selected leads
//         |--------------------------------------------------------------------------
//         */

//         $updated = DB::table('leads')
//             ->where('company_id', $companyId)
//             ->whereIn(
//                 'id',
//                 $selected->pluck('id')->all()
//             )
//             ->whereNull('assigned_to')
//             ->whereNull('deleted_at')
//             ->whereRaw($pendingStatus, ['pending'])
//             ->update([
//                 'assigned_to' => $userId,
//                 'updated_at' => $now,
//             ]);

//         // Rollback if all leads could not be assigned
//         if ($updated !== $selected->count()) {
//             throw new \RuntimeException(
//                 'Could not assign all selected leads.'
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Save batch items and assignment history
//         |--------------------------------------------------------------------------
//         */

//         foreach ($selected as $lead) {

//             DB::table('get_more_lead_items')->insert([
//                 'batch_id' => $batchId,
//                 'lead_id' => $lead->id,
//                 'city' => mb_strtolower(
//                     trim((string) $lead->city)
//                 ),
//             ]);

//             DB::table('lead_assignments')->insert([
//                 'company_id' => $companyId,
//                 'lead_id' => $lead->id,
//                 'previous_user_id' => null,
//                 'new_user_id' => $userId,
//                 'assigned_by' => $userId,
//                 'reason' => 'Get More Leads',
//                 'assigned_at' => $now,
//                 'created_at' => $now,
//                 'updated_at' => $now,
//             ]);

//             $lead->assigned_to = $userId;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Return success response
//         |--------------------------------------------------------------------------
//         */

//         return $this->batchResponse(
//             'assigned',
//             $batchId,
//             $selected,
//             'Leads assigned successfully.'
//         );

//     }, 3);
// }


// public function store(Request $request)
// {
//     /*
//     |--------------------------------------------------------------------------
//     | Normalize empty inputs
//     |--------------------------------------------------------------------------
//     */

//     if (
//         is_string($request->input('category')) &&
//         trim($request->input('category')) === ''
//     ) {
//         $request->merge([
//             'category' => null,
//         ]);
//     }

//     /*
//     |--------------------------------------------------------------------------
//     | Validate request
//     |--------------------------------------------------------------------------
//     */

//     $input = $request->validate([
//         'state' => ['nullable', 'string', 'max:120'],
//         'category' => ['nullable', 'integer', 'min:1'],
//     ]);

//     /*
//     |--------------------------------------------------------------------------
//     | State and category both optional
//     |--------------------------------------------------------------------------
//     */

//     $state = trim((string) ($input['state'] ?? ''));

//     $state = $state !== ''
//         ? $state
//         : null;

//     // Category parameter contains category ID
//     $categoryId = isset($input['category'])
//         ? (int) $input['category']
//         : null;

//     $companyId = $this->companyId($request);
//     $userId = (int) $request->user()->id;

//     $stateKey = $state !== null
//         ? mb_strtolower($state)
//         : null;

//     return DB::transaction(function () use (
//         $companyId,
//         $userId,
//         $state,
//         $stateKey,
//         $categoryId
//     ) {

//         /*
//         |--------------------------------------------------------------------------
//         | Lock company to prevent duplicate assignments
//         |--------------------------------------------------------------------------
//         */

//         DB::table('companies')
//             ->where('id', $companyId)
//             ->lockForUpdate()
//             ->firstOrFail();

//         /*
//         |--------------------------------------------------------------------------
//         | Find previous batch with same filters
//         |--------------------------------------------------------------------------
//         */

//         $previousQuery = DB::table('get_more_lead_batches')
//             ->where('company_id', $companyId)
//             ->where('user_id', $userId);

//         // Match previous state filter
//         if ($stateKey !== null) {

//             $previousQuery->whereRaw(
//                 'LOWER(TRIM(state)) = ?',
//                 [$stateKey]
//             );

//         } else {

//             $previousQuery->where(function ($query) {

//                 $query->whereNull('state')
//                     ->orWhereRaw("TRIM(state) = ''");

//             });
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Match previous category ID
//         |--------------------------------------------------------------------------
//         |
//         | Existing batch table has category column.
//         | Store and compare category ID as string in that column.
//         |
//         */

//         if ($categoryId !== null) {

//             $previousQuery->where(
//                 'category',
//                 (string) $categoryId
//             );

//         } else {

//             $previousQuery->where(function ($query) {

//                 $query->whereNull('category')
//                     ->orWhereRaw("TRIM(category) = ''");

//             });
//         }

//         $previous = $previousQuery
//             ->orderByDesc('id')
//             ->first();

//         /*
//         |--------------------------------------------------------------------------
//         | Available leads pool
//         |--------------------------------------------------------------------------
//         */

//         $pool = $this->availableLeads($companyId);

//         /*
//         |--------------------------------------------------------------------------
//         | Apply state filter only when provided
//         |--------------------------------------------------------------------------
//         */

//         if ($stateKey !== null) {

//             $pool->whereRaw(
//                 'LOWER(TRIM(state)) = ?',
//                 [$stateKey]
//             );

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Apply category ID filter only when provided
//         |--------------------------------------------------------------------------
//         |
//         | Match request category ID with leads.category_id.
//         | Do not match category name.
//         |
//         */

//         if ($categoryId !== null) {

//             $pool->where(
//                 'leads.category_id',
//                 $categoryId
//             );

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Demo city priority (NOT REQUIRED)
//         |--------------------------------------------------------------------------
//         */

//         $selected = collect();

//         if ($previous) {

//             $demoCities = $this->demoCities($previous);

//             // Demo cities available
//             if ($demoCities->isNotEmpty()) {

//                 // Clone original filtered pool
//                 $demoPool = clone $pool;

//                 $demoPool->whereIn(
//                     DB::raw('LOWER(TRIM(city))'),
//                     $demoCities->all()
//                 );

//                 // First try assigning demo city leads
//                 $selected = $this->pickLeads($demoPool);
//             }
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Fallback: Assign normal eligible leads
//         |--------------------------------------------------------------------------
//         |
//         | 1. Previous batch not available
//         | 2. Demo city not available
//         | 3. Demo city stock not available
//         |
//         | State and category ID filters remain applied.
//         |
//         */

//         if ($selected->isEmpty()) {

//             $selected = $this->pickLeads($pool);

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Check stock availability
//         |--------------------------------------------------------------------------
//         */

//         if ($selected->isEmpty()) {

//             return $this->batchResponse(
//                 'no_stock',
//                 $previous?->id,
//                 collect(),
//                 'No eligible unassigned leads available.'
//             );

//         }

//         $now = now();

//         $pendingStatus =
//             "LOWER(TRIM(COALESCE(call_status, ''))) = ?";

//         /*
//         |--------------------------------------------------------------------------
//         | Release user's existing pending leads
//         |--------------------------------------------------------------------------
//         |
//         | Old pending leads will only be released when
//         | fresh leads are successfully selected.
//         |
//         */

//         DB::table('leads')
//             ->where('company_id', $companyId)
//             ->where('assigned_to', $userId)
//             ->whereNull('deleted_at')
//             ->whereRaw($pendingStatus, ['pending'])
//             ->update([
//                 'assigned_to' => null,
//                 'updated_at' => $now,
//             ]);

//         /*
//         |--------------------------------------------------------------------------
//         | Close existing active batches
//         |--------------------------------------------------------------------------
//         */

//         $activeBatches = DB::table('get_more_lead_batches')
//             ->where('company_id', $companyId)
//             ->where('user_id', $userId)
//             ->whereNull('history_end_id')
//             ->orderBy('id')
//             ->get();

//         foreach ($activeBatches as $activeBatch) {

//             $historyEndId = max(
//                 (int) $activeBatch->history_start_id,
//                 (int) (
//                     $this->batchHistory($activeBatch)
//                         ->max('id') ?? 0
//                 )
//             );

//             DB::table('get_more_lead_batches')
//                 ->where('id', $activeBatch->id)
//                 ->whereNull('history_end_id')
//                 ->update([
//                     'history_end_id' => $historyEndId,
//                     'updated_at' => $now,
//                 ]);
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Get current call history ID
//         |--------------------------------------------------------------------------
//         */

//         $historyStartId = (int) (
//             CallHistory::query()
//                 ->where('user_id', $userId)
//                 ->max('id') ?? 0
//         );

//         /*
//         |--------------------------------------------------------------------------
//         | Create new lead batch
//         |--------------------------------------------------------------------------
//         */

//         $batchId = DB::table('get_more_lead_batches')
//             ->insertGetId([
//                 'company_id' => $companyId,
//                 'user_id' => $userId,

//                 // Optional state
//                 'state' => $state,

//                 // Store category ID in existing category column
//                 'category' => $categoryId !== null
//                     ? (string) $categoryId
//                     : null,

//                 'history_start_id' => $historyStartId,
//                 'history_end_id' => null,
//                 'created_at' => $now,
//                 'updated_at' => $now,
//             ]);

//         /*
//         |--------------------------------------------------------------------------
//         | Prepare assignment query
//         |--------------------------------------------------------------------------
//         */

//         $assignQuery = DB::table('leads')
//             ->where('company_id', $companyId)
//             ->whereIn(
//                 'id',
//                 $selected->pluck('id')->all()
//             )
//             ->whereNull('assigned_to')
//             ->whereNull('deleted_at')
//             ->whereRaw($pendingStatus, ['pending']);

//         /*
//         |--------------------------------------------------------------------------
//         | Recheck state before final assignment
//         |--------------------------------------------------------------------------
//         */

//         if ($stateKey !== null) {

//             $assignQuery->whereRaw(
//                 'LOWER(TRIM(state)) = ?',
//                 [$stateKey]
//             );

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Recheck category ID before final assignment
//         |--------------------------------------------------------------------------
//         */

//         if ($categoryId !== null) {

//             $assignQuery->where(
//                 'category_id',
//                 $categoryId
//             );

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Assign selected leads
//         |--------------------------------------------------------------------------
//         */

//         $updated = $assignQuery->update([
//             'assigned_to' => $userId,
//             'updated_at' => $now,
//         ]);

//         /*
//         |--------------------------------------------------------------------------
//         | Rollback if all selected leads could not be assigned
//         |--------------------------------------------------------------------------
//         */

//         if ($updated !== $selected->count()) {

//             throw new \RuntimeException(
//                 'Could not assign all selected leads.'
//             );

//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Save batch items and assignment history
//         |--------------------------------------------------------------------------
//         */

//         foreach ($selected as $lead) {

//             DB::table('get_more_lead_items')->insert([
//                 'batch_id' => $batchId,
//                 'lead_id' => $lead->id,
//                 'city' => mb_strtolower(
//                     trim((string) $lead->city)
//                 ),
//             ]);

//             DB::table('lead_assignments')->insert([
//                 'company_id' => $companyId,
//                 'lead_id' => $lead->id,
//                 'previous_user_id' => null,
//                 'new_user_id' => $userId,
//                 'assigned_by' => $userId,
//                 'reason' => 'Get More Leads',
//                 'assigned_at' => $now,
//                 'created_at' => $now,
//                 'updated_at' => $now,
//             ]);

//             $lead->assigned_to = $userId;
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Return success response
//         |--------------------------------------------------------------------------
//         */

//         return $this->batchResponse(
//             'assigned',
//             $batchId,
//             $selected,
//             'Leads assigned successfully.'
//         );

//     }, 3);
// }


public function store(Request $request)
{
    // Validate category input type
    $requestCategory = $request->input('category');

    if (
        $requestCategory !== null &&
        !is_string($requestCategory) &&
        !is_int($requestCategory)
    ) {
        return response()->json([
            'success' => false,
            'message' => 'Category must be a valid ID or name.',
        ], 422);
    }

    // Normalize category input
    $requestCategory = trim(
        (string) ($requestCategory ?? '')
    );

    $request->merge([
        'category' => $requestCategory !== ''
            ? $requestCategory
            : null,
    ]);

    // Validate request
    $input = $request->validate([
        'state' => ['nullable', 'string', 'max:120'],
        'category' => ['nullable', 'string', 'max:120'],
    ]);

    // State and category both optional
    $state = trim((string) ($input['state'] ?? ''));
    $category = trim((string) ($input['category'] ?? ''));

    $state = $state !== '' ? $state : null;
    $category = $category !== '' ? $category : null;

    $companyId = $this->companyId($request);
    $userId = (int) $request->user()->id;

    $stateKey = $state !== null
        ? mb_strtolower($state)
        : null;

    return DB::transaction(function () use (
        $companyId,
        $userId,
        $state,
        $stateKey,
        $category
    ) {

        /*
        |--------------------------------------------------------------------------
        | Lock company
        |--------------------------------------------------------------------------
        */

        DB::table('companies')
            ->where('id', $companyId)
            ->lockForUpdate()
            ->firstOrFail();

        /*
        |--------------------------------------------------------------------------
        | Resolve category from categories table
        |--------------------------------------------------------------------------
        */

        $categoryId = null;
        $categoryName = null;
        $categoryKey = null;

        if ($category !== null) {

            $categoryQuery = DB::table('categories')
                ->where('company_id', $companyId);

            if (ctype_digit($category)) {

                // Numeric input: Category ID
                $requestedId = (int) $category;

                if (
                    $requestedId < 1 ||
                    (string) $requestedId !== ltrim($category, '0')
                ) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid category ID.',
                    ], 422);
                }

                $categoryQuery->where(
                    'id',
                    $requestedId
                );

            } else {

                // String input: Category Name
                $categoryQuery->whereRaw(
                    'LOWER(TRIM(name)) = ?',
                    [mb_strtolower($category)]
                );

            }

            $matchedCategories = $categoryQuery
                ->select('id', 'name')
                ->limit(2)
                ->get();

            if ($matchedCategories->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Category not found in your company.',
                    'category' => $category,
                ], 422);
            }

            if ($matchedCategories->count() > 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Multiple categories found. Please use category ID.',
                ], 422);
            }

            $categoryRecord = $matchedCategories->first();

            $categoryId = (int) $categoryRecord->id;

            $categoryName = trim(
                (string) $categoryRecord->name
            );

            // Always store category ID in batch
            $categoryKey = (string) $categoryId;
        }

        /*
        |--------------------------------------------------------------------------
        | Strict state and category filters
        |--------------------------------------------------------------------------
        |
        | Category matching ONLY through leads.category_id.
        | No category name OR matching.
        |
        */

        $applyFilters = function ($query) use (
            $stateKey,
            $categoryId
        ) {

            if ($stateKey !== null) {
                $query->whereRaw(
                    'LOWER(TRIM(leads.state)) = ?',
                    [$stateKey]
                );
            }

            if ($categoryId !== null) {
                $query->where(
                    'leads.category_id',
                    $categoryId
                );
            }

            return $query;
        };

        /*
        |--------------------------------------------------------------------------
        | Find previous batch
        |--------------------------------------------------------------------------
        */

        $previousQuery = DB::table('get_more_lead_batches')
            ->where('company_id', $companyId)
            ->where('user_id', $userId);

        // Previous state matching
        if ($stateKey !== null) {

            $previousQuery->whereRaw(
                'LOWER(TRIM(state)) = ?',
                [$stateKey]
            );

        } else {

            $previousQuery->where(function ($query) {
                $query->whereNull('state')
                    ->orWhereRaw("TRIM(state) = ''");
            });

        }

        // Previous category matching
        if ($categoryId !== null) {

            $previousQuery->whereIn(
                DB::raw('LOWER(TRIM(category))'),
                [
                    (string) $categoryId,
                    mb_strtolower($categoryName),
                ]
            );

        } else {

            $previousQuery->where(function ($query) {
                $query->whereNull('category')
                    ->orWhereRaw("TRIM(category) = ''");
            });

        }

        $previous = $previousQuery
            ->orderByDesc('id')
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Get eligible lead pool
        |--------------------------------------------------------------------------
        */

        $pool = $this->availableLeads($companyId);

        // Apply selected state and category
        $applyFilters($pool);

        $demoCities = $previous ? $this->demoCities($previous) : collect();
        $selected = collect();

        // Exhaust eligible leads without call history before using previously called leads.
        $priorityPools = [
            (clone $pool)->doesntHave('callHistories'),
            (clone $pool)->has('callHistories'),
        ];

        foreach ($priorityPools as $priorityPool) {
            if ($demoCities->isNotEmpty()) {
                $demoPool = (clone $priorityPool)
                    ->whereIn(
                        DB::raw("LOWER(TRIM(COALESCE(leads.city, '')))"),
                        $demoCities->all()
                    )
                    ->whereNotIn('leads.id', $selected->pluck('id')->all());

                $selected = $selected->merge(
                    $this->pickLeads($demoPool, self::BATCH_SIZE - $selected->count())
                );
            }

            $remaining = self::BATCH_SIZE - $selected->count();

            if ($remaining > 0) {
                $remainingPool = (clone $priorityPool)
                    ->whereNotIn('leads.id', $selected->pluck('id')->all());

                $selected = $selected->merge(
                    $this->pickLeads($remainingPool, $remaining)
                );
            }

            if ($selected->count() === self::BATCH_SIZE) {
                break;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Check available stock
        |--------------------------------------------------------------------------
        */

        if ($selected->isEmpty()) {

            return $this->batchResponse(
                'no_stock',
                $previous?->id,
                collect(),
                'No eligible unassigned leads available.'
            );

        }

        /*
        |--------------------------------------------------------------------------
        | Verify selected category before assignment
        |--------------------------------------------------------------------------
        */

        if ($categoryId !== null) {

            $wrongCategoryLeads = $selected->filter(
                function ($lead) use ($categoryId) {
                    return (int) $lead->category_id !== $categoryId;
                }
            );

            if ($wrongCategoryLeads->isNotEmpty()) {

                \Illuminate\Support\Facades\Log::error(
                    'Wrong category leads selected',
                    [
                        'company_id' => $companyId,
                        'user_id' => $userId,
                        'expected_category_id' => $categoryId,
                        'selected_category_ids' => $selected
                            ->pluck('category_id')
                            ->unique()
                            ->values()
                            ->all(),
                        'wrong_lead_ids' => $wrongCategoryLeads
                            ->pluck('id')
                            ->all(),
                    ]
                );

                throw new \RuntimeException(
                    'Selected leads do not belong to requested category.'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Verify selected company
        |--------------------------------------------------------------------------
        */

        $wrongCompanyLeads = $selected->filter(
            function ($lead) use ($companyId) {
                return (int) $lead->company_id !== $companyId;
            }
        );

        if ($wrongCompanyLeads->isNotEmpty()) {
            throw new \RuntimeException(
                'Selected leads do not belong to your company.'
            );
        }

        $now = now();

        $pendingStatus =
            "LOWER(TRIM(COALESCE(call_status, ''))) = ?";

        /*
        |--------------------------------------------------------------------------
        | Release user's old pending leads
        |--------------------------------------------------------------------------
        |
        | Only release old leads after fresh leads are selected.
        |
        */

        Lead::query()
            ->withoutSale()
            ->where('company_id', $companyId)
            ->where('assigned_to', $userId)
            ->whereNull('deleted_at')
            ->whereRaw(
                $pendingStatus,
                ['pending']
            )
            ->update([
                'assigned_to' => null,
                'updated_at' => $now,
            ]);

        /*
        |--------------------------------------------------------------------------
        | Close existing active batches
        |--------------------------------------------------------------------------
        */

        $activeBatches = DB::table('get_more_lead_batches')
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->whereNull('history_end_id')
            ->orderBy('id')
            ->get();

        foreach ($activeBatches as $activeBatch) {

            $historyEndId = max(
                (int) $activeBatch->history_start_id,
                (int) (
                    $this->batchHistory($activeBatch)
                        ->max('id') ?? 0
                )
            );

            DB::table('get_more_lead_batches')
                ->where('id', $activeBatch->id)
                ->whereNull('history_end_id')
                ->update([
                    'history_end_id' => $historyEndId,
                    'updated_at' => $now,
                ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Get current call history ID
        |--------------------------------------------------------------------------
        */

        $historyStartId = (int) (
            CallHistory::query()
                ->where('user_id', $userId)
                ->max('id') ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Create new batch
        |--------------------------------------------------------------------------
        */

        $batchId = DB::table('get_more_lead_batches')
            ->insertGetId([
                'company_id' => $companyId,
                'user_id' => $userId,
                'state' => $state,
                'category' => $categoryKey,
                'history_start_id' => $historyStartId,
                'history_end_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        /*
        |--------------------------------------------------------------------------
        | Final lead assignment query
        |--------------------------------------------------------------------------
        */

        $assignQuery = $this->availableLeads($companyId)
            ->whereIn('leads.id', $selected->pluck('id')->all());

        /*
        |--------------------------------------------------------------------------
        | Recheck strict state and category filters
        |--------------------------------------------------------------------------
        */

        $applyFilters($assignQuery);

        /*
        |--------------------------------------------------------------------------
        | Assign selected leads
        |--------------------------------------------------------------------------
        */

        $updated = $assignQuery->update([
            'assigned_to' => $userId,
            'updated_at' => $now,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Rollback if assignment is incomplete
        |--------------------------------------------------------------------------
        */

        if ($updated !== $selected->count()) {

            throw new \RuntimeException(
                'Could not assign all selected leads.'
            );

        }

        /*
        |--------------------------------------------------------------------------
        | Save batch items and assignment history
        |--------------------------------------------------------------------------
        */

        foreach ($selected as $lead) {

            DB::table('get_more_lead_items')->insert([
                'batch_id' => $batchId,
                'lead_id' => $lead->id,
                'city' => mb_strtolower(
                    trim((string) ($lead->city ?? ''))
                ),
            ]);

            DB::table('lead_assignments')->insert([
                'company_id' => $companyId,
                'lead_id' => $lead->id,
                'previous_user_id' => null,
                'new_user_id' => $userId,
                'assigned_by' => $userId,
                'reason' => 'Get More Leads',
                'assigned_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $lead->assigned_to = $userId;
            $lead->updated_at = $now;
        }

        /*
        |--------------------------------------------------------------------------
        | Log successful assignment
        |--------------------------------------------------------------------------
        */

        \Illuminate\Support\Facades\Log::info(
            'Get More Leads assigned successfully',
            [
                'company_id' => $companyId,
                'user_id' => $userId,
                'requested_category' => $category,
                'resolved_category_id' => $categoryId,
                'resolved_category_name' => $categoryName,
                'assigned_category_ids' => $selected
                    ->pluck('category_id')
                    ->unique()
                    ->values()
                    ->all(),
                'count' => $selected->count(),
                'batch_id' => $batchId,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Return response
        |--------------------------------------------------------------------------
        */

        return $this->batchResponse(
            'assigned',
            $batchId,
            $selected,
            'Leads assigned successfully.'
        );

    }, 3);
}
    /*
    |--------------------------------------------------------------------------
    | SELECT LEADS FROM DIFFERENT CITIES
    |--------------------------------------------------------------------------
    |
    | Round-robin:
    | City A -> 1 lead
    | City B -> 1 lead
    | City C -> 1 lead
    |
    | Then next round until 15 leads.
    |--------------------------------------------------------------------------
    */

private function pickLeads($pool, int $limit): Collection
{
    /*
    |--------------------------------------------------------------------------
    | Normalize city
    |--------------------------------------------------------------------------
    */

    $cityExpression =
        "LOWER(TRIM(COALESCE(leads.city, '')))";

    /*
    |--------------------------------------------------------------------------
    | Get cities from filtered pool only
    |--------------------------------------------------------------------------
    */

    $cities = (clone $pool)
        ->selectRaw(
            "$cityExpression AS city_key"
        )
        ->selectRaw(
            'MIN(leads.id) AS first_id'
        )
        ->groupByRaw(
            $cityExpression
        )
        ->orderBy('first_id')
        ->limit($limit)
        ->pluck('city_key');

    $selected = collect();

    /*
    |--------------------------------------------------------------------------
    | Select leads city-wise
    |--------------------------------------------------------------------------
    */

    while (
        $cities->isNotEmpty() &&
        $selected->count() < $limit
    ) {

        $nextCities = collect();

        foreach ($cities as $city) {

            $lead = (clone $pool)
                ->whereRaw(
                    "$cityExpression = ?",
                    [(string) $city]
                )
                ->whereNotIn(
                    'leads.id',
                    $selected->pluck('id')->all()
                )
                ->orderBy('leads.id')
                ->lockForUpdate()
                ->first();

            if (!$lead) {
                continue;
            }

            $selected->push($lead);

            $nextCities->push($city);

            if (
                $selected->count() >= $limit
            ) {
                break;
            }
        }

        $cities = $nextCities;
    }

    /*
    |--------------------------------------------------------------------------
    | Fill remaining leads from same filtered pool
    |--------------------------------------------------------------------------
    */

    $remaining =
        $limit - $selected->count();

    if ($remaining > 0) {

        $extraLeads = (clone $pool)
            ->whereNotIn(
                'leads.id',
                $selected->pluck('id')->all()
            )
            ->orderBy('leads.id')
            ->limit($remaining)
            ->lockForUpdate()
            ->get();

        $selected = $selected
            ->merge($extraLeads)
            ->unique('id')
            ->values();
    }

    return $selected;
}

    /*
    |--------------------------------------------------------------------------
    | BATCH HISTORY
    |--------------------------------------------------------------------------
    */

    private function batchHistory(object $batch)
    {
        $query = CallHistory::query()
            ->where('user_id', $batch->user_id)
            ->where(
                'id',
                '>',
                $batch->history_start_id
            )
            ->whereIn('lead_id', function ($query) use (
                $batch
            ) {

                $query->select('lead_id')
                    ->from('get_more_lead_items')
                    ->where('batch_id', $batch->id);
            });

        if ($batch->history_end_id !== null) {

            $query->where(
                'id',
                '<=',
                $batch->history_end_id
            );
        }

        return $query;
    }

    /*
    |--------------------------------------------------------------------------
    | PENDING LEADS FROM EXISTING BATCH
    |--------------------------------------------------------------------------
    */

    private function pendingBatchLeads(
        object $batch,
        int $companyId,
        int $userId
    ): Collection {

        $leadIds = DB::table(
            'get_more_lead_items'
        )
            ->where('batch_id', $batch->id)
            ->pluck('lead_id');

        if ($leadIds->isEmpty()) {
            return collect();
        }

        /*
         | A lead is considered processed when
         | there is a non-pending call history.
         */

        $completedIds = $this->batchHistory($batch)
            ->whereRaw(
                "LOWER(TRIM(COALESCE(call_status, ''))) <> ?",
                ['pending']
            )
            ->whereNotNull('call_status')
            ->distinct()
            ->pluck('lead_id');

        $pendingIds = $leadIds
            ->diff($completedIds)
            ->values();

        if ($pendingIds->isEmpty()) {
            return collect();
        }

        return Lead::query()
            ->where('company_id', $companyId)
            ->where('assigned_to', $userId)
            ->whereIn('id', $pendingIds)
            ->whereRaw(
                "LOWER(TRIM(COALESCE(call_status, ''))) = ?",
                ['pending']
            )
            ->where(function ($query) {
                $query->where('do_not_call', false)
                    ->orWhereNull('do_not_call');
            })
            ->orderBy('id')
            ->get();
    }

    /*
    |--------------------------------------------------------------------------
    | DEMO SENT CITIES
    |--------------------------------------------------------------------------
    */

    private function demoCities(object $batch): Collection
    {
        $demoLeadIds = $this->batchHistory($batch)
            ->whereRaw(
                "LOWER(TRIM(COALESCE(call_status, ''))) IN (?, ?)",
                ['demo_sent', 'demo send']
            )
            ->distinct()
            ->pluck('lead_id');

        if ($demoLeadIds->isEmpty()) {
            return collect();
        }

        return DB::table('get_more_lead_items')
            ->where('batch_id', $batch->id)
            ->whereIn('lead_id', $demoLeadIds)
            ->whereNotNull('city')
            ->selectRaw('LOWER(TRIM(city)) AS city_key')
            ->distinct()
            ->pluck('city_key')
            ->filter(fn ($city) => $city !== '')
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | GET CALL HISTORY
    | GET /api/get-more-leads/call-history
    |--------------------------------------------------------------------------
    */

    // public function history(Request $request)
    // {
    //     $filters = $request->validate([
    //         'batch_id' => [
    //             'nullable',
    //             'integer',
    //             'min:1',
    //         ],
    //         'lead_id' => [
    //             'nullable',
    //             'integer',
    //             'min:1',
    //         ],
    //         'call_status' => [
    //             'nullable',
    //             'string',
    //             'max:255',
    //         ],
    //         'per_page' => [
    //             'nullable',
    //             'integer',
    //             'between:1,100',
    //         ],
    //     ]);

    //     $companyId = $this->companyId($request);
    //     $userId = (int) $request->user()->id;

    //     if (!empty($filters['batch_id'])) {

    //         $batch = DB::table(
    //             'get_more_lead_batches'
    //         )
    //             ->where(
    //                 'company_id',
    //                 $companyId
    //             )
    //             ->where(
    //                 'user_id',
    //                 $userId
    //             )
    //             ->where(
    //                 'id',
    //                 $filters['batch_id']
    //             )
    //             ->first();

    //         if (!$batch) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Batch not found.',
    //             ], 404);
    //         }

    //         $query = $this->batchHistory($batch);

    //     } else {

    //         $query = CallHistory::query()
    //             ->where('user_id', $userId);
    //     }

    //     /*
    //      | Only leads belonging to user's company.
    //      */

    //     $query->whereHas(
    //         'lead',
    //         fn ($q) => $q->withTrashed()
    //             ->where('company_id', $companyId)
    //     );

    //     $query->with([
    //         'lead' => fn ($q) => $q->withTrashed()
    //             ->select(
    //                 'id',
    //                 'name',
    //                 'mobile',
    //                 'state',
    //                 'city'
    //             ),
    //     ]);

    //     if (!empty($filters['lead_id'])) {

    //         $query->where(
    //             'lead_id',
    //             $filters['lead_id']
    //         );
    //     }

    //     if (!empty($filters['call_status'])) {

    //         $query->where(
    //             'call_status',
    //             $filters['call_status']
    //         );
    //     }

    //     $history = $query
    //         ->orderByDesc('call_at')
    //         ->orderByDesc('id')
    //         ->paginate(
    //             $filters['per_page'] ?? 25
    //         )
    //         ->withQueryString();

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Call history fetched.',
    //         'data' => $history,
    //     ]);
    // }


    // public function history(Request $request)
    // {
    //     $filters = $request->validate([
    //         'batch_id' => 'nullable|integer|min:1',
    //         'lead_id' => 'nullable|integer|min:1',
    //         'call_status' => 'nullable|string|max:255',
    //         'direction' => 'nullable|in:incoming,outgoing',
    //         'call_type' => 'nullable|in:incoming,outgoing,missed,rejected',
    //         'mobile' => 'nullable|string|max:30',
    //         'per_page' => 'nullable|integer|between:1,100',
    //     ]);

    //     $companyId = $this->companyId($request);
    //     $userId = (int) $request->user()->id;

    //     // पुराना batch filter बरकरार
    //     if (!empty($filters['batch_id'])) {

    //         $batch = DB::table('get_more_lead_batches')
    //             ->where('company_id', $companyId)
    //             ->where('user_id', $userId)
    //             ->where('id', $filters['batch_id'])
    //             ->first();

    //         if (!$batch) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Batch not found.',
    //             ], 404);
    //         }

    //         $query = $this->batchHistory($batch);

    //     } else {

    //         // Employee की सभी call histories
    //         $query = CallHistory::query()
    //             ->where('user_id', $userId);
    //     }

    //     // Lead नहीं है, तब भी history दिखनी चाहिए
    //     $query->where(function ($q) use ($companyId) {

    //         $q->whereNull('lead_id')

    //         ->orWhereHas('lead', function ($leadQuery) use ($companyId) {

    //             $leadQuery->withTrashed()
    //                 ->where('company_id', $companyId);

    //         });
    //     });

    //     // Lead की जानकारी
    //     $query->with([
    //         'lead' => fn ($q) => $q
    //             ->withTrashed()
    //             ->select(
    //                 'id',
    //                 'name',
    //                 'mobile',
    //                 'state',
    //                 'city'
    //             ),
    //     ]);

    //     // Existing + new filters
    //     foreach ([
    //         'lead_id',
    //         'call_status',
    //         'direction',
    //         'call_type'
    //     ] as $field) {

    //         if (
    //             isset($filters[$field]) &&
    //             $filters[$field] !== ''
    //         ) {
    //             $query->where($field, $filters[$field]);
    //         }
    //     }

    //     // Mobile filter
    //     if (!empty($filters['mobile'])) {

    //         $digits = preg_replace(
    //             '/\D+/',
    //             '',
    //             $filters['mobile']
    //         );

    //         if (
    //             strlen($digits) === 12 &&
    //             str_starts_with($digits, '91')
    //         ) {
    //             $digits = substr($digits, 2);
    //         } elseif (
    //             strlen($digits) === 11 &&
    //             str_starts_with($digits, '0')
    //         ) {
    //             $digits = substr($digits, 1);
    //         }

    //         if (!preg_match('/^[6-9][0-9]{9}$/', $digits)) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Invalid mobile number.',
    //             ], 422);
    //         }

    //         $query->where('mobile', $digits);
    //     }

    //     $history = $query
    //         ->orderByDesc('call_at')
    //         ->orderByDesc('id')
    //         ->paginate($filters['per_page'] ?? 25)
    //         ->withQueryString();

    //     // Response में lead name और has_lead जोड़ना
    //     $history->getCollection()->transform(
    //         function (CallHistory $item) {

    //             $data = $item->toArray();

    //             $data['has_lead'] =
    //                 $item->lead_id !== null;

    //             $data['lead_name'] =
    //                 $item->lead?->name;

    //             return $data;
    //         }
    //     );

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Call history fetched.',
    //         'data' => $history,
    //     ]);
    // }



// public function history(Request $request)
// {
//     $filters = $request->validate([
//         'batch_id' => 'nullable|integer|min:1',
//         'lead_id' => 'nullable|integer|min:1',
//         'call_status' => 'nullable|string|max:255',
//         'direction' => 'nullable|in:incoming,outgoing',
//         'call_type' => 'nullable|in:incoming,outgoing,missed,rejected',
//         'mobile' => 'nullable|string|max:30',
//         'per_page' => 'nullable|integer|between:1,100',
//     ]);

//     $companyId = $this->companyId($request);
//     $userId = (int) $request->user()->id;

//     // Base Query
//     if (!empty($filters['batch_id'])) {

//         $batch = DB::table('get_more_lead_batches')
//             ->where('company_id', $companyId)
//             ->where('user_id', $userId)
//             ->where('id', $filters['batch_id'])
//             ->first();

//         if (!$batch) {
//             return response()->json([
//                 'success' => false,
//                 'message' => 'Batch not found.',
//             ], 404);
//         }

//         $query = $this->batchHistory($batch);

//     } else {

//         $query = CallHistory::query()
//             ->where('user_id', $userId);
//     }

//     // Lead नहीं है, तब भी history दिखेगी
//     $query->where(function ($q) use ($companyId) {

//         $q->whereNull('lead_id')

//             ->orWhereHas('lead', function ($leadQuery) use ($companyId) {

//                 $leadQuery->withTrashed()
//                     ->where('company_id', $companyId);

//             });
//     });

//     // Lead Information
//     $query->with([
//         'lead' => fn ($q) => $q
//             ->withTrashed()
//             ->select(
//                 'id',
//                 'name',
//                 'mobile',
//                 'state',
//                 'city'
//             ),
//     ]);

//     // Apply Filters
//     foreach ([
//         'lead_id',
//         'call_status',
//         'direction',
//         'call_type'
//     ] as $field) {

//         if (
//             isset($filters[$field]) &&
//             $filters[$field] !== ''
//         ) {
//             $query->where($field, $filters[$field]);
//         }
//     }

//     // Mobile Filter
//     if (!empty($filters['mobile'])) {

//         $digits = preg_replace(
//             '/\D+/',
//             '',
//             $filters['mobile']
//         );

//         if (
//             strlen($digits) === 12 &&
//             str_starts_with($digits, '91')
//         ) {
//             $digits = substr($digits, 2);

//         } elseif (
//             strlen($digits) === 11 &&
//             str_starts_with($digits, '0')
//         ) {
//             $digits = substr($digits, 1);
//         }

//         if (!preg_match('/^[6-9][0-9]{9}$/', $digits)) {

//             return response()->json([
//                 'success' => false,
//                 'message' => 'Invalid mobile number.',
//             ], 422);
//         }

//         $query->where('mobile', $digits);
//     }

//     /*
//     |--------------------------------------------------------------------------
//     | Call Status Wise Count
//     |--------------------------------------------------------------------------
//     | demo_sent:
//     | Same lead ko multiple times demo bhejne par 1 hi count hoga.
//     |
//     | Other statuses:
//     | Normal call history count hoga.
//     |
//     | lead_id NULL:
//     | Mobile number se unique count hoga.
//     */

//     $callStatusCounts = (clone $query)
//         ->reorder()
//         ->selectRaw("
//             call_status,
//             CASE
//                 WHEN call_status = 'demo_sent' THEN
//                     COUNT(DISTINCT
//                         CASE
//                             WHEN lead_id IS NOT NULL
//                                 THEN CONCAT('lead:', lead_id)

//                             WHEN mobile IS NOT NULL AND mobile != ''
//                                 THEN CONCAT('mobile:', mobile)

//                             ELSE CONCAT('history:', id)
//                         END
//                     )
//                 ELSE COUNT(*)
//             END as total
//         ")
//         ->groupBy('call_status')
//         ->pluck('total', 'call_status');

//     // Total Count
//     $totalCallHistory = $callStatusCounts->sum();

//     /*
//     |--------------------------------------------------------------------------
//     | Pagination
//     |--------------------------------------------------------------------------
//     */

//     $history = $query
//         ->orderByDesc('call_at')
//         ->orderByDesc('id')
//         ->paginate($filters['per_page'] ?? 25)
//         ->withQueryString();

//     // Add Lead Information
//     $history->getCollection()->transform(
//         function (CallHistory $item) {

//             $data = $item->toArray();

//             $data['has_lead'] = $item->lead_id !== null;

//             $data['lead_name'] = $item->lead?->name;

//             return $data;
//         }
//     );

//     // Final Response
//     return response()->json([
//         'success' => true,
//         'message' => 'Call history fetched.',

//         'call_status_counts' => $callStatusCounts,

//         'total_call_history' => $totalCallHistory,

//         'data' => $history,
//     ]);
// }




public function history(Request $request)
{
    $filters = $request->validate([
        'batch_id' => 'nullable|integer|min:1',
        'lead_id' => 'nullable|integer|min:1',
        'call_status' => 'nullable|string|max:255',
        'direction' => 'nullable|in:incoming,outgoing',
        'call_type' => 'nullable|in:incoming,outgoing,missed,rejected',
        'mobile' => 'nullable|string|max:30',
        'per_page' => 'nullable|integer|between:1,100',
    ]);

    $companyId = $this->companyId($request);
    $userId = (int) $request->user()->id;

    /*
    |--------------------------------------------------------------------------
    | Normalize Call Status - Same as Web
    |--------------------------------------------------------------------------
    */

    $normalizeStatus = static function (?string $status): ?string {

        if ($status !== null) {

            $normalized = str_replace(
                [' ', '-'],
                '_',
                strtolower(trim($status))
            );

            if (in_array(
                $normalized,
                ['demo_sent', 'demo_send'],
                true
            )) {
                return 'demo_sent';
            }

            if ($normalized === 'not_interested') {
                return 'not_interested';
            }
        }

        return in_array(
            $status,
            ['not_answered', 'not_answer', 'no_answer'],
            true
        )
            ? 'not_answered'
            : $status;
    };

    $normalizedStatusSql = static function (string $column): string {

        return "LOWER(
            REPLACE(
                REPLACE(
                    TRIM(COALESCE({$column}, '')),
                    ' ',
                    '_'
                ),
                '-',
                '_'
            )
        )";
    };

    /*
    |--------------------------------------------------------------------------
    | Base Query
    |--------------------------------------------------------------------------
    */

    if (!empty($filters['batch_id'])) {

        $batch = DB::table('get_more_lead_batches')
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('id', $filters['batch_id'])
            ->first();

        if (!$batch) {
            return response()->json([
                'success' => false,
                'message' => 'Batch not found.',
            ], 404);
        }

        $query = $this->batchHistory($batch);

    } else {

        $query = CallHistory::query()
            ->where('call_histories.user_id', $userId);
    }

    /*
    |--------------------------------------------------------------------------
    | Company and Employee Scope
    |--------------------------------------------------------------------------
    */

    $query->where('call_histories.user_id', $userId);

    $query->where(function ($q) use ($companyId) {

        $q->whereNull('call_histories.lead_id')

            ->orWhereHas('lead', function ($leadQuery) use ($companyId) {

                $leadQuery->withTrashed()
                    ->where('company_id', $companyId);
            });
    });

    /*
    |--------------------------------------------------------------------------
    | Exclude Sold Leads - Same as Web
    |--------------------------------------------------------------------------
    */

    $query->whereDoesntHave('lead', function ($leadQuery) {

        $leadQuery->withTrashed()
            ->whereHas('status', function ($statusQuery) {

                $statusQuery->where('is_converted', true);
            });
    });

    /*
    |--------------------------------------------------------------------------
    | Apply Common Filters
    |--------------------------------------------------------------------------
    */

    foreach ([
        'lead_id',
        'direction',
    ] as $field) {

        if (
            isset($filters[$field]) &&
            $filters[$field] !== ''
        ) {
            $query->where(
                'call_histories.' . $field,
                $filters[$field]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Mobile Filter
    |--------------------------------------------------------------------------
    */

    if (!empty($filters['mobile'])) {

        $digits = preg_replace(
            '/\D+/',
            '',
            $filters['mobile']
        );

        if (
            strlen($digits) === 12 &&
            str_starts_with($digits, '91')
        ) {

            $digits = substr($digits, 2);

        } elseif (
            strlen($digits) === 11 &&
            str_starts_with($digits, '0')
        ) {

            $digits = substr($digits, 1);
        }

        if (!preg_match('/^[6-9][0-9]{9}$/', $digits)) {

            return response()->json([
                'success' => false,
                'message' => 'Invalid mobile number.',
            ], 422);
        }

        $query->where('call_histories.mobile', $digits);
    }

    /*
    |--------------------------------------------------------------------------
    | Overview Query - Same as Web
    |--------------------------------------------------------------------------
    |
    | Counts are independent of the selected call status.
    | Common filters remain applied.
    |
    */

    $overviewQuery = clone $query;

    // Match the Web Calling Leads overview: linked leads only.
    // Keep unlinked calls in the general history list for compatibility.
    $overviewQuery->whereNotNull('call_histories.lead_id');

    if (
        !empty($filters['call_type']) &&
        $filters['call_type'] !== 'missed'
    ) {

        $overviewQuery->where(
            'call_histories.call_type',
            $filters['call_type']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Count Calls By Status - Same as Web
    |--------------------------------------------------------------------------
    */

    $rawStatusCounts = (clone $overviewQuery)
        ->reorder()
        ->select('call_histories.call_status')
        ->selectRaw('COUNT(*) AS call_count')
        ->groupBy('call_histories.call_status')
        ->pluck('call_count', 'call_status');

    /*
    |--------------------------------------------------------------------------
    | Normalize and Merge Status Counts
    |--------------------------------------------------------------------------
    |
    | demo_sent + demo_send + Demo Sent + Demo Send
    | will be counted under demo_sent.
    |
    | not_answered + not_answer + no_answer
    | will be counted under not_answered.
    |
    */

    $callStatusCounts = collect();

    foreach ($rawStatusCounts as $status => $count) {

        $normalized = $normalizeStatus((string) $status);

        $previousCount = (int) $callStatusCounts->get(
            $normalized,
            0
        );

        $callStatusCounts->put(
            $normalized,
            $previousCount + (int) $count
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Default Status Counts
    |--------------------------------------------------------------------------
    */

    foreach ([
        'demo_sent',
        'not_answered',
        'not_interested',
    ] as $status) {

        if (!$callStatusCounts->has($status)) {

            $callStatusCounts->put($status, 0);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Not Interested After Demo - Same as Web
    |--------------------------------------------------------------------------
    */

    $scopeNotInterestedAfterDemo = static function ($calls) use (
        $normalizedStatusSql
    ): void {

        $refusalTime =
            'COALESCE(call_histories.call_at, call_histories.created_at)';

        $demoTime =
            'COALESCE(demo_history.call_at, demo_history.created_at)';

        $calls
            ->whereNotNull('call_histories.lead_id')

            ->whereRaw(
                $normalizedStatusSql(
                    'call_histories.call_status'
                ) . ' = ?',
                ['not_interested']
            )

            ->where(function ($historyQuery) use (
                $normalizedStatusSql,
                $refusalTime,
                $demoTime
            ) {

                /*
                |--------------------------------------------------------------------------
                | Check Earlier Demo History
                |--------------------------------------------------------------------------
                */

                $historyQuery->whereExists(function ($demo) use (
                    $normalizedStatusSql,
                    $refusalTime,
                    $demoTime
                ) {

                    $demo->selectRaw('1')
                        ->from('call_histories as demo_history')

                        ->whereColumn(
                            'demo_history.lead_id',
                            'call_histories.lead_id'
                        )

                        ->whereRaw(
                            $normalizedStatusSql(
                                'demo_history.call_status'
                            ) . ' IN (?, ?)',
                            ['demo_sent', 'demo_send']
                        )

                        ->where(function ($order) use (
                            $refusalTime,
                            $demoTime
                        ) {

                            $order->whereRaw(
                                "{$demoTime} < {$refusalTime}"
                            )

                            ->orWhere(function ($sameTime) use (
                                $refusalTime,
                                $demoTime
                            ) {

                                $sameTime
                                    ->whereRaw(
                                        "{$demoTime} = {$refusalTime}"
                                    )

                                    ->whereColumn(
                                        'demo_history.id',
                                        '<',
                                        'call_histories.id'
                                    );
                            });
                        });
                })

                /*
                |--------------------------------------------------------------------------
                | Check Manually Sent Demo From Lead
                |--------------------------------------------------------------------------
                */

                ->orWhereHas('lead', function ($leadQuery) use (
                    $refusalTime
                ) {

                    $leadQuery->withTrashed()
                        ->whereNotNull('leads.demo_sent_at')
                        ->whereRaw(
                            "leads.demo_sent_at < {$refusalTime}"
                        );
                });
            });
    };

    /*
    |--------------------------------------------------------------------------
    | Unique Not Interested After Demo Count
    |--------------------------------------------------------------------------
    */

    $notInterestedAfterDemoQuery = clone $overviewQuery;

    $scopeNotInterestedAfterDemo(
        $notInterestedAfterDemoQuery
    );

    $notInterestedAfterDemoCount = (int)
        $notInterestedAfterDemoQuery
            ->reorder()
            ->distinct()
            ->count('call_histories.lead_id');

    $callStatusCounts->put(
        'not_interested_after_demo',
        $notInterestedAfterDemoCount
    );

    /*
    |--------------------------------------------------------------------------
    | Total Actual Calls - Same as Web
    |--------------------------------------------------------------------------
    |
    | Manual status updates are not actual phone calls.
    |
    */

    $totalCallHistory = (int) (clone $overviewQuery)
        ->reorder()
        ->whereRaw(
            "COALESCE(call_histories.call_type, '') <> ?",
            ['manual_status']
        )
        ->count();

    /*
    |--------------------------------------------------------------------------
    | Missed Calls Count - Same as Web
    |--------------------------------------------------------------------------
    */

    $missedCallsCount = (int) (clone $overviewQuery)
        ->reorder()
        ->where(function ($missedQuery) {

            $missedQuery
                ->where('call_histories.call_type', 'missed')
                ->orWhere('call_histories.call_status', 'missed');
        })
        ->count();

    /*
    |--------------------------------------------------------------------------
    | Apply Selected Call Status To History List
    |--------------------------------------------------------------------------
    */

    $selectedStatus = $normalizeStatus(
        $filters['call_status'] ?? null
    );

    if ($selectedStatus !== null && $selectedStatus !== '') {

        if ($selectedStatus === 'demo_sent') {

            $query->whereRaw(
                $normalizedStatusSql(
                    'call_histories.call_status'
                ) . ' IN (?, ?)',
                ['demo_sent', 'demo_send']
            );

        } elseif ($selectedStatus === 'not_interested') {

            $query->whereRaw(
                $normalizedStatusSql(
                    'call_histories.call_status'
                ) . ' = ?',
                ['not_interested']
            );

        } elseif ($selectedStatus === 'not_answered') {

            $query->whereIn(
                'call_histories.call_status',
                [
                    'not_answered',
                    'not_answer',
                    'no_answer',
                ]
            );

        } elseif (
            $selectedStatus === 'not_interested_after_demo'
        ) {

            $scopeNotInterestedAfterDemo($query);

        } else {

            $query->where(
                'call_histories.call_status',
                $selectedStatus
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Apply Call Type Filter
    |--------------------------------------------------------------------------
    */

    // Demo Sent card must list the same linked records counted by Web.
    if ($selectedStatus === 'demo_sent') {
        $query->whereNotNull('call_histories.lead_id');
    }

    if (!empty($filters['call_type'])) {

        if ($filters['call_type'] === 'missed') {

            $query->where(function ($missedQuery) {

                $missedQuery
                    ->where('call_histories.call_type', 'missed')
                    ->orWhere('call_histories.call_status', 'missed');
            });

        } else {

            $query->where(
                'call_histories.call_type',
                $filters['call_type']
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Load Lead Information
    |--------------------------------------------------------------------------
    */

    $query->with([
        'lead' => fn ($q) => $q
            ->withTrashed()
            ->select(
                'id',
                'name',
                'mobile',
                'state',
                'city'
            ),
    ]);

    /*
    |--------------------------------------------------------------------------
    | Pagination and Actual Call Time Sorting
    |--------------------------------------------------------------------------
    */

    $history = $query
        ->reorder()

        ->orderByRaw(
            'COALESCE(
                call_histories.call_at,
                call_histories.created_at
            ) DESC'
        )

        ->orderByDesc('call_histories.id')

        ->paginate($filters['per_page'] ?? 25)

        ->withQueryString();

    /*
    |--------------------------------------------------------------------------
    | Add Lead Information
    |--------------------------------------------------------------------------
    */

    $history->getCollection()->transform(
        function (CallHistory $item) {

            $data = $item->toArray();

            $data['has_lead'] = $item->lead_id !== null;

            $data['lead_name'] = $item->lead?->name;

            return $data;
        }
    );

    /*
    |--------------------------------------------------------------------------
    | Final API Response
    |--------------------------------------------------------------------------
    */

    return response()->json([
        'success' => true,

        'message' => 'Call history fetched.',

        'call_status_counts' => $callStatusCounts,

        'total_call_history' => $totalCallHistory,

        'missed_calls_count' => $missedCallsCount,

        'data' => $history,

    ])->header('Cache-Control', 'private, no-store');
}






    /*
    |--------------------------------------------------------------------------
    | COMMON API RESPONSE
    |--------------------------------------------------------------------------
    */

    private function batchResponse(
        string $status,
        ?int $batchId,
        Collection $leads,
        string $message
    ) {
        return response()->json([
            'success' => true,
            'message' => $message,
            'batch_status' => $status,
            'batch_id' => $batchId,
            'count' => $leads->count(),
            'data' => $leads->values(),
        ]);
    }
}
