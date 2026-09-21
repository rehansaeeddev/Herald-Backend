<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the merchant chose "Skip for now" in the setup wizard. Persisting it is
 * what makes the skip stick — the Dashboard's onboarding nudge respects it, so a
 * dismissed merchant isn't re-nagged every visit (the original recorded nothing
 * and re-offered the wizard on every load).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->timestamp('setup_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('setup_dismissed_at');
        });
    }
};
