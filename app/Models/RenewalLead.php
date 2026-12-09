<?php

namespace App\Models;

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
        ];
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
        return $this->belongsTo(
            User::class,
            'assigned_to'
        );
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'assigned_by'
        );
    }

public function callHistories(): HasMany
{
    return $this->hasMany(
        RenewalCallHistory::class,
        'renewal_lead_id'
    );
}
}