<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Track Shopify's `updated_at` on ingested checkouts/orders so out-of-order
 * webhook deliveries can be skipped (never overwrite newer data with older).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table) {
            $table->timestamp('shopify_updated_at')->nullable()->after('abandoned_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('shopify_updated_at')->nullable()->after('processed_at');
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', fn (Blueprint $table) => $table->dropColumn('shopify_updated_at'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('shopify_updated_at'));
    }
};
