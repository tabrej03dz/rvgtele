<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_ups', function (Blueprint $table): void {
            $table->dateTime('scheduled_at')->nullable()->change();
            $table->boolean('is_feedback')->default(false);
            $table->unsignedBigInteger('legacy_call_reminder_id')->nullable()->unique();
            $table->index(['lead_id', 'created_at', 'id'], 'follow_ups_lead_created_id_index');
        });

        DB::transaction(function (): void {
            DB::table('call_history_reminders as reminders')
                ->join('leads', 'leads.id', '=', 'reminders.lead_id')
                ->select([
                    'reminders.id',
                    'reminders.lead_id',
                    'reminders.user_id',
                    'reminders.message',
                    'reminders.created_at',
                    'reminders.updated_at',
                    'leads.company_id',
                ])
                ->chunkById(500, function ($reminders): void {
                    $rows = $reminders->map(function (object $reminder): array {
                        $createdAt = $reminder->created_at ?? $reminder->updated_at ?? now();

                        // Keep the original reminder schedule in its existing notification flow.
                        return [
                            'legacy_call_reminder_id' => $reminder->id,
                            'company_id' => $reminder->company_id,
                            'lead_id' => $reminder->lead_id,
                            'assigned_to' => $reminder->user_id,
                            'created_by' => $reminder->user_id,
                            'type' => 'phone',
                            'status' => 'completed',
                            'priority' => 'normal',
                            'is_feedback' => true,
                            'notes' => $reminder->message,
                            'scheduled_at' => null,
                            'completed_at' => $createdAt,
                            'created_at' => $createdAt,
                            'updated_at' => $reminder->updated_at ?? $createdAt,
                        ];
                    })->all();

                    DB::table('follow_ups')->insert($rows);
                }, 'reminders.id', 'id');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('follow_ups')->whereNotNull('legacy_call_reminder_id')->delete();

            DB::table('follow_ups')->whereNull('scheduled_at')->update([
                'scheduled_at' => DB::raw('COALESCE(completed_at, created_at, CURRENT_TIMESTAMP)'),
            ]);
        });

        Schema::table('follow_ups', function (Blueprint $table): void {
            $table->dropIndex('follow_ups_lead_created_id_index');
            $table->dropUnique(['legacy_call_reminder_id']);
            $table->dropColumn(['is_feedback', 'legacy_call_reminder_id']);
            $table->dateTime('scheduled_at')->nullable(false)->change();
        });
    }
};
