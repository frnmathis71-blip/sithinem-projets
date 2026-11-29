<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogManagementService
{
    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $restore  Also accept an archived item and put it back on sale with these changes.
     */
    public function save(string $kind, ?int $id, array $data, bool $restore = false): CatalogItem
    {
        return app(RestaurantLock::class)->run(function () use ($kind, $id, $data, $restore) {
            $model = app(CatalogService::class)->model($kind);
            $entry = $id ? ($restore ? $model::query()->withTrashed() : $model::query())->findOrFail($id) : new $model;
            if ($restore && $entry->trashed()) {
                $entry->setAttribute($entry->getDeletedAtColumn(), null);
            }
            if ($entry instanceof Product && $entry->parent_id !== null) {
                throw ValidationException::withMessages(['variants' => 'Modifiez cette déclinaison depuis son plat principal.']);
            }
            $variants = $data['variants'] ?? [];
            $composition = array_filter($data['composition'] ?? [], fn ($q) => (int) $q > 0);
            $newProduct = $data['offer_product'] ?? [];
            unset($data['variants'], $data['composition'], $data['offer_product'], $data['create_offer_product'], $data['no_end_date']);
            if ($kind === 'product' && ($data['has_variants'] ?? false)) {
                $prices = array_column($variants, 'price');
                if ($prices === []) {
                    throw ValidationException::withMessages(['variants' => 'Ajoutez au moins une déclinaison.']);
                }
                $data['price'] = min($prices);
            }
            if ($kind === 'product' && str_starts_with((string) ($data['category_id'] ?? ''), 'type:')) {
                $code = substr($data['category_id'], 5);
                $category = Category::query()->where('code', $code)->where('menu_only', false)->orderBy('id')->first();
                if (! $category) {
                    $name = Category::LABELS[$code];
                    while (Category::query()->where('name', $name)->exists()) {
                        $name .= ' · '.$code;
                    }
                    $category = Category::create(['name' => $name, 'code' => $code]);
                }
                $data['category_id'] = $category->id;
            }
            $entry->fill($data)->save();
            if ($entry instanceof Product) {
                if (array_key_exists('restricted_sides', $data)) {
                    $sideIds = array_map('intval', $data['compatible_side_ids'] ?? []);
                    foreach ($sideIds as $sideId) {
                        $side = Product::query()->find($sideId);
                        if (! $side || $side->has_variants || $side->categoryCode() !== 'side') {
                            throw ValidationException::withMessages(['compatible_side_ids' => 'Choisissez uniquement des accompagnements ou leurs déclinaisons.']);
                        }
                        // A dish reserved for menus is served with sides reserved for menus (and the other way round).
                        if ($side->menuOnly() !== $entry->menuOnly() || $side->menuTypeId() !== $entry->menuTypeId()) {
                            throw ValidationException::withMessages(['compatible_side_ids' => $entry->menuOnly() ? 'Ce plat est réservé aux menus : choisissez des accompagnements d’une catégorie réservée aux menus.' : 'Les accompagnements réservés aux menus ne s’associent qu’aux plats réservés aux menus.']);
                        }
                    }
                    $entry->update(['compatible_side_ids' => $sideIds]);
                }
                $ids = [];
                foreach (($entry->has_variants ? $variants : []) as $position => $variant) {
                    $child = empty($variant['id']) ? new Product : $entry->variants()->whereKey($variant['id'])->first();
                    if (! $child) {
                        throw ValidationException::withMessages(['variants' => 'Une déclinaison ne correspond pas à ce plat. Rechargez le formulaire.']);
                    }
                    if (array_key_exists('image', $variant)) {
                        $child->image = $variant['image'];
                    }
                    $child->fill(['parent_id' => $entry->id, 'name' => $entry->name, 'name_lo' => $entry->getAttribute('name_lo'), 'variant_label' => $variant['label'], 'price' => $variant['price'], 'available' => $variant['available'], 'veggie' => (bool) ($variant['veggie'] ?? false), 'offer_only' => $entry->offer_only, 'menu_supplement' => $entry->menu_supplement, 'category_id' => $entry->getAttribute('category_id'), 'position' => $position])->save();
                    $ids[] = $child->id;
                }
                $entry->variants()->whereNotIn('id', $ids)->delete();
            } else {
                if ($kind === 'offer' && $newProduct !== []) {
                    $product = Product::query()->create(['name' => $newProduct['name'], 'description' => $newProduct['description'] ?? null, 'price' => $newProduct['price'], 'available' => true, 'offer_only' => true]);
                    $composition[$product->id] = $newProduct['quantity'];
                }
                $products = Product::query()->with('parent')->whereIn('id', array_keys($composition))->get();
                if ($composition === [] || $products->count() !== count($composition)) {
                    throw ValidationException::withMessages(['composition' => 'Sélectionnez au moins un produit valide ou créez un produit réservé à l’offre.']);
                }
                foreach ($products as $product) {
                    if ($product->has_variants || ($product->parent_id && (! $product->parent || $product->parent->trashed() || ! $product->parent->has_variants))
                        || ($kind !== 'offer' && ($product->offer_only || $product->parent?->offer_only))) {
                        throw ValidationException::withMessages(['composition' => 'Choisissez une déclinaison précise. Les produits réservés aux offres ne peuvent pas être inclus dans un menu classique.']);
                    }
                    if ($product->menuOnly()) {
                        throw ValidationException::withMessages(['composition' => '« '.$product->displayName().' » est réservé aux menus à étapes : il ne peut pas entrer dans une composition fixe.']);
                    }
                }
                DB::table($kind.'_items')->where($kind.'_id', $entry->id)->delete();
                foreach ($composition as $product => $quantity) {
                    DB::table($kind.'_items')->insert([$kind.'_id' => $entry->id, 'product_id' => $product, 'quantity' => $quantity]);
                }
            }

            return $entry;
        });
    }

    /**
     * Order of the dishes inside their menu card category, as dragged in the back office (first id first).
     *
     * @param  list<int>  $ids
     */
    public function reorder(array $ids): void
    {
        app(RestaurantLock::class)->run(function () use ($ids) {
            foreach ($ids as $position => $id) {
                Product::query()->whereKey($id)->whereNull('parent_id')->update(['position' => $position + 1]);
            }
        });
    }

    /** "En rupture" switch of the menu card list: the dish (and so its variants) stops or starts being sold. */
    public function setAvailable(Product $product, bool $available): void
    {
        app(RestaurantLock::class)->run(fn () => $product->update(['available' => $available]));
    }

    public function cents(string $price): int
    {
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '.', $price)), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
