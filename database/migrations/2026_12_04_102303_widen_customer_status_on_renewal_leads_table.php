<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table) {
            $table->string('customer_status', 8)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('renewal_leads')->whereIn('customer_status', ['new', 'inactive'])->exists()) {
            throw new RuntimeException(
                'Convert extended customer statuses before rolling back this migration.'
            );
        }

        Schema::table('renewal_leads', function (Blueprint $table) {
            $table->char('customer_status', 1)->nullable()->change();
        });
    }
};