<?php

namespace App\Services;

use App\Contracts\EmailSender;

/**
 * Sends an application e-mail through a provider template when one is set up (BREVO_TEMPLATE_*),
 * otherwise through the given fallback (the Laravel Mailable or Notification used so far).
 */
class TransactionalMail
{
    public const TEMPLATES = ['password_reset', 'verify_email', 'email_changed', 'pickup_changed', 'order_confirmed'];

    public function __construct(private readonly EmailSender $sender) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  callable(): mixed  $fallback
     */
    public function send(string $template, string $email, ?string $name, array $params, callable $fallback): void
    {
        $templateId = $this->sender->templateId($template);
        if ($templateId === null || ! $this->sender->emailConfigured()) {
            $fallback();

            return;
        }
        $this->sender->sendTemplate($email, $name, $templateId, $params);
    }
}
