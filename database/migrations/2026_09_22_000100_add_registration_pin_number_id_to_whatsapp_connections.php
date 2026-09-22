<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which phone number the stored registration_pin was minted for.
     *
     * Meta keeps a number's two-step verification PIN on its side across
     * disconnects, so reconnecting the same number must reuse the same PIN
     * (a fresh one is rejected with #133005). We therefore keep the PIN after
     * a disconnect and reuse it only when the number matches this id; a
     * different number starts with a new PIN.
     *
     * Not encrypted: this is the same public phone_number_id already exposed
     * on the connection, not a secret.
     */
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->string('registration_pin_number_id', 32)->nullable()->after('registration_pin');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn('registration_pin_number_id');
        });
    }
};
