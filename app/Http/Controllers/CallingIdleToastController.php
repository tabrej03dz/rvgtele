<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\RenewalLead;
use App\Services\CallingActivityService;
use App\Services\HrmsAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CallingIdleToastController extends Controller
{
    public function __invoke(
        Request $request,
        CallingActivityService $activity,
        HrmsAttendanceService $attendance
    ): JsonResponse {
        $user = $request->user();
        $now = CarbonImmutable::now(config('app.timezone', 'UTC'))->startOfSecond();
        $day = $now->setTimezone('Asia/Kolkata')->toDateString();
        $sessionKey = 'calling_idle_toast.' . $user->id;
        $hidden = fn () => $this->reply(false);

        // Never accept another employee's ID from the browser.
        if (!$user->is_active
            || !$user->company_id
            || (int) $user->hrms_id <= 0
            || !$user->hasAnyRole(config('call_idle_reminders.roles', []))
            || $request->session()->has('impersonator_id')) {
            $request->session()->forget($sessionKey);

            return $hidden();
        }

        [$shiftStart, $shiftEnd] = $activity->shift($now);

        if ($now->lessThan($shiftStart) || $now->greaterThanOrEqualTo($shiftEnd)) {
            $request->session()->forget($sessionKey);

            return $hidden();
        }

        if ($activity->isLunch($now)) {
            return $hidden();
        }

        $companyId = (int) $user->company_id;
        $userId = (int) $user->id;

        $normal = $user->canWorkOnLeads('normal')
            && Lead::query()
                ->where('company_id', $companyId)
                ->where('assigned_to', $userId)
                ->withoutSale()
                ->where('do_not_call', false)
                ->where(fn ($q) => $q->whereNull('call_status')
                    ->orWhereNotIn('call_status', [Lead::SALE_CALL_STATUS, 'not_interested']))
                ->exists();

        $renewal = $user->canWorkOnLeads('renewal')
            && RenewalLead::query()
                ->where('company_id', $companyId)
                ->where('assigned_to', $userId)
                ->whereNull('source_archived_at')
                ->where('is_renewed', false)
                ->openForCalling()
                ->exists();

        if (!$normal && !$renewal) {
            $request->session()->forget($sessionKey);

            return $hidden();
        }

        // HRMS returns true only when currently checked in.
        // On network/API failure, hide rather than show a false inactivity warning.
        try {
            $working = $attendance->workStatus((int) $user->hrms_id);
        } catch (\Throwable $exception) {
            report($exception);

            return $hidden();
        }

        if ($working !== true) {
            if ($working === false) {
                $request->session()->forget($sessionKey);
            }

            return $hidden();
        }

        $dayStart = $now->setTimezone('Asia/Kolkata')->startOfDay()->setTimezone($now->timezone);
        $historyTime = 'COALESCE(call_at, created_at)';
        $candidates = [];
        $workStarts = [];

        // Include both modules for users eligible for both, even when current
        // assignments exist in just one module.
        foreach (['normal', 'renewal'] as $type) {
            if (!$user->canWorkOnLeads($type)) {
                continue;
            }

            $isRenewal = $type === 'renewal';
            $state = DB::table(CallingActivityService::stateTable($isRenewal))
                ->where('user_id', $userId)
                ->first();

            if ($state?->work_started_at) {
                $workStart = $this->date($state->work_started_at, $now);

                if ($workStart->betweenIncluded($shiftStart, $now)) {
                    $workStarts[] = $workStart;
                }
            }

            if ($state?->last_call_activity_at) {
                $candidates[] = $state->last_call_activity_at;
            }

            $history = DB::table($isRenewal ? 'renewal_call_histories' : 'call_histories')
                ->where('user_id', $userId)
                ->whereRaw("{$historyTime} BETWEEN ? AND ?", [$dayStart, $now])
                ->whereRaw("COALESCE(call_type, '') <> ?", ['manual_status']);

            if ($isRenewal) {
                $history->where('company_id', $companyId)->where(function ($q) {
                    $q->where('direction', 'outgoing')
                        ->orWhere(fn ($legacy) => $legacy->whereNull('direction')
                            ->whereIn('call_type', ['dialed', 'dial']));
                });
            } else {
                $history->where(function ($q) {
                    $q->where('direction', 'outgoing')
                        ->orWhere(function ($legacy) {
                            $legacy->whereNull('direction')
                                ->where(fn ($types) => $types->whereNull('call_type')
                                    ->orWhereIn('call_type', ['outgoing', 'dialed', 'dial']));
                        });
                });
            }

            $candidates[] = $history->max(DB::raw($historyTime));
            $candidates[] = $activity->latestOtherModuleDialedCall($userId, $isRenewal, $now);

            if (!$isRenewal) {
                $logTime = 'COALESCE(l.ended_at, l.started_at, l.created_at)';
                // Preserve the existing rule that a manual demo-only log
                // without device call evidence is not an actual phone call.
                $candidates[] = DB::table('call_logs as l')
                    ->leftJoin('call_dispositions as d', 'd.id', '=', 'l.call_disposition_id')
                    ->where('l.user_id', $userId)
                    ->where('l.company_id', $companyId)
                    ->where('l.direction', 'outgoing')
                    ->whereRaw("{$logTime} BETWEEN ? AND ?", [$dayStart, $now])
                    ->whereRaw("NOT (
                        COALESCE(LOWER(TRIM(d.name)), '') = 'demo'
                        AND l.device_call_key IS NULL
                        AND COALESCE(l.duration_seconds, 0) = 0
                        AND COALESCE(l.started_at, '') = COALESCE(l.ended_at, '')
                    )")
                    ->max(DB::raw($logTime));
            }
        }

        // Use the detected working-session start from the existing idle system.
        // If no working-session state exists, begin measuring from the first
        // confirmed-working web check instead of counting overnight/off time.
        $anchor = $shiftStart;
        if ($workStarts !== []) {
            foreach ($workStarts as $start) {
                if ($start->greaterThan($anchor)) {
                    $anchor = $start;
                }
            }
        } else {
            $saved = $request->session()->get($sessionKey);
            if (!is_array($saved) || ($saved['day'] ?? null) !== $day) {
                $saved = ['day' => $day, 'started_at' => $now->getTimestamp()];
                $request->session()->put($sessionKey, $saved);
            }

            $firstSeen = CarbonImmutable::createFromTimestamp((int) $saved['started_at'], $now->timezone);
            if ($firstSeen->betweenIncluded($shiftStart, $now)) {
                $anchor = $firstSeen;
            }
        }

        foreach ($candidates as $value) {
            if ($value === null) {
                continue;
            }

            $at = $this->date($value, $now);
            if ($at->betweenIncluded($dayStart, $now) && $at->greaterThan($anchor)) {
                $anchor = $at;
            }
        }

        $idle = $activity->callIdleSeconds($anchor, $now);

        return $this->reply($idle >= 600, intdiv($idle, 60));
    }

    private function date(mixed $value, CarbonImmutable $now): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $now->timezone);
    }

    private function reply(bool $show, int $minutes = 0): JsonResponse
    {
        return response()->json([
            'show' => $show,
            'idle_minutes' => $minutes,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }
}
