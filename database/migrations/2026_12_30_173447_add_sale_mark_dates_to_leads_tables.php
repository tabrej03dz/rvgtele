<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->date('sale_marked_on')
                ->nullable()
                ->index();
        });

        Schema::table('renewal_leads', function (Blueprint $table) {
            $table->date('renewal_marked_on')
                ->nullable()
                ->index();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['sale_marked_on']);
            $table->dropColumn('sale_marked_on');
        });

        Schema::table('renewal_leads', function (Blueprint $table) {
            $table->dropIndex(['renewal_marked_on']);
            $table->dropColumn('renewal_marked_on');
        });
    }
};