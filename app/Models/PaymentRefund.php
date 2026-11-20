<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payment_id
 * @property int|null $user_id
 * @property string $reason_key
 * @property string $reason
 * @property int $amount
 * @property string $status
 * @property string|null $error
 * @property CarbonImmutable|null $refunded_at
 * @property CarbonImmutable $created_at
 * @property-read Payment $payment
 */
class PaymentRefund extends Model
{
    public const STATUSES = ['pending' => 'En cours', 'done' => 'Remboursé', 'failed' => 'Échec'];

    protected $guarded = [];

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'refunded_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
