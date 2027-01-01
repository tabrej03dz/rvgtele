<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use App\Services\CallingActivityService;

class CallingActivityController extends Controller
{
    public function callStarted(Request $request): Response
    {
        $data = $request->validate([
            'activity_at' => ['required', 'integer'],
            'lead_type' => ['nullable', 'in:normal,renewal'],
            'call_type' => ['nullable', 'in:outgoing,dialed,dial'],
        ]);

        $now = CarbonImmutable::now(config('app.timezone'));
        $at = CarbonImmutable::createFromTimestamp(
            (int) $data['activity_at'],
            $now->timezone
        );

        abort_if(
            $at->lessThan($now->subMinutes(2))
                || $at->getTimestamp() > $now->getTimestamp(),
            422,
            'activity_at must be a recent Unix timestamp in seconds.',
        );

        $configuredType = $request->user()->lead_work_type;
        $type = $data['lead_type'] ?? (
            in_array($configuredType, ['normal', 'renewal'], true) ? $configuredType : 'normal'
        );

        // Explicit manual dial events belong to the configured work type.
        if (in_array($data['call_type'] ?? null, ['dialed', 'dial'], true)
            && in_array($configuredType, ['normal', 'renewal'], true)) {
            $type = $configuredType;
        }

        abort_unless(
            $request->user()->canWorkOnLeads($type),
            403,
            'Your account is not assigned to this lead type.'
        );

        // Both workers share a single activity timer, irrespective of the open module.
        $renewal = $type === 'renewal' && $configuredType !== 'both';
        $stateTable = CallingActivityService::stateTable($renewal);

        DB::transaction(function () use ($request, $at, $renewal, $stateTable): void {
            $user = User::query()
                ->whereKey($request->user()->id)
                ->where('is_active', 1)
                ->whereNotNull('company_id')
                ->when($renewal, fn ($query) => $query
                    ->whereExists(CallingActivityService::renewalAssignments()))
                ->lockForUpdate()
                ->firstOrFail();

            DB::table($stateTable)->insertOrIgnore(['user_id' => $user->id]);

            DB::table($stateTable)
                ->where('user_id', $user->id)
                ->where(function ($query) use ($at) {
                    $query->whereNull('last_call_activity_at')
                        ->orWhere('last_call_activity_at', '<', $at);
                })
                ->update(['last_call_activity_at' => $at]);
        }, 3);

        return response()->noContent();
    }
}