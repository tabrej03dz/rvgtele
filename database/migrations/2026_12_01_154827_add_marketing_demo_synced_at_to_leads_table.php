<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('marketing_demo_synced_at')->nullable();

            $table->index(
                ['company_id', 'call_status', 'id'],
                'leads_demo_marketing_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_demo_marketing_lookup');
            $table->dropColumn('marketing_demo_synced_at');
        });
    }
};