<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency key for outbound sends: a client-generated id that makes a
     * double-clicked reply a no-op. Unique per shop; NULL for inbound and any
     * send that doesn't supply one (NULLs aren't unique-equal).
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('client_message_id')->nullable();
            $table->unique(['shop_id', 'client_message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'client_message_id']);
            $table->dropColumn('client_message_id');
        });
    }
};
