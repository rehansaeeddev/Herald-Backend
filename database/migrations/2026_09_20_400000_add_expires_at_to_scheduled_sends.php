<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A send's shelf life (item 34). Set at enqueue (default run_at + 24h). The queue
 * worker cancels a row that's past it, so a message queued during an outage never
 * goes out days late. Nullable: existing rows and any future enqueue that opts out
 * simply never expire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_sends', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('run_at');
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_sends', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
