<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * E8.2 content engine: one registry row per material of every source
 * (archive, legacy recipes, Gutenberg candidates), topic clusters, and
 * checkpoints on pipeline runs so a run continues after an interruption.
 * Additive only: originals are never written; down() removes exactly this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_registry', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 30);        // archive_recipe | legacy_recipe | gutenberg_candidate
            $table->string('source_key', 64);         // id in its source
            $table->unsignedBigInteger('archive_recipe_id')->nullable()->index();
            $table->unsignedBigInteger('recipe_id')->nullable()->index();
            $table->string('collection', 100)->nullable()->index();
            $table->string('origin', 255)->nullable(); // book or source name (archive claim)
            $table->string('origin_url', 2048)->nullable();
            $table->char('checksum', 64);              // SHA-256 of the source record as stored
            $table->char('text_sha256', 64)->nullable()->index(); // normalised ingredients + steps
            $table->string('title', 255)->nullable();
            $table->string('base_status', 30);        // what the source data implies (pass 1)
            $table->json('base_reasons')->nullable();
            $table->string('status', 30)->index();    // final, after duplicates and pipeline results (pass 2)
            $table->json('reasons')->nullable();
            $table->text('minhash')->nullable();
            $table->json('field_status')->nullable();
            $table->json('quality')->nullable();
            $table->json('classification')->nullable();
            $table->json('duplicate')->nullable();
            $table->json('analysis')->nullable();
            $table->string('cluster_key', 120)->nullable()->index();
            $table->unsignedSmallInteger('wave')->nullable()->index();
            $table->unsignedBigInteger('last_run_id')->nullable();
            $table->unsignedBigInteger('recipe_edition_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('algorithm_version', 40)->nullable();
            $table->timestamp('analysed_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['source_type', 'source_key']);
        });

        Schema::create('content_clusters', function (Blueprint $table) {
            $table->id();
            $table->string('cluster_key', 120)->unique();
            $table->string('label', 255);
            $table->string('category', 60);
            $table->string('main_ingredient', 60);
            $table->unsignedInteger('size')->default(0);
            $table->json('by_status')->nullable();
            $table->json('by_cuisine')->nullable();
            $table->unsignedInteger('ready')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->decimal('avg_quality', 5, 1)->nullable();
            $table->json('demand')->nullable();
            $table->json('competition')->nullable();
            $table->json('signals')->nullable();       // E1 / E2.1
            $table->decimal('opportunity_score', 8, 3)->nullable();
            $table->unsignedSmallInteger('wave')->nullable();
            $table->string('algorithm_version', 20);
            $table->timestamps();
        });

        Schema::table('content_pipeline_runs', function (Blueprint $table) {
            $table->string('status', 20)->default('completed');
            $table->unsignedBigInteger('cursor')->nullable();
            $table->timestamp('checkpoint_at')->nullable();
            $table->unsignedInteger('errors')->default(0);
            $table->json('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_pipeline_runs', function (Blueprint $table) {
            $table->dropColumn(['status', 'cursor', 'checkpoint_at', 'errors', 'options']);
        });
        Schema::dropIfExists('content_clusters');
        Schema::dropIfExists('content_registry');
    }
};
