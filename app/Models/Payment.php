<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One SumUp hosted checkout for an order. An order may have several (a new one after a failed or expired attempt),
 * only one of them can end up paid.
 *
 * @property int $id
 * @property int $order_id
 * @property string $provider
 * @property string $method
 * @property string $mode
 * @property string $status
 * @property int $amount
 * @property string $currency
 * @property string $checkout_reference
 * @property string|null $sumup_checkout_id
 * @property string|null $hosted_checkout_url
 * @property string|null $transaction_id
 * @property string|null $transaction_code
 * @property CarbonImmutable|null $valid_until
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $last_checked_at
 * @property string|null $failure_reason
 * @property array<string, mixed>|null $raw_last_response
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 */
class Payment extends Model
{
    public const STATUSES = ['pending' => 'En attente', 'paid' => 'Payé', 'failed' => 'Échoué', 'expired' => 'Expiré'];

    protected $guarded = [];

    /** Amount paid and not refunded (refunds being sent count as refunded). */
    public function netAmount(): int
    {
        if ($this->status !== 'paid') {
            return 0;
        }

        return max(0, $this->amount - (int) $this->refunds()->whereIn('status', ['pending', 'done'])->sum('amount'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount' => 'integer', 'valid_until' => 'immutable_datetime', 'paid_at' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'raw_last_response' => 'array',
        ];
    }
}
