<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads_packages', function (Blueprint $table) {
            $table->char('package_status', 1)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('renewal_leads_packages')->whereNull('package_status')->exists()) {
            throw new RuntimeException('Resolve unknown package statuses before rollback.');
        }

        Schema::table('renewal_leads_packages', function (Blueprint $table) {
            $table->char('package_status', 1)->nullable(false)->change();
        });
    }
};