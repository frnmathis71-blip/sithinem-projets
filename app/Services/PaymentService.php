<?php

namespace App\Services;

use App\Exceptions\SumUpException;
use App\Mail\PaymentAlert;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Who may pay how, and the life of an online payment: SumUp checkout, confirmation (webhook, return page,
 * scheduler or admin button: all through sync()), expiry and refunds. SumUp HTTP calls never run inside RestaurantLock.
 *
 * @phpstan-type Method array{allowed: bool, label: string, description: string, reason: string|null}
 */
class PaymentService
{
    public function __construct(private SumUpService $sumup) {}

    public function settings(): PaymentSetting
    {
        return PaymentSetting::current();
    }

    /** Online payment offered right now: switched on and credentials present for the chosen mode. */
    public function onlineAvailable(?PaymentSetting $settings = null): bool
    {
        $settings ??= $this->settings();

        return $settings->online_enabled && $this->sumup->configured($settings->sumup_mode);
    }

    /**
     * The only place deciding how a customer ordering on the website may pay.
     *
     * - card: anyone, without phone verification, while online payment is on;
     * - on site: an account whose phone is verified (and is the phone of the order), or a guest whose phone was verified
     *   ($guestPhoneVerifiedAt, filled by the guest SMS verification once it exists), unless the restaurant no longer
     *   requires it. The verification is only demanded when the customer has a way out: paying by card, or verifying
     *   their number (SMS verification on). Otherwise nobody could order, so on site stays open to everyone.
     *
     * @return array{online: Method, onsite: Method}
     */
    public function allowedPaymentMethods(?User $user, ?string $phone = null, ?CarbonInterface $guestPhoneVerifiedAt = null, ?PaymentSetting $settings = null): array
    {
        $settings ??= $this->settings();
        $online = $this->onlineAvailable($settings);
        if ($settings->online_enabled && ! $online) {
            Log::channel('sumup')->warning('Online payment is switched on but SumUp credentials are missing for mode '.$settings->sumup_mode);
        }
        $verifiable = (bool) config('services.phone_verification.enabled');
        $normalized = filled($phone) ? app(PhoneVerificationService::class)->normalize((string) $phone) : null;
        $verified = $user
            ? $user->phone_verified_at !== null && ($normalized === null || $normalized === $user->phone)
            : $guestPhoneVerifiedAt !== null;
        $required = $settings->onsite_requires_verified_phone && ($online || $verifiable);
        $onsiteReason = match (true) {
            ! $settings->onsite_enabled => 'Le paiement sur place n’est pas proposé pour le moment.',
            ! $required || $verified => null,
            $user !== null && $verifiable => 'Disponible une fois votre numéro de téléphone vérifié.',
            $user !== null => 'Le paiement sur place est réservé aux numéros de téléphone vérifiés : payez en ligne.',
            $verifiable => 'Réservé aux numéros vérifiés : vérifiez le vôtre par SMS'.($online ? ', ou payez en ligne.' : '.'),
            default => 'Le paiement sur place est réservé aux numéros de téléphone vérifiés : payez en ligne.',
        };

        return [
            'online' => ['allowed' => $online, 'label' => $settings->online_label, 'description' => $settings->online_description, 'reason' => $online ? null : $settings->online_disabled_message],
            'onsite' => ['allowed' => $onsiteReason === null, 'label' => $settings->onsite_label, 'description' => $settings->onsite_description, 'reason' => $onsiteReason],
        ];
    }

    /**
     * Guest phone verification: GuestPhoneVerificationController stores each number verified by SMS in the session,
     * as "verified_guest_phones" => [normalized phone => ISO date]. With a phone, only that number counts.
     */
    public function guestPhoneVerifiedAt(Session $session, ?string $phone): ?CarbonImmutable
    {
        $verified = array_filter((array) $session->get('verified_guest_phones', []), 'is_string');
        if ($phone !== null) {
            try {
                $normalized = app(PhoneVerificationService::class)->normalize($phone);
            } catch (ValidationException) {
                return null;
            }
            $verified = array_intersect_key($verified, [$normalized => true]);
        }
        $latest = collect($verified)->sortDesc()->first();

        return is_string($latest) ? CarbonImmutable::parse($latest) : null;
    }

