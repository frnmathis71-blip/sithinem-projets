<?php

namespace App\Services;

use App\Jobs\SendOrderPush;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /** What a guest must give to order without an account (also checked by the checkout form). */
    public const GUEST_EMAIL_RULES = ['required', 'string', 'max:255', 'email:rfc'];

    public const GUEST_MESSAGES = ['first_name.required' => 'Indiquez votre prénom.', 'last_name.required' => 'Indiquez votre nom.',
        'email.required' => 'Indiquez votre adresse e-mail : la confirmation de commande y est envoyée.', 'email.email' => 'Cette adresse e-mail n’est pas valide.'];

    public const GUEST_ATTRIBUTES = ['first_name' => 'prénom', 'last_name' => 'nom', 'email' => 'adresse e-mail'];

    /** @param array<string, int> $cart */
    public function place(User $user, int $slotId, string $phone, string $key, array $cart, ?int $expectedTotal = null, ?string $customerMessage = null, string $paymentMethod = 'onsite'): Order
    {
        return $this->placeOrder($user, $slotId, $phone, $key, $cart, $expectedTotal, $customerMessage, paymentMethod: $paymentMethod);
    }

    /**
     * An order placed on the website without an account: the customer gives their first name, last name, e-mail
     * address (where the order confirmation is sent) and phone.
     *
     * @param  array<string, int>  $cart
     */
    public function placeAsGuest(string $firstName, string $lastName, string $email, int $slotId, string $phone, string $key, array $cart, ?int $expectedTotal = null, ?string $customerMessage = null, string $paymentMethod = 'onsite', ?CarbonInterface $phoneVerifiedAt = null): Order
    {
        $email = User::normalizeEmail($email);
        Validator::make(['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email], [
            'first_name' => 'required|string|max:120', 'last_name' => 'required|string|max:120', 'email' => self::GUEST_EMAIL_RULES,
        ], self::GUEST_MESSAGES, self::GUEST_ATTRIBUTES)->validate();

        return $this->placeOrder(null, $slotId, $phone, $key, $cart, $expectedTotal, $customerMessage, trim($firstName).' '.trim($lastName), paymentMethod: $paymentMethod, guestPhoneVerifiedAt: $phoneVerifiedAt, customerEmail: $email);
    }

    /**
     * Order taken by the staff (telephone or counter), always paid on site and already accepted: it starts in
     * "preparing", silently (no alert, no push). The phone is optional: the quick telephone order only asks for the
     * name and the slot (an empty phone is stored as "").
     *
     * @param  array<string, int>  $cart
     */
    public function placeForStaff(User $actor, int $slotId, ?string $phone, string $key, array $cart, string $customerName, string $source, ?int $expectedTotal, ?string $customerMessage = null): Order
    {
        abort_unless($actor->role === 'admin', 403);
        Validator::make(['customer_name' => $customerName, 'source' => $source], [
            'customer_name' => 'required|string|max:255', 'source' => 'required|in:phone,counter',
        ])->validate();

        return $this->placeOrder($actor, $slotId, trim($phone ?? ''), $key, $cart, $expectedTotal, $customerMessage, trim($customerName), $source);
    }

    /** @param array<string, int> $cart */
    private function placeOrder(?User $user, int $slotId, string $phone, string $key, array $cart, ?int $expectedTotal, ?string $customerMessage, ?string $customerName = null, string $source = 'online', string $paymentMethod = 'onsite', ?CarbonInterface $guestPhoneVerifiedAt = null, ?string $customerEmail = null): Order
    {
        // Orders taken by the staff are always paid on site.
        if (! in_array($paymentMethod, ['onsite', 'online'], true) || ($source !== 'online' && $paymentMethod !== 'onsite')) {
            throw ValidationException::withMessages(['payment_method' => 'Ce mode de paiement n’est pas disponible.']);
        }
        // Only the staff may leave the phone empty (quick telephone order: name and slot only).
        $withoutPhone = $source !== 'online' && $phone === '';
        Validator::make(['phone' => $phone, 'key' => $key], ['phone' => [$withoutPhone ? 'nullable' : 'required', 'string', 'regex:/^\+?[0-9][0-9 .()\-]{7,24}$/'], 'key' => 'required|uuid'])->validate();

        Validator::make(['customer_message' => $customerMessage], ['customer_message' => 'nullable|string|max:1000'])->validate();
        $customerMessage = trim($customerMessage ?? '');

        return app(RestaurantLock::class)->run(function (RestaurantSetting $settings) use ($withoutPhone, $user, $slotId, $phone, $key, $cart, $expectedTotal, $customerMessage, $customerName, $source, $paymentMethod, $guestPhoneVerifiedAt, $customerEmail) {
            $existing = Order::query()->where('user_id', $user?->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            $user = $user ? User::query()->lockForUpdate()->findOrFail($user->id) : null;
            $phone = $withoutPhone ? '' : app(PhoneVerificationService::class)->normalize($phone);
            // Who may pay how (card: anyone; on site: a verified phone) is decided by PaymentService only.
            if ($source === 'online') {
                app(PaymentService::class)->assertAllowed($paymentMethod, $user, $phone, $guestPhoneVerifiedAt);
            }
            $online = $paymentMethod === 'online';
            $slot = TimeSlot::query()->lockForUpdate()->findOrFail($slotId);
            $pickup = CarbonImmutable::parse($slot->date->format('Y-m-d').' '.$slot->starts_at, $settings->timezone);
            $quote = app(CatalogService::class)->quote($cart, $pickup);
            $this->assertAvailable($slot, $settings, $quote['total']);
            if ($expectedTotal !== null && $expectedTotal !== $quote['total']) {
                throw ValidationException::withMessages(['cart' => 'Le tarif a changé. Consultez votre panier avant de confirmer à nouveau.']);
            }
            // Taken by the staff (telephone, counter): already accepted, straight to the kitchen.
            $staff = $source !== 'online';
            $order = Order::query()->create([...$this->dailyNumber($slot), 'user_id' => $user?->id, 'time_slot_id' => $slot->id, 'customer_name' => $customerName ?? trim($user?->first_name.' '.$user?->name), 'source' => $source, 'phone' => $phone, 'total' => $quote['total'], 'status' => $online ? 'awaiting_payment' : ($staff ? 'preparing' : 'received'), 'payment_method' => $paymentMethod, 'idempotency_key' => $key]);
            $order->update(['customer_message' => $customerMessage === '' ? null : $customerMessage, 'phone_verified_at' => $user ? null : $guestPhoneVerifiedAt, 'customer_email' => $user ? null : $customerEmail]);
            $order->items()->createMany($quote['lines']);
            if ($user && $source === 'online' && $user->phone !== $phone) {
                $user->forceFill(['phone' => $phone, 'phone_verified_at' => null, 'pending_phone' => null])->save();
            }
            // Paid online: the kitchen only hears about it once SumUp confirms the payment.
            $this->history($order, $user, null, $online ? 'awaiting_payment' : 'received');
            if ($staff) {
                // Silent: no "new order" alert nor push for an order the staff has just typed in; its kitchen ticket
                // is printed automatically like any accepted order. The customer of a staff order gets no e-mail.
                $this->history($order, $user, 'received', 'preparing');
            } elseif (! $online) {
                $this->notifyKitchen($order);
                $this->confirmToCustomer($order);
            }

            return $order;
        });
    }

    /**
     * Next number of the slot's day, from 1 each day: "12-221126". Runs inside RestaurantLock, so two orders cannot share it.
     *
     * @return array{number: string, number_date: string, daily_number: int}
     */
    private function dailyNumber(TimeSlot $slot): array
    {
        $date = $slot->date->format('Y-m-d');
        $next = (int) Order::query()->where('number_date', $date)->max('daily_number') + 1;

        return ['number' => $next.'-'.$slot->date->format('dmy'), 'number_date' => $date, 'daily_number' => $next];
    }

    /**
     * Called by PaymentService inside RestaurantLock once SumUp says the checkout is paid.
     * "confirmed": the order reaches the kitchen; "late": it was already cancelled (to refund); "already": nothing to do.
     */
    public function confirmOnlinePayment(Order $order, Payment $payment): string
    {
        $order = Order::query()->lockForUpdate()->findOrFail($order->id);
        if ($order->paid_at) {
            return 'already';
        }
        $order->update(['paid_at' => now(), 'paid_amount' => $payment->amount]);
        if ($order->status !== 'awaiting_payment') {
            return 'late';
        }
        $this->history($order, null, 'awaiting_payment', 'paid_online');
        $this->history($order, null, 'awaiting_payment', 'received');
        $order->update(['status' => 'received']);
        $this->notifyKitchen($order);
        $this->confirmToCustomer($order);

        return 'confirmed';
    }

    /** An online order whose payment never came in time: cancelled, its slot freed. */
    public function cancelUnpaid(Order $order): void
    {
        app(RestaurantLock::class)->run(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'awaiting_payment' || $order->paid_at) {
                return;
            }
            $this->history($order, $order->user, 'awaiting_payment', 'cancelled');
            $order->update(['status' => 'cancelled']);
        });
    }

    /** Order confirmation e-mail, once the order reaches the kitchen (paid online: once SumUp confirms), sent after commit. */
    private function confirmToCustomer(Order $order): void
    {
        $orderId = $order->id;
        DB::afterCommit(static fn () => app(CustomerNotifier::class)->orderConfirmed(Order::query()->findOrFail($orderId)));
    }

    private function notifyKitchen(Order $order): void
    {
        $outboxId = DB::table('notification_outbox')->insertGetId(['order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::afterCommit(static function () use ($outboxId): void {
            try {
                SendOrderPush::dispatch($outboxId)->onConnection('database');
            } catch (\Throwable) {
                // The committed outbox is retried by the scheduler if the queue is unavailable.
                logger()->warning('Restaurant push dispatch postponed; outbox retained.');
            }
        });
    }

    /** The restaurant adds a dish or an offer to an order still in progress; the total follows. */
    public function addItem(Order $order, User $actor, string $key, int $quantity): void
    {
        abort_unless($actor->role === 'admin', 403);
        Validator::make(['item' => $key, 'quantity' => $quantity], ['item' => ['required', 'regex:/^(product|offer):\d+$/'], 'quantity' => 'required|integer|min:1|max:50'])->validate();
        app(RestaurantLock::class)->run(function (RestaurantSetting $settings) use ($order, $actor, $key, $quantity) {
            $order = $this->editable($order);
            $pickup = CarbonImmutable::parse($order->slot->date->format('Y-m-d').' '.$order->slot->starts_at, $settings->timezone);
            try {
                $line = app(CatalogService::class)->quote([$key => $quantity], $pickup)['lines'][0];
            } catch (ValidationException) {
                throw ValidationException::withMessages(['item' => 'Cet article n’est pas disponible pour l’heure de retrait de la commande.']);
            }
            $same = $order->items()->where('item_type', $line['item_type'])->where('item_id', $line['item_id'])->where('unit_price', $line['unit_price'])->first();
            $same ? $same->increment('quantity', $quantity) : $order->items()->create($line);
            $this->reprice($order, $pickup);
            $this->edited($order, $actor);
            // A discount reached thanks to the new item can bring the total below what was already paid online.
            app(PaymentService::class)->refundOverpayment($order->refresh(), 'edit:'.DB::table('order_status_histories')->where('order_id', $order->id)->max('id'), $actor);
        });
    }

    /** The restaurant removes a line; an order keeps at least one line (cancel it instead). */
    public function removeItem(Order $order, User $actor, int $itemId): void
    {
        abort_unless($actor->role === 'admin', 403);
        app(RestaurantLock::class)->run(function (RestaurantSetting $settings) use ($order, $actor, $itemId) {
            $order = $this->editable($order);
            $item = $order->items()->findOrFail($itemId);
            if ($item->getAttribute('item_type') === 'promotion') {
                throw ValidationException::withMessages(['item' => 'Une offre promotionnelle ne se retire pas : elle est recalculée d’après les articles de la commande.']);
            }
            if ($order->items()->where('item_type', '!=', 'promotion')->count() === 1) {
                throw ValidationException::withMessages(['item' => 'C’est le dernier article : annulez plutôt la commande.']);
            }
            $item->delete();
            // The offers depended on the whole cart (minimum amount, "X bought = Y free"): judged again on what is left.
            $this->reprice($order, CarbonImmutable::parse($order->slot->date->format('Y-m-d').' '.$order->slot->starts_at, $settings->timezone));
            $this->edited($order, $actor);
            // Paid online beyond the new total: the difference goes back to the customer.
            app(PaymentService::class)->refundOverpayment($order->refresh(), 'edit:'.DB::table('order_status_histories')->where('order_id', $order->id)->max('id'), $actor);
        });
    }

    /** Moves the pickup to another slot, then tells the customer by email and, when SMS is set up, by text message. */
    public function reschedule(Order $order, User $actor, int $slotId): bool
    {
        abort_unless($actor->role === 'admin', 403);

        return app(RestaurantLock::class)->run(function (RestaurantSetting $settings) use ($order, $actor, $slotId) {
            $order = $this->editable($order);
            $slot = TimeSlot::query()->lockForUpdate()->findOrFail($slotId);
            if ($slot->id === $order->time_slot_id) {
                return false;
            }
            $start = CarbonImmutable::parse($slot->date->format('Y-m-d').' '.$slot->starts_at, $settings->timezone);
            if ($start->isPast()) {
                throw ValidationException::withMessages(['slot_id' => 'Choisissez un créneau à venir.']);
            }
            $previous = $order->slot;
            $order->update(['time_slot_id' => $slot->id]);
            $this->history($order, $actor, $order->status, 'rescheduled');
            $order->setRelation('slot', $slot);
            DB::afterCommit(fn () => app(CustomerNotifier::class)->pickupChanged($order, $previous));

            return true;
        });
    }

    private function editable(Order $order): Order
    {
        $order = Order::query()->with('slot')->lockForUpdate()->findOrFail($order->id);
        if (! $order->isActive()) {
            throw ValidationException::withMessages(['order' => 'Seule une commande en cours (reçue, acceptée ou prête) peut être modifiée.']);
        }

        return $order;
    }

    /**
     * Recomputes the offers that depend on the whole order (minimum amount, "X bought = Y free") after an item was
     * added or removed, as when the order was placed (same pickup day). The lines keep their frozen prices: only the offer lines change.
     */
    private function reprice(Order $order, CarbonImmutable $pickup): void
    {
        $lines = $order->items()->where('item_type', '!=', 'promotion')->orderBy('id')->get()->map(fn (OrderItem $item) => [
            'item_type' => $item->getAttribute('item_type'), 'item_id' => $item->getAttribute('item_id'), 'composition' => $item->composition ?? [],
            'quantity' => $item->quantity, 'unit_price' => (int) ($item->pricing_snapshot['original_price'] ?? $item->unit_price), 'pricing_snapshot' => [],
        ])->all();
        $order->items()->where('item_type', 'promotion')->delete();
        $order->items()->createMany(app(PromotionService::class)->apply($lines, $pickup)['discounts']);
    }

    private function edited(Order $order, User $actor): void
    {
        // Never below zero, whatever the lines say.
        $order->update(['total' => max(0, (int) $order->items()->sum(DB::raw('quantity * unit_price')))]);
        $this->history($order, $actor, $order->status, 'edited');
    }

    /**
     * @param  string|null  $from  The status the person saw when they clicked: when the order has moved since (someone
     *                             else changed it), nothing is done, so that a late click cannot reopen a completed order.
     */
    public function changeStatus(Order $order, User $actor, string $status, ?string $from = null): void
    {
        abort_unless($actor->role === 'admin', 403);
        app(RestaurantLock::class)->run(function () use ($order, $actor, $status, $from) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($status === $order->status) {
                return;
            }
            if ($from !== null && $from !== $order->status) {
                throw ValidationException::withMessages(['status' => 'Cette commande vient d’être modifiée par quelqu’un d’autre : elle est maintenant « '.Order::STATUSES[$order->status].' ». Rechargez la page pour voir son état actuel.']);
            }
            if (! in_array($status, Order::TRANSITIONS[$order->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Ce changement de statut n’est pas autorisé.']);
            }
            $previous = $order->status;
            $this->history($order, $actor, $order->status, $status);
            $order->update(['status' => $status]);
            if ($status === 'cancelled') {
                // Everything paid online is refunded; a checkout still open is closed after the commit.
                app(PaymentService::class)->refundCancelledOrder($order, $actor);
                if ($previous === 'awaiting_payment') {
                    DB::afterCommit(fn () => app(PaymentService::class)->closeCheckouts($order));
                }
            }
        });
    }

    private function assertAvailable(TimeSlot $slot, RestaurantSetting $settings, int $orderTotal): void
    {
        $availability = app(SlotService::class)->describe($slot, $settings, $orderTotal);
        if (! $availability['selectable']) {
            throw ValidationException::withMessages(['slot_id' => 'Ce créneau n’est plus disponible : '.$availability['reason'].'. Choisissez un autre horaire.']);
        }
    }

    /** $user is null for what a guest customer did (placing their order, paying it online). */
    private function history(Order $order, ?User $user, ?string $from, string $to): void
    {
        DB::table('order_status_histories')->insert(['order_id' => $order->id, 'user_id' => $user?->id, 'from_status' => $from, 'to_status' => $to, 'created_at' => now(), 'updated_at' => now()]);
    }
}
