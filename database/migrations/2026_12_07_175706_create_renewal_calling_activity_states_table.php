<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_calling_activity_states', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->primary()
                ->constrained('users')
                ->cascadeOnDelete();

            $table->dateTime('work_started_at')->nullable();
            $table->dateTime('last_call_activity_at')->nullable();
            $table->json('sent')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_calling_activity_states');
    }
};