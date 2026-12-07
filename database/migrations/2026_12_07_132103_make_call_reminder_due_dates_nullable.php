<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['call_history_reminders', 'renewal_call_reminders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dateTime('due_at')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        $tables = ['call_history_reminders', 'renewal_call_reminders'];

        foreach ($tables as $tableName) {
            if (DB::table($tableName)->whereNull('due_at')->exists()) {
                throw new \RuntimeException('Cannot roll back while undated reminder remarks exist.');
            }
        }

        foreach ($tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dateTime('due_at')->nullable(false)->change();
            });
        }
    }
};