<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The merchant's FAQ / knowledge text — the one non-customer source the AI
     * assistant is allowed to answer from (item 42 stage 2, see
     * docs/designs/ai-assistant.md §4). Facts only; never unlocks the forbidden
     * list. The rest of the AI settings columns land with the settings category.
     */
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->text('ai_knowledge')->nullable()->after('business_description');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn('ai_knowledge');
        });
    }
};
