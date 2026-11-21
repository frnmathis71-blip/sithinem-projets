<?php

namespace App\Services;

use App\Contracts\SmsSender;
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
        // Phone and counter orders belong to the staff account: only online customers get the email.
        // Guests gave no email address: they get the text message only.
        if ($order->source === 'online' && filled($order->user?->email)) {
            try {
                $user = $order->user;
                $this->mail->send('pickup_changed', $user->email, $user->displayName(), [
                    'name' => $user->displayName(),
                    'order_number' => $order->number,
                    'pickup_date' => $order->slot->date->format('d/m/Y'),
                    'pickup_time' => substr($order->slot->starts_at, 0, 5),
                    'previous_time' => substr($previous->starts_at, 0, 5),
                    'tracking_url' => route('orders.show', $order),
                ], fn () => Mail::to($user->email)->send(new PickupTimeChanged($order, $previous)));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        $this->sms($order->phone, 'Sithinem : votre commande '.$order->number.' sera prête le '.$order->slot->date->format('d/m').' à '.substr($order->slot->starts_at, 0, 5).' (au lieu de '.substr($previous->starts_at, 0, 5).').'.($order->isGuest() ? '' : ' Suivi : '.route('orders.show', $order)));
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
