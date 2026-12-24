<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A message sent with the contact form. Deleted automatically
 * macfood.contact_retention_days (90) days after it was received: model:prune
 * runs daily (routes/console.php), as the Privacy Policy states.
 */
class ContactMessage extends Model
{
    use MassPrunable;

    protected $fillable = ['name', 'email', 'subject', 'message'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public static function retentionDays(): int
    {
        return max(1, (int) config('macfood.contact_retention_days', 90));
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<=', now()->subDays(self::retentionDays()));
    }
}
