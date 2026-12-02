<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_history_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('lead_name');
            $table->string('message', 500);
            $table->dateTime('due_at');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('dismissed_at')->nullable();
            $table->timestamps();

            $table->index(['published_at', 'due_at']);
            $table->index(['user_id', 'dismissed_at', 'due_at']);
        });

        Schema::table('employee_push_notifications', function (Blueprint $table): void {
            $table->boolean('is_call_history_reminder')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('employee_push_notifications', function (Blueprint $table): void {
            $table->dropColumn('is_call_history_reminder');
        });

        Schema::dropIfExists('call_history_reminders');
    }
};