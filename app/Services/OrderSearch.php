<?php

namespace App\Services;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Admin quick search. Understands "12" (N°12, the most recent days first), "12-221126" (the full daily number),
 * "221126" (every order of 22/11/2026), "#40" (database id), "SN-…" (older numbers), a customer name or a phone number.
 */
class OrderSearch
{
    public const LIMIT = 20;

    /** @return Collection<int, Order> */
    public function find(string $term): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $query = Order::query()->with('slot');

        if (preg_match('/^(\d{1,4})-(\d{6})$/', $term, $match)) {
            $query->where('number', $match[1].'-'.$match[2]);
        } elseif (preg_match('/^(?:n\s*°?|no\.?|n°)?\s*(\d{1,4})$/iu', $term, $match)) {
            $query->where('daily_number', (int) $match[1])->orderByDesc('number_date');
        } elseif (preg_match('/^(\d{2})(\d{2})(\d{2})$/', $term, $match) && checkdate((int) $match[2], (int) $match[1], 2000 + (int) $match[3])) {
            $query->whereDate('number_date', CarbonImmutable::createFromFormat('dmy', $term)->format('Y-m-d'))->orderBy('daily_number');
        } elseif (preg_match('/^#(\d+)$/', $term, $match)) {
            $query->whereKey((int) $match[1]);
        } elseif (preg_match('/^sn-/i', $term)) {
            $query->where('number', 'like', strtoupper($term).'%');
        } else {
            $digits = preg_replace('/\D/', '', $term) ?? '';
            $query->where(function (Builder $where) use ($term, $digits) {
                $where->whereRaw('LOWER(customer_name) LIKE ?', ['%'.mb_strtolower($term).'%']);
                // A phone typed the French way (06 12…) is stored as +33612…: match on the digits after the leading 0.
                if (strlen($digits) >= 4) {
                    $where->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%');
                }
            });
        }

        return $query->orderByDesc('id')->limit(self::LIMIT)->get();
    }

    /** @return array{label: string, number: string, customer: string, pickup: string, status: string, status_key: string, total: string, url: string} */
    public static function present(Order $order): array
    {
        $date = CarbonImmutable::parse($order->slot->date->format('Y-m-d'));
        $date->locale('fr');

        return [
            'label' => $order->label(), 'number' => $order->number, 'customer' => $order->customer_name,
            'pickup' => $date->translatedFormat('D j/m').' · '.substr($order->slot->starts_at, 0, 5),
            'status' => Order::STATUSES[$order->status], 'status_key' => $order->status,
            'total' => number_format($order->total / 100, 2, ',', ' ').' €', 'url' => route('admin.orders.show', $order),
        ];
    }
}
