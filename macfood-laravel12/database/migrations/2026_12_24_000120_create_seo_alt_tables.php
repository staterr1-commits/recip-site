<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Alt AI (part of SEO Brain): ALT texts of images.
 *
 * seo_alt_texts keeps every version of an image's ALT text: proposed by a
 * vision provider or written by hand, then approved or rejected by a person.
 * At most one approved version per image is current (the newest approved).
 * seo_alt_events is the append-only log of everything that happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_alt_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_asset_id')->constrained('media_assets')->restrictOnDelete();
            $table->string('alt_text', 250);
            $table->string('language', 10)->default('en');
            $table->string('origin', 20); // provider | manual | imported
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->char('image_sha256', 64)->nullable();
            $table->json('context')->nullable();
            $table->json('issues')->nullable();
            $table->string('status', 20)->default('proposed')->index(); // proposed | approved | rejected | superseded
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['media_asset_id', 'status']);
        });

        Schema::create('seo_alt_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_asset_id')->constrained('media_assets')->restrictOnDelete();
            $table->foreignId('seo_alt_text_id')->nullable()->constrained('seo_alt_texts')->restrictOnDelete();
            $table->string('event', 30); // proposed | approved | rejected | edited | superseded | refused | audit_flag
            $table->string('actor', 100);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['media_asset_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_alt_events');
        Schema::dropIfExists('seo_alt_texts');
    }
};
