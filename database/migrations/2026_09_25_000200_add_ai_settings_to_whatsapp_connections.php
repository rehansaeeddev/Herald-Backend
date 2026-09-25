<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI assistant settings (item 42 stage 2 — docs/designs/ai-assistant.md §10).
     * ai_knowledge (the FAQ) already exists from an earlier migration. These gate
     * the auto-reply engine; suggestions (stage 1) work whenever AI is configured
     * and the mode isn't off.
     */
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            // off | suggest | auto. Default suggest so a configured shop keeps the
            // human-in-loop Suggest button; a merchant opts up to auto or down to off.
            $table->string('ai_mode')->default('suggest')->after('ai_knowledge');
            // Manual "Away" override (auto-reply also fires outside business hours).
            $table->boolean('ai_away')->default(false)->after('ai_mode');
            // Per-day open/close in the connection timezone; null day = closed.
            $table->json('ai_business_hours')->nullable()->after('ai_away');
            // cautious | balanced | confident — maps to a numeric threshold in code.
            $table->string('ai_confidence')->default('balanced')->after('ai_business_hours');
            // One holding message per away period on handoff (off by default).
            $table->boolean('ai_holding_enabled')->default(false)->after('ai_confidence');
            $table->text('ai_holding_message')->nullable()->after('ai_holding_enabled');
            // The transparency disclosure prepended to the first automated message;
            // null falls back to a built-in line (merchant can reword, not remove).
            $table->text('ai_greeting')->nullable()->after('ai_holding_message');
            // Cost/abuse ceilings (auto-replies). Per shop per day, and per conversation.
            $table->unsignedInteger('ai_daily_cap')->default(200)->after('ai_greeting');
            $table->unsignedInteger('ai_per_conversation_cap')->default(3)->after('ai_daily_cap');
            // Global panic switch — one click stops all auto-reply without losing the mode.
            $table->boolean('ai_kill')->default(false)->after('ai_per_conversation_cap');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn([
                'ai_mode', 'ai_away', 'ai_business_hours', 'ai_confidence',
                'ai_holding_enabled', 'ai_holding_message', 'ai_greeting',
                'ai_daily_cap', 'ai_per_conversation_cap', 'ai_kill',
            ]);
        });
    }
};
