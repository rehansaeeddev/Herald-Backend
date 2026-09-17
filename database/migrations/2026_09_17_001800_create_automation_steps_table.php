<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Steps of an automation, in order. `delay_minutes` waits after the previous step
 * (after the trigger for step 1). Cascade-deletes with the automation — the one
 * real FK in the Phase 3 cluster.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();

            $table->unsignedInteger('position');
            $table->string('template_name')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->text('body')->nullable();

            $table->timestamps();

            $table->index('automation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_steps');
    }
};
