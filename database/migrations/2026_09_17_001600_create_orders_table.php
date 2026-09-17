<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders, ingested from Shopify webhooks (Phase 3). `checkout_id` is a soft link
 * back to the recovering checkout. COD orders carry their own confirmation
 * sub-lifecycle in `cod_status`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('order_id'); // Shopify order id
            $table->string('order_number')->nullable(); // human-facing, e.g. "#1043"
            $table->string('shopify_customer_id')->nullable(); // for GDPR redact matching

            $table->string('customer_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('wa_id')->nullable();
            $table->string('email')->nullable();

            $table->json('line_items')->nullable(); // [{title, quantity}]
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->string('currency')->nullable();

            // Raw Shopify strings, not fixed enums.
            $table->string('financial_status')->nullable();   // paid | pending | ...
            $table->string('fulfillment_status')->nullable(); // fulfilled | null | ...

            $table->boolean('is_cod')->default(false);
            $table->string('cod_status')->default('none'); // none | pending | confirmed | declined

            $table->string('checkout_id')->nullable(); // soft link to the checkout
            $table->timestamp('processed_at')->nullable();

            $table->timestamps();

            $table->unique(['shop_id', 'order_id']);
            $table->index(['shop_id', 'cod_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
