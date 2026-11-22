<?php

namespace App\Models;

use App\Services\PromotionService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Promotional offer on à la carte dishes (menus, formulas and grouped offers keep their own price).
 *
 * - "discount": the targeted dishes cost less (struck-through price), in percent or euros;
 * - "buy_get": for each `buy_quantity` targeted dishes bought, `reward_quantity` reward dishes are free
 *   (100 %) or discounted, the cheapest ones first;
 * - "order": the whole order costs less once it reaches `min_total`.
 *
 * Amounts are in cents; `value` is a percentage (1-100) or cents depending on `value_type`.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string $type
 * @property string $target_type
 * @property int|null $target_id
 * @property string|null $reward_target_type
 * @property int|null $reward_target_id
 * @property int $buy_quantity
 * @property int $reward_quantity
 * @property string $value_type
 * @property int $value
 * @property int|null $min_total
 * @property int|null $max_per_order
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property array<int, int|string>|null $available_weekdays
 * @property bool $active
 */
class Promotion extends Model
{
    public const TYPES = [
        'discount' => 'Remise sur des articles (prix barré)',
        'buy_get' => 'Article(s) acheté(s), article(s) offert(s) ou remisé(s)',
        'order' => 'Remise sur la commande',
    ];

    public const TARGETS = ['all' => 'Toute la carte (menus et formules compris)', 'category' => 'Une catégorie', 'product' => 'Un plat'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => app(PromotionService::class)->forget());
        static::deleted(fn () => app(PromotionService::class)->forget());
    }

    protected $attributes = ['target_type' => 'all', 'buy_quantity' => 1, 'reward_quantity' => 1, 'value_type' => 'percent', 'active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['target_id' => 'integer', 'reward_target_id' => 'integer', 'buy_quantity' => 'integer', 'reward_quantity' => 'integer', 'value' => 'integer',
            'min_total' => 'integer', 'max_per_order' => 'integer', 'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date',
            'available_weekdays' => 'array', 'active' => 'boolean'];
    }

    /** @return list<int>|null */
    public function weekdays(): ?array
    {
        $days = $this->available_weekdays;

        return is_array($days) && $days !== [] ? array_values(array_map('intval', $days)) : null;
    }

    /** Active for a pickup on this day (Europe/Paris calendar day): period and weekdays. */
    public function validOn(CarbonInterface $day): bool
    {
        $date = $day->format('Y-m-d');
        $days = $this->weekdays();

        return $this->active
            && ($this->starts_on === null || $date >= $this->starts_on->format('Y-m-d'))
            && ($this->ends_on === null || $date <= $this->ends_on->format('Y-m-d'))
            && ($days === null || in_array($day->isoWeekday(), $days, true));
    }

    /** Still to come or running: not over and not switched off. */
    public function current(CarbonInterface $today): bool
    {
        return $this->active && ($this->ends_on === null || $today->format('Y-m-d') <= $this->ends_on->format('Y-m-d'));
    }

    /** Amount taken off one unit at this price. */
    public function cut(int $price): int
    {
        $cut = $this->value_type === 'percent' ? (int) round($price * min(100, $this->value) / 100) : $this->value;

        return max(0, min($price, $cut));
    }

    /** "-5 %", "-1,50 €", "offert". */
    public function valueLabel(): string
    {
        if ($this->type === 'buy_get' && $this->value_type === 'percent' && $this->value >= 100) {
            return 'offert';
        }

        return $this->value_type === 'percent' ? '-'.$this->value.' %' : '-'.number_format($this->value / 100, 2, ',', ' ').' €';
    }

    /** "Uniquement le mardi", "Du 01/12 au 24/12", … for the customer. */
    public function periodLabel(): ?string
    {
        $parts = [];
        $days = $this->weekdays();
        if ($days !== null) {
            sort($days);
            $names = array_map(fn (int $day) => CatalogItem::WEEKDAYS[$day], $days);
            $last = array_pop($names);
            $parts[] = $names === [] ? 'le '.$last : 'les '.implode(', ', $names).' et '.$last;
        }
        if ($this->starts_on && $this->ends_on) {
            $parts[] = 'du '.$this->starts_on->format('d/m').' au '.$this->ends_on->format('d/m/Y');
        } elseif ($this->ends_on) {
            $parts[] = 'jusqu’au '.$this->ends_on->format('d/m/Y');
        } elseif ($this->starts_on) {
            $parts[] = 'à partir du '.$this->starts_on->format('d/m/Y');
        }

        return $parts === [] ? null : ucfirst(implode(', ', $parts));
    }
}
