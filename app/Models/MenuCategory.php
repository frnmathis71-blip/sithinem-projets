<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of formulas in the "Menus" tab, shown to customers as a large tile.
 *
 * @property int $id
 * @property string $name
 * @property string|null $image
 * @property int $position
 */
class MenuCategory extends Model
{
    /** Name of the tile gathering the formulas without a category. */
    public const OTHERS = 'Autres';

    /** Query value of the "Autres" tile in /menus?categorie=… */
    public const OTHERS_KEY = 'autres';

    protected $guarded = [];

    protected $attributes = ['position' => 0];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * Categories reserved for menus whose products make up the formulas of this menu category ("Plat enfant"…).
     *
     * @return HasMany<Category, $this>
     */
    public function productCategories(): HasMany
    {
        return $this->hasMany(Category::class)->where('menu_only', true)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<MenuRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(MenuRule::class);
    }
}
