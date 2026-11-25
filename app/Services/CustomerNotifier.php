<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Mail\OrderConfirmed;
use App\Mail\PickupTimeChanged;
use App\Models\Order;
use App\Models\TimeSlot;
use Illuminate\Support\Facades\Mail;

/** Messages sent to a customer about their order. A failed channel is logged and never blocks the change itself. */
class CustomerNotifier
{
    public function __construct(private readonly SmsSender $sms, private readonly TransactionalMail $mail) {}

    public function pickupChanged(Order $order, TimeSlot $previous): void
    {
        [$email, $name] = $this->recipient($order);
        if ($email !== null) {
            try {
                $this->mail->send('pickup_changed', $email, $name, [
                    'name' => $name,
                    'order_number' => $order->number,
                    'pickup_date' => $order->slot->date->format('d/m/Y'),
                    'pickup_time' => substr($order->slot->starts_at, 0, 5),
                    'previous_time' => substr($previous->starts_at, 0, 5),
                    // Guest orders are not tracked online (no link).
                    'tracking_url' => $order->isGuest() ? '' : route('orders.show', $order),
                ], fn () => Mail::to($email)->send(new PickupTimeChanged($order, $previous)));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        $this->sms($order->phone, 'Sithinem : votre commande '.$order->number.' sera prête le '.$order->slot->date->format('d/m').' à '.substr($order->slot->starts_at, 0, 5).' (au lieu de '.substr($previous->starts_at, 0, 5).').'.($order->isGuest() ? '' : ' Suivi : '.route('orders.show', $order)));
    }

    /**
     * Order confirmation, sent once the order is placed (paid online: once the payment is confirmed),
     * to the account holder or to the guest at the address they gave.
     */
    public function orderConfirmed(Order $order): void
    {
        [$email, $name] = $this->recipient($order);
        if ($email === null) {
            return;
        }
        try {
            $order->loadMissing(['slot', 'items', 'payments']);
            $money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €';
            $this->mail->send('order_confirmed', $email, $name, [
                'name' => $name,
                'order_number' => $order->number,
                'order_label' => $order->label(),
                'pickup_date' => $order->slot->date->format('d/m/Y'),
                'pickup_time' => substr($order->slot->starts_at, 0, 5),
                'items' => $order->items->map(fn ($item) => [
                    'label' => $item->item_type === 'promotion' ? $item->name : $item->quantity.' × '.$item->name,
                    'amount' => $money($item->quantity * $item->unit_price),
                ])->all(),
                'total' => $money($order->total),
                'payment' => implode(' · ', app(PaymentService::class)->summary($order)['lines']),
                'customer_message' => (string) $order->customer_message,
                // Guest orders are not tracked online (no link).
                'tracking_url' => $order->isGuest() ? '' : route('orders.show', $order),
            ], fn () => Mail::to($email)->send(new OrderConfirmed($order)));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Who gets the e-mails about an order: the account holder, or the guest at the address they gave.
     * Phone and counter orders belong to the staff account: nobody.
     *
     * @return array{0: string|null, 1: string}
     */
    private function recipient(Order $order): array
    {
        if ($order->source !== 'online') {
            return [null, ''];
        }
        if ($order->isGuest()) {
            return [filled($order->customer_email) ? $order->customer_email : null, $order->customer_name];
        }

        return filled($order->user?->email) ? [$order->user->email, $order->user->displayName()] : [null, ''];
    }

    public function smsEnabled(): bool
    {
        return (bool) config('services.sms.enabled') && $this->sms->smsConfigured();
    }

    private function sms(?string $phone, string $message): void
    {
        if (blank($phone) || ! $this->smsEnabled()) {
            return;
        }
        try {
            $this->sms->sendSms(app(PhoneVerificationService::class)->normalize($phone), $message, 'pickup-change');
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
