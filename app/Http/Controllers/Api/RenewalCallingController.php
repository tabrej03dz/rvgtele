<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RenewalLead;
use App\Models\RenewalCallHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class RenewalCallingController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'call_status' => 'nullable|string|max:255',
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

        if (!empty($filters['call_status'])) {

            $query->where(
                'call_status',
                $filters['call_status']
            );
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
                'assigned_to' => $lead->assigned_to,
                'last_called_at' => $lead->last_called_at,
                'call_histories_count' => $lead->call_histories_count,
                'packages' => $lead->packages,
            ];
        });

        return response()->json($leads);
    }

    public function callStatus(
        Request $request,
        int $renewalLead
    ) {
        $user = $request->user();

        $validated = $request->validate([
            'mobile' => ['nullable', 'string', 'max:30'],

            'call_status' => ['required', 'string', 'max:255'],

            'direction' => ['nullable', 'in:incoming,outgoing'],

            'call_type' => [
                'nullable',
                'in:incoming,outgoing,missed,rejected'
            ],

            'call_duration' => ['nullable', 'integer', 'min:0'],

            'call_at' => ['nullable', 'date_format:Y-m-d H:i:s'],

            'remarks' => ['nullable', 'string', 'max:10000'],

            'client_call_id' => ['required', 'uuid'],

            'recording' => [
                'nullable',
                'file',
                'mimes:mp3,wav,m4a,ogg,webm,mp4,3gp,amr',
                'max:20480',
            ],
        ]);

        $recordingPath = null;

        try {

            $result = DB::transaction(function () use (
                $request,
                $user,
                $validated,
                $renewalLead,
                &$recordingPath
            ) {

                $lead = $this->assignedLeads($request)
                    ->whereKey($renewalLead)
                    ->lockForUpdate()
                    ->firstOrFail();

                $mobile = $this->normalize(
                    $validated['mobile'] ?? $lead->phone
                );

                $allowedNumbers = array_filter([
                    $this->normalize($lead->phone),
                    $this->normalize($lead->phone1),
                    $this->normalize($lead->change_number),
                ]);

                if (
                    $mobile === ''
                    || !in_array($mobile, $allowedNumbers, true)
                ) {

                    throw ValidationException::withMessages([
                        'mobile' => 'Mobile does not match renewal lead.',
                    ]);
                }

                $existing = RenewalCallHistory::query()

                    ->where('user_id', $user->id)

                    ->where(
                        'client_call_id',
                        $validated['client_call_id']
                    )

                    ->first();

                if ($existing) {

                    if (
                        (int) $existing->renewal_lead_id !== $lead->id
                        || $existing->mobile !== $mobile
                    ) {

                        throw ValidationException::withMessages([
                            'client_call_id' => 'Call ID already used.',
                        ]);
                    }

                    return [
                        'history' => $existing,
                        'duplicate' => true,
                    ];
                }

                $callAt = !empty($validated['call_at'])

                    ? Carbon::createFromFormat(
                        'Y-m-d H:i:s',
                        $validated['call_at'],
                        config('app.timezone')
                    )

                    : now();

                if ($request->hasFile('recording')) {

                    $recordingPath = $request
                        ->file('recording')
                        ->store(
                            'renewal_call_recordings',
                            'local'
                        );

                    if (!$recordingPath) {
                        throw new \RuntimeException(
                            'Recording upload failed.'
                        );
                    }
                }

                $callType = $validated['call_type'] ?? null;

                $direction = $validated['direction']

                    ?? (
                        in_array(
                            $callType,
                            ['incoming', 'missed', 'rejected'],
                            true
                        )

                        ? 'incoming'

                        : 'outgoing'
                    );

                $callType = $callType ?? $direction;

                $history = RenewalCallHistory::create([
                    'company_id' => $lead->company_id,

                    'renewal_lead_id' => $lead->id,

                    'user_id' => $user->id,

                    'mobile' => $mobile,

                    'call_status' => $validated['call_status'],

                    'direction' => $direction,

                    'call_type' => $callType,

                    'call_duration' => $validated['call_duration'] ?? 0,

                    'call_at' => $callAt,

                    'remarks' => $validated['remarks'] ?? null,

                    'recording' => $recordingPath,

                    'client_call_id' => $validated['client_call_id'],
                ]);

                if (
                    !$lead->last_called_at

                    || $callAt->greaterThanOrEqualTo(
                        $lead->last_called_at
                    )
                ) {

                    $lead->update([
                        'call_status' => $validated['call_status'],

                        'last_called_at' => $callAt,
                    ]);
                }

                return [
                    'history' => $history,
                    'duplicate' => false,
                ];
            });

        } catch (\Throwable $exception) {

            if ($recordingPath) {

                Storage::disk('local')->delete($recordingPath);
            }

            throw $exception;
        }

        $history = $result['history'];

        return response()->json([
            'success' => true,

            'duplicate' => $result['duplicate'],

            'message' => 'Renewal call saved successfully.',

            'data' => $this->historyData($history),
        ]);
    }

    public function history(
        Request $request,
        int $renewalLead
    ) {
        $lead = $this->assignedLeads($request)
            ->findOrFail($renewalLead);

        $histories = $lead->callHistories()

            ->where('company_id', $lead->company_id)

            ->with('user:id,name')

            ->orderByDesc('call_at')

            ->orderByDesc('id')

            ->paginate(50);

        $histories->through(
            fn (RenewalCallHistory $call) =>
                $this->historyData($call)
        );

        return response()->json($histories)
            ->header('Cache-Control', 'private, no-store');
    }

    public function recording(
        Request $request,
        int $renewalLead,
        int $history
    ) {
        $lead = $this->assignedLeads($request)
            ->findOrFail($renewalLead);

        $call = $lead->callHistories()

            ->where('company_id', $lead->company_id)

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

        $mime = match (
            strtolower(pathinfo($path, PATHINFO_EXTENSION))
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

    private function historyData(
        RenewalCallHistory $call
    ): array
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

                ? route('api.renewal-leads.recording', [
                    'renewalLead' => $call->renewal_lead_id,
                    'history' => $call->id,
                ])

                : null,
        ];
    }

    private function normalize($number): string
    {
        $digits = preg_replace(
            '/\D+/',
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

        return preg_match('/^[6-9][0-9]{9}$/', $digits)
            ? $digits
            : '';
    }
}