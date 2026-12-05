<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_call_reminders', function (Blueprint $table) {

            $table->id();

            $table->foreignId('renewal_lead_id')
                ->constrained('renewal_leads')
                ->cascadeOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->cascadeOnDelete();

            $table->string('lead_name');

            $table->string('message', 500);

            $table->dateTime('due_at');

            $table->dateTime('published_at')
                ->nullable();

            $table->dateTime('dismissed_at')
                ->nullable();

            $table->timestamps();

            $table->index([
                'published_at',
                'due_at'
            ]);

            $table->index([
                'user_id',
                'dismissed_at',
                'due_at'
            ]);

            $table->index([
                'renewal_lead_id',
                'user_id'
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_call_reminders');
    }
};