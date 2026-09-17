<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automations — a trigger + one or more steps that send a template when an event
 * fires (Phase 3). `config` holds the trigger conditions / send spec as JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('name');
            $table->string('category')->default('custom'); // transactional | recovery | custom
            // cart_abandoned | order_placed | order_fulfilled | order_delivered | back_in_stock | tagged_vip
            $table->string('trigger');
            $table->string('status')->default('draft'); // draft | active | paused

            $table->json('config')->nullable(); // trigger conditions / send spec

            $table->unsignedInteger('sends_count')->default(0);
            $table->unsignedBigInteger('revenue_cents')->default(0);
            $table->timestamp('last_sent_at')->nullable();

            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automations');
    }
};
