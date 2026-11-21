<?php

namespace App\Services;

use App\Models\MenuRule;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Validation\ValidationException;

/**
 * "Recommander": rebuilds cart lines from a past order, at today's prices. Lines that can no longer be sold
 * (product removed, formula changed, out of stock…) are left out and counted, so the customer is told.
 */
class ReorderService
{
    /** @return array{cart: array<string, int>, missing: list<string>} */
    public function cartFrom(Order $order): array
    {
        $catalog = app(CatalogService::class);
        $cart = [];
        $missing = [];
        foreach ($order->items as $item) {
            if ($item->item_type === 'promotion') {
                continue;
            }
            $key = $this->key($item);
            try {
                if ($key === null) {
                    throw ValidationException::withMessages(['cart' => 'indisponible']);
                }
                $catalog->quote([$key => $item->quantity]);
                $cart[$key] = min(50, ($cart[$key] ?? 0) + $item->quantity);
            } catch (ValidationException) {
                $missing[] = $item->name;
            }
        }

        return ['cart' => $cart, 'missing' => $missing];
    }

    private function key(OrderItem $item): ?string
    {
        $menus = app(DynamicMenuService::class);
        $parts = collect($item->composition);

        return match ($item->item_type) {
            'product', 'menu', 'offer' => $item->item_type.':'.$item->item_id,
            'paired_product' => $menus->key($parts->filter(fn ($part) => isset($part['category'], $part['product_id']))->mapWithKeys(fn ($part) => [$part['category'] => (int) $part['product_id']])->all()),
            'dynamic_menu' => $this->formulaKey($item),
            default => null,
        };
    }

    /** A formula: by product category for classic ones, step by step (matched on the step's title) for the others. */
    private function formulaKey(OrderItem $item): ?string
    {
        $rule = MenuRule::query()->with('menuSteps.category')->find($item->item_id);
        if (! $rule) {
            return null;
        }
        $menus = app(DynamicMenuService::class);
        $parts = collect($item->composition)->reject(fn ($part) => ! empty($part['included']));
        if (! $rule->uses_steps) {
            return $menus->key($parts->filter(fn ($part) => isset($part['category'], $part['product_id']))->mapWithKeys(fn ($part) => [$part['category'] => (int) $part['product_id']])->all(), $rule->id);
        }
        $steps = [];
        foreach ($parts as $part) {
            $step = $rule->menuSteps->first(fn ($step) => ! $step->included && $step->title() === ($part['step'] ?? null));
            if (! $step || ! isset($part['product_id'])) {
                return null;
            }
            $steps[$step->id][] = (int) $part['product_id'];
        }

        return $menus->stepKey($rule->id, $steps);
    }
}
