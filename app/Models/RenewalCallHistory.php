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