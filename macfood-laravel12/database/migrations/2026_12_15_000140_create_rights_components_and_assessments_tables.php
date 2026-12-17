<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — what is protected in a source (components) and the legal decisions
 * on each component per jurisdiction (assessments, append-only). The current
 * assessment for (component, jurisdiction) is the newest row. "cleared" is
 * only ever written by RightsAssessor for an identified person with a written
 * basis; no code derives it from dates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rights_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('bibliographic_sources')->restrictOnDelete();
            $table->string('component', 30); // original_text | editorial_additions | translation | notes | illustrations | digital_edition | title_markup | metadata
            $table->boolean('present')->default(true);
            $table->text('holder_note')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['source_id', 'component']);
        });

        Schema::create('rights_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('component_id')->constrained('rights_components')->restrictOnDelete();
            $table->string('jurisdiction', 10); // US | EU | UA | GLOBAL
            $table->string('status', 20)->default('undetermined'); // undetermined | pending_review | cleared | restricted | rejected
            $table->string('basis', 30)->default('none'); // public_domain_assessed | license | permission | own_work | none
            $table->text('basis_text')->nullable();
            $table->string('license_id', 100)->nullable();
            $table->json('evidence_ids');
            $table->string('decided_by_type', 10); // person | process
            $table->string('decided_by', 255);
            $table->dateTime('decided_at');
            $table->dateTime('valid_from')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('rights_assessments')->restrictOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->string('revoked_by', 255)->nullable();
            $table->text('revoked_reason')->nullable();
            $table->timestamps();

            $table->index(['component_id', 'jurisdiction', 'id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rights_assessments');
        Schema::dropIfExists('rights_components');
    }
};
