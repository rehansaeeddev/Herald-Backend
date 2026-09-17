<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abandoned checkouts, ingested from Shopify webhooks (Phase 3). Recovery
 * automations schedule messages off these. `recovered_order_id` is a soft link
 * to the Shopify order that converted (no local FK — it's a Shopify id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('checkout_id'); // Shopify checkout id or token
            $table->string('shopify_customer_id')->nullable(); // for GDPR redact matching

            $table->string('customer_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('wa_id')->nullable();  // normalized WhatsApp id
            $table->string('email')->nullable();

            $table->json('line_items')->nullable(); // [{title, quantity}]
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->string('currency')->nullable();

            $table->timestamp('abandoned_at'); // last checkout activity
            $table->string('status')->default('open'); // open | recovered
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->string('recovered_order_id')->nullable(); // soft link (Shopify order id)

            $table->timestamps();

            $table->unique(['shop_id', 'checkout_id']);
            $table->index(['shop_id', 'status', 'abandoned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkouts');
    }
};
