<?php

namespace App\Support;

use App\Models\RenewalLead;
use App\Models\RenewalLeadPackage;

final class RenewalLeadHistoryData
{
    public static function relations(): array
    {
        return [
            'assignedUser:id,name',
            'packages' => static fn ($packages) => $packages
                ->whereNull('source_removed_at')
                ->whereNull('source_package_deleted_at')
                ->orderByDesc('expiry_date')
                ->orderByDesc('id'),
        ];
    }

    public static function from(RenewalLead $lead): array
    {
        return [
            ...$lead->only([
                'id', 'company_id', 'postimage_user_id', 'name', 'business_name',
                'email', 'phone', 'phone1', 'change_number', 'country', 'state',
                'city', 'pin', 'address', 'gst_number', 'customer_status',
                'call_status', 'assigned_to', 'assigned_by',
            ]),
            'renewal_lead_id' => $lead->id,
            'lead_type' => 'renewal',
            'mobile' => $lead->phone,
            'is_hot' => (bool) $lead->is_hot,
            'start_date' => $lead->start_date?->toDateString(),
            'end_date' => $lead->end_date?->toDateString(),
            'assigned_at' => $lead->assigned_at?->toISOString(),
            'last_called_at' => $lead->last_called_at?->toISOString(),
            'assigned_user' => $lead->assignedUser?->only(['id', 'name']),
            'total_packages' => $lead->packages->count(),
            'packages' => $lead->packages->map(static fn (RenewalLeadPackage $package) => [
                ...$package->only([
                    'id', 'renewal_lead_id', 'postimage_user_package_id',
                    'postimage_package_id', 'package_name', 'package_description',
                    'package_price', 'selling_price', 'package_duration',
                    'package_status', 'invoice_url',
                ]),
                'start_date' => $package->start_date?->toDateString(),
                'expiry_date' => $package->expiry_date?->toDateString(),
            ])->values()->all(),
        ];
    }
}