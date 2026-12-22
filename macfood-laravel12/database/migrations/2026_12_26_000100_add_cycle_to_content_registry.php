<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The full processing cycle of every registry material (E8.3): which stage it
 * reached, why it stopped there, and its prepared draft page. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_registry', function (Blueprint $table) {
            $table->boolean('cycle_complete')->default(false)->index();
            $table->string('cycle_result', 30)->nullable()->index(); // page_prepared | edition_drafted | stopped
            $table->string('cycle_stage', 30)->nullable();           // last stage reached
            $table->string('cycle_stop_reason', 255)->nullable();
            $table->string('cycle_version', 40)->nullable();
            $table->string('page_path', 500)->nullable();
            $table->char('page_sha256', 64)->nullable();
            $table->json('cycle')->nullable();
            $table->unsignedSmallInteger('cycle_attempts')->default(0);
            $table->text('cycle_error')->nullable();
            $table->dateTime('cycled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_registry', function (Blueprint $table) {
            $table->dropIndex(['cycle_complete']);
            $table->dropIndex(['cycle_result']);
            $table->dropColumn(['cycle_complete', 'cycle_result', 'cycle_stage', 'cycle_stop_reason', 'cycle_version',
                'page_path', 'page_sha256', 'cycle', 'cycle_attempts', 'cycle_error', 'cycled_at']);
        });
    }
};
