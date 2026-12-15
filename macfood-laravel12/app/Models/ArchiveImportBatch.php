<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ArchiveImportBatch extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    protected $fillable = [
        'archive_sha256', 'source_repository', 'source_commit', 'selection_version', 'status',
        'records_read', 'records_imported', 'records_excluded', 'records_deferred',
        'started_at', 'finished_at', 'rolled_back_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(ArchiveRecipe::class, 'batch_id');
    }
}
