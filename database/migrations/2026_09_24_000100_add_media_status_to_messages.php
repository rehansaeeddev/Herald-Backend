<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks the archive state of an inbound media file (item 53). WhatsApp keeps
     * media for ~30 days, so we download and cache it on receipt rather than
     * hoping someone opens it in time:
     *   null        — not a media message (or an outbound one)
     *   "pending"   — media id stored, download queued
     *   "stored"    — cached on our disk
     *   "unavailable" — could not be archived, or pruned past retention; the
     *                   thread shows an honest "no longer available" instead of
     *                   a dead attachment.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('media_status')->nullable()->after('media_mime');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('media_status');
        });
    }
};
