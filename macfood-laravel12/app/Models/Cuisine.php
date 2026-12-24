<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cuisine extends Model
{
    protected $fillable = ['name', 'slug'];

    /**
     * Country names in the legacy data, as the adjective the other cuisines
     * use ("French", not "France"). The slug, and so every URL, is kept.
     */
    public const NAME_FIXES = [
        'Argentina' => 'Argentinian',
        'France' => 'French',
        'India' => 'Indian',
        'Netherlands' => 'Dutch',
        'Norway' => 'Norwegian',
        'Slovakia' => 'Slovak',
        'United States' => 'American',
        'Venezuela' => 'Venezuelan',
    ];

    public static function normalName(string $name): string
    {
        return self::NAME_FIXES[$name] ?? $name;
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class);
    }
}
