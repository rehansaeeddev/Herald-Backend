<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Analytics daily series and the Dashboard metrics both scan messages by
 * `shop_id` over a `created_at` range. The existing indexes (unique
 * shop_id+wa_message_id, and conversation_id+id) don't serve that scan, so add a
 * composite (shop_id, created_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'created_at']);
        });
    }
};
