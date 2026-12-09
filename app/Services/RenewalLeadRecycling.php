<?php

namespace App\Services;

use App\Models\RenewalLead;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RenewalLeadRecycling
{
    private const EMPLOYEE_ROLES = ['employee', 'team_leader', 'telecaller'];

    private const OUTCOMES = [
        'no_answer' => 'no_answer',
        'not_answer' => 'no_answer',
        'not_answered' => 'no_answer',
        'not_anwered' => 'no_answer',
        'no_answered' => 'no_answer',
        'unanswered' => 'no_answer',
        'demo_send' => 'demo_sent',
        'demo_sent' => 'demo_sent',
        'not_interested' => 'not_interested',
    ];

    private const NORMALIZED_STATUS = "LOWER(REPLACE(REPLACE(TRIM(call_status), ' ', '_'), '-', '_'))";

    public static function employees(int $companyId): Builder
    {
        return User::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $roles) => $roles
                ->whereIn('name', self::EMPLOYEE_ROLES))
            ->where(User::leadWorkFilter('renewal'));
    }

    public static function canReceiveLeads(User $user): bool
    {
        return $user->is_active && $user->company_id
            && $user->hasAnyRole(self::EMPLOYEE_ROLES)
            && in_array($user->lead_work_type, [null, 'renewal'], true);
    }

    public static function outcome(string $status): string
    {
        return self::OUTCOMES[self::statusKey($status)] ?? $status;
    }

    public function recordFeedback(RenewalLead $lead, string $status, CarbonInterface $callAt): void
    {
        if (self::outcome($lead->call_status) === 'not_interested') {
            return;
        }

        $lead->last_called_at = $callAt;
        $lead->call_status = $status;

        if ($status === 'not_interested') {
            DB::table('renewal_lead_refusals')->insertOrIgnore([
                'renewal_lead_id' => $lead->id,
                'user_id' => $lead->assigned_to,
            ]);

            $lead->demo_activity_at = null;
            $lead->release_at = now()->addDays(7);

            if (!$lead->is_renewed && $this->everyoneRefused($lead)) {
                $this->returnToPool($lead, true);

                return;
            }
        } elseif ($status === 'demo_sent') {
            $this->extendDemoRetention($lead, now());
        } elseif ($lead->demo_activity_at) {
            $this->extendDemoRetention($lead, $callAt);
        } else {
            $lead->release_at = $status === 'no_answer' ? now()->addHours(24) : null;
        }

        $lead->save();
    }

    public function recordOutgoingCall(RenewalLead $lead, CarbonInterface $callAt): void
    {
        if ($lead->frozen_at || $lead->is_renewed) {
            return;
        }

        if ($lead->demo_activity_at) {
            $this->extendDemoRetention($lead, $callAt);
            $lead->save();
        }
    }

    public function assignmentError(RenewalLead $lead, int $userId): ?string
    {
        if ($lead->frozen_at) {
            return 'This renewal lead is frozen.';
        }

        if (DB::table('renewal_lead_refusals')
            ->where('renewal_lead_id', $lead->id)
            ->where('user_id', $userId)
            ->exists()) {
            return 'This employee already recorded Not Interested for this renewal lead.';
        }

        if ($lead->demo_activity_at || $lead->release_at || isset(self::OUTCOMES[self::statusKey($lead->call_status)])) {
            return 'This renewal lead is still in its current assignment period.';
        }

        return null;
    }

    public function candidates(CarbonInterface $asOf): Builder
    {
        return RenewalLead::query()
            ->openForCalling()
            ->whereNull('source_archived_at')
            ->where('is_renewed', false)
            ->where(function (Builder $leads) use ($asOf): void {
                $leads->where('release_at', '<=', $asOf)
                    ->orWhere(fn (Builder $legacy) => $legacy
                        ->whereNull('release_at')
                        ->whereIn(DB::raw(self::NORMALIZED_STATUS), array_keys(self::OUTCOMES)));
            });
    }

    public function process(RenewalLead $lead, CarbonInterface $asOf): ?string
    {
        if (!$lead->release_at) {
            $this->initializeLegacyPeriod($lead);
        }

        $freeze = self::outcome($lead->call_status) === 'not_interested'
            && $this->everyoneRefused($lead);

        if ($freeze || !$lead->assigned_to || $lead->release_at->lessThanOrEqualTo($asOf)) {
            $this->returnToPool($lead, $freeze);

            return $freeze ? 'frozen' : 'released';
        }

        $lead->save();

        return null;
    }

    public function initializeLegacyDemo(RenewalLead $lead): void
    {
        if (!$lead->release_at && self::outcome($lead->call_status) === 'demo_sent') {
            $this->initializeLegacyPeriod($lead);
        }
    }

    private function initializeLegacyPeriod(RenewalLead $lead): void
    {
        $outcome = self::outcome($lead->call_status);
        $statusKeys = array_keys(self::OUTCOMES, $outcome, true);

        $feedback = $lead->callHistories()
            ->where('company_id', $lead->company_id)
            ->when($outcome !== 'not_interested', fn ($calls) => $calls->where('user_id', $lead->assigned_to))
            ->where('direction', 'outgoing')
            ->where(fn (Builder $calls) => $calls->whereNull('call_type')
                ->orWhereNotIn('call_type', ['dial', 'dialed']))
            ->whereIn(DB::raw(self::NORMALIZED_STATUS), $statusKeys)
            ->latest('call_at')
            ->latest('id')
            ->first();

        $feedbackAt = $feedback?->updated_at ?? $feedback?->created_at
            ?? $lead->last_called_at ?? $lead->assigned_at ?? $lead->created_at ?? now();

        if ($outcome === 'demo_sent') {
            $lastOutgoing = $lead->callHistories()
                ->where('company_id', $lead->company_id)
                ->where('user_id', $lead->assigned_to)
                ->where('direction', 'outgoing')
                ->max('call_at');

            $activityAt = $lastOutgoing ? $feedbackAt->copy()->max($lastOutgoing) : $feedbackAt;
            $this->extendDemoRetention($lead, $activityAt);
        } else {
            $lead->release_at = $outcome === 'not_interested'
                ? $feedbackAt->copy()->addDays(7)
                : $feedbackAt->copy()->addHours(24);
        }
    }

    private function extendDemoRetention(RenewalLead $lead, CarbonInterface $activityAt): void
    {
        if (!$lead->demo_activity_at || $activityAt->greaterThan($lead->demo_activity_at)) {
            $lead->demo_activity_at = $activityAt;
            $lead->release_at = $activityAt->copy()->addMonthNoOverflow();
        }
    }

    private function everyoneRefused(RenewalLead $lead): bool
    {
        $employees = self::employees((int) $lead->company_id)->pluck('users.id');

        $refusals = DB::table('renewal_lead_refusals')
            ->where('renewal_lead_id', $lead->id)
            ->lockForUpdate()
            ->pluck('user_id');

        return $employees->isNotEmpty() && $employees->diff($refusals)->isEmpty();
    }

    private function returnToPool(RenewalLead $lead, bool $freeze): void
    {
        $lead->forceFill([
            'assigned_to' => null,
            'assigned_by' => null,
            'assigned_at' => null,
            'call_status' => $freeze ? 'frozen' : 'pending',
            'release_at' => null,
            'demo_activity_at' => null,
            'frozen_at' => $freeze ? now() : null,
        ])->save();
    }

    private static function statusKey(string $status): string
    {
        return str_replace([' ', '-'], '_', strtolower(trim($status)));
    }
}