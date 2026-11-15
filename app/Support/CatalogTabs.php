<?php

namespace App\Support;

use App\Models\Category;
use App\Models\RestaurantSetting;
use Illuminate\Support\Collection;

/**
 * Order of the tabs above the menu: the food categories plus the "Offres" and "Menus" tabs.
 *
 * Categories keep their own `position`; the two special tabs store their rank in the whole list
 * (restaurant_settings.offers_tab_position / menus_tab_position).
 */
class CatalogTabs
{
    public const OFFERS = 'offers';

    public const MENUS = 'menus';

    public const LABELS = [self::OFFERS => 'Offres', self::MENUS => 'Menus'];

    /**
     * Tabs in display order: each entry is "offers", "menus" or a Category.
     *
     * @param  Collection<int, Category>|null  $categories  already ordered by position, to save a query
     * @return array<int, string|Category>
     */
    public static function ordered(?Collection $categories = null): array
    {
        $categories ??= Category::query()->orderBy('position')->orderBy('id')->get();
        $settings = RestaurantSetting::query()->find(1);
        $tabs = $categories->values()->all();
        $special = [self::OFFERS => (int) ($settings->offers_tab_position ?? 0), self::MENUS => (int) ($settings->menus_tab_position ?? 999)];
        asort($special);
        foreach ($special as $key => $rank) {
            array_splice($tabs, min($rank, count($tabs)), 0, [$key]);
        }

        return $tabs;
    }

    /**
     * Keys of the ordered tabs: "offers", "menus" or the category id as a string.
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_map(fn ($tab) => self::key($tab), self::ordered());
    }

    public static function key(string|Category $tab): string
    {
        return $tab instanceof Category ? (string) $tab->id : $tab;
    }

    /** Moves a tab to a 0-based rank. Must run inside RestaurantLock. */
    public static function place(string $key, int $rank): void
    {
        $keys = array_values(array_filter(self::keys(), fn ($k) => $k !== $key));
        array_splice($keys, max(0, min($rank, count($keys))), 0, [$key]);
        self::save($keys);
    }

    /** Moves a tab one rank up (-1) or down (+1). Must run inside RestaurantLock. */
    public static function move(string $key, int $offset): void
    {
        $index = array_search($key, self::keys(), true);
        abort_if($index === false, 404);
        self::place($key, max(0, $index + $offset));
    }

    /** @param  array<int, string>  $keys */
    private static function save(array $keys): void
    {
        $position = 0;
        $settings = [];
        foreach ($keys as $rank => $key) {
            if (isset(self::LABELS[$key])) {
                $settings[$key.'_tab_position'] = $rank;

                continue;
            }
            Category::query()->whereKey((int) $key)->where('position', '!=', $position)->update(['position' => $position]);
            $position++;
        }
        RestaurantSetting::query()->whereKey(1)->update($settings);
    }
}
