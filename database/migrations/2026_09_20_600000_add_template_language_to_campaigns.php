<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns need to remember which template language they send in (item 33b).
 * Previously the language only rode the send/schedule request and was lost, so
 * every send fell back to en_US. Nullable — a draft may not have chosen one yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('template_language')->nullable()->after('template_name');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('template_language');
        });
    }
};
