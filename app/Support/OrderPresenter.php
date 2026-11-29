<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\PaymentService;

/** JSON shape of an order for the admin board's "mode commande" (orders waiting to be accepted). */
class OrderPresenter
{
    public const SOURCES = ['online' => 'Site internet', 'phone' => 'Téléphone', 'counter' => 'Comptoir'];

    /** @return array<string, mixed> */
    public static function order(Order $order): array
    {
        $summary = app(PaymentService::class)->summary($order);

        return [
            'id' => $order->id, 'number' => $order->number, 'label' => $order->label(), 'status' => $order->status, 'status_label' => Order::STATUSES[$order->status],
            'source' => $order->getAttribute('source') ?? 'online', 'source_label' => self::SOURCES[$order->getAttribute('source') ?? 'online'] ?? 'Site internet',
            'customer_name' => $order->customer_name, 'phone' => $order->phone ?: null, 'total' => $order->total,
            'paid' => $order->paid_at !== null, 'payment_method' => $order->payment_method, 'payment_label' => $summary['label'], 'payment_lines' => $summary['lines'],
            'due_on_site' => $summary['due_on_site'], 'refund_on_cancel' => $summary['online_paid'],
            'customer_message' => $order->getAttribute('customer_message'), 'accent' => $order->accent(),
            'slot' => ['id' => $order->slot->id, 'date' => $order->slot->date->format('Y-m-d'), 'start' => substr($order->slot->starts_at, 0, 5)],
            'items' => $order->items->map(fn (OrderItem $item) => [
                'name' => $item->getAttribute('name'), 'quantity' => $item->quantity, 'unit_price' => $item->unit_price,
                'composition' => $item->getAttribute('item_type') !== 'product' ? array_map(fn ($part) => ['name' => $part['name'], 'quantity' => $part['quantity']], $item->composition ?? []) : [],
            ])->all(),
        ];
    }
}
