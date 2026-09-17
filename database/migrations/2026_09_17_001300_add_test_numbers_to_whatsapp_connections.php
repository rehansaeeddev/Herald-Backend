<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The merchant's saved test numbers (E.164, no '+'). Template test-sends may only
 * go to a number in this list — a test send skips the consent gate, so it must
 * never reach an arbitrary customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->json('test_numbers')->nullable()->after('quiet_hours');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn('test_numbers');
        });
    }
};
