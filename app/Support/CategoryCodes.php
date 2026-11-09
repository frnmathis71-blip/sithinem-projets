<?php

namespace App\Support;

use App\Models\Category;

/**
 * Category codes (main, side, chef_main...) read once per request instead of once per product check:
 * the home page alone asked for them more than fifty times. Bound as a scoped instance, so queue
 * workers start each job afresh, and emptied whenever a category is saved or deleted.
 */
class CategoryCodes
{
    /** @var array<int, string|null>|null */
    private ?array $codes = null;

    public function of(?int $categoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }
        $this->codes ??= Category::query()->pluck('code', 'id')->all();

        return $this->codes[$categoryId] ?? null;
    }

    public function forget(): void
    {
        $this->codes = null;
    }
}
