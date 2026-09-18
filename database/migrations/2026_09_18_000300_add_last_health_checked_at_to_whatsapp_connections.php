<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the daily whatsapp:refresh-tokens command last health-checked this
     * connection. Lets the dashboard's Meta row say "Live · checked 3h ago" — a
     * materially different claim from a bare "Live": it tells the merchant whether
     * the row is stating a fresh fact or an old memory.
     */
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->timestamp('last_health_checked_at')->nullable()->after('token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn('last_health_checked_at');
        });
    }
};
