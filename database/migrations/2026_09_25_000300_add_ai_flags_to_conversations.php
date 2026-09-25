<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-conversation AI state (item 42 stage 2 — docs/designs/ai-assistant.md §9/§10).
     *   ai_handoff_at    — set when the bot hands a chat to a human ("Needs you");
     *                      cleared when a human replies/resolves.
     *   ai_paused        — an agent silenced the bot on this chat.
     *   last_bot_reply_at — for the per-conversation rate cap + debounce.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('ai_handoff_at')->nullable()->after('window_expires_at');
            $table->boolean('ai_paused')->default(false)->after('ai_handoff_at');
            $table->timestamp('last_bot_reply_at')->nullable()->after('ai_paused');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['ai_handoff_at', 'ai_paused', 'last_bot_reply_at']);
        });
    }
};
