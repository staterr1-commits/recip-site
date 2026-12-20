<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Support\Publication\DemoBlocklist;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Permission to publish one recipe. Append-only: the newest row of a recipe is
 * its current permission. "granted" needs an identified person.
 */
class PublicationPermission extends Model
{
    use AppendOnly;

    public const NOT_REQUESTED = 'not_requested';

    public const PENDING = 'pending';

    public const GRANTED = 'granted';

    public const DENIED = 'denied';

    public const REVOKED = 'revoked';

    public const BLOCKED = 'blocked';

    public const STATUSES = [self::NOT_REQUESTED, self::PENDING, self::GRANTED, self::DENIED, self::REVOKED, self::BLOCKED];

    public const TYPE_RECIPE = 'recipe';

    public const TYPE_ARCHIVE_RECIPE = 'archive_recipe';

    public const TYPES = [self::TYPE_RECIPE, self::TYPE_ARCHIVE_RECIPE];

    public const SCOPE_WEB_PAGE = 'web_page';

    public const SCOPE_LISTING = 'listing';

    public const SCOPE_SEARCH = 'search';

    public const SCOPE_SITEMAP = 'sitemap';

    public const SCOPE_STRUCTURED_DATA = 'structured_data';

    public const SCOPES = [self::SCOPE_WEB_PAGE, self::SCOPE_LISTING, self::SCOPE_SEARCH, self::SCOPE_SITEMAP, self::SCOPE_STRUCTURED_DATA];

    protected $fillable = [
        'publishable_type', 'publishable_id', 'status',
        'scope_web_page', 'scope_listing', 'scope_search', 'scope_sitemap', 'scope_structured_data',
        'rights_assessment_ids', 'decided_by_type', 'decided_by', 'decided_at', 'reason', 'supersedes_id',
    ];

    protected function casts(): array
    {
        return [
            'rights_assessment_ids' => 'array',
            'decided_at' => 'datetime',
            'scope_web_page' => 'boolean',
            'scope_listing' => 'boolean',
            'scope_search' => 'boolean',
            'scope_sitemap' => 'boolean',
            'scope_structured_data' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $p): void {
            if (! in_array($p->status, self::STATUSES, true)) {
                throw new InvalidArgumentException("Unknown permission status \"{$p->status}\".");
            }
            if (! in_array($p->publishable_type, self::TYPES, true)) {
                throw new InvalidArgumentException("Unknown publishable type \"{$p->publishable_type}\".");
            }
            if (! in_array($p->decided_by_type, ['person', 'process'], true) || trim((string) $p->decided_by) === '') {
                throw new InvalidArgumentException('A publication decision needs an identified decision maker.');
            }
            if ($p->status === self::GRANTED && $p->decided_by_type !== 'person') {
                throw new InvalidArgumentException('Only a person can grant publication.');
            }
            // The demo block cannot be bypassed by writing this model directly
            // (Rev4 8.5.5): no "granted" row for a blocked archive record, nor
            // for any archive record while the list is unavailable.
            if ($p->status === self::GRANTED && $p->publishable_type === self::TYPE_ARCHIVE_RECIPE) {
                $record = ArchiveRecipe::query()->find($p->publishable_id);
                $refusal = $record === null ? 'record_missing' : DemoBlocklist::refusal($record);
                if ($refusal !== null) {
                    throw new InvalidArgumentException("Publication cannot be granted: {$refusal}");
                }
            }
        });
    }

    public function allowsScope(string $scope): bool
    {
        return in_array($scope, self::SCOPES, true) && (bool) $this->{'scope_'.$scope};
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_values(array_filter(self::SCOPES, fn (string $s) => $this->allowsScope($s)));
    }
}
