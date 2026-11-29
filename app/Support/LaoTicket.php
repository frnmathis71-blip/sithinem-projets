<?php

namespace App\Support;

use App\Models\Menu;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Lao version of the order ticket, for kitchen staff who do not read French.
 * Dish names come from the optional "name_lo" field of the catalogue (French name when it is empty).
 */
class LaoTicket
{
    public const LABELS = [
        'cuisine' => 'ຄົວ · CUISINE',
        'salle' => 'ໜ້າຮ້ານ · SALLE',
        'order' => 'ອໍເດີ',
        'pickup' => 'ມາຮັບ',
        'items' => 'ລາຍການ',
        'comment' => 'ຄຳເຫັນຂອງລູກຄ້າ · COMMENTAIRE',
        'no_comment' => 'ບໍ່ມີຄຳເຫັນ',
        'per_menu' => 'ຕໍ່ຊຸດ',
    ];

    public const STATUSES = [
        'awaiting_payment' => 'ລໍຖ້າຈ່າຍເງິນ',
        'received' => 'ໄດ້ຮັບແລ້ວ',
        'preparing' => 'ກຳລັງກະກຽມ',
        'ready' => 'ພ້ອມແລ້ວ',
        'completed' => 'ສຳເລັດ',
        'cancelled' => 'ຍົກເລີກ',
    ];

    /** @var array<string, array<int, string>> */
    private array $names = ['product' => [], 'menu' => [], 'offer' => []];

    /** @param Collection<int, Order> $orders */
    public function __construct(Collection $orders)
    {
        $ids = ['product' => [], 'menu' => [], 'offer' => []];
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                if (isset($ids[$item->item_type]) && $item->item_id) {
                    $ids[$item->item_type][] = (int) $item->item_id;
                }
                foreach ($item->composition ?? [] as $part) {
                    if (! empty($part['product_id'])) {
                        $ids['product'][] = (int) $part['product_id'];
                    }
                }
            }
        }
        $this->names['product'] = Product::withTrashed()->with(['parent' => fn ($q) => $q->withTrashed()])->whereIn('id', array_unique($ids['product']))->get()
            ->mapWithKeys(fn (Product $product) => [$product->id => $this->productName($product)])->filter()->all();
        foreach (['menu' => Menu::class, 'offer' => Offer::class] as $kind => $model) {
            $this->names[$kind] = $model::withTrashed()->whereIn('id', array_unique($ids[$kind]))->whereNotNull('name_lo')->where('name_lo', '!=', '')->pluck('name_lo', 'id')->all();
        }
    }

    /** Lao name of an order line or of one of its parts, or null when none was entered. */
    public function name(string $type, ?int $id): ?string
    {
        return $id ? ($this->names[$type][$id] ?? null) : null;
    }

    private function productName(Product $product): ?string
    {
        $name = $product->name_lo ?: $product->parent?->name_lo;

        return $name ? ($product->variant_label ? $name.' — '.$product->variant_label : $name) : null;
    }
}
