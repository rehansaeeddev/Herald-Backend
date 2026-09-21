<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's current Shopify app subscription (item 49). `plan` is the config
 * plan key; `billing_status` mirrors the Shopify AppSubscription status
 * (active | pending | cancelled | declined | frozen | expired); `subscription_id`
 * is the AppSubscription GID we reconcile against. All null until the merchant
 * subscribes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('plan')->nullable();
            $table->string('billing_status')->nullable();
            $table->string('subscription_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['plan', 'billing_status', 'subscription_id']);
        });
    }
};
