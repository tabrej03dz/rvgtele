<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (
            DB::table('call_histories')
                ->whereNotNull('renewal_lead_id')
                ->exists()
        ) {
            throw new RuntimeException(
                'Renewal call history exists. Migrate these records first.'
            );
        }

        Schema::table('call_histories', function (Blueprint $table) {

            $table->dropConstrainedForeignId('renewal_lead_id');

        });
    }

    public function down(): void
    {
        Schema::table('call_histories', function (Blueprint $table) {

            $table->foreignId('renewal_lead_id')
                ->nullable()
                ->constrained('renewal_leads')
                ->nullOnDelete();

        });
    }
};