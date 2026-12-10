<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RenewalCallHistory extends Model
{
    protected $table = 'renewal_call_histories';

    protected $fillable = [
        'company_id',
        'renewal_lead_id',
        'user_id',
        'mobile',
        'call_status',
        'direction',
        'call_type',
        'call_duration',
        'call_at',
        'recording',
        'remarks',
        'client_call_id',
    ];

    protected $casts = [
        'call_at' => 'datetime',
        'call_duration' => 'integer',
    ];

        public function isDialedCall(): bool
    {
        return in_array($this->call_type, ['dialed', 'dial'], true);
    }

    public function mobileCallNumberFor(User $user): ?string
    {
        if (!$user->is_active || !$user->canWorkOnLeads('renewal')) {
            return null;
        }

        $canManageRenewals = $user->hasAnyRole(['super_admin', 'owner', 'admin']);
        $isDialed = $this->isDialedCall();
        $isOwnDialedCall = $isDialed && (int) $this->user_id === (int) $user->id;
        $lead = $this->renewalLead;

        if ($lead) {
            if (
                (int) $lead->company_id !== (int) $this->company_id
                || $lead->source_archived_at !== null
                || $lead->frozen_at !== null
                || (!$canManageRenewals
                    && !$isOwnDialedCall
                    && (int) $lead->assigned_to !== (int) $user->id)
            ) {
                return null;
            }
        } elseif (
            $this->renewal_lead_id !== null
            || !$isDialed
            || (!$canManageRenewals && !$isOwnDialedCall)
        ) {
            return null;
        }

        $number = $isDialed ? $this->mobile : $lead->phone;
        $mobile = preg_replace('/[^0-9]/', '', (string) $number);

        if (strlen($mobile) === 12 && str_starts_with($mobile, '91')) {
            $mobile = substr($mobile, 2);
        } elseif (strlen($mobile) === 11 && str_starts_with($mobile, '0')) {
            $mobile = substr($mobile, 1);
        }

        return preg_match('/^[6-9][0-9]{9}$/', $mobile) ? $mobile : null;
    }


    public function renewalLead(): BelongsTo
    {
        return $this->belongsTo(
            RenewalLead::class,
            'renewal_lead_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(
            Company::class,
            'company_id'
        );
    }
}