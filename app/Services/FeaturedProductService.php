<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class FeaturedProductService
{
    public const CACHE_KEY = 'featured-products:units-sold';

    /**
     * Units sold per dish (variants counted on their parent), across every order kept.
     * Reading every order line on each home page view grew slower with each order: the totals
     * are kept for a quarter of an hour at most, and dropped as soon as an order changes.
     *
     * @return array<int, int>
     */
    public function unitsSold(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addMinutes(15), function () {
            $parents = Product::withTrashed()->pluck('parent_id', 'id');
            $counts = [];
            foreach (OrderItem::query()->whereIn('order_id', Order::query()->select('id')->whereNotIn('status', ['cancelled', 'awaiting_payment']))->cursor() as $line) {
                $parts = $line->item_type === 'product' ? [['product_id' => $line->item_id, 'quantity' => 1]] : $line->composition;
                foreach ($parts as $part) {
                    $id = $part['product_id'] ?? null;
                    $id = $parents[$id] ?? $id;
                    if ($id) {
                        $counts[$id] = ($counts[$id] ?? 0) + $line->quantity * $part['quantity'];
                    }
                }
            }

            return $counts;
        });
    }

    /** @param Collection<int, Product> $products
     * @return Collection<int, Product>
     */
    public function select(Collection $products): Collection
    {
        $catalog = app(CatalogService::class);
        $eligible = $products->filter(fn (Product $p) => in_array($p->categoryCode(), ['starter', 'main', 'chef_main', 'side'], true)
            && ($p->has_variants ? $p->variants->contains(fn (Product $v) => $catalog->productAvailable($v)) : $catalog->productAvailable($p)))->keyBy('id');
        $units = $this->unitsSold();
        $counts = array_intersect_key($units, $eligible->all());
        $ranked = $eligible->filter(fn (Product $p) => ($counts[$p->id] ?? 0) >= config('restaurant.featured_min_units', 3))
            ->sort(fn (Product $a, Product $b) => $counts[$b->id] <=> $counts[$a->id] ?: $a->id <=> $b->id);

        return $ranked->concat($eligible->filter(fn (Product $p) => $p->categoryCode() === 'chef_main' && ! $ranked->has($p->id)))
            ->take(config('restaurant.featured_limit', 6))->values();
    }
}
