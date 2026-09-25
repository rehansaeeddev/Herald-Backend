<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Structured payload for non-text message types that carry more than a body
     * or a media id (item 56):
     *   location → { latitude, longitude, name?, address? }
     *   contacts → { contacts: [ { name?, phones: [ { phone, wa_id? } ] } ] }
     * Both used to hit parseContent's else branch, which kept only the type and
     * dropped the real data, rendering a blank bubble.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->json('payload')->nullable()->after('reaction_emoji');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('payload');
        });
    }
};
