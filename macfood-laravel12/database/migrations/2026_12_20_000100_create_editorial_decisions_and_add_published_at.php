<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package B1 — editorial publication (additive only).
 *
 *  - editorial_decisions: append-only journal of every editorial:publish and
 *    editorial:withdraw, with the identified person, the reason and the gate
 *    state at the moment of the decision;
 *  - published_at on both recipe tables: when the record was last published
 *    by an editorial decision (null: never). Only EditorialDecisions writes it.
 *
 * down() removes exactly what up() adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('editorial_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('publishable_type', 20); // recipe | archive_recipe
            $table->unsignedBigInteger('publishable_id');
            $table->string('action', 20); // publish | withdraw
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->string('decided_by', 150);
            $table->text('reason');
            $table->json('gate_reasons')->nullable(); // gate refusals at the moment of the decision
            $table->foreignId('supersedes_id')->nullable()->constrained('editorial_decisions')->restrictOnDelete();
            $table->timestamps();

            $table->index(['publishable_type', 'publishable_id', 'id'], 'editorial_decisions_record_index');
        });

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dateTime('published_at')->nullable()->after('status');
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->dateTime('published_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });

        Schema::table('archive_recipes', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });

        Schema::dropIfExists('editorial_decisions');
    }
};
