<?php

namespace App\Seo\Intel;

use App\Models\SeoRecommendation as R;
use App\Models\SeoRecommendationEvent as E;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Status changes made by a person: NEW → REVIEWED → APPROVED → DONE, and
 * REJECTED from any open status. Each change is checked against the state
 * machine and logged as an event. The operator label (--by) is a required,
 * non-empty text recorded as given; it is not authentication and does not
 * prove who the person is. When it matches a user id or e-mail, the user id
 * is added to the event's metadata.
 */
final class RecommendationWorkflow
{
    public static function normalizeStatus(string $status): string
    {
        return strtoupper(trim($status));
    }

    /**
     * Why the operator label is not acceptable, or null.
     */
    public static function invalidOperator(string $by): ?string
    {
        if (trim($by) === '') {
            return 'the operator label (--by) is required and may not be empty';
        }
        if (mb_strlen(trim($by)) > 255) {
            return 'the operator label (--by) is longer than 255 characters';
        }
        if (preg_match('/[\p{Cc}\p{Cf}]/u', $by) === 1 || ! mb_check_encoding($by, 'UTF-8')) {
            return 'the operator label (--by) contains control characters or invalid text';
        }

        return null;
    }

    public static function transition(int $id, string $to, string $by, ?string $note = null): R
    {
        $to = self::normalizeStatus($to);
        if (! in_array($to, R::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown status {$to}; use one of ".implode(', ', R::STATUSES).'.');
        }
        $invalid = self::invalidOperator($by);
        if ($invalid !== null) {
            throw new InvalidArgumentException(ucfirst($invalid).'.');
        }
        $by = trim($by);
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null;

        IntelWriteGuard::watch(DB::connection());

        return IntelWriteGuard::run(fn () => DB::transaction(function () use ($id, $to, $by, $note) {
            $rec = R::query()->lockForUpdate()->find($id);
            if ($rec === null) {
                throw new InvalidArgumentException("No recommendation #{$id}.");
            }
            $from = $rec->status;
            if (! in_array($to, R::TRANSITIONS[$from] ?? [], true)) {
                $allowed = R::TRANSITIONS[$from] ?? [];
                throw new InvalidArgumentException("Recommendation #{$id} cannot go from {$from} to {$to}"
                    .($allowed === [] ? " ({$from} is final)." : '; allowed: '.implode(', ', $allowed).'.'));
            }

            $now = now();
            $rec->status = $to;
            if (! in_array($to, R::OPEN_STATUSES, true)) {
                $rec->open_key = null;
            }
            match ($to) {
                R::STATUS_REVIEWED => [$rec->reviewed_by, $rec->reviewed_at] = [$by, $now],
                R::STATUS_DONE => [$rec->done_by, $rec->done_at] = [$by, $now],
                default => [$rec->decided_by, $rec->decided_at] = [$by, $now],
            };
            $rec->save();

            E::create(['recommendation_id' => $rec->id, 'event' => E::TRANSITION, 'from_status' => $from, 'to_status' => $to,
                'actor' => $by, 'note' => $note, 'meta' => self::operatorMeta($by)]);

            return $rec->fresh();
        }));
    }

    /**
     * @return array<string, mixed>
     */
    private static function operatorMeta(string $by): array
    {
        $meta = ['operator_label' => $by, 'authenticated' => false];
        $user = null;
        if (ctype_digit($by)) {
            $user = User::query()->find((int) $by);
            $matched = 'id';
        } elseif (filter_var($by, FILTER_VALIDATE_EMAIL) !== false) {
            $user = User::query()->where('email', $by)->first();
            $matched = 'email';
        }
        if ($user !== null) {
            $meta['user_id'] = (int) $user->id;
            $meta['matched_by'] = $matched;
        }

        return $meta;
    }
}
