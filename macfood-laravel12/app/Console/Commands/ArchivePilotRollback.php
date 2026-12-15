<?php

namespace App\Console\Commands;

use App\Models\ArchiveImportBatch;
use App\Models\ArchiveRecipe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArchivePilotRollback extends Command
{
    protected $signature = 'macfood:archive-pilot-rollback
        {--batch= : Batch id to roll back}
        {--dry-run : Show what would be removed, change nothing}
        {--confirm= : Must equal ROLLBACK-<batch id> for a real rollback}';

    protected $description = 'Remove the archive_recipes rows of one pilot batch (only that batch)';

    public function handle(): int
    {
        $batchId = (int) $this->option('batch');
        $batch = $batchId > 0 ? ArchiveImportBatch::find($batchId) : null;
        if (! $batch) {
            $this->error('Unknown batch. Batches: '.ArchiveImportBatch::query()->pluck('status', 'id')->map(fn ($s, $id) => "#{$id} {$s}")->implode(', '));

            return self::FAILURE;
        }

        $rows = ArchiveRecipe::query()->where('batch_id', $batch->id)->count();
        $this->line("Batch #{$batch->id} ({$batch->status}): {$rows} rows in archive_recipes. Other tables are not touched.");

        if ($this->option('dry-run')) {
            $this->info('DRY RUN: nothing was changed.');

            return self::SUCCESS;
        }

        if ($this->option('confirm') !== "ROLLBACK-{$batch->id}") {
            $this->error("Refused: a real rollback needs --confirm=ROLLBACK-{$batch->id} (or use --dry-run).");

            return self::FAILURE;
        }

        DB::transaction(function () use ($batch) {
            ArchiveRecipe::query()->where('batch_id', $batch->id)->delete();
            $batch->update(['status' => ArchiveImportBatch::STATUS_ROLLED_BACK, 'rolled_back_at' => now()]);
        });

        $this->info("Batch #{$batch->id} rolled back. archive_recipes rows now: ".ArchiveRecipe::query()->count());

        return self::SUCCESS;
    }
}
