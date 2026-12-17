<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — people named in sources and their role in a given source.
 * A death year is bibliographic data only; nothing derives a rights status from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('persons', function (Blueprint $table) {
            $table->id();
            $table->string('display_name', 255);
            $table->string('sort_name', 255);
            $table->unsignedSmallInteger('birth_year')->nullable();
            $table->unsignedSmallInteger('death_year')->nullable();
            $table->text('death_year_source')->nullable();
            $table->string('authority_id', 255)->nullable();
            $table->timestamps();

            $table->index('sort_name');
        });

        Schema::create('evidence_items', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 40); // bibliographic_source | rights_component | archive_recipe | recipe | person
            $table->unsignedBigInteger('subject_id');
            $table->string('claim', 30); // edition_year | title | author | publisher | death_year | digitised_on | rights_status | license | permission
            $table->text('claimed_value')->nullable();
            $table->string('kind', 30); // catalogue_record | title_page_text | scan_page | license_text | correspondence | legal_opinion | other
            $table->string('url', 2048)->nullable();
            $table->string('stored_path', 500)->nullable();
            $table->char('stored_sha256', 64)->nullable();
            $table->text('excerpt')->nullable();
            $table->dateTime('retrieved_at')->nullable();
            $table->string('collected_by_type', 10); // person | process
            $table->string('collected_by', 255);
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('source_contributors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('bibliographic_sources')->restrictOnDelete();
            $table->foreignId('person_id')->constrained('persons')->restrictOnDelete();
            $table->string('role', 20); // author | editor | translator | illustrator | annotator | compiler
            $table->string('attribution_status', 20); // catalogue | title_page | attributed | unconfirmed
            $table->foreignId('evidence_item_id')->nullable()->constrained('evidence_items')->restrictOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->timestamps();

            $table->unique(['source_id', 'person_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_contributors');
        Schema::dropIfExists('evidence_items');
        Schema::dropIfExists('persons');
    }
};
