<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Applies the promotional offers to a quoted cart. One instance per request (scoped): the promotions
 * are read once, and forgotten whenever one is saved or deleted.
 *
 * Rules, in this order:
 * 1. "discount": each à la carte dish gets the best price cut that targets it (never cumulated);
 * 2. "buy_get": with the prices from step 1, each promotion pairs bought dishes with reward dishes,
 *    the cheapest rewards first; a dish counts in one pairing only, across all such promotions;
 * 3. "order": the best order discount whose minimum is reached by the cart before any promotion.
 * A "discount" on the whole menu ("all") also lowers the price of menus and formulas; grouped offers
 * keep their own price. All of them count towards an order minimum.
 */
class PromotionService
{
    /** @var Collection<int, Promotion>|null */
    private ?Collection $promotions = null;

    /** @var array<int, string>|null */
    private ?array $categoryNames = null;

    private ?bool $hasCurrentOffers = null;

    /** @return Collection<int, Promotion> */
    public function all(): Collection
    {
        return $this->promotions ??= Promotion::query()->where('active', true)->orderBy('id')->get();
    }

    public function forget(): void
    {
        $this->promotions = null;
        $this->categoryNames = null;
        $this->hasCurrentOffers = null;
    }

    /** The calendar day of the pickup in the restaurant's time zone, today when not chosen yet. */
    /**
     * Whether the "Offres" page has something to show (a grouped offer on sale or a current promotion):
     * otherwise its tab and links are hidden. Read once per request.
     */
    public function hasCurrentOffers(): bool
    {
        return $this->hasCurrentOffers ??= $this->all()->contains(fn (Promotion $promotion) => $promotion->current($this->day()))
            || Offer::query()->where('available', true)->where('starts_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))->exists();
    }

    public function day(?CarbonInterface $pickup = null): CarbonImmutable
    {
        return CarbonImmutable::instance($pickup ?? CarbonImmutable::now())->timezone('Europe/Paris')->startOfDay();
    }

    /** @return Collection<int, Promotion> */
    public function validOn(?CarbonInterface $pickup = null, ?string $type = null): Collection
    {
        $day = $this->day($pickup);

        return $this->all()->filter(fn (Promotion $promotion) => ($type === null || $promotion->type === $type) && $promotion->validOn($day))->values();
    }

    /** Does the dish (or the dish its variant belongs to) fall within this target? */
    public function matches(?string $targetType, ?int $targetId, Product $product): bool
    {
        if ($product->offer_only || $product->menuOnly()) {
            return false;
        }
        $owner = $product->parent ?? $product;

        return match ($targetType) {
            'all' => true,
            'category' => $targetId !== null && in_array($targetId, [(int) $owner->getAttribute('category_id'), (int) $owner->getAttribute('display_category_id')], true),
            'product' => $targetId !== null && in_array($targetId, [$product->id, $owner->id], true),
            default => false,
        };
    }

    /**
     * Price of one unit of a dish for a pickup day, with the best "discount" promotion.
     *
     * @return array{price: int, original: int, promotion: Promotion|null}
     */
    public function unitPrice(Product $product, ?CarbonInterface $pickup = null): array
    {
        $best = null;
        $cut = 0;
        foreach ($this->validOn($pickup, 'discount') as $promotion) {
            $amount = $promotion->cut($product->price);
            if ($amount > $cut && $this->matches($promotion->target_type, $promotion->target_id, $product)) {
                [$best, $cut] = [$promotion, $amount];
            }
        }

        return ['price' => $product->price - $cut, 'original' => $product->price, 'promotion' => $best];
    }

    /**
     * Price of one menu or formula for a pickup day: only a "discount" on the whole menu ("all") lowers it.
     *
     * @return array{price: int, original: int, promotion: Promotion|null}
     */
    public function menuPrice(int $price, ?CarbonInterface $pickup = null): array
    {
        $best = null;
        $cut = 0;
        foreach ($this->validOn($pickup, 'discount') as $promotion) {
            $amount = $promotion->cut($price);
            if ($promotion->target_type === 'all' && $amount > $cut) {
                [$best, $cut] = [$promotion, $amount];
            }
        }

        return ['price' => $price - $cut, 'original' => $price, 'promotion' => $best];
    }

    /**
     * Lowest price shown on a card: the dish itself, or its cheapest variant.
     *
     * @return array{price: int, original: int, promotion: Promotion|null}
     */
    public function cardPrice(Product $product, ?CarbonInterface $pickup = null): array
    {
        if (! $product->has_variants) {
            return $this->unitPrice($product, $pickup);
        }
        $prices = $product->variants->where('available', true)->map(fn (Product $variant) => $this->unitPrice($variant->setRelation('parent', $product), $pickup));

        return $prices->sortBy('price')->first() ?? ['price' => $product->price, 'original' => $product->price, 'promotion' => null];
    }

    /**
     * Promotions involving this dish that its price does not show today ("buy … get …", another day's cut), for its card.
     *
     * @return list<string>
     */
    public function badges(Product $product): array
    {
        $today = $this->day();
        $badges = [];
        foreach ($this->all() as $promotion) {
            if (! $promotion->current($today)) {
                continue;
            }
            $target = $this->matches($promotion->target_type, $promotion->target_id, $product);
            if ($promotion->type === 'buy_get' && ($target || $this->matches($promotion->reward_target_type ?? $promotion->target_type, $promotion->reward_target_type === null ? $promotion->target_id : $promotion->reward_target_id, $product))) {
                $badges[] = $promotion->name.($promotion->validOn($today) ? '' : ' · '.$promotion->periodLabel());
            } elseif ($promotion->type === 'discount' && $target && ! $promotion->validOn($today)) {
                // Today's price cut is already shown struck-through; another day's is announced.
                $badges[] = $promotion->valueLabel().' · '.$promotion->periodLabel();
            }
        }

        return $badges;
    }

    /**
     * Applies the promotions to quoted lines (CatalogService::quote shape). À la carte lines get their
     * reduced unit price (with `original_price`), and each other saving becomes a negative line.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{lines: array<int, array<string, mixed>>, discounts: array<int, array<string, mixed>>, subtotal: int, total: int, hints: list<string>}
     */
    public function apply(array $lines, ?CarbonInterface $pickup = null): array
    {
        $subtotal = 0;
        foreach ($lines as $line) {
            $subtotal += (int) $line['quantity'] * (int) $line['unit_price'];
        }
        // A dish with its side chosen in the builder ("paired_product") is still à la carte: both parts count.
        $productIds = collect($lines)->where('item_type', 'product')->pluck('item_id')
            ->merge(collect($lines)->where('item_type', 'paired_product')->flatMap(fn ($line) => array_column($line['composition'] ?? [], 'product_id')))->filter()->unique()->all();
        $products = $productIds === [] ? collect() : Product::withTrashed()->with('parent')->whereIn('id', $productIds)->get()->keyBy('id');
        $units = [];
        foreach ($lines as $index => $line) {
            if ($line['item_type'] === 'paired_product') {
                $cut = 0;
                $parts = [];
                foreach ($line['composition'] ?? [] as $part) {
                    $product = $products->get($part['product_id'] ?? 0);
                    if ($product) {
                        $price = $this->unitPrice($product, $pickup);
                        $cut += $price['original'] - $price['price'];
                        $parts[] = ['product' => $product, 'price' => $price['price']];
                    }
                }
                if ($cut > 0) {
                    $lines[$index]['unit_price'] = max(0, $line['unit_price'] - $cut);
                    $lines[$index]['pricing_snapshot'] = [...($line['pricing_snapshot'] ?? []), 'original_price' => $line['unit_price'], 'promotion' => 'Prix promotionnel'];
                }
                for ($i = 0; $i < $line['quantity']; $i++) {
                    array_push($units, ...$parts);
                }

                continue;
            }
            if (in_array($line['item_type'], ['menu', 'dynamic_menu'], true)) {
                $price = $this->menuPrice((int) $line['unit_price'], $pickup);
                if ($price['promotion']) {
                    $lines[$index]['unit_price'] = $price['price'];
                    $lines[$index]['pricing_snapshot'] = [...($line['pricing_snapshot'] ?? []), 'original_price' => $price['original'], 'promotion_id' => $price['promotion']->id, 'promotion' => $price['promotion']->name];
                }

                continue;
            }
            $product = $line['item_type'] === 'product' ? $products->get($line['item_id']) : null;
            if (! $product) {
                continue;
            }
            $price = $this->unitPrice($product, $pickup);
            if ($price['promotion']) {
                $lines[$index]['unit_price'] = $price['price'];
                $lines[$index]['pricing_snapshot'] = ['original_price' => $price['original'], 'promotion_id' => $price['promotion']->id, 'promotion' => $price['promotion']->name];
            }
            for ($i = 0; $i < $line['quantity']; $i++) {
                $units[] = ['product' => $product, 'price' => $price['price']];
            }
        }

        $discounts = [];
        $hints = [];
        foreach ($this->validOn($pickup, 'buy_get') as $promotion) {
            if ($promotion->min_total !== null && $subtotal < $promotion->min_total) {
                continue;
            }
            [$units, $saving, $rewards, $waiting] = $this->pair($promotion, $units);
            if ($saving > 0) {
                $discounts[] = $this->line($promotion, $saving, $rewards);
            } elseif ($waiting && $rewards === []) {
                $hints[] = 'Profitez de « '.$promotion->name.' » : '.$this->rewardHint($promotion).'.';
            }
        }

        $afterItems = $this->sum($lines) + (int) array_sum(array_column($discounts, 'unit_price'));
        $best = null;
        $bestCut = 0;
        foreach ($this->validOn($pickup, 'order') as $promotion) {
            if ($subtotal < ($promotion->min_total ?? 0)) {
                if ($promotion->min_total !== null && $promotion->min_total - $subtotal <= 1500) {
                    $hints[] = 'Plus que '.number_format(($promotion->min_total - $subtotal) / 100, 2, ',', ' ').' € pour profiter de « '.$promotion->name.' ».';
                }

                continue;
            }
            $cut = $promotion->cut($afterItems);
            if ($cut > $bestCut) {
                [$best, $bestCut] = [$promotion, $cut];
            }
        }
        if ($best) {
            $discounts[] = $this->line($best, $bestCut, []);
        }

        $total = max(0, $afterItems - $bestCut);

        return ['lines' => $lines, 'discounts' => $discounts, 'subtotal' => $subtotal, 'total' => $total, 'hints' => $hints];
    }

    /** Readable summary of a promotion for the back-office list. */
    public function summary(Promotion $promotion): string
    {
        $target = $this->targetLabel($promotion->target_type, $promotion->target_id);
        $text = match ($promotion->type) {
            'discount' => $promotion->valueLabel().' sur '.$target,
            'buy_get' => $promotion->buy_quantity.' acheté'.($promotion->buy_quantity > 1 ? 's' : '').' parmi '.$target.' = '
                .$promotion->reward_quantity.' '.($promotion->reward_target_type === null ? 'de plus' : 'parmi '.$this->targetLabel($promotion->reward_target_type, $promotion->reward_target_id))
                .' '.($promotion->valueLabel() === 'offert' ? 'offert'.($promotion->reward_quantity > 1 ? 's' : '') : 'à '.$promotion->valueLabel())
                .($promotion->max_per_order ? ' (au plus '.$promotion->max_per_order.' fois par commande)' : ''),
            default => $promotion->valueLabel().' sur la commande',
        };
        if ($promotion->min_total) {
            $text .= ' dès '.number_format($promotion->min_total / 100, 2, ',', ' ').' € d’achat';
        }

        return $text;
    }

    public function targetLabel(?string $type, ?int $id): string
    {
        return match ($type) {
            'category' => '« '.($this->categoryNames()[$id] ?? 'catégorie supprimée').' »',
            'product' => '« '.(Product::withTrashed()->whereKey($id)->value('name') ?? 'plat supprimé').' »',
            default => 'toute la carte (menus et formules compris)',
        };
    }

    /**
     * Pairs bought units with reward units for one "buy_get" promotion.
     *
     * @param  array<int, array{product: Product, price: int}>  $units
     * @return array{0: array<int, array{product: Product, price: int}>, 1: int, 2: array<string, int>, 3: bool}
     */
    private function pair(Promotion $promotion, array $units): array
    {
        $rewardType = $promotion->reward_target_type ?? $promotion->target_type;
        $rewardId = $promotion->reward_target_type === null ? $promotion->target_id : $promotion->reward_target_id;
        $saving = 0;
        $rewards = [];
        $applied = 0;
        // Enough dishes bought but not the reward yet: the cart suggests adding it.
        $bought = count(array_filter($units, fn ($unit) => $this->matches($promotion->target_type, $promotion->target_id, $unit['product'])));
        $involved = count(array_filter($units, fn ($unit) => $this->matches($promotion->target_type, $promotion->target_id, $unit['product']) || $this->matches($rewardType, $rewardId, $unit['product'])));
        $waiting = $bought >= $promotion->buy_quantity && $involved < $promotion->buy_quantity + $promotion->reward_quantity;
        while ($promotion->max_per_order === null || $applied < $promotion->max_per_order) {
            // The cheapest reward units are given; the most expensive bought units qualify.
            $candidates = array_filter($units, fn ($unit) => $this->matches($rewardType, $rewardId, $unit['product']));
            uasort($candidates, fn ($a, $b) => $a['price'] <=> $b['price']);
            $given = array_slice(array_keys($candidates), 0, $promotion->reward_quantity);
            $bought = array_filter($units, fn ($unit, $key) => ! in_array($key, $given, true) && $this->matches($promotion->target_type, $promotion->target_id, $unit['product']), ARRAY_FILTER_USE_BOTH);
            uasort($bought, fn ($a, $b) => $b['price'] <=> $a['price']);
            $qualifying = array_slice(array_keys($bought), 0, $promotion->buy_quantity);
            if (count($qualifying) < $promotion->buy_quantity) {
                break;
            }
            if (count($given) < $promotion->reward_quantity) {
                break;
            }
            foreach ($given as $key) {
                $saving += $promotion->cut($units[$key]['price']);
                $name = $units[$key]['product']->displayName();
                $rewards[$name] = ($rewards[$name] ?? 0) + 1;
            }
            foreach ([...$given, ...$qualifying] as $key) {
                unset($units[$key]);
            }
            $applied++;
        }

        return [$units, $saving, $rewards, $waiting];
    }

    /**
     * @param  array<string, int>  $rewards
     * @return array<string, mixed>
     */
    private function line(Promotion $promotion, int $saving, array $rewards): array
    {
        $composition = [];
        foreach ($rewards as $name => $quantity) {
            $composition[] = ['name' => $name.($promotion->valueLabel() === 'offert' ? ' (offert)' : ' ('.$promotion->valueLabel().')'), 'quantity' => $quantity];
        }

        return ['item_type' => 'promotion', 'item_id' => $promotion->id, 'name' => 'Offre : '.$promotion->name, 'composition' => $composition,
            'quantity' => 1, 'unit_price' => -$saving, 'pricing_snapshot' => ['promotion_id' => $promotion->id, 'type' => $promotion->type, 'summary' => $this->summary($promotion)]];
    }

    private function rewardHint(Promotion $promotion): string
    {
        $what = $promotion->reward_target_type === null ? 'un article de plus' : 'un article parmi '.$this->targetLabel($promotion->reward_target_type, $promotion->reward_target_id);

        return 'ajoutez '.$what.($promotion->valueLabel() === 'offert' ? ', il vous est offert' : ', il est à '.$promotion->valueLabel());
    }

    /** @param  array<int, array<string, mixed>>  $lines */
    private function sum(array $lines): int
    {
        return array_sum(array_map(fn ($line) => (int) $line['quantity'] * (int) $line['unit_price'], $lines));
    }

    /** @return array<int, string> */
    private function categoryNames(): array
    {
        return $this->categoryNames ??= Category::query()->pluck('name', 'id')->all();
    }
}
