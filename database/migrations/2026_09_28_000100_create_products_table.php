<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Local mirror of the shop's Shopify catalog (products + variants, in the
     * sibling table). Kept fresh by webhooks and healed by a scheduled
     * reconciliation, so the AI and (later) conversational checkout can read
     * price/stock fast without hitting Shopify on every request.
     *
     * `product_id` is Shopify's product id (gid stripped to the numeric part),
     * stored as a string like the other Shopify ids (orders.order_id, …); the
     * unique (shop_id, product_id) key makes the sync upsert idempotent.
     * `shopify_updated_at` backs the stale-delivery guard.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('product_id'); // Shopify product id (numeric string)
            $table->string('title');
            $table->string('handle')->nullable();
            $table->string('status')->nullable();       // ACTIVE | DRAFT | ARCHIVED (raw)
            $table->string('product_type')->nullable();
            $table->string('vendor')->nullable();
            $table->json('tags')->nullable();
            $table->string('image_url')->nullable();
            $table->timestamp('shopify_updated_at')->nullable();
            $table->timestamp('synced_at')->nullable(); // when we last mirrored it
            $table->timestamps();

            $table->unique(['shop_id', 'product_id']); // idempotency key
            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
