<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Templates — WhatsApp message templates, mirroring Meta's registry.
     */
    public function up(): void
    {
        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('name');
            // "utility" | "marketing" | "authentication"
            $table->string('category')->default('utility');
            $table->string('language')->default('en');
            // "approved" | "pending" | "rejected" | "paused"
            $table->string('status')->default('pending');

            $table->text('body');
            $table->text('footer')->nullable();
            $table->json('buttons')->nullable(); // string[]
            $table->json('variables_example')->nullable(); // string[] preview values
            $table->string('meta_template_id')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->unsignedInteger('sends_count')->default(0);
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();

            // Meta identifies a template by name + language within an account.
            // The unique starts with shop_id, so it also covers shop-only lookups.
            $table->unique(['shop_id', 'name', 'language']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('templates');
    }
};
