<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Staging table for open-recipe-archive drafts. Deliberately separate from
 * "recipes": the public site lists every row of "recipes" (drafts included),
 * so pilot records must never be written there. Nothing on the site reads
 * this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('archive_import_batches')->restrictOnDelete();

            // Where the record came from in the archive.
            $table->string('collection', 100);
            $table->string('source_slug', 255);
            $table->string('md_path', 500);
            $table->unsignedInteger('jsonl_line');
            $table->char('record_sha256', 64);

            // Text, stored verbatim.
            $table->string('title', 255);
            $table->mediumText('body_markdown');
            $table->json('ingredients');
            $table->json('directions');

            // Provenance of the original book.
            $table->string('source_author', 255)->nullable();
            $table->string('source_title', 255);
            $table->string('source_year', 10);
            $table->string('source_url', 2048);

            // Rights, kept separately for the book and for the text layer.
            $table->string('license_claimed', 100);
            $table->unsignedTinyInteger('rights_group');
            $table->string('rights_basis_us', 255);
            $table->string('rights_basis_eu', 255);
            $table->string('text_layer', 255);
            $table->string('editor_credit', 255);

            $table->string('status', 20)->default('draft')->index();
            $table->timestamps();

            $table->unique(['collection', 'source_slug']);
            $table->index(['collection', 'source_title']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_recipes');
    }
};
