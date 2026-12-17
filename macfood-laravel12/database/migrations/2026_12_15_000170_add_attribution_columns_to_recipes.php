<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stage 2 — additive columns only; down() drops exactly these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->foreignId('bibliographic_source_id')->nullable()->after('license')
                ->constrained('bibliographic_sources')->restrictOnDelete();
            $table->string('origin_kind', 20)->nullable()->after('bibliographic_source_id'); // modern | legacy_macfood | historical
            $table->string('integrity_status', 20)->default('unchecked')->after('origin_kind'); // unchecked | ok | failed
            $table->dateTime('integrity_checked_at')->nullable()->after('integrity_status');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bibliographic_source_id');
            $table->dropColumn(['origin_kind', 'integrity_status', 'integrity_checked_at']);
        });
    }
};
