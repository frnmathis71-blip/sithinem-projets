<?php

namespace App\Contracts;

use App\Exceptions\MessagingException;

/**
 * Transactional e-mail provider. The application only depends on this contract:
 * switching provider means writing another implementation and changing its binding.
 */
interface EmailSender
{
    /** Whether the provider has the credentials and sender it needs. */
    public function emailConfigured(): bool;

    /** The provider's template id for an application template key (password_reset…), or null when none is set. */
    public function templateId(string $template): ?int;

    /**
     * @param  array<string, mixed>  $params  dynamic values used by the template
     *
     * @throws MessagingException
     */
    public function sendTemplate(string $email, ?string $name, int $templateId, array $params): void;

    /**
     * @param  list<array{email: string, name: string|null}>  $to
     * @param  list<array{email: string, name: string|null}>  $cc
     * @param  list<array{email: string, name: string|null}>  $bcc
     * @param  array{email: string, name: string|null}|null  $replyTo
     *
     * @throws MessagingException
     */
    public function sendHtml(array $to, string $subject, ?string $html, ?string $text, array $cc = [], array $bcc = [], ?array $replyTo = null): void;
}
