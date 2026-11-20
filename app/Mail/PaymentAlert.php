<?php

namespace App\Mail;

use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent to the restaurant's payment addresses (Paramètres d’encaissement). */
class PaymentAlert extends Mailable
{
    use Queueable, SerializesModels;

    public const SUBJECTS = [
        'confirmed' => 'Paiement en ligne reçu',
        'failed' => 'Paiement en ligne échoué',
        'late' => 'Paiement reçu après annulation : remboursement',
        'mismatch' => 'Montant payé incorrect : remboursement',
        'refund_failed' => 'Échec d’un remboursement SumUp',
    ];

    public function __construct(public Payment $payment, public string $event, public ?PaymentRefund $refund = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (self::SUBJECTS[$this->event] ?? 'Paiement en ligne').' · commande #'.$this->payment->order_id);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.payment-alert');
    }
}
