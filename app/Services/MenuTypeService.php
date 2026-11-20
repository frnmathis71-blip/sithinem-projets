<?php

namespace App\Services;

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\MenuType;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Menu types ("Menu enfant", "Menu étudiant"…): each has its own categories reserved for menus. A formula of a type
 * offers one article of each of them, in order.
 */
class MenuTypeService
{
    /** Categories created with a new type, in the order the customer goes through them. */
    public const DEFAULT_CATEGORIES = ['main' => 'Plat', 'side' => 'Accompagnement', 'dessert' => 'Dessert', 'drink' => 'Boisson'];

    /** @return Collection<int, MenuType> */
    public function ordered(): Collection
    {
        return MenuType::query()->with('categories')->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Creates a type with its categories ("Menu midi" → Plat midi, Accompagnement midi…), or renames one.
     * Renaming a type leaves the names of its categories alone (they can be renamed on the card page).
     */
    public function save(Request $request, ?int $id = null): MenuType
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('menu_types', 'name')->ignore($id)],
            'categories' => 'sometimes|array', 'categories.*' => ['string', 'distinct', Rule::in(array_keys(self::DEFAULT_CATEGORIES))],
        ], [
            'name.required' => 'Donnez un nom au type de menu, par exemple « Menu étudiant ».',
            'name.unique' => 'Un type de menu porte déjà ce nom.',
        ]);

        return app(RestaurantLock::class)->run(function () use ($data, $id) {
            $type = $id ? MenuType::query()->findOrFail($id) : new MenuType(['position' => (int) MenuType::query()->max('position') + 1]);
            $type->name = trim($data['name']);
            $type->save();
            if (! $id) {
                $codes = $data['categories'] ?? array_keys(self::DEFAULT_CATEGORIES);
                $position = (int) Category::query()->max('position') + 1;
                foreach (self::DEFAULT_CATEGORIES as $code => $label) {
                    if (! in_array($code, $codes, true)) {
                        continue;
                    }
                    $name = $label.' '.$type->suffix();
                    if (Category::query()->where('name', $name)->exists()) {
                        throw ValidationException::withMessages(['name' => 'La catégorie « '.$name.' » existe déjà : choisissez un autre nom de menu.']);
                    }
                    Category::create(['name' => $name, 'code' => $code, 'menu_only' => true, 'menu_type_id' => $type->id, 'position' => $position++]);
                }
            }

            return $type;
        });
    }

    /**
     * Deletes a type. Its categories stay reserved for menus, and its formulas keep their steps (they become formulas
     * with custom steps).
     */
    public function delete(int $id): void
    {
        app(RestaurantLock::class)->run(function () use ($id) {
            $type = MenuType::query()->findOrFail($id);
            MenuRule::withTrashed()->where('menu_type_id', $type->id)->update(['menu_type_id' => null]);
            Category::query()->where('menu_type_id', $type->id)->update(['menu_type_id' => null]);
            $type->delete();
        });
    }
}
