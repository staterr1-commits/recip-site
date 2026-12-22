<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One run of the E8 content pipeline (see config/content_pipeline.php). */
class ContentPipelineRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['models' => 'array', 'stats' => 'array', 'options' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'checkpoint_at' => 'datetime', 'cursor' => 'integer', 'errors' => 'integer'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ContentPipelineItem::class, 'run_id');
    }
}
