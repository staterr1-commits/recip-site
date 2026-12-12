<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table) {
            $table->id();

            // Provenance of the record (legacy MacFood dump / external source).
            $table->unsignedInteger('legacy_id')->nullable()->unique();
            $table->string('external_id', 50)->nullable()->unique();
            $table->string('source_name', 100)->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->string('license', 100)->nullable();

            // Content.
            $table->string('title', 255);
            $table->string('slug', 255)->unique();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cuisine_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('ingredients_raw')->nullable();
            $table->mediumText('instructions')->nullable();

            // Image reference (not downloaded) and its rights metadata.
            $table->string('image_url', 500)->nullable();
            $table->string('image_credit', 255)->nullable();
            $table->string('image_license', 100)->nullable();

            // Publishing.
            $table->string('status', 20)->default('draft')->index();
            $table->string('locale', 10)->default('en')->index();

            $table->timestamp('legacy_created_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipes');
    }
};
