<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The automation/campaign send queue (Phase 3). One row = one pending outbound
 * message to one recipient. A worker claims due rows (status=pending, run_at<=now,
 * claimed_at null) and sends them. This table is what item 33 (no double-send,
 * via the dedupe_key unique) and item 25 (cancel a contact's pending MARKETING
 * sends on opt-out, via contact_id/wa_id + is_marketing) act on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            $table->string('kind'); // automation_send | campaign_send
            // Opt-out cancels marketing sends but never transactional ones.
            $table->boolean('is_marketing')->default(true);

            // Source (local FKs). Deleting the source detaches, keeping job history.
            $table->foreignId('automation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            // The recipient. Deleting the contact (e.g. GDPR redact) drops pending sends.
            $table->foreignId('contact_id')->nullable()->constrained()->cascadeOnDelete();
            // The message once sent.
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();

            // Recipient snapshot (kept even if the contact is later removed).
            $table->string('wa_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('phone')->nullable();

            $table->string('template_name')->nullable();
            $table->string('language')->default('en_US');
            $table->json('variables')->nullable(); // string[]

            $table->timestamp('run_at'); // due time
            $table->string('status')->default('pending'); // pending | sent | failed | cancelled
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable(); // worker claim, prevents double-processing
            $table->text('last_error')->nullable();
            $table->string('dedupe_key')->nullable();

            $table->timestamps();

            $table->index(['status', 'run_at']);           // the poller's due-job query
            $table->index(['shop_id', 'wa_id', 'status']);  // cancel a contact's pending sends
            $table->unique(['shop_id', 'dedupe_key']);      // idempotency (no double-enqueue)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_sends');
    }
};
