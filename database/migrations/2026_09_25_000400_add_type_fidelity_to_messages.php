<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Message-type fidelity (item 55) — capture what parseContent used to drop:
     *   is_voice       — WhatsApp voice notes (audio.voice=true) vs an uploaded
     *                    mp3, so the thread can show a voice bubble.
     *   media_filename — a document's original filename (document.filename),
     *                    needed by the item 54 download link.
     *   reaction_emoji — a customer's reaction (👍 …) is attached to the message
     *                    it targets instead of rendering as a blank standalone
     *                    row; null once the reaction is removed.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('is_voice')->default(false)->after('media_status');
            $table->string('media_filename')->nullable()->after('is_voice');
            $table->string('reaction_emoji')->nullable()->after('media_filename');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['is_voice', 'media_filename', 'reaction_emoji']);
        });
    }
};
