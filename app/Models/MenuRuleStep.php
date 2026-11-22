<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a menu made of steps: the customer picks between min_choices and max_choices products of the category
 * (none at all when the step is optional). With depends_on, only the products allowed by the dish chosen at that
 * earlier step (1-based rank) are offered: the sides of a kids' dish, for instance. An included step offers no choice:
 * every available article of its category (allowed by the dish) comes with the menu.
 *
 * @property int $id
 * @property int $menu_rule_id
 * @property int|null $category_id
 * @property string|null $label
 * @property int $position
 * @property bool $required
 * @property int $min_choices
 * @property int $max_choices
 * @property int|null $depends_on
 * @property bool $included
 * @property-read Category|null $category
 */
class MenuRuleStep extends Model
{
    protected $guarded = [];

    protected $attributes = ['position' => 0, 'required' => true, 'min_choices' => 1, 'max_choices' => 1, 'included' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['category_id' => 'integer', 'position' => 'integer', 'required' => 'boolean', 'min_choices' => 'integer', 'max_choices' => 'integer', 'depends_on' => 'integer', 'included' => 'boolean'];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function title(): string
    {
        return $this->label ?: ($this->category->name ?? 'Étape');
    }

    /** Smallest number of products to pick when the customer fills the step (an optional step can also stay empty). */
    public function minimum(): int
    {
        return max(1, $this->min_choices);
    }

    public function maximum(): int
    {
        return max($this->minimum(), $this->max_choices);
    }

    /** "1 choix", "1 à 2 choix", "Facultatif · jusqu’à 2 choix"… */
    /** What the customer reads under a step: « 1 choix à faire », « Entre 1 et 3 choix », « Facultatif · jusqu’à 2 choix ». */
    public function customerHint(): string
    {
        if (! $this->required) {
            return 'Facultatif · jusqu’à '.$this->maximum().' choix';
        }

        return $this->minimum() === $this->maximum() ? $this->minimum().' choix à faire' : 'Entre '.$this->minimum().' et '.$this->maximum().' choix';
    }

    public function hint(): string
    {
        $range = $this->minimum() === $this->maximum() ? $this->minimum().' choix' : $this->minimum().' à '.$this->maximum().' choix';

        return $this->required ? 'Obligatoire · '.$range : 'Facultatif · '.($this->minimum() === 1 ? 'jusqu’à '.$this->maximum().' choix' : $range);
    }
}
