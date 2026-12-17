<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — permission to publish one recipe. Append-only: the current
 * permission of a recipe is its newest row. "granted" is written only by
 * PublicationPermissions::grant() for an identified person.
 * The plan's scope "set" is stored as one boolean per scope so that it can be
 * filtered the same way in SQLite and MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publication_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('publishable_type', 20); // recipe | archive_recipe
            $table->unsignedBigInteger('publishable_id');
            $table->string('status', 20); // not_requested | pending | granted | denied | revoked | blocked
            $table->boolean('scope_web_page')->default(true);
            $table->boolean('scope_listing')->default(true);
            $table->boolean('scope_search')->default(true);
            $table->boolean('scope_sitemap')->default(true);
            $table->boolean('scope_structured_data')->default(true);
            $table->json('rights_assessment_ids');
            $table->string('decided_by_type', 10); // person | process
            $table->string('decided_by', 255);
            $table->dateTime('decided_at');
            $table->text('reason')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('publication_permissions')->restrictOnDelete();
            $table->timestamps();

            $table->index(['publishable_type', 'publishable_id', 'id'], 'publication_permissions_current_index');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publication_permissions');
    }
};
