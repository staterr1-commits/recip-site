<?php

use App\Models\Cuisine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cuisine names in normal English: the legacy data names some cuisines by
 * country ("France", "United States") next to adjectives ("British"). Only
 * the shown name changes; the slug, and so every URL, stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Cuisine::NAME_FIXES as $old => $new) {
            if (! DB::table('cuisines')->where('name', $new)->exists()) {
                DB::table('cuisines')->where('name', $old)->update(['name' => $new]);
            }
        }
    }

    public function down(): void
    {
        foreach (Cuisine::NAME_FIXES as $old => $new) {
            if (! DB::table('cuisines')->where('name', $old)->exists()) {
                DB::table('cuisines')->where('name', $new)->update(['name' => $old]);
            }
        }
    }
};
