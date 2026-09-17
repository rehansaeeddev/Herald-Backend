<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shop profile pulled from Shopify by SyncShopDetails after install/reinstall.
     * country_code (ISO 3166-1 alpha-2) is the default region for parsing local
     * phone numbers with libphonenumber.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->char('country_code', 2)->nullable();
            $table->string('name')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('timezone')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['country_code', 'name', 'currency', 'timezone']);
        });
    }
};
