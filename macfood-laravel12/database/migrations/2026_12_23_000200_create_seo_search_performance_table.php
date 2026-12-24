<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Search performance imported from Google Search Console (or Bing Webmaster
 * Tools) exports: clicks, impressions, CTR and average position per query
 * or per page for a period. Additive; nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_search_performance', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);          // gsc | bing
            $table->string('dimension', 10);       // query | page
            $table->string('item', 512);           // the query text or the page URL
            $table->char('item_hash', 64);         // sha256 of item (unique key; item can be long)
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 7, 4)->nullable();      // 0..1
            $table->decimal('position', 7, 2)->nullable(); // average position
            $table->date('period_start');
            $table->date('period_end');
            $table->string('import_file', 255);
            $table->timestamp('imported_at');
            $table->unique(['source', 'dimension', 'period_start', 'period_end', 'item_hash'], 'seo_search_perf_unique');
            $table->index(['dimension', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_search_performance');
    }
};
