<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Full-text indexes for the unified recipe search (regular + historical).
 *
 * Two indexes, one per table. Title matches are ranked by the query on the
 * rows already found, so no separate title-only index is needed.
 *  - recipes:         title + ingredients_raw
 *  - archive_recipes: title + title_original + body_markdown
 *    (the JSON "ingredients" column uses a binary collation and cannot be
 *    part of a FULLTEXT index; body_markdown holds the same ingredient lines.)
 *
 * MariaDB/MySQL only. SQLite (used by the test suite) has no FULLTEXT
 * indexes, so the migration does nothing there and search falls back to LIKE.
 *
 * Note for MariaDB: creating the first FULLTEXT index of a table rebuilds it
 * and blocks writes (reads are allowed) while it runs; it also adds the hidden
 * FTS_DOC_ID column, which stays after down() until the table is rebuilt.
 */
return new class extends Migration
{
    private function supported(): bool
    {
        return in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function up(): void
    {
        if (! $this->supported()) {
            return;
        }

        Schema::table('recipes', function (Blueprint $table) {
            $table->fullText(['title', 'ingredients_raw'], 'recipes_search_fulltext');
        });

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->fullText(['title', 'title_original', 'body_markdown'], 'archive_recipes_search_fulltext');
        });
    }

    public function down(): void
    {
        if (! $this->supported()) {
            return;
        }

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropFullText('archive_recipes_search_fulltext');
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->dropFullText('recipes_search_fulltext');
        });
    }
};
