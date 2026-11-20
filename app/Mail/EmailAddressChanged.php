<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent to the previous address, so the owner notices a change they did not make. */
class EmailAddressChanged extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $name, public string $newEmail) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'L’adresse e-mail de votre compte Sithinem a été modifiée');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.email-address-changed');
    }
}