    /** Refuses a payment method the customer may not use, with the reason they are shown. */
    public function assertAllowed(string $method, ?User $user, string $phone, ?CarbonInterface $guestPhoneVerifiedAt = null): void
    {
        $methods = $this->allowedPaymentMethods($user, $phone, $guestPhoneVerifiedAt);
        if (! isset($methods[$method])) {
            throw ValidationException::withMessages(['payment_method' => 'Choisissez un moyen de paiement.']);
        }
        if (! $methods[$method]['allowed']) {
            throw ValidationException::withMessages(['payment_method' => $methods[$method]['reason'] ?? 'Ce moyen de paiement n’est pas disponible.']);
        }
    }

    /** When an unpaid online order is cancelled and its slot freed. */
    public function deadline(Order $order): CarbonImmutable
    {
        return $order->created_at->addMinutes(max(1, $this->settings()->payment_timeout_minutes));
    }

    /**
     * The SumUp page where the customer pays this order. A pending checkout still valid is reused (double click,
     * back button, second tab): never two payable checkouts for one order.
     */
    public function checkoutUrl(Order $order): string
    {
        $lock = Cache::lock('sumup-checkout:'.$order->id, 30);
        if (! $lock->block(15)) {
            throw ValidationException::withMessages(['payment' => 'Votre paiement est en cours de préparation : patientez quelques secondes.']);
        }
        try {
            $order->refresh();
            if ($order->payment_method !== 'online' || $order->status !== 'awaiting_payment' || $order->paid_at) {
                throw ValidationException::withMessages(['payment' => 'Cette commande n’attend plus de paiement en ligne.']);
            }
            $deadline = $this->deadline($order);
            if ($deadline->lte(now()->addMinute())) {
                throw ValidationException::withMessages(['payment' => 'Le délai de paiement de cette commande est dépassé : elle va être annulée. Vous pouvez passer une nouvelle commande.']);
            }
            $settings = $this->settings();
            if (! $this->onlineAvailable($settings)) {
                throw ValidationException::withMessages(['payment' => $settings->online_disabled_message]);
            }
            $current = $order->payments()->where('status', 'pending')->whereNotNull('hosted_checkout_url')
                ->where('mode', $settings->sumup_mode)->where('amount', $order->total)
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()->addMinute()))->latest('id')->first();
            if ($current) {
                return (string) $current->hosted_checkout_url;
            }
            $attempt = $order->payments()->count() + 1;
            $payment = $order->payments()->create([
                'provider' => 'sumup', 'method' => 'online', 'mode' => $settings->sumup_mode, 'status' => 'pending',
                // Server-side amount only: the order total computed when it was placed.
                'amount' => $order->total, 'currency' => 'EUR', 'checkout_reference' => $order->number.'-'.$attempt,
                'valid_until' => $deadline,
            ]);
            try {
                $checkout = $this->sumup->createCheckout(
                    $payment->mode, $payment->checkout_reference, $payment->amount, 'Sithinem · commande '.$order->number,
                    route('orders.payment.return', $order), $this->webhookUrl(), $deadline,
                );
            } catch (SumUpException $exception) {
                $payment->update(['status' => 'failed', 'failure_reason' => $exception->getMessage()]);

                throw ValidationException::withMessages(['payment' => 'Le paiement en ligne est momentanément indisponible. Réessayez dans un instant : votre créneau reste réservé jusqu’à '.$deadline->timezone('Europe/Paris')->format('H:i').'.']);
            }
            $payment->update([
                'sumup_checkout_id' => $checkout['id'], 'hosted_checkout_url' => $checkout['hosted_checkout_url'],
                'valid_until' => $checkout['valid_until'] ?? $deadline, 'raw_last_response' => $checkout['raw'], 'last_checked_at' => now(),
            ]);

