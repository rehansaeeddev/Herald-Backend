<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contacts — customers the merchant can message on WhatsApp.
     *
     * Consent is a single tri-state (`consent_status`); the Node app also stored
     * a redundant `opt_in` boolean kept in sync by hand — dropped here to avoid
     * that drift. A computed opt_in accessor lives on the model instead.
     */
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('wa_id'); // WhatsApp id (digits, e.g. "923001234456")
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();

            // "subscribed" | "unsubscribed" | "none" (never asked)
            $table->string('consent_status')->default('none');
            // "checkout" | "manual" | "import" | "chat"
            $table->string('opt_in_source')->nullable();
            $table->timestamp('opt_in_at')->nullable();

            $table->string('shopify_customer_id')->nullable();
            $table->unsignedInteger('orders_count')->default(0);
            // bigint, not int: cents overflow INT (~$21.4M) on high-value stores.
            $table->unsignedBigInteger('total_spend_cents')->default(0);
            $table->json('tags')->nullable(); // string[]
            $table->timestamp('last_message_at')->nullable();

            $table->timestamps();

            $table->unique(['shop_id', 'wa_id']);
            // No standalone shop_id index: the unique above and the composite
            // below both start with shop_id, covering shop-only lookups.
            $table->index(['shop_id', 'consent_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
