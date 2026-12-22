<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Themed collections ("Dumplings of Central Europe"): an editorial selection
 * of archive recipes. A theme is shown only when it is published AND has at
 * least one recipe the publication gate allows; its recipes are always
 * filtered by the gate. Additive: nothing existing is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_themes', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('title', 160);
            $table->string('summary', 300)->nullable();
            $table->text('intro')->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'position']);
        });

        Schema::create('catalog_theme_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_theme_id')->constrained('catalog_themes')->cascadeOnDelete();
            $table->foreignId('archive_recipe_id')->constrained('archive_recipes')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['catalog_theme_id', 'archive_recipe_id']);
            $table->index('archive_recipe_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_theme_items');
        Schema::dropIfExists('catalog_themes');
    }
};