            return (string) $checkout['hosted_checkout_url'];
        } finally {
            $lock->release();
        }
    }

    /** SumUp's server-to-server notification: only a public HTTPS address can receive it. */
    public function webhookUrl(): ?string
    {
        $url = route('payments.sumup.webhook');

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /** Webhook: its content is never trusted, only the checkout id, read back from SumUp. */
    public function handleWebhook(string $checkoutId): void
    {
        $payment = Payment::query()->where('sumup_checkout_id', $checkoutId)->first();
        if (! $payment) {
            Log::channel('sumup')->notice('Webhook for an unknown checkout ignored', ['checkout' => $checkoutId]);

            return;
        }
        $this->sync($payment);
    }

    /** Re-reads the pending payments of an order (return page, admin), at most every few seconds. */
    public function syncOrder(Order $order, int $minimumSeconds = 3): void
    {
        foreach ($order->payments()->whereIn('status', ['pending', 'failed'])->whereNotNull('sumup_checkout_id')->get() as $payment) {
            if ($payment->last_checked_at === null || $payment->last_checked_at->lte(now()->subSeconds($minimumSeconds))) {
                try {
                    $this->sync($payment);
                } catch (SumUpException $exception) {
                    report($exception);
                }
            }
        }
    }

    /**
     * Reads the real status at SumUp and applies it, once: a webhook received twice, the return page and the
     * scheduler may all call this at the same time.
     */
    public function sync(Payment $payment): Payment
    {
        if ($payment->sumup_checkout_id === null) {
            return $payment;
        }
        $checkout = $this->sumup->getCheckout($payment->mode, $payment->sumup_checkout_id);
        $status = match ($checkout['status']) {
            'PAID' => 'paid',
            'FAILED' => 'failed',
            'EXPIRED' => 'expired',
            default => 'pending',
        };

        $outcome = app(RestaurantLock::class)->run(function () use ($payment, $checkout, $status) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $previous = $payment->status;
            $payment->fill(['raw_last_response' => $checkout['raw'], 'last_checked_at' => now()]);
            // A paid checkout never goes back; a failed one may still be paid (the customer tries another card).
            if ($previous !== 'paid' && $status !== $previous && ($status !== 'pending' || $previous === 'failed')) {
                $payment->status = $status;
                if ($status === 'paid') {
                    $payment->fill(['paid_at' => now(), 'transaction_id' => $checkout['transaction_id'], 'transaction_code' => $checkout['transaction_code'], 'failure_reason' => null]);
                } elseif ($status === 'failed') {
                    $payment->failure_reason = 'Paiement refusé ou abandonné chez SumUp.';
                }
            }
            $payment->save();
            if ($status !== 'paid' || $previous === 'paid') {
                return $status === 'failed' && $previous !== 'failed' ? 'failed' : null;
            }
            if ($checkout['amount'] !== $payment->amount || $checkout['currency'] !== 'EUR') {
                Log::channel('sumup')->error('Paid amount differs from the order total', ['payment' => $payment->id, 'expected' => $payment->amount, 'paid' => $checkout['amount']]);
                $payment->update(['failure_reason' => 'Montant payé différent du montant attendu : remboursé.', 'amount' => $checkout['amount']]);
                $this->queueRefund($payment, 'mismatch', 'Montant payé différent du montant de la commande', $checkout['amount'], null);

                return 'mismatch';
            }

            $result = app(OrderService::class)->confirmOnlinePayment($payment->order()->firstOrFail(), $payment);

            return $result === 'already' ? null : $result;
        });

        if ($outcome === 'late') {
            // Paid after the order was cancelled (expired): the customer gets their money back.
            app(RestaurantLock::class)->run(fn () => $this->queueRefund($payment, 'late', 'Paiement reçu après l’annulation de la commande', $payment->amount, null));
        }
        if ($outcome !== null) {
            $this->alert($payment->fresh() ?? $payment, $outcome);
        }

        return $payment->fresh() ?? $payment;
    }

    /**
     * Unpaid in time: the order is cancelled and its slot freed. SumUp is read first (a payment may have just
     * arrived), then every checkout of the order is closed. A payment arriving later is refunded automatically.
     */
    public function expire(Order $order): void
    {
        foreach ($order->payments()->whereIn('status', ['pending', 'failed'])->whereNotNull('sumup_checkout_id')->get() as $payment) {
            try {
                $this->sync($payment);
            } catch (SumUpException $exception) {
                report($exception);
            }
        }
        if ($order->fresh()?->status !== 'awaiting_payment') {
            return;
        }
        $this->closeCheckouts($order);
        app(OrderService::class)->cancelUnpaid($order);
    }

    /** Closes the checkouts still payable, so a cancelled order cannot be paid any more. */
    public function closeCheckouts(Order $order): void
    {
        foreach ($order->payments()->where('status', 'pending')->whereNotNull('sumup_checkout_id')->get() as $payment) {
            try {
                $this->sumup->deactivateCheckout($payment->mode, (string) $payment->sumup_checkout_id);
                $payment->update(['status' => 'expired', 'last_checked_at' => now()]);
            } catch (SumUpException $exception) {
                report($exception);
            }
        }
    }

    /** Amount the customer paid online for this order and that is not refunded. */
    public function onlineNet(Order $order): int
    {
        return (int) $order->payments()->where('status', 'paid')->get()->sum(fn (Payment $payment) => $payment->netAmount());
    }

    /**
     * Inside RestaurantLock, when the restaurant cancels an order: everything paid online is refunded.
     * The SumUp call itself happens after the commit.
     */
    public function refundCancelledOrder(Order $order, ?User $actor): void
    {
        foreach ($order->payments()->where('status', 'paid')->get() as $payment) {
            $this->queueRefund($payment, 'cancel', 'Commande annulée par le restaurant', $payment->netAmount(), $actor);
        }
    }

    /**
     * Inside RestaurantLock, after the restaurant removed items: what was paid beyond the new total is refunded
     * (an added item is paid on site, so it only lowers what is refunded).
     */
    public function refundOverpayment(Order $order, string $cause, ?User $actor): void
    {
        $over = (int) $order->paid_amount - $order->total;
        foreach ($order->payments()->where('status', 'paid')->orderByDesc('id')->get() as $payment) {
            $amount = min($over, $payment->netAmount());
            if ($amount <= 0) {
                break;
            }
            $this->queueRefund($payment, $cause, 'Articles retirés de la commande', $amount, $actor);
            $over -= $amount;
        }
    }

    /** Must run inside RestaurantLock: records the refund (once per cause), sends it to SumUp after the commit. */
    private function queueRefund(Payment $payment, string $key, string $reason, int $amount, ?User $actor): void
    {
        if ($amount <= 0) {
            return;
        }
        $inserted = DB::table('payment_refunds')->insertOrIgnore([
            'payment_id' => $payment->id, 'user_id' => $actor?->id, 'reason_key' => $key, 'reason' => $reason, 'amount' => $amount,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return;
        }
        $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
        $order->update(['paid_amount' => max(0, (int) $order->paid_amount - $amount)]);
        DB::table('order_status_histories')->insert(['order_id' => $order->id, 'user_id' => $actor?->id, 'from_status' => $order->status, 'to_status' => 'refunded', 'created_at' => now(), 'updated_at' => now()]);
        $refund = PaymentRefund::query()->where('payment_id', $payment->id)->where('reason_key', $key)->firstOrFail();
        DB::afterCommit(fn () => $this->sendRefund($refund));
    }

    /** Sends (or sends again) a refund to SumUp. A failure stays visible on the order with a retry button. */
    public function sendRefund(PaymentRefund $refund): PaymentRefund
    {
        $lock = Cache::lock('sumup-refund:'.$refund->id, 30);
        if (! $lock->get()) {
            return $refund;
        }
        try {
            $refund->refresh();
            if ($refund->status === 'done') {
                return $refund;
            }
            $payment = $refund->payment;
            try {
                if ($payment->transaction_id === null) {
                    throw new SumUpException('Transaction SumUp inconnue : remboursez depuis le tableau de bord SumUp.');
                }
                $this->sumup->refund($payment->mode, $payment->transaction_id, $refund->amount);
                $refund->update(['status' => 'done', 'error' => null, 'refunded_at' => now()]);
            } catch (SumUpException $exception) {
                $refund->update(['status' => 'failed', 'error' => $exception->getMessage()]);
                $this->alert($payment, 'refund_failed', $refund);
            }

            return $refund;
        } finally {
            $lock->release();
        }
    }

    /**
     * What the ticket, the order pages and the Windows application say about how the order is (to be) paid.
     *
     * @return array{label: string, lines: list<string>, online_paid: int, due_on_site: int, to_refund: int, settled: bool}
     */
    public function summary(Order $order): array
    {
        $money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €';
        $paid = (int) ($order->paid_at ? $order->paid_amount : 0);
        $online = $order->payment_method === 'online' && $order->paid_at ? $this->onlineNet($order) : 0;
        $cancelled = $order->status === 'cancelled';
        $due = $cancelled ? 0 : max(0, $order->total - $paid);
        $refund = $order->payments->isEmpty() ? [] : PaymentRefund::query()->whereIn('payment_id', $order->payments->pluck('id'))->get();
        $refunded = (int) collect($refund)->where('status', 'done')->sum('amount');
        $refundPending = collect($refund)->whereIn('status', ['pending', 'failed'])->isNotEmpty();

        if ($order->payment_method === 'online' && $order->status === 'awaiting_payment') {
            return ['label' => 'Paiement en ligne en attente', 'lines' => ['Paiement en ligne en attente'], 'online_paid' => 0, 'due_on_site' => 0, 'to_refund' => 0, 'settled' => false];
        }
        if ($order->payment_method === 'online' && $order->paid_at) {
            $lines = ['Paiement en ligne effectué'.($online + $refunded > 0 ? ' : '.$money($online + $refunded) : '')];
            if ($refunded > 0 || $refundPending) {
                $lines[] = ($refundPending ? 'Remboursement en cours' : 'Remboursé').($refunded > 0 ? ' : '.$money($refunded) : '');
            }
            if ($due > 0) {
                $lines[] = 'Reste à régler sur place : '.$money($due);
            }

            return ['label' => $cancelled ? ($refundPending ? 'Remboursement en cours' : 'Payée en ligne · remboursée') : ($due > 0 ? 'Payée en ligne · '.$money($due).' à régler sur place' : 'Payée en ligne'),
                'lines' => $lines, 'online_paid' => $online, 'due_on_site' => $due, 'to_refund' => max(0, $paid - ($cancelled ? 0 : $order->total)), 'settled' => $due === 0];
        }
        if ($order->payment_method === 'online') {
            return ['label' => 'Paiement en ligne non abouti', 'lines' => ['Paiement en ligne non abouti'], 'online_paid' => 0, 'due_on_site' => 0, 'to_refund' => 0, 'settled' => false];
        }
        if ($order->paid_at && $due === 0) {
            return ['label' => 'Payée sur place', 'lines' => ['Paiement sur place effectué'], 'online_paid' => 0, 'due_on_site' => 0, 'to_refund' => max(0, $paid - $order->total), 'settled' => true];
        }

        return ['label' => $cancelled ? 'Paiement sur place' : 'À régler sur place', 'lines' => [$cancelled ? 'Paiement sur place (commande annulée)' : 'Paiement sur place à effectuer : '.$money($due)],
            'online_paid' => 0, 'due_on_site' => $due, 'to_refund' => 0, 'settled' => $cancelled];
    }

    /** E-mail to the restaurant's addresses; a mail failure never breaks the payment. */
    private function alert(Payment $payment, string $event, ?PaymentRefund $refund = null): void
    {
        $settings = $this->settings();
        $wanted = match ($event) {
            'confirmed' => $settings->notify_success,
            'failed' => $settings->notify_failure,
            default => true,
        };
        $recipients = $settings->notificationRecipients();
        if (! $wanted || $recipients === []) {
            return;
        }
        try {
            Mail::to($recipients)->send(new PaymentAlert($payment->loadMissing('order'), $event, $refund));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
