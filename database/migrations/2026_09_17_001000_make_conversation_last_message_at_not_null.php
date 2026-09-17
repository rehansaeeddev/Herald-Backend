<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cursor pagination can't order by a nullable column, and the inbox is
     * ordered by last_message_at. Backfill any nulls with created_at, then make
     * the column non-null. It's set on every conversation create from here on.
     */
    public function up(): void
    {
        DB::table('conversations')
            ->whereNull('last_message_at')
            ->update(['last_message_at' => DB::raw('created_at')]);

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('last_message_at')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('last_message_at')->nullable()->change();
        });
    }
};
