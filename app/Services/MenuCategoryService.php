<?php

namespace App\Services;

use App\Models\Category;
use App\Models\MenuCategory;
use App\Models\MenuRule;
use App\Support\CategoryCodes;
use App\Support\DisplayOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Categories of formulas ("Formules classiques", "Formules plat du chef"…) created by the manager.
 * Formulas without a category are gathered under "Autres", always shown last.
 */
class MenuCategoryService
{
    /**
     * The formulas grouped as the tiles of the "Menus" tab: categories in their order, then "Autres".
     * Categories without any of the given formulas are left out.
     *
     * @param  Collection<int, MenuRule>  $rules
     * @return Collection<int, array{key: string, name: string, image: string|null, category: MenuCategory|null, rules: Collection<int, MenuRule>}>
     */
    public function groups(Collection $rules): Collection
    {
        $byCategory = $rules->groupBy(fn (MenuRule $rule) => (string) ($rule->menu_category_id ?? MenuCategory::OTHERS_KEY));
        $groups = [];
        foreach ([...$this->ordered()->all(), null] as $category) {
            $key = $category ? (string) $category->id : MenuCategory::OTHERS_KEY;
            /** @var Collection<int, MenuRule> $members */
            $members = $byCategory->get($key, collect())->values();
            if ($members->isNotEmpty()) {
                $groups[] = ['key' => $key, 'name' => $category->name ?? MenuCategory::OTHERS, 'image' => $category?->image, 'category' => $category, 'rules' => $members];
            }
        }

        return collect($groups);
    }

    /** @return Collection<int, MenuCategory> */
    public function ordered(): Collection
    {
        return MenuCategory::query()->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Creates (without $id) or updates a category: name, optional photo and rank among the categories.
     * The formulas themselves are not touched.
     */
    public function save(Request $request, ?int $id = null): MenuCategory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('menu_categories', 'name')->ignore($id), Rule::notIn([MenuCategory::OTHERS])],
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:20480',
            'remove_image' => 'sometimes|boolean',
            'position' => 'sometimes|integer|min:0|max:999',
            'product_categories' => 'sometimes|array', 'product_categories.*' => 'integer|distinct|exists:categories,id',
        ], [
            'name.required' => 'Donnez un nom à la catégorie.',
            'name.unique' => 'Une catégorie porte déjà ce nom.',
            'name.not_in' => '« Autres » est réservé aux formules sans catégorie : choisissez un autre nom.',
            'image.image' => 'La photo doit être une image JPG, PNG ou WebP.',
            'image.mimes' => 'La photo doit être une image JPG, PNG ou WebP.',
            'image.max' => 'La photo ne doit pas dépasser 20 Mo.',
        ]);
        $image = $request->hasFile('image') ? app(CatalogImageService::class)->store($request->file('image')) : null;

        $linked = $request->boolean('product_categories_sent') ? array_map('intval', $data['product_categories'] ?? []) : null;

        return app(RestaurantLock::class)->run(function () use ($id, $data, $image, $request, $linked) {
            $category = $this->write($id, trim($data['name']), $image, $request->boolean('remove_image'), $data['position'] ?? null);
            if ($linked !== null) {
                // Only categories reserved for menus can be the product categories of a menu category.
                Category::query()->where('menu_category_id', $category->id)->whereNotIn('id', $linked)->update(['menu_category_id' => null]);
                Category::query()->where('menu_only', true)->whereIn('id', $linked)->update(['menu_category_id' => $category->id]);
                app(CategoryCodes::class)->forget();
            }

            return $category;
        });
    }

    /**
     * Name and photo typed in the formula form under "+ Nouvelle catégorie".
     * Validated here, written by write() inside the formula's lock.
     *
     * @return array{name: string, image: string|null}
     */
    public function validateNew(Request $request): array
    {
        $data = $request->validate([
            'new_category_name' => ['required', 'string', 'max:255', Rule::unique('menu_categories', 'name'), Rule::notIn([MenuCategory::OTHERS])],
            'new_category_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:20480',
        ], [
            'new_category_name.required' => 'Donnez un nom à la nouvelle catégorie.',
            'new_category_name.unique' => 'Une catégorie porte déjà ce nom : choisissez-la dans la liste.',
            'new_category_name.not_in' => '« Autres » est réservé aux formules sans catégorie : choisissez un autre nom.',
            'new_category_image.image' => 'La photo de la catégorie doit être une image JPG, PNG ou WebP.',
            'new_category_image.mimes' => 'La photo de la catégorie doit être une image JPG, PNG ou WebP.',
            'new_category_image.max' => 'La photo de la catégorie ne doit pas dépasser 20 Mo.',
        ]);

        return ['name' => trim($data['new_category_name']), 'image' => $request->hasFile('new_category_image') ? app(CatalogImageService::class)->store($request->file('new_category_image')) : null];
    }

    /** Must run inside RestaurantLock. A new category without a rank goes last. */
    public function write(?int $id, string $name, ?string $image, bool $removeImage = false, ?int $position = null): MenuCategory
    {
        $category = $id ? MenuCategory::query()->findOrFail($id) : new MenuCategory;
        if (! $id && MenuCategory::query()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['new_category_name' => 'Une catégorie porte déjà ce nom : choisissez-la dans la liste.']);
        }
        $category->name = $name;
        if ($image !== null) {
            $category->image = $image;
        } elseif ($removeImage) {
            $category->image = null;
        }
        if (! $category->exists) {
            $category->position = (int) MenuCategory::query()->max('position') + 1;
        }
        $category->save();
        if ($position !== null) {
            DisplayOrder::place(MenuCategory::query(), $category, $position);
        } else {
            DisplayOrder::normalize(MenuCategory::query());
        }

        return $category;
    }

    /**
     * Deletes a category. Its formulas are kept and move to "Autres"; when there are some,
     * the manager must have confirmed it.
     */
    public function delete(int $id, bool $confirmed): int
    {
        return app(RestaurantLock::class)->run(function () use ($id, $confirmed) {
            $category = MenuCategory::query()->findOrFail($id);
            $count = MenuRule::query()->where('menu_category_id', $category->id)->count();
            if ($count > 0 && ! $confirmed) {
                throw ValidationException::withMessages(['menu_category' => 'La catégorie « '.$category->name.' » contient encore des formules : confirmez sa suppression.']);
            }
            MenuRule::withTrashed()->where('menu_category_id', $category->id)->update(['menu_category_id' => null]);
            $category->delete();
            DisplayOrder::normalize(MenuCategory::query());
            DisplayOrder::normalize(MenuRule::query()->whereNull('menu_category_id'));

            return $count;
        });
    }

    /** Moves a category one rank up (-1) or down (+1). */
    public function move(int $id, int $offset): void
    {
        app(RestaurantLock::class)->run(function () use ($id, $offset) {
            $category = MenuCategory::query()->findOrFail($id);
            $rank = $this->ordered()->search(fn (MenuCategory $entry) => $entry->is($category));
            DisplayOrder::place(MenuCategory::query(), $category, max(0, (int) $rank + $offset));
        });
    }
}
