<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table): void {
            $table->timestamp('local_deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table): void {
            $table->dropColumn('local_deleted_at');
        });
    }
};
