<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row of a Search Console / Bing export: a query or a page for a period. */
class SeoSearchPerformance extends Model
{
    public const DIMENSION_QUERY = 'query';

    public const DIMENSION_PAGE = 'page';

    protected $table = 'seo_search_performance';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'clicks' => 'integer',
        'impressions' => 'integer',
        'ctr' => 'float',
        'position' => 'float',
        'period_start' => 'date',
        'period_end' => 'date',
        'imported_at' => 'datetime',
    ];
}
