<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RenewalLead extends Model
{
    protected $fillable = [
        'name', 'business_name', 'email', 'phone', 'phone1', 'change_number',
        'country', 'state', 'city', 'pin', 'address', 'gst_number',
        'start_date', 'end_date', 'customer_status',
    ];

    protected function casts(): array
    {
        return [
            'source_revision' => 'integer',
            'source_archived_at' => 'datetime',
            'start_date' => 'date',
            'end_date' => 'date',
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
}