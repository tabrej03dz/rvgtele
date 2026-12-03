<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RenewalLeadPackage extends Model
{
    protected $table = 'renewal_leads_packages';

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'expiry_date' => 'date',
            'package_price' => 'decimal:2',
            'source_created_at' => 'datetime',
            'source_updated_at' => 'datetime',
            'source_package_deleted_at' => 'datetime',
            'source_removed_at' => 'datetime',
        ];
    }

    public function renewalLead(): BelongsTo
    {
        return $this->belongsTo(RenewalLead::class);
    }
}