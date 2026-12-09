<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->dropForeign(['renewal_lead_id']);
        });

        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->unsignedBigInteger('renewal_lead_id')->nullable()->change();
        });

        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->foreign('renewal_lead_id')
                ->references('id')
                ->on('renewal_leads')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('renewal_call_histories')->whereNull('renewal_lead_id')->exists()) {
            throw new \RuntimeException(
                'Link unmatched renewal call histories before rolling back.'
            );
        }

        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->dropForeign(['renewal_lead_id']);
        });

        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->unsignedBigInteger('renewal_lead_id')->nullable(false)->change();
        });

        Schema::table('renewal_call_histories', function (Blueprint $table) {
            $table->foreign('renewal_lead_id')
                ->references('id')
                ->on('renewal_leads')
                ->restrictOnDelete();
        });
    }
};