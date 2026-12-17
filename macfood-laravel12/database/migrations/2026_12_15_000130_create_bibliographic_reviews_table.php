<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — history of bibliographic decisions. Append-only (the model refuses
 * updates and deletes). A process may only propose ("unverified"); "verified"
 * needs reviewer_type = person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bibliographic_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('bibliographic_sources')->restrictOnDelete();
            $table->string('field', 30); // edition_year | title_full | author | publisher | ...
            $table->string('decision', 20); // verified | unverified | conflict
            $table->text('decided_value')->nullable();
            $table->text('rationale');
            $table->json('evidence_ids');
            $table->string('reviewer_type', 10); // person | process
            $table->string('reviewer', 255);
            $table->dateTime('reviewed_at');
            $table->foreignId('supersedes_id')->nullable()->constrained('bibliographic_reviews')->restrictOnDelete();
            $table->timestamps();

            $table->index(['source_id', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bibliographic_reviews');
    }
};
