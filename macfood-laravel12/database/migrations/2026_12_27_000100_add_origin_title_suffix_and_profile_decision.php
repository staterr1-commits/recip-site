<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only:
 *  - archive_recipes.origin_type: where the record was imported from
 *    (open-recipe-archive | project-gutenberg);
 *  - archive_recipes.title_suffix: book and year shown after a title that
 *    several records share (editorial; the source title is never changed);
 *  - bibliographic_sources.component_profile*: the component profile a
 *    person assigned to the source, with who and when (owner decision file).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->string('origin_type', 30)->default('open-recipe-archive')->index();
            $table->string('title_suffix', 160)->nullable();
        });
        Schema::table('bibliographic_sources', function (Blueprint $table) {
            $table->string('component_profile', 60)->nullable();
            $table->string('component_profile_decided_by', 255)->nullable();
            $table->dateTime('component_profile_decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropIndex(['origin_type']);
            $table->dropColumn(['origin_type', 'title_suffix']);
        });
        Schema::table('bibliographic_sources', function (Blueprint $table) {
            $table->dropColumn(['component_profile', 'component_profile_decided_by', 'component_profile_decided_at']);
        });
    }
};
