<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table) {

            $table->foreignId('assigned_to')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('assigned_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('assigned_at')->nullable();

            $table->string('call_status', 255)
                ->default('pending');

            $table->timestamp('last_called_at')->nullable();

            $table->index(['company_id', 'assigned_to']);
        });

        Schema::table('call_histories', function (Blueprint $table) {

            $table->foreignId('renewal_lead_id')
                ->nullable()
                ->constrained('renewal_leads')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('call_histories', function (Blueprint $table) {

            $table->dropConstrainedForeignId('renewal_lead_id');
        });

        Schema::table('renewal_leads', function (Blueprint $table) {

            $table->dropIndex(['company_id', 'assigned_to']);

            $table->dropConstrainedForeignId('assigned_to');
            $table->dropConstrainedForeignId('assigned_by');

            $table->dropColumn([
                'assigned_at',
                'call_status',
                'last_called_at',
            ]);
        });
    }
};