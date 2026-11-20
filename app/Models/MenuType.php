<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of menu ("Menu enfant", "Menu étudiant"…) with its own categories reserved for menus. A formula of this type
 * offers one article of each of these categories, in their order: nothing else to set up.
 *
 * @property int $id
 * @property string $name
 * @property int $position
 * @property-read Collection<int, Category> $categories
 */
class MenuType extends Model
{
    protected $guarded = [];

    protected $attributes = ['position' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<MenuRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(MenuRule::class);
    }

    /** "étudiant" for "Menu étudiant": the word added to the names of its categories ("Plat étudiant"). */
    public function suffix(): string
    {
        $suffix = trim((string) preg_replace('/^menus?\s+/iu', '', $this->name));

        return mb_strtolower(mb_substr($suffix, 0, 1)).mb_substr($suffix, 1);
    }
}
