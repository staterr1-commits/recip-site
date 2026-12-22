<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * E8 content pipeline: one row per run and one per processed record, with
 * the result of every stage. Additive only; nothing here is read by the
 * public site or by the publication gate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_pipeline_runs', function (Blueprint $table) {
            $table->id();
            $table->string('algorithm_version', 20);
            $table->string('mode', 20); // mock | dry_run | live
            $table->string('provider', 30);
            $table->string('serp_provider', 30);
            $table->json('models');
            $table->unsignedInteger('requested')->default(0);
            $table->unsignedInteger('drafted')->default(0);
            $table->unsignedInteger('rejected')->default(0);
            $table->json('stats')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('content_pipeline_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('content_pipeline_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('archive_recipe_id')->index();
            $table->char('based_on_sha256', 64);
            $table->string('status', 20); // drafted | rejected | dry_run_ok
            $table->string('stage', 30); // last stage reached
            $table->json('reasons')->nullable();
            $table->json('brief')->nullable();
            $table->json('generated')->nullable();
            $table->json('fact_check')->nullable();
            $table->json('seo_check')->nullable();
            $table->json('gate')->nullable();
            $table->string('page_path', 255)->nullable();
            $table->char('page_sha256', 64)->nullable();
            $table->unsignedBigInteger('recipe_edition_id')->nullable()->index();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
            $table->unique(['run_id', 'archive_recipe_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_pipeline_items');
        Schema::dropIfExists('content_pipeline_runs');
    }
};
