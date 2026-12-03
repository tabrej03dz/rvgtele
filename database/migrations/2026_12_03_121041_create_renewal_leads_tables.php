<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('postimage_user_id');
            $table->unsignedBigInteger('source_revision')->default(0);

            $table->string('name')->nullable();
            $table->string('business_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone1')->nullable();
            $table->string('change_number')->nullable();
            $table->string('country')->nullable();
            $table->string('state')->nullable();
            $table->string('city')->nullable();
            $table->string('pin')->nullable();
            $table->text('address')->nullable();
            $table->string('gst_number')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->char('customer_status', 1)->nullable();
            $table->timestamp('source_archived_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'postimage_user_id'],
                'renewal_leads_company_source_unique'
            );
            $table->index(['company_id', 'phone']);
        });

        Schema::create('renewal_leads_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('renewal_lead_id')
                ->constrained('renewal_leads')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('postimage_user_package_id');
            $table->unsignedBigInteger('postimage_package_id');
            $table->string('package_name')->nullable();
            $table->text('package_description')->nullable();
            $table->decimal('package_price', 8, 2)->nullable();
            $table->integer('package_duration')->nullable();
            $table->date('start_date');
            $table->date('expiry_date');
            $table->char('package_status', 1);
            $table->string('selling_price')->nullable();
            $table->string('invoice_url')->nullable();
            $table->dateTime('source_created_at')->nullable();
            $table->dateTime('source_updated_at')->nullable();
            $table->dateTime('source_package_deleted_at')->nullable();
            $table->timestamp('source_removed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['renewal_lead_id', 'postimage_user_package_id'],
                'renewal_lead_source_package_unique'
            );
            $table->index(['package_status', 'expiry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_leads_packages');
        Schema::dropIfExists('renewal_leads');
    }
};