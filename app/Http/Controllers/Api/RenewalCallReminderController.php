<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RenewalLead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalCallReminderController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Get Authorized Renewal Leads
    |--------------------------------------------------------------------------
    */

    private function authorizedLeads(Request $request)
    {
        $user = $request->user();

        abort_unless($user->is_active, 403);

        $companyId = $user->hasRole('super_admin')
            ? (int) config('postimage_renewals.company_id')
            : (int) $user->company_id;

        abort_if($companyId < 1, 403);

        $query = RenewalLead::query()
            ->where('company_id', $companyId)
            ->whereNull('source_archived_at');

        if (!$user->hasRole('super_admin')) {

            $query->where(
                'assigned_to',
                $user->id
            );
        }

        return $query;
    }

    /*
    |--------------------------------------------------------------------------
    | Set Renewal Call Reminder
    |--------------------------------------------------------------------------
    */

    public function store(
        Request $request,
        int $renewalLead
    ): JsonResponse {

        $user = $request->user();

        $lead = $this->authorizedLeads($request)
            ->findOrFail($renewalLead);

        $validated = $request->validate([

            'message' => [
                'required',
                'string',
                'max:500',
            ],

            'remind_at' => [
                'required',
                'date_format:Y-m-d\TH:i',
            ],
        ]);

        /*
        | Receive reminder time in IST.
        | Store reminder time in UTC.
        */

        $dueAt = CarbonImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $validated['remind_at'],
            'Asia/Kolkata'
        )->utc();

        if ($dueAt->lessThanOrEqualTo(now('UTC'))) {

            throw ValidationException::withMessages([

                'remind_at' =>
                    'Please select a future date and time.',
            ]);
        }

        $now = now();

        $reminderId = DB::table(
            'renewal_call_reminders'
        )->insertGetId([

            'renewal_lead_id' => $lead->id,

            'user_id' => $user->id,

            'company_id' => $lead->company_id,

            'lead_name' => $lead->business_name
                ?: $lead->name
                ?: "Renewal Lead #{$lead->id}",

            'message' => trim($validated['message']),

            'due_at' => $dueAt->toDateTimeString(),

            'created_at' => $now,

            'updated_at' => $now,
        ]);

        return response()->json([

            'success' => true,

            'message' => 'Renewal call reminder set successfully.',

            'data' => [

                'id' => $reminderId,

                'renewal_lead_id' => $lead->id,

                'lead_name' => $lead->business_name
                    ?: $lead->name,

                'mobile' => $lead->phone,

                'message' => trim($validated['message']),

                'remind_at' => $dueAt
                    ->setTimezone('Asia/Kolkata')
                    ->format('Y-m-d\TH:i'),

                'due_at' => $dueAt->toIso8601String(),

                'formatted_date' => $dueAt
                    ->setTimezone('Asia/Kolkata')
                    ->format('d M Y'),

                'formatted_time' => $dueAt
                    ->setTimezone('Asia/Kolkata')
                    ->format('h:i A'),

                'timezone' => 'Asia/Kolkata',

                'status' => 'pending',
            ],

        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | Get All Reminders Of Selected Renewal Lead
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request,
        int $renewalLead
    ): JsonResponse {

        $user = $request->user();

        $lead = $this->authorizedLeads($request)
            ->findOrFail($renewalLead);

        $reminders = DB::table('renewal_call_reminders')
            ->where('renewal_lead_id', $lead->id)
            ->where('company_id', $lead->company_id)
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50);

        $reminders->through(
            fn ($reminder) => $this->formatReminder(
                $reminder
            )
        );

        return response()->json([

            'success' => true,

            'data' => $reminders,

        ])->header('Cache-Control', 'private, no-store');
    }

    /*
    |--------------------------------------------------------------------------
    | Get Due Reminders For Logged-in Employee
    |--------------------------------------------------------------------------
    */

    public function due(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user->is_active, 403);

        $authorizedLeadIds = $this
            ->authorizedLeads($request)
            ->select('renewal_leads.id');

        $reminders = DB::table(
            'renewal_call_reminders'
        )
            ->where('user_id', $user->id)
            ->whereIn(
                'renewal_lead_id',
                $authorizedLeadIds
            )
            ->whereNull('dismissed_at')
            ->where(
                'due_at',
                '<=',
                now('UTC')->toDateTimeString()
            )
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(20)
            ->get();

        $leads = $this->authorizedLeads($request)

            ->whereIn(
                'id',
                $reminders
                    ->pluck('renewal_lead_id')
                    ->unique()
                    ->values()
            )

            ->get()

            ->keyBy('id');

        $data = $reminders->map(
            function ($reminder) use ($leads) {

                $lead = $leads->get(
                    $reminder->renewal_lead_id
                );

                return array_merge(

                    $this->formatReminder($reminder),

                    [
                        'lead_details' => $lead ? [

                            'id' => $lead->id,

                            'renewal_lead_id' => $lead->id,

                            'lead_type' => 'renewal',

                            'name' => $lead->name,

                            'business_name' =>
                                $lead->business_name,

                            'mobile' => $lead->phone,

                            'city' => $lead->city,

                            'state' => $lead->state,

                            'call_status' =>
                                $lead->call_status,

                        ] : null,
                    ]
                );
            }
        );

        return response()->json([

            'success' => true,

            'total' => $data->count(),

            'has_reminders' => $data->isNotEmpty(),

            'reminders' => $data->values(),

        ])->header('Cache-Control', 'private, no-store');
    }

    /*
    |--------------------------------------------------------------------------
    | Dismiss Reminder - Show Popup Only Once After Dismissal
    |--------------------------------------------------------------------------
    */

    public function dismiss(
        Request $request,
        int $reminder
    ): JsonResponse {

        $user = $request->user();

        abort_unless($user->is_active, 403);

        $authorizedLeadIds = $this
            ->authorizedLeads($request)
            ->select('renewal_leads.id');

        $query = DB::table('renewal_call_reminders')
            ->where('id', $reminder)
            ->where('user_id', $user->id)
            ->whereIn(
                'renewal_lead_id',
                $authorizedLeadIds
            );

        $item = (clone $query)->first();

        abort_unless($item, 404);

        if ($item->dismissed_at !== null) {

            return response()->json([

                'success' => true,

                'message' => 'Reminder already dismissed.',
            ]);
        }

        if (
            CarbonImmutable::parse(
                $item->due_at,
                'UTC'
            )->isFuture()
        ) {

            return response()->json([

                'success' => false,

                'message' => 'Reminder is not due yet.',

            ], 422);
        }

        $query
            ->whereNull('dismissed_at')
            ->update([

                'dismissed_at' => now('UTC')
                    ->toDateTimeString(),

                'updated_at' => now(),
            ]);

        return response()->json([

            'success' => true,

            'message' => 'Reminder dismissed successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Common Reminder Response
    |--------------------------------------------------------------------------
    */

    private function formatReminder(object $reminder): array
    {
        $dueAt = CarbonImmutable::parse(
            $reminder->due_at,
            'UTC'
        );

        $localTime = $dueAt->setTimezone(
            'Asia/Kolkata'
        );

        $status = match (true) {

            $reminder->dismissed_at !== null
                => 'dismissed',

            $dueAt->lessThanOrEqualTo(now('UTC'))
                => 'due',

            default => 'pending',
        };

        return [

            'id' => (int) $reminder->id,

            'renewal_lead_id' =>
                (int) $reminder->renewal_lead_id,

            'lead_type' => 'renewal',

            'user_id' => (int) $reminder->user_id,

            'lead_name' => $reminder->lead_name,

            'message' => $reminder->message,

            'remind_at' => $localTime
                ->format('Y-m-d\TH:i'),

            'due_at' => $dueAt->toIso8601String(),

            'formatted_date' => $localTime
                ->format('d M Y'),

            'formatted_time' => $localTime
                ->format('h:i A'),

            'timezone' => 'Asia/Kolkata',

            'status' => $status,

            'is_published' =>
                $reminder->published_at !== null,

            'is_dismissed' =>
                $reminder->dismissed_at !== null,

            'created_at' => $reminder->created_at,
        ];
    }
}