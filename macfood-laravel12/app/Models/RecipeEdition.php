<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An editor's processed version of an archive recipe. The original record is
 * never changed; each edition is a new version that names the original it
 * was based on (based_on_sha256 = record_sha256 of the original). Approving
 * an edition does not publish anything.
 */
class RecipeEdition extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_REJECTED];

    protected $fillable = [
        'archive_recipe_id', 'version', 'based_on_sha256', 'title', 'ingredients', 'directions',
        'editor_notes', 'status', 'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'ingredients' => 'array',
            'directions' => 'array',
            'version' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function archiveRecipe(): BelongsTo
    {
        return $this->belongsTo(ArchiveRecipe::class);
    }

    /** Creates the next version for a recipe; the original stays untouched. */
    public static function createFor(ArchiveRecipe $recipe, array $values, ?int $userId = null): self
    {
        if ($recipe->isMetadataOnly()) {
            throw new \DomainException('This record keeps metadata only; no edition of its text can be made.');
        }

        return DB::transaction(function () use ($recipe, $values, $userId) {
            $next = (int) self::query()->where('archive_recipe_id', $recipe->id)->lockForUpdate()->max('version') + 1;

            return self::create([
                'archive_recipe_id' => $recipe->id,
                'version' => $next,
                'based_on_sha256' => $recipe->record_sha256,
                'title' => $values['title'],
                'ingredients' => array_values($values['ingredients']),
                'directions' => array_values($values['directions']),
                'editor_notes' => $values['editor_notes'] ?? null,
                'status' => self::STATUS_DRAFT,
                'created_by' => $userId,
            ]);
        });
    }
}
