<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery signal for the dashboard health card. A verified Shopify webhook
     * proves the whole chain — registration, delivery, our HMAC check, the queue —
     * so we stamp when the last one arrived (throttled in VerifyShopifyWebhook).
     * Registration can't be queried for declarative (shopify.app.toml) webhooks,
     * so this arrival timestamp is the health signal we actually have.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->timestamp('last_webhook_received_at')->nullable()->after('uninstalled_at');
            $table->string('last_webhook_topic')->nullable()->after('last_webhook_received_at');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['last_webhook_received_at', 'last_webhook_topic']);
        });
    }
};
