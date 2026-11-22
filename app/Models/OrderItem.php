<?php

namespace App\Models;

use App\Services\FeaturedProductService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $quantity
 * @property int $unit_price
 * @property array<int, array{name: string, quantity: int, product_id?: int, category?: string, step?: string, included?: bool, price?: int, supplement?: int}> $composition
 * @property array<string, mixed>|null $pricing_snapshot
 */
class OrderItem extends Model
{
    protected $guarded = [];

    /** Popular dishes on the home page are counted from orders: recount after any change. */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(FeaturedProductService::CACHE_KEY));
        static::deleted(fn () => Cache::forget(FeaturedProductService::CACHE_KEY));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['composition' => 'array', 'pricing_snapshot' => 'array', 'quantity' => 'integer', 'unit_price' => 'integer'];
    }
}
