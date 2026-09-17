<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The item-15 migration defaulted templates.status to 'pending', which is not a
 * case in the TemplateStatus enum (item 22a) — a row created without an explicit
 * status would fail to cast on read. A locally-created template is a draft, so
 * make 'draft' the default. (New migration, not an edit to the old one.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->string('status')->default('draft')->change();
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->string('status')->default('pending')->change();
        });
    }
};
