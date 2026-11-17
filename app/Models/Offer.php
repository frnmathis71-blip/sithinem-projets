<?php

namespace App\Models;

use App\Services\PromotionService;
use Carbon\CarbonImmutable;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 */
class Offer extends CatalogItem
{
    protected static function booted(): void
    {
        // The "Offres" tab is shown only while an offer is on sale.
        static::saved(fn () => app(PromotionService::class)->forget());
        static::deleted(fn () => app(PromotionService::class)->forget());
    }
}
