<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conversations — a message thread with one contact.
     */
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();

            // "open" | "snoozed" | "closed"
            $table->string('status')->default('open');
            // FK to team_members deferred until that table exists (Team phase).
            $table->unsignedBigInteger('assigned_to_id')->nullable();
            $table->boolean('unread')->default(false);
            $table->text('last_message_preview')->nullable();
            $table->timestamp('last_message_at')->nullable();
            // End of the 24-hour customer-service window (free-form replies OK).
            $table->timestamp('window_expires_at')->nullable();
            $table->json('tags')->nullable(); // string[]

            $table->timestamps();

            // Inbox list: a shop's threads ordered by most recent activity.
            $table->index(['shop_id', 'last_message_at']);
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'unread']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
