<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_leads', function (Blueprint $table): void {
            // Keep upstream archival separate from local Recycle Bin deletion.
            $table->timestamp('upstream_archived_at')->nullable();
            $table->index(['company_id', 'local_deleted_at'], 'renewal_leads_company_local_deleted_index');
        });

        DB::table('renewal_leads')
            ->whereNull('local_deleted_at')
            ->whereNotNull('source_archived_at')
            ->update(['upstream_archived_at' => DB::raw('source_archived_at')]);

        // Retain only the source identity so permanently deleted leads cannot
        // reappear when Postimage sends a later snapshot.
        Schema::create('renewal_lead_permanent_deletions', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('postimage_user_id');
            $table->timestamp('permanently_deleted_at');

            $table->primary(['company_id', 'postimage_user_id'], 'renewal_permanent_deletion_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_lead_permanent_deletions');

        Schema::table('renewal_leads', function (Blueprint $table): void {
            $table->dropIndex('renewal_leads_company_local_deleted_index');
            $table->dropColumn('upstream_archived_at');
        });
    }
};
