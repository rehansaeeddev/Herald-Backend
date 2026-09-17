<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns — a one-off broadcast to a segment (or, when segment_id is null, all
 * subscribed contacts). Per-recipient status lives on the scheduled_sends + the
 * messages rows; the campaign keeps only aggregate counters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('name');
            $table->string('status')->default('draft'); // draft | scheduled | sending | sent | failed

            // Null segment = all subscribed contacts. Segment removal keeps the campaign.
            $table->foreignId('segment_id')->nullable()->constrained()->nullOnDelete();

            $table->string('template_name')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('replied_count')->default(0);
            $table->unsignedBigInteger('revenue_cents')->default(0);

            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaigns');
    }
};
