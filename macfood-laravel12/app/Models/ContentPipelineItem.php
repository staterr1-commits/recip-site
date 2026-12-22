<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One archive record processed by a pipeline run, with every stage's result. */
class ContentPipelineItem extends Model
{
    public const STATUS_DRAFTED = 'drafted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DRY_RUN_OK = 'dry_run_ok';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reasons' => 'array', 'brief' => 'array', 'generated' => 'array', 'fact_check' => 'array',
            'seo_check' => 'array', 'gate' => 'array', 'cost_usd' => 'float',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ContentPipelineRun::class, 'run_id');
    }

    public function archiveRecipe(): BelongsTo
    {
        return $this->belongsTo(ArchiveRecipe::class);
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(RecipeEdition::class, 'recipe_edition_id');
    }
}
