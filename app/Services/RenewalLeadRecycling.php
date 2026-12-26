<?php

namespace App\Services;

use App\Models\RenewalLead;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
        return (bool) $user->is_active
            && (int) $user->company_id > 0
            && $user->canWorkOnLeads('renewal');
    }

    /**
     * Rotation pool: explicitly configured renewal workers, plus legacy
     * calling employees whose lead_work_type has not yet been set.
     * Inactive accounts, normal-only employees and other companies do
     * not prevent a renewal lead from being called again.
     */
    private static function rotationEmployees(int $companyId): Builder
    {
        return User::query()
            ->where('users.company_id', $companyId)
            ->where('users.is_active', true)
            ->where(function (Builder $users): void {
                $users->where('users.lead_work_type', 'renewal')
                    ->orWhere(function (Builder $legacy): void {
                        $legacy->whereNull('users.lead_work_type')
                            ->whereHas('roles', fn (Builder $roles) => $roles
                                ->whereIn('name', [...self::EMPLOYEE_ROLES, 'sales_executive']));
                    });
            });
    }

    /**
     * Match the existing definition of a previous call: CRM outgoing
     * calls and dial/dialed records. Incoming-only history is not a trial.
     */
    private static function outgoingTrial(Builder|QueryBuilder $history): Builder|QueryBuilder
    {
        return $history->where(function ($calls): void {
            $calls->where('renewal_call_histories.direction', 'outgoing')
                ->orWhereIn('renewal_call_histories.call_type', ['outgoing', 'dial', 'dialed']);
        });
    }

    private static function employeeTrial(Builder $history, int $companyId, int $userId): Builder
    {
        $history->where('renewal_call_histories.company_id', $companyId)
            ->where('renewal_call_histories.user_id', $userId);

        self::outgoingTrial($history);

        return $history;
    }

    /**
     * A lead can go to the current employee if they have never called it,
     * OR if no other eligible renewal employee can make a first attempt.
     *
     * This scope does not remove the caller's refusal, pending-status,
     * assignment, same-day, package, freeze or archive restrictions.
     */
    public static function applyCallerRotation(Builder $query, int $companyId, int $userId): Builder
    {
        $untriedEmployees = self::rotationEmployees($companyId)
            ->where('users.id', '<>', $userId)
            ->whereNotExists(function (QueryBuilder $refusals): void {
                $refusals->selectRaw('1')
                    ->from('renewal_lead_refusals')
                    ->whereColumn('renewal_lead_refusals.renewal_lead_id', 'renewal_leads.id')
                    ->whereColumn('renewal_lead_refusals.user_id', 'users.id');
            })
            ->whereNotExists(function (QueryBuilder $history) use ($companyId): void {
                $history->selectRaw('1')
                    ->from('renewal_call_histories')
                    ->where('renewal_call_histories.company_id', $companyId)
                    ->whereColumn('renewal_call_histories.renewal_lead_id', 'renewal_leads.id')
                    ->whereColumn('renewal_call_histories.user_id', 'users.id');

                self::outgoingTrial($history);
            })
            ->selectRaw('1');

        return $query->where(function (Builder $leads) use ($companyId, $userId, $untriedEmployees): void {
            $leads->whereDoesntHave(
                'callHistories',
                fn (Builder $history) => self::employeeTrial($history, $companyId, $userId)
            )->orWhereNotExists($untriedEmployees->toBase());
        });
    }

    /**
     * Within the existing assigned/unassigned pools, show first-attempt
     * leads before repeat-attempt leads that have completed their rotation.
     */
    public static function prioritizeFirstAttempts(Builder $query, int $companyId, int $userId): Builder
    {
        return $query->withExists([
            'callHistories as called_by_current_employee' => fn (Builder $history) =>
                self::employeeTrial($history, $companyId, $userId),
        ])->orderBy('called_by_current_employee');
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

            if (!$lead->is_renewed) {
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

        if ($lead->is_renewed) {
            return 'This renewal lead has already been renewed.';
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

        // Use the same previous-caller rule for manual and bulk assignment.
        // The caller is eligible again once no other untried worker remains.
        $canRotate = self::applyCallerRotation(
            RenewalLead::query()->whereKey($lead->id),
            (int) $lead->company_id,
            $userId
        )->exists();

        if (!$canRotate) {
            return 'This employee already called the lead. Assign it to an eligible employee who has not called it yet.';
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