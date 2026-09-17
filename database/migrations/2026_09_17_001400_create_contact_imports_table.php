<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks one CSV contact import (item 23b): a queued job processes the uploaded
 * file and writes progress, per-row problems and consent-confirmation details
 * back here. The uploaded file is deleted once processing finishes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();

            // pending | processing | completed | failed
            $table->string('status')->default('pending');

            $table->unsignedInteger('total_rows')->nullable();
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('subscribed')->default(0);

            // Capped list of problem rows: [{row, reason, value}].
            $table->json('report')->nullable();
            $table->text('error')->nullable();

            // Consent attestation captured at upload time.
            $table->boolean('confirm_consent')->default(false);
            $table->string('consent_confirmed_by')->nullable();
            $table->timestamp('consent_confirmed_at')->nullable();

            $table->string('file_path')->nullable(); // deleted after processing
            $table->string('original_filename')->nullable();

            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_imports');
    }
};
