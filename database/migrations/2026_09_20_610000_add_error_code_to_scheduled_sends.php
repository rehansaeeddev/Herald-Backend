<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records Meta's numeric error code on a send that failed (item 33b), alongside
 * the stable `last_error` reason, so a permanent failure can be diagnosed in the
 * UI without parsing the message. Nullable — only set when Meta returns an error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_sends', function (Blueprint $table) {
            $table->string('error_code')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_sends', function (Blueprint $table) {
            $table->dropColumn('error_code');
        });
    }
};
