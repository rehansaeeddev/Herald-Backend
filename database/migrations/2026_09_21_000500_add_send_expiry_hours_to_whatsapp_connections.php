<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long a queued send stays valid before SendQueue marks it `expired`. Null
 * falls back to the app default (config `whatsapp.send_ttl_hours`, 24h) — so
 * existing shops keep today's behaviour until a merchant changes it on Settings →
 * Sending.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->unsignedSmallInteger('send_expiry_hours')->nullable()->after('quiet_hours');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn('send_expiry_hours');
        });
    }
};
