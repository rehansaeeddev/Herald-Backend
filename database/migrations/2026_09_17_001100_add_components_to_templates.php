<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store Meta's full template structure as one `components` JSON blob and read the
 * header, footer, buttons and variables from it (a Template accessor does the
 * parsing). This supersedes the separate footer/buttons/variables_example columns
 * from the item-15 migration, which we drop here rather than editing that
 * migration (see the migration rule). The `body` column stays as a denormalised
 * copy for cheap list previews and name/body search.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            // Meta's raw component array: [{type: BODY|HEADER|FOOTER|BUTTONS, ...}].
            $table->json('components')->nullable()->after('body');
        });

        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn(['footer', 'buttons', 'variables_example']);
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->text('footer')->nullable()->after('body');
            $table->json('buttons')->nullable()->after('footer');
            $table->json('variables_example')->nullable()->after('buttons');
        });

        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn('components');
        });
    }
};
