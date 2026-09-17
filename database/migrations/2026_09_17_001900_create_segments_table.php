<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segments — reusable contact groups (Phase 3). `criteria` is a flat JSON filter
 * ({min_orders?, min_spend_cents?, tag?}); membership always also requires
 * consent_status = subscribed. `cached_count` is a denormalized member count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('name');
            $table->json('criteria')->nullable(); // {min_orders?, min_spend_cents?, tag?}
            $table->boolean('is_system')->default(false);
            $table->unsignedInteger('cached_count')->default(0);

            $table->timestamps();

            $table->index('shop_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('segments');
    }
};
