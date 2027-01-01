<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RenewalLead extends Model
{
    protected $fillable = [
        'name',
        'business_name',
        'email',
        'phone',
        'phone1',
        'change_number',
        'country',
        'state',
        'city',
        'pin',
        'address',
        'gst_number',
        'start_date',
        'end_date',
        'customer_status',
        'assigned_to',
        'assigned_by',
        'assigned_at',
        'call_status',
        'last_called_at',
    ];

    protected function casts(): array
    {
        return [
            'source_revision' => 'integer',
            'is_hot' => 'boolean',
            'is_renewed' => 'boolean',
            'source_archived_at' => 'datetime',
            'start_date' => 'date',
            'end_date' => 'date',
            'assigned_at' => 'datetime',
            'last_called_at' => 'datetime',
            'release_at' => 'datetime',
            'demo_activity_at' => 'datetime',
            'frozen_at' => 'datetime',
        ];
    }

    public static function canRequestDeletion(User $user): bool
    {
        if (!$user->is_active) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return (int) config('postimage_renewals.company_id') > 0;
        }

        if ((int) $user->company_id < 1) {
            return false;
        }

        if ($user->hasAnyRole(['owner', 'admin'])) {
            return $user->can('leads.delete');
        }

        // Employees may delete only their own assigned renewal leads.
        return in_array($user->lead_work_type, ['renewal', 'both'], true);
    }

    public function canBeDeletedBy(User $user): bool
    {
        if (!self::canRequestDeletion($user)) {
            return false;
        }

        $companyId = $user->hasRole('super_admin')
            ? (int) config('postimage_renewals.company_id')
            : (int) $user->company_id;

        return (int) $this->company_id === $companyId
            && $this->source_archived_at === null
            && $this->local_deleted_at === null
            && $this->frozen_at === null
            && !$this->is_renewed
            && (
                $user->hasAnyRole(['super_admin', 'owner', 'admin'])
                || (int) $this->assigned_to === (int) $user->id
            );
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(RenewalLeadPackage::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function scopeOpenForCalling(Builder $query): Builder
    {
        return $query->whereNull('frozen_at');
    }

    public function scopeWithoutRefusalFrom(Builder $query, int $userId): Builder
    {
        return $query->whereNotExists(fn ($refusals) => $refusals
            ->selectRaw('1')
            ->from('renewal_lead_refusals')
            ->whereColumn('renewal_lead_refusals.renewal_lead_id', 'renewal_leads.id')
            ->where('renewal_lead_refusals.user_id', $userId));
    }

    public function callHistories(): HasMany
    {
        return $this->hasMany(RenewalCallHistory::class, 'renewal_lead_id');
    }
}