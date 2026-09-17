<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activity log — append-only audit trail of sends, replies, and system
     * events. No updated_at: rows are never mutated after insert.
     */
    public function up(): void
    {
        Schema::create('activity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            // "send" | "reply" | "template" | "webhook" | "system"
            $table->string('category');
            // "success" | "info" | "attention" | "critical"
            $table->string('tone')->default('info');
            $table->text('text');
            $table->json('meta')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_id', 'category']);
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_events');
    }
};
