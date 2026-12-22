<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A topic cluster of the content engine (category × main ingredient). */
class ContentCluster extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['by_status' => 'array', 'by_cuisine' => 'array', 'demand' => 'array', 'competition' => 'array', 'signals' => 'array', 'opportunity_score' => 'float', 'avg_quality' => 'float'];
    }
}
