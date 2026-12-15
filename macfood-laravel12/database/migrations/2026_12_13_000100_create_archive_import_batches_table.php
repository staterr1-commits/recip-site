<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Journal of open-recipe-archive pilot imports. Separate from the site's
 * own tables: no controller, route or view reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_import_batches', function (Blueprint $table) {
            $table->id();
            $table->char('archive_sha256', 64);
            $table->string('source_repository', 255);
            $table->string('source_commit', 64);
            $table->string('selection_version', 100);
            $table->string('status', 20)->default('running')->index(); // running | completed | rolled_back
            $table->unsignedInteger('records_read')->default(0);
            $table->unsignedInteger('records_imported')->default(0);
            $table->unsignedInteger('records_excluded')->default(0);
            $table->unsignedInteger('records_deferred')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_import_batches');
    }
};
