<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Onboarding state for a WhatsApp connection:
     * - registration_pin: the 6-digit two-step PIN sent to /register, kept
     *   (encrypted) so re-registration reuses it.
     * - status_reason: why the connection is `pending` (onboarding calls
     *   failed) or `reauth_required` (token invalid), shown to the merchant.
     *
     * A separate migration (not an edit to the create table) so the already-
     * applied dev database keeps its data.
     */
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->text('registration_pin')->nullable();
            $table->text('status_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn(['registration_pin', 'status_reason']);
        });
    }
};
