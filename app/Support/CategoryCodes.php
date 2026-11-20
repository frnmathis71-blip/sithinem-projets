<?php

namespace App\Support;

use App\Models\Category;

/**
 * Category codes (main, side, chef_main...) and "réservée aux menus" flags, read once per request
 * instead of once per product check: the home page alone asked for them more than fifty times.
 * Bound as a scoped instance, so queue workers start each job afresh, and emptied whenever a
 * category is saved or deleted.
 */
class CategoryCodes
{
    /** @var array<int, string|null>|null */
    private ?array $codes = null;

    /** @var array<int, bool>|null */
    private ?array $menuOnly = null;

    /** @var array<int, int|null>|null */
    private ?array $menuTypes = null;

    public function of(?int $categoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }
        $this->load();

        return $this->codes[$categoryId] ?? null;
    }

    /** Products of this category are sold only inside a menu. */
    public function menuOnly(?int $categoryId): bool
    {
        if ($categoryId === null) {
            return false;
        }
        $this->load();

        return $this->menuOnly[$categoryId] ?? false;
    }

    /** Menu type (Menu enfant…) of a category reserved for menus. */
    public function menuType(?int $categoryId): ?int
    {
        if ($categoryId === null) {
            return null;
        }
        $this->load();

        return $this->menuTypes[$categoryId] ?? null;
    }

    /** @return list<int> */
    public function menuOnlyIds(): array
    {
        $this->load();

        return array_keys(array_filter($this->menuOnly ?? []));
    }

    public function forget(): void
    {
        $this->codes = null;
        $this->menuOnly = null;
        $this->menuTypes = null;
    }

    private function load(): void
    {
        if ($this->codes !== null) {
            return;
        }
        $rows = Category::query()->get(['id', 'code', 'menu_only', 'menu_type_id']);
        $this->codes = $rows->pluck('code', 'id')->all();
        $this->menuOnly = $rows->mapWithKeys(fn (Category $category) => [$category->id => (bool) $category->getAttribute('menu_only')])->all();
        $this->menuTypes = $rows->mapWithKeys(fn (Category $category) => [$category->id => $category->menu_type_id])->all();
    }
}
