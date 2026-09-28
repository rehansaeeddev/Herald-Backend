<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Variants of a mirrored product. `product_id` is the LOCAL FK to products.id
     * (Laravel convention); the Shopify variant id lives in `variant_id` (string).
     * `inventory_item_id` is what the inventory_levels/update webhook is keyed by,
     * so we can map an inventory change back to the right variant.
     *
     * Price is stored in minor units (cents) like the commerce tables; `available`
     * is derived (quantity > 0, or inventory_policy = CONTINUE for oversell).
     */
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete(); // local products.id
            $table->string('variant_id');                 // Shopify variant id (numeric string)
            $table->string('inventory_item_id')->nullable(); // keys the inventory webhook
            $table->string('title')->nullable();
            $table->string('sku')->nullable();
            $table->unsignedBigInteger('price_cents')->default(0);
            $table->unsignedBigInteger('compare_at_price_cents')->nullable();
            $table->string('currency')->nullable();
            $table->integer('inventory_quantity')->nullable();
            $table->string('inventory_policy')->nullable(); // DENY | CONTINUE
            $table->boolean('available')->default(false);
            $table->unsignedInteger('position')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'variant_id']); // idempotency key
            $table->index(['shop_id', 'inventory_item_id']); // inventory webhook lookup
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
    }
};
