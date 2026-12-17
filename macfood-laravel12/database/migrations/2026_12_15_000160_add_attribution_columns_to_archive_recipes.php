<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — additive columns only. The legacy columns (source_year,
 * source_author, source_title, license_claimed, rights_*, text_layer,
 * editor_credit) stay exactly as they are and are no longer used for display.
 * down() drops exactly these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->foreignId('bibliographic_source_id')->nullable()->after('batch_id')
                ->constrained('bibliographic_sources')->restrictOnDelete();
            $table->string('source_locator', 255)->nullable()->after('bibliographic_source_id');
            $table->unsignedSmallInteger('recipe_year')->nullable()->after('source_locator');
            $table->string('recipe_year_status', 20)->default('unknown')->after('recipe_year'); // unknown | verified | conflict
            $table->string('integrity_status', 20)->default('unchecked')->after('recipe_year_status'); // unchecked | ok | failed
            $table->dateTime('integrity_checked_at')->nullable()->after('integrity_status');
        });
    }

    public function down(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bibliographic_source_id');
            $table->dropColumn(['source_locator', 'recipe_year', 'recipe_year_status', 'integrity_status', 'integrity_checked_at']);
        });
    }
};
