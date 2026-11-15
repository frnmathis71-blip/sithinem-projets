<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Display order shown to the admin as ranks ("1re position", "2e position"…).
 *
 * The `position` column holds a 0-based rank: placing an entry at a rank shifts
 * the others and renumbers the whole list 0, 1, 2… so two entries never share a
 * position and the order shown in the back-office is exactly the one on the menu.
 */
class DisplayOrder
{
    /**
     * Moves the entry to the given 0-based rank within the query's entries and renumbers them.
     * Must run inside RestaurantLock.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function place(Builder $query, Model $entry, int $rank): void
    {
        $ids = $query->clone()->orderBy('position')->orderBy('id')->pluck('id')
            ->reject(fn ($id) => (int) $id === (int) $entry->getKey())->values()->all();
        array_splice($ids, max(0, min($rank, count($ids))), 0, [$entry->getKey()]);
        self::renumber($query, $ids);
    }

    /**
     * Renumbers the entries 0, 1, 2… keeping their current order.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function normalize(Builder $query): void
    {
        self::renumber($query, $query->clone()->orderBy('position')->orderBy('id')->pluck('id')->all());
    }

    /** Human label of a 0-based rank among $count entries. */
    public static function label(int $rank, int $count): string
    {
        $label = ($rank === 0 ? '1re' : ($rank + 1).'e').' position';

        return match (true) {
            $count <= 1 => $label,
            $rank === 0 => $label.' (en premier)',
            $rank === $count - 1 => $label.' (en dernier)',
            default => $label,
        };
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, int|string>  $ids
     */
    private static function renumber(Builder $query, array $ids): void
    {
        foreach ($ids as $position => $id) {
            $query->clone()->whereKey($id)->where('position', '!=', $position)->update(['position' => $position]);
        }
    }
}
