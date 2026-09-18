<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only log of Shopify webhooks that FAILED the HMAC check, for a known
     * installed shop. A wrong app secret makes every real delivery fail this check,
     * and this is the only thing that can see that silent, total outage — a
     * registration check can't. The dashboard only alarms when no valid webhook has
     * verified since the first rejection (see DashboardController::health), so a
     * live shop's targeted junk stays noise. Pruned after 48h.
     */
    public function up(): void
    {
        Schema::create('webhook_rejections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('topic')->nullable();
            $table->timestamp('created_at')->nullable();

            // Both the 24h alarm window and the prune read (shop_id, created_at).
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_rejections');
    }
};
