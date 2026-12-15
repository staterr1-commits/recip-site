<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Review marks for open-recipe-archive drafts. Additive only: down() drops
 * exactly these columns. Records skipped by the decisions file (non-food,
 * exact duplicates) never reach this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->string('title_original', 255)->after('title');
            $table->string('duplicate_group', 20)->nullable()->after('record_sha256');
            $table->json('similar_to')->nullable()->after('duplicate_group');
            $table->json('quality_flags')->after('similar_to');
            $table->json('incomplete_reasons')->nullable()->after('quality_flags');
            $table->boolean('needs_review')->default(false)->after('incomplete_reasons');
            $table->index('needs_review');
        });
    }

    public function down(): void
    {
        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropIndex(['needs_review']);
            $table->dropColumn(['title_original', 'duplicate_group', 'similar_to', 'quality_flags', 'incomplete_reasons', 'needs_review']);
        });
    }
};
