<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One WhatsApp Cloud API connection per shop. Holds the Meta credentials
     * and the shop's messaging policy defaults. The Node app keyed this by the
     * "shop" domain string; here it hangs off shops.id like every other table.
     */
    public function up(): void
    {
        Schema::create('whatsapp_connections', function (Blueprint $table) {
            $table->id();
            // One connection per shop; cascade so it's removed on uninstall.
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();

            // "disconnected" | "pending" | "connected"
            $table->string('status')->default('disconnected');
            // "embedded_signup" | "manual"
            $table->string('connected_via')->nullable();

            $table->string('phone_number_id')->nullable();
            $table->string('waba_id')->nullable();
            $table->string('phone_number')->nullable(); // display, e.g. "+92 317 6683449"
            $table->string('display_name')->nullable();
            $table->string('business_category')->nullable();
            $table->string('timezone')->nullable();
            $table->text('business_description')->nullable();

            // Encrypted at rest with APP_KEY via the model's `encrypted` cast.
            $table->text('access_token')->nullable();
            // 60-day token from Embedded Signup; a job refreshes before this.
            $table->timestamp('token_expires_at')->nullable();

            // Consent / policy defaults applied to new automations.
            $table->boolean('require_opt_in')->default(true);
            $table->boolean('allow_utility')->default(true);
            $table->boolean('allow_marketing')->default(true);
            $table->string('default_language')->default('en');
            $table->string('quiet_hours')->nullable(); // "22:00-08:00"

            $table->timestamps();

            // One WhatsApp number belongs to exactly one shop, so the inbound
            // webhook can route by phone_number_id. An unknown id must be logged
            // and dropped — never guessed to the "first connected shop". Nullable
            // while disconnected; NULLs aren't unique-equal so that's fine.
            $table->unique('phone_number_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_connections');
    }
};
