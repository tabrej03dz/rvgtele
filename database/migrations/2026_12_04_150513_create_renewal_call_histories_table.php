<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_call_histories', function (Blueprint $table) {

            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignId('renewal_lead_id')
                ->constrained('renewal_leads')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('mobile', 30);

            $table->string('call_status', 255)
                ->default('pending');

            $table->string('direction', 30)
                ->default('outgoing');

            $table->string('call_type', 30)
                ->nullable();

            $table->unsignedInteger('call_duration')
                ->default(0);

            $table->timestamp('call_at')->nullable();

            $table->string('recording')->nullable();

            $table->text('remarks')->nullable();

            $table->string('client_call_id', 100)
                ->nullable();

            $table->timestamps();

            $table->unique([
                'user_id',
                'client_call_id'
            ], 'renewal_call_unique');

            $table->index([
                'renewal_lead_id',
                'call_at'
            ], 'renewal_history_lead_date_index');

            $table->index([
                'company_id',
                'user_id',
                'call_at'
            ], 'renewal_history_company_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_call_histories');
    }
};