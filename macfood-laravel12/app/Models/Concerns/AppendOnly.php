<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Decision records are never edited or deleted: a new decision is appended
 * instead. A model may name "service" columns that can still be filled once
 * (from null), e.g. the revocation fields of a rights assessment.
 */
trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(function (self $model): void {
            $allowed = $model->appendOnlyServiceColumns();
            foreach (array_keys($model->getDirty()) as $column) {
                if ($column === 'updated_at') {
                    continue;
                }
                if (! in_array($column, $allowed, true) || $model->getOriginal($column) !== null) {
                    throw new LogicException(static::class." records are append-only: column \"{$column}\" cannot be changed.");
                }
            }
        });

        static::deleting(function (self $model): void {
            throw new LogicException(static::class.' records are append-only and cannot be deleted.');
        });
    }

    /**
     * @return list<string>
     */
    protected function appendOnlyServiceColumns(): array
    {
        return [];
    }
}
