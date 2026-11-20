<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $category_key
 * @property int $price
 * @property bool $available
 * @property int $version
 * @property string|null $name
 * @property string|null $description
 * @property string|null $image
 * @property bool $visible
 * @property int $position
 * @property CarbonInterface|null $deleted_at
 * @property int|null $menu_category_id
 * @property bool $uses_steps
 * @property int|null $menu_type_id
 * @property-read MenuType|null $menuType
 * @property-read MenuCategory|null $menuCategory
 * @property-read Collection<int, MenuRuleStep> $menuSteps
 */
class MenuRule extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $attributes = ['price' => 2000, 'available' => true, 'visible' => true, 'position' => 0, 'version' => 1, 'uses_steps' => false];

    protected function casts(): array
    {
        return ['price' => 'integer', 'available' => 'boolean', 'visible' => 'boolean', 'position' => 'integer', 'version' => 'integer', 'menu_category_id' => 'integer', 'uses_steps' => 'boolean', 'menu_type_id' => 'integer'];
    }

    /** @return BelongsTo<MenuType, $this> */
    public function menuType(): BelongsTo
    {
        return $this->belongsTo(MenuType::class);
    }

    /** @return BelongsTo<MenuCategory, $this> */
    public function menuCategory(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class);
    }

    /**
     * Steps of a menu made of steps (kids' menu, lunch menu…), in order. Classic formulas have none.
     *
     * @return HasMany<MenuRuleStep, $this>
     */
    public function menuSteps(): HasMany
    {
        return $this->hasMany(MenuRuleStep::class)->orderBy('position')->orderBy('id');
    }

    public function label(): string
    {
        return $this->name ?: 'Menu '.$this->categoryLabel();
    }

    public function categoryLabel(): string
    {
        if ($this->uses_steps) {
            return $this->menuSteps->map(fn (MenuRuleStep $step) => $step->title())->implode(' + ');
        }

        return implode(' + ', array_map(fn ($code) => Category::LABELS[$code] ?? $code, $this->categories()));
    }

    /** @return array<int, string> */
    public function categories(): array
    {
        return $this->category_key === '' ? [] : explode(',', $this->category_key);
    }

    /** @return array<int, string> */
    public function steps(): array
    {
        $categories = $this->categories();

        return array_values(array_filter(['starter', 'main', 'chef_main', 'side', 'dessert', 'drink'], fn ($code) => in_array($code === 'side' ? 'main' : $code, $categories, true)));
    }
}
