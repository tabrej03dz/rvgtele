<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_push_recipients', function (Blueprint $table): void {
            $table->timestamp('admin_copied_at')->nullable();
        });

        Schema::table('employee_push_notifications', function (Blueprint $table): void {
            $table->boolean('is_admin_copy')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('employee_push_recipients', function (Blueprint $table): void {
            $table->dropColumn('admin_copied_at');
        });

        Schema::table('employee_push_notifications', function (Blueprint $table): void {
            $table->dropColumn('is_admin_copy');
        });
    }
};