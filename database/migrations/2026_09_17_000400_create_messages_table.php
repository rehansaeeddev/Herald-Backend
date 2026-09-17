<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Messages — individual WhatsApp messages within a conversation.
     *
     * `wa_message_id` (Meta's "wamid…") is uniquely constrained per shop so a
     * re-delivered inbound webhook can't create a duplicate row. `sent_at` is
     * the WhatsApp event time; created_at/updated_at track the row itself
     * (status moves sent → delivered → read after insert).
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();

            $table->string('wa_message_id')->nullable(); // Meta's "wamid…"
            // "inbound" | "outbound"
            $table->string('direction');
            $table->boolean('from_bot')->default(false);
            // "text" | "template" | "image" | "document" | "audio" | "video" | "interactive"
            $table->string('type')->default('text');
            $table->text('body')->nullable();
            $table->string('template_name')->nullable();

            // WhatsApp media id + MIME, fetched on demand.
            $table->string('media_id')->nullable();
            $table->string('media_type')->nullable();
            $table->string('media_mime')->nullable();

            // "sent" | "delivered" | "read" | "failed" | "received"
            $table->string('status')->default('sent');
            $table->text('error_reason')->nullable();
            // FK to team_members deferred until that table exists (Team phase).
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->timestamp('sent_at')->nullable(); // WhatsApp event time

            $table->timestamps();

            // NULLs aren't equal, so many outbound rows may share a null wamid.
            // Also serves shop-only lookups as the leftmost-prefix index.
            $table->unique(['shop_id', 'wa_message_id']);
            // Hottest inbox query: a thread's messages in order.
            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
