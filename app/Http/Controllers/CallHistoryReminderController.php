<?php

namespace App\Http\Controllers;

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

        abort_unless(
            $user->is_active && (
                $user->hasRole('super_admin') || (int) $lead->assigned_to === (int) $user->id
            ),
            403
        );

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'remind_at' => ['required', 'date_format:Y-m-d\TH:i'],
        ]);

        $dueAt = CarbonImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $validated['remind_at'],
            'Asia/Kolkata'
        )->utc();

        if ($dueAt->lessThanOrEqualTo(now('UTC'))) {
            throw ValidationException::withMessages([
                'remind_at' => 'Choose a future date and time (IST).',
            ]);
        }

        $now = now();

        DB::table('call_history_reminders')->insert([
            'user_id' => $user->id,
            'lead_id' => $lead->id,
            'lead_name' => $lead->name ?: "Lead #{$lead->id}",
            'message' => $validated['message'],
            'due_at' => $dueAt->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'message' => 'Reminder set for '
                . $dueAt->setTimezone('Asia/Kolkata')->format('d M Y, h:i A')
                . ' IST.',
        ], 201);
    }

    public function due(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);

        $reminders = DB::table('call_history_reminders')
            ->where('user_id', $request->user()->id)
            ->whereNull('dismissed_at')
            ->where('due_at', '<=', now('UTC')->toDateTimeString())
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'lead_name', 'message'])
            ->map(fn ($reminder) => [
                'id' => $reminder->id,
                'lead_name' => $reminder->lead_name,
                'message' => $reminder->message,
                'dismiss_url' => route('calling-crm.reminders.dismiss', [
                    'reminder' => $reminder->id,
                ]),
            ]);

        return response()->json(['reminders' => $reminders])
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