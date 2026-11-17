<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $category_key
 * @property int $price
 * @property bool $available
 * @property int $version
 * @property string|null $name
 * @property string|null $description
 * @property bool $visible
 * @property int $position
 * @property CarbonInterface|null $deleted_at
 * @property int|null $menu_category_id
 * @property-read MenuCategory|null $menuCategory
 */
class MenuRule extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $attributes = ['price' => 2000, 'available' => true, 'visible' => true, 'position' => 0, 'version' => 1];

    protected function casts(): array
    {
        return ['price' => 'integer', 'available' => 'boolean', 'visible' => 'boolean', 'position' => 'integer', 'version' => 'integer', 'menu_category_id' => 'integer'];
    }

    /** @return BelongsTo<MenuCategory, $this> */
    public function menuCategory(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class);
    }

    public function label(): string
    {
        return $this->name ?: 'Menu '.$this->categoryLabel();
    }

    public function categoryLabel(): string
    {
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
