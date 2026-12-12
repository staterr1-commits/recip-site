<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    protected $fillable = [
        'legacy_id', 'external_id', 'source_name', 'source_url', 'license',
        'title', 'slug', 'category_id', 'cuisine_id', 'ingredients_raw', 'instructions',
        'image_url', 'image_credit', 'image_license', 'status', 'locale', 'legacy_created_at',
    ];

    protected function casts(): array
    {
        return ['legacy_created_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function cuisine(): BelongsTo
    {
        return $this->belongsTo(Cuisine::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('position');
    }
}
