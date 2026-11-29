<?php

namespace App\Models;

use App\Services\FeaturedProductService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int $time_slot_id
 * @property string $number "12-221126" (12th order to collect that day), or "SN-…" for older orders
 * @property string|null $number_date
 * @property int|null $daily_number
 * @property string $status
 * @property string $customer_name
 * @property string $phone
 * @property string|null $customer_email e-mail given by a guest; account orders use the user’s
 * @property int $total
 * @property CarbonImmutable|null $paid_at
 * @property string $payment_method
 * @property int|null $paid_amount
 * @property string|null $stripe_session_id
 * @property CarbonImmutable|null $phone_verified_at
 * @property CarbonImmutable $created_at
 * @property-read TimeSlot $slot
 * @property-read User|null $user
 */
class Order extends Model
{
    /**
     * An order paid online waits in "awaiting_payment" (its slot reserved, unseen by the kitchen) until SumUp confirms it.
     * Then the restaurant moves it along: received, accepted ("preparing", the value older orders already use), ready, completed.
     */
    public const STATUSES = ['awaiting_payment' => 'Paiement en attente', 'received' => 'Reçue', 'preparing' => 'Acceptée', 'ready' => 'Prête', 'completed' => 'Terminée', 'cancelled' => 'Annulée'];

    /** Orders the kitchen still has to handle: on the board, printed automatically, editable. */
    public const ACTIVE = ['received', 'preparing', 'ready'];

    /** Orders the restaurant has accepted: only these get an automatic kitchen ticket. */
    public const ACCEPTED = ['preparing', 'ready'];

    /** Steps shown to the customer, with what each one means for them. */
    public const TRACKING = [
        'received' => 'Le restaurant a bien reçu votre commande.',
        'preparing' => 'Votre commande est acceptée : elle sera préparée pour votre heure de retrait.',
        'ready' => 'Votre commande est prête : vous pouvez venir la retirer.',
        'completed' => 'Commande retirée. Bon appétit !',
    ];

    /**
     * Where the restaurant may move an order from each status: one step forward at a time, never back to "received";
     * a ready or completed order can step back once to correct a mistake. A cancelled order stays cancelled
     * (one paid online has been refunded).
     */
    public const TRANSITIONS = [
        'awaiting_payment' => ['cancelled'],
        'received' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['completed', 'preparing', 'cancelled'],
        'completed' => ['ready'],
        'cancelled' => [],
    ];

    /** Short name shown to people: "N°12" (12th order of its pickup day), or "#id" for orders numbered before daily numbers. */
    public function label(): string
    {
        return $this->daily_number ? 'N°'.$this->daily_number : '#'.$this->id;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Whether the customer still follows this order live (on its way, or waiting for its payment). */
    /** Placed on the website without an account: no online tracking, only a confirmation page right after ordering. */
    public function isGuest(): bool
    {
        return $this->user_id === null && $this->source === 'online';
    }

    public function isFollowed(): bool
    {
        return $this->isActive() || $this->status === 'awaiting_payment';
    }

    /**
     * Changes whenever one of the customer's recent orders moves on, is moved, edited or paid:
     * the customer pages poll it and refresh what they show when it differs.
     */
    public static function liveSignature(int $userId): string
    {
        return md5(self::query()->where('user_id', $userId)->latest('id')->limit(50)->get(['id', 'status', 'time_slot_id', 'total', 'paid_at'])
            ->map(fn (Order $order) => $order->id.':'.$order->status.':'.$order->time_slot_id.':'.$order->total.':'.$order->getRawOriginal('paid_at'))->implode('|'));
    }

    public const PAYMENT_METHODS = ['onsite' => 'Sur place au retrait', 'online' => 'En ligne'];

    /** Older status names, current ones, and the changes the restaurant made to an order. */
    public const HISTORY_LABELS = ['new' => 'Nouvelle', 'confirmed' => 'Confirmée', 'collected' => 'Retirée', ...self::STATUSES, 'rescheduled' => 'Heure de retrait modifiée', 'edited' => 'Articles modifiés par le restaurant', 'paid_online' => 'Paiement en ligne reçu', 'refunded' => 'Client remboursé'];

    public function accent(): string
    {
        return ['#28796b', '#b5691c', '#7760a5', '#386fa4', '#b44f65', '#5c7935', '#ad613e', '#547583'][$this->id % 8];
    }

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
        return ['total' => 'integer', 'paid_amount' => 'integer', 'paid_at' => 'immutable_datetime', 'phone_verified_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<TimeSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(TimeSlot::class, 'time_slot_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
