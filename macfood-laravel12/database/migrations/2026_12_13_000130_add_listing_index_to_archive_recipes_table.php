<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index for the "Historical recipes" listings.
 *
 * Serves both listing queries without a table scan or a sort:
 *  - collection page: WHERE collection = ? AND status = 'published' ORDER BY title, id
 *    (InnoDB appends the primary key, so "id" is in the index too);
 *  - collections page: WHERE status = 'published' GROUP BY collection (index-only).
 *
 * It does not duplicate an existing index: the others on this table are
 * (collection, source_slug) unique, (collection, source_title), (status) and
 * (needs_review); none of them starts with (collection, status).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->index(['collection', 'status', 'title'], 'archive_recipes_listing_index');
        });
    }

    public function down(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropIndex('archive_recipes_listing_index');
        });
    }
};
