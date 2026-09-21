<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Campaign variable mapping (item 33c). A campaign broadcasts one template to
     * a whole segment, so each {{variable}} needs a rule for how to fill it per
     * recipient: a contact field (first name / full name / store name) or a fixed
     * value sent to everyone. `variable_fallback` is the stand-in when a contact
     * field is empty (no name, a phone-number "name", a placeholder) — so nobody
     * gets "Hi ,". Resolution happens at enqueue time (CampaignVariables); the
     * send worker is unchanged.
     */
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('template_variables')->nullable()->after('template_language');
            $table->string('variable_fallback')->nullable()->after('template_variables');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['template_variables', 'variable_fallback']);
        });
    }
};
