<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table): void {
            $table->timestamp('release_at')->nullable()->index();
            $table->timestamp('demo_activity_at')->nullable();
            $table->timestamp('frozen_at')->nullable();
        });

        Schema::create('renewal_lead_refusals', function (Blueprint $table): void {
            $table->foreignId('renewal_lead_id')->constrained('renewal_leads')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['renewal_lead_id', 'user_id']);
        });

        $historicalRefusals = DB::table('renewal_call_histories')
            ->whereNotNull('renewal_lead_id')
            ->whereNotNull('user_id')
            ->where('direction', 'outgoing')
            ->where(fn ($calls) => $calls->whereNull('call_type')
                ->orWhereNotIn('call_type', ['dial', 'dialed']))
            ->whereRaw(
                "LOWER(REPLACE(REPLACE(TRIM(call_status), ' ', '_'), '-', '_')) = ?",
                ['not_interested']
            )
            ->select('renewal_lead_id', 'user_id')
            ->distinct();

        DB::table('renewal_lead_refusals')->insertUsing(
            ['renewal_lead_id', 'user_id'],
            $historicalRefusals
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_lead_refusals');

        Schema::table('renewal_leads', function (Blueprint $table): void {
            $table->dropIndex(['release_at']);
            $table->dropColumn(['release_at', 'demo_activity_at', 'frozen_at']);
        });
    }
};