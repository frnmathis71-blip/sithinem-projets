<?php

namespace App\Models;

use App\Support\CategoryCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int|null $parent_id
 * @property string|null $variant_label
 * @property bool $has_variants
 * @property bool $offer_only
 * @property int|null $display_category_id
 * @property bool $veggie
 * @property list<string>|null $allergens codes of self::ALLERGENS; null when not filled in yet
 * @property int $menu_supplement
 * @property-read Product|null $parent
 */
class Product extends CatalogItem
{
    protected $attributes = ['available' => true, 'has_variants' => false, 'offer_only' => false, 'restricted_sides' => false, 'veggie' => false, 'menu_supplement' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [...parent::casts(), 'has_variants' => 'boolean', 'offer_only' => 'boolean', 'restricted_sides' => 'boolean', 'compatible_side_ids' => 'array', 'display_category_id' => 'integer', 'veggie' => 'boolean', 'menu_supplement' => 'integer', 'allergens' => 'array'];
    }

    /** @return BelongsTo<Product, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    /** @return HasMany<Product, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position')->orderBy('id');
    }

    public function displayName(): string
    {
        return $this->variant_label ? $this->name.' — '.$this->variant_label : $this->name;
    }

    /** Variants follow the days chosen on their parent dish. */
    public function weekdays(): ?array
    {
        return $this->parent_id !== null && $this->parent ? $this->parent->weekdays() : parent::weekdays();
    }

    public function categoryCode(): ?string
    {
        $categoryId = ($this->parent ?? $this)->getAttribute('category_id');

        return app(CategoryCodes::class)->of($categoryId === null ? null : (int) $categoryId);
    }

    /** The menu category the dish is listed under: the one chosen for display, otherwise its own type's category. */
    public function displayCategoryId(): ?int
    {
        $owner = $this->parent ?? $this;
        $categoryId = $owner->getAttribute('display_category_id') ?? $owner->getAttribute('category_id');

        return $categoryId === null ? null : (int) $categoryId;
    }

    /** The 14 allergens to declare (EU regulation 1169/2011), in the usual order. */
    public const ALLERGENS = ['gluten' => 'Gluten', 'crustaceans' => 'Crustacés', 'eggs' => 'Œufs', 'fish' => 'Poisson', 'peanuts' => 'Arachides', 'soy' => 'Soja', 'milk' => 'Lait',
        'nuts' => 'Fruits à coque', 'celery' => 'Céleri', 'mustard' => 'Moutarde', 'sesame' => 'Sésame', 'sulphites' => 'Sulfites', 'lupin' => 'Lupin', 'molluscs' => 'Mollusques'];

    /**
     * Allergens shown and filtered on the menu card: a variant follows its parent dish, a dish with variants gathers those of its variants.
     *
     * @return list<string>|null null when not filled in
     */
    public function allergenCodes(): ?array
    {
        if ($this->allergens !== null) {
            return array_values(array_intersect(array_keys(self::ALLERGENS), $this->allergens));
        }
        if ($this->parent_id !== null) {
            return $this->parent?->allergenCodes();
        }

        return null;
    }

    /** A dish with variants is veggie when ticked itself, or when every one of its variants is. */
    public function isVeggie(): bool
    {
        if ($this->veggie) {
            return true;
        }

        return $this->has_variants && $this->variants->isNotEmpty() && $this->variants->every(fn (Product $variant) => $variant->veggie);
    }

    public function requiresSide(): bool
    {
        return $this->categoryCode() === 'main';
    }

    public function includesSide(): bool
    {
        return $this->categoryCode() === 'chef_main';
    }

    public function acceptsSide(Product $side): bool
    {
        $owner = $this->parent ?? $this;

        return $side->categoryCode() === 'side' && (! $owner->getAttribute('restricted_sides') || in_array($side->id, $owner->getAttribute('compatible_side_ids') ?? [], true));
    }

    /** Sold only inside a menu: inherited from the category of the dish (or of the dish its variant belongs to). */
    public function menuOnly(): bool
    {
        $categoryId = ($this->parent ?? $this)->getAttribute('category_id');

        return app(CategoryCodes::class)->menuOnly($categoryId === null ? null : (int) $categoryId);
    }

    /** Menu type (Menu enfant, Menu étudiant…) of the category of a product reserved for menus. */
    public function menuTypeId(): ?int
    {
        $categoryId = ($this->parent ?? $this)->getAttribute('category_id');

        return app(CategoryCodes::class)->menuType($categoryId === null ? null : (int) $categoryId);
    }

    /**
     * Inside a step menu, may this product (a side, a sauce…) follow the dish? Products reserved for menus accept the
     * companions ticked on the dish (all of them when none is ticked); the other dishes follow their usual side restriction.
     */
    public function allowsCompanion(Product $companion): bool
    {
        $owner = $this->parent ?? $this;
        $allowed = $owner->getAttribute('compatible_side_ids') ?? [];

        // A dish reserved for menus without any side ticked offers them all.
        if ($this->menuOnly()) {
            return $allowed === [] || in_array($companion->id, $allowed, true);
        }

        return ! $owner->getAttribute('restricted_sides') || in_array($companion->id, $allowed, true);
    }

    /**
     * Dishes that can be sold on their own: neither reserved for offers nor in a category reserved for menus.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSoldAlone(Builder $query): void
    {
        $query->where('offer_only', false);
        $menuOnly = app(CategoryCodes::class)->menuOnlyIds();
        if ($menuOnly !== []) {
            $query->where(fn (Builder $q) => $q->whereNull('category_id')->orWhereNotIn('category_id', $menuOnly));
        }
    }
}
