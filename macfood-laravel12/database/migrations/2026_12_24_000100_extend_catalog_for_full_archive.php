<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog for the whole open-recipe-archive (54,843 records, 31 cultures).
 *
 * - archive_recipes keeps the original archive text verbatim (integrity
 *   columns are never rewritten). Records whose source may not be stored in
 *   full (rights group 3) keep metadata only: body, ingredients and
 *   directions are NULL for them (content_policy = metadata_only).
 * - culture / collection_name / source_tags come from the archive record.
 * - content_sha256 is the hash of the normalised ingredients and directions
 *   (duplicate control); duplicate_of_id points at the first record with the
 *   same hash.
 * - exclusion_reason marks records kept for completeness but never meant for
 *   the catalog (non_food, exact_duplicate).
 * - users.is_admin opens the internal admin area.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->mediumText('body_markdown')->nullable()->change();
            $table->json('ingredients')->nullable()->change();
            $table->json('directions')->nullable()->change();
        });

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->string('culture', 50)->nullable()->after('collection');
            $table->string('collection_name', 255)->nullable()->after('culture');
            $table->json('source_tags')->nullable()->after('license_claimed');
            $table->unsignedSmallInteger('source_year_num')->nullable()->after('source_year');
            $table->string('content_policy', 20)->default('full_text')->after('status');
            $table->string('exclusion_reason', 30)->nullable()->after('content_policy');
            $table->char('content_sha256', 64)->nullable()->after('record_sha256');
            $table->foreignId('duplicate_of_id')->nullable()->after('content_sha256')
                ->constrained('archive_recipes')->restrictOnDelete();

            $table->index(['culture', 'status', 'title'], 'archive_recipes_culture_listing_index');
            $table->index('source_year_num');
            $table->index('content_sha256');
            $table->index('exclusion_reason');
            $table->index('rights_group');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropIndex('archive_recipes_culture_listing_index');
            $table->dropIndex(['source_year_num']);
            $table->dropIndex(['content_sha256']);
            $table->dropIndex(['exclusion_reason']);
            $table->dropIndex(['rights_group']);
            $table->dropConstrainedForeignId('duplicate_of_id');
            $table->dropColumn(['culture', 'collection_name', 'source_tags', 'source_year_num',
                'content_policy', 'exclusion_reason', 'content_sha256']);
        });
        // body_markdown / ingredients / directions stay nullable: making them
        // NOT NULL again would fail on metadata-only rows.
    }
};
