<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Processed editions and images.
 *
 * recipe_editions: an editor's processed version of an archive recipe. The
 * original in archive_recipes is never changed; every edition is a new row
 * (version 1, 2, ...) that records which original it was based on.
 *
 * media_assets: one image (a local file or an external reference) with its
 * source, credit, licence and permission. An image is shown or put into
 * structured data only when permission_status = granted.
 *
 * media_attachments: links an asset to a recipe (polymorphic) with a role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_editions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('archive_recipe_id')->constrained('archive_recipes')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->char('based_on_sha256', 64);
            $table->string('title', 255);
            $table->json('ingredients');
            $table->json('directions');
            $table->text('editor_notes')->nullable();
            $table->string('status', 20)->default('draft')->index(); // draft | approved | rejected
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['archive_recipe_id', 'version']);
        });

        Schema::create('media_assets', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('image');
            $table->string('source_type', 20); // external_url | local_file
            $table->string('external_url', 2048)->nullable();
            $table->string('storage_disk', 50)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('origin', 100); // where the record came from, e.g. themealdb-via-legacy-macfood
            $table->string('credit', 255)->nullable();
            $table->string('license', 100)->nullable();
            $table->string('license_url', 2048)->nullable();
            $table->string('permission_status', 20)->default('unknown')->index(); // unknown | pending | granted | denied
            $table->text('permission_evidence')->nullable();
            $table->char('dedupe_key', 64)->unique();
            $table->timestamps();
        });

        Schema::create('media_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_asset_id')->constrained('media_assets')->restrictOnDelete();
            $table->string('attachable_type', 50);
            $table->unsignedBigInteger('attachable_id');
            $table->string('role', 20)->default('primary'); // primary | gallery
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['media_asset_id', 'attachable_type', 'attachable_id'], 'media_attachments_unique');
            $table->index(['attachable_type', 'attachable_id', 'role'], 'media_attachments_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_attachments');
        Schema::dropIfExists('media_assets');
        Schema::dropIfExists('recipe_editions');
    }
};
