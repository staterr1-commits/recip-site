<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — one row per concrete edition (copy) a recipe text was taken from.
 * Additive only. edition_year may be filled without being confirmed; only
 * edition_year_verified (set by BibliographicReviewer for a person's
 * "verified" decision) allows a year to be shown anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bibliographic_sources', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            // "<collection>|<source_title>" of the archive rows this source was created from (null for others).
            $table->string('legacy_key', 400)->nullable()->unique();
            $table->string('title_full', 1000);
            $table->string('title_short', 255);
            $table->string('title_source', 20)->default('unknown'); // title_page | catalogue | transcription | unknown
            $table->string('publisher', 255)->nullable();
            $table->string('place_of_publication', 255)->nullable();
            $table->string('edition_statement', 255)->nullable();
            $table->unsignedSmallInteger('edition_year')->nullable();
            $table->string('edition_year_status', 20)->default('unverified'); // unverified | verified | conflict | not_applicable
            $table->boolean('edition_year_verified')->default(false);
            $table->unsignedSmallInteger('first_published_year_stated')->nullable();
            $table->string('language', 5)->default('en');
            $table->string('digital_copy_provider', 100)->nullable();
            $table->string('digital_copy_identifier', 255)->nullable();
            $table->string('digital_copy_url', 2048)->nullable();
            $table->date('digitised_on')->nullable();
            $table->string('transcription_layer', 255)->nullable();
            $table->dateTime('bibliographic_checked_at')->nullable();
            $table->json('legacy_values');
            $table->timestamps();

            $table->index('edition_year_verified');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bibliographic_sources');
    }
};
