<?php

namespace App\Http\Controllers;

use App\Models\FollowUp;
use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CallHistoryReminderController extends Controller
{
    public function store(Request $request, Lead $lead): JsonResponse
    {
        $user = $request->user();

        abort_unless($user->is_active && $user->can('calling-crm.view'), 403);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'remind_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);

        $dueAt = isset($validated['remind_at'])
            ? CarbonImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $validated['remind_at'],
                'Asia/Kolkata'
            )->utc()
            : null;

        if ($dueAt !== null && $dueAt->lessThanOrEqualTo(now('UTC'))) {
            throw ValidationException::withMessages([
                'remind_at' => 'Choose a future date and time (IST).',
            ]);
        }

        $feedback = DB::transaction(function () use ($user, $lead, $validated, $dueAt): FollowUp {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);

            abort_unless(
                $user->hasRole('super_admin') || (
                    (int) $lead->company_id === (int) $user->company_id
                    && (int) $lead->assigned_to === (int) $user->id
                ),
                403
            );

            return $lead->followUps()->create([
                'company_id' => $lead->company_id,
                'assigned_to' => $lead->assigned_to ?: $user->id,
                'created_by' => $user->id,
                'type' => 'phone',
                'priority' => 'normal',
                'scheduled_at' => $dueAt?->setTimezone(config('app.timezone', 'UTC')),
                'status' => $dueAt === null ? 'completed' : 'pending',
                'completed_at' => $dueAt === null ? now() : null,
                'notes' => $validated['message'],
                'is_feedback' => true,
            ]);
        }, 3);

        return response()->json([
            'message' => $dueAt === null
                ? 'Feedback saved.'
                : 'Feedback saved. Follow-up scheduled for '
                    . $dueAt->setTimezone('Asia/Kolkata')->format('d M Y, h:i A')
                    . ' IST.',
            'data' => [
                'lead_id' => $lead->id,
                'message' => $feedback->notes,
            ],
        ], 201);
    }

    public function due(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->is_active, 403);

        $reminders = DB::table('call_history_reminders')
            ->where('user_id', $user->id)
            ->whereNull('dismissed_at')
            ->where('due_at', '<=', now('UTC')->toDateTimeString())
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'lead_id', 'lead_name', 'message', 'due_at']);

        $leads = Lead::query()
            ->whereIn('id', $reminders->pluck('lead_id')->unique()->values())
            ->with(['leadCategory:id,name', 'assignedUser:id,name'])
            ->get(['id', 'company_id', 'assigned_to', 'name', 'mobile', 'city', 'state', 'category_id', 'call_status'])
            ->keyBy('id');

        $isSuperAdmin = $user->hasRole('super_admin');
        $canViewLeadDetails = $user->can('leads.view');

        $items = $reminders->map(function ($reminder) use (
            $user,
            $leads,
            $isSuperAdmin,
            $canViewLeadDetails
        ) {
            $lead = $leads->get($reminder->lead_id);
            $leadUrl = null;
            $details = null;

            if ($lead && ($isSuperAdmin || (int) $lead->assigned_to === (int) $user->id)) {
                $sameCompany = (int) $lead->company_id === (int) $user->company_id;

                if ($isSuperAdmin || $sameCompany) {
                    $details = [
                        'id' => $lead->id,
                        'name' => $lead->name,
                        'mobile' => $lead->mobile,
                        'location' => implode(', ', array_filter([$lead->city, $lead->state])),
                        'category' => $lead->leadCategory?->name,
                        'employee' => $lead->assignedUser?->name,
                        'call_status' => $lead->call_status,
                    ];
                }

                $leadUrl = $canViewLeadDetails && $sameCompany
                    ? route('leads.show', ['lead' => $lead->id])
                    : route('calling-crm.index', ['lead_id' => $lead->id]) . '#calling-leads';
            }

            return [
                'id' => $reminder->id,
                'lead_name' => $reminder->lead_name,
                'message' => $reminder->message,
                'lead_details' => $details,
                'due_at' => CarbonImmutable::parse($reminder->due_at, 'UTC')
                    ->setTimezone('Asia/Kolkata')->format('d M Y, h:i A') . ' IST',
                'lead_url' => $leadUrl,
                'dismiss_url' => route('calling-crm.reminders.dismiss', [
                    'reminder' => $reminder->id,
                ]),
            ];
        });

        return response()->json(['reminders' => $items])
            ->header('Cache-Control', 'private, no-store');
    }

    public function dismiss(Request $request, int $reminder): Response
    {
        abort_unless($request->user()->is_active, 403);

        DB::table('call_history_reminders')
            ->where('id', $reminder)
            ->where('user_id', $request->user()->id)
            ->whereNull('dismissed_at')
            ->where('due_at', '<=', now('UTC')->toDateTimeString())
            ->update([
                'dismissed_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now(),
            ]);

        return response()->noContent();
    }
}