<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;

class Lead extends Model
{
    use SoftDeletes;

    protected $guarded = [];


    public const SALE_CALL_STATUS = 'marked_as_sale';

    public function markSaleWithCallStatus(int $saleStatusId): bool
    {
        $changes = [
            'lead_status_id' => $saleStatusId,
            'call_status' => self::SALE_CALL_STATUS,
        ];

        if ($this->call_status !== self::SALE_CALL_STATUS) {
            $customData = $this->custom_data ?? [];
            $customData['call_status_before_sale'] = $this->call_status;
            $changes['custom_data'] = $customData;
        }

        return $this->update($changes);
    }

    public function unmarkSaleWithCallStatus(int $normalStatusId): bool
    {
        $changes = ['lead_status_id' => $normalStatusId];

        if ($this->call_status === self::SALE_CALL_STATUS) {
            $customData = $this->custom_data ?? [];
            $changes['call_status'] = $customData['call_status_before_sale'] ?? 'pending';

            unset($customData['call_status_before_sale']);
            $changes['custom_data'] = $customData;
        }

        return $this->update($changes);
    }

    protected function casts(): array
    {
        return [
            'next_follow_up_at'    => 'datetime',
            'expected_closing_date' => 'date',
            'last_contact_at'      => 'datetime',
            'custom_data'          => 'array',
            'do_not_call'          => 'boolean',
            'demo_send' => 'boolean',
            'demo_sent_at' => 'datetime',
        ];
    }


    public function callLogs()
{
    return $this->hasMany(CallLog::class);
}

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function calls()
    {
        return $this->hasMany(CallLog::class);
    }

    public function followUps()
    {
        return $this->hasMany(FollowUp::class);
    }

    public function notes()
    {
        return $this->hasMany(Note::class);
    }

    public function assignments()
    {
        return $this->hasMany(LeadAssignment::class);
    }

    public function pipelineStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'pipeline_stage_id'
        );
    }

    public function assignedUser()
    {
        return $this->belongsTo(
            User::class,
            'assigned_to'
        );
    }

    public function source()
    {
        return $this->belongsTo(
            LeadSource::class,
            'lead_source_id'
        );
    }

    public function status()
    {
        return $this->belongsTo(
            LeadStatus::class,
            'lead_status_id'
        );
    }

    public function scopeWithoutSale(Builder $query): Builder
{
    return $query->whereDoesntHave('status', function (Builder $statusQuery) {
        $statusQuery->where('is_converted', true);
    });
}

    public function team()
    {
        return $this->belongsTo(
            Team::class,
            'team_id'
        );
    }

    public function stage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'pipeline_stage_id'
        );
    }

    public function labels()
    {
        return $this->belongsToMany(
            LeadLabel::class,
            'lead_label_lead'
        )->withTimestamps();
    }

    public function latestCall()
    {
        return $this->hasOne(CallLog::class)->latestOfMany();
    }

    public function latestNote()
    {
        return $this->hasOne(Note::class)->latestOfMany();
    }

    public function latestFollowUp()
    {
        return $this->hasOne(FollowUp::class)->latestOfMany();
    }

    public function leadCategory()
    {
        return $this->belongsTo(
            Category::class,
            'category_id'
        );
    }

    public function callHistories()
    {
        return $this->hasMany(
            \App\Models\CallHistory::class,
            'lead_id',
            'id'
        );
    }

}
