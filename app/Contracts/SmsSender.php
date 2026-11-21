<?php

namespace App\Contracts;

use App\Exceptions\MessagingException;

/** Transactional SMS provider (verification codes, pickup changes). */
interface SmsSender
{
    /** Whether the provider has the credentials and a valid sender name. */
    public function smsConfigured(): bool;

    /**
     * @param  string  $phone  a normalized number (+33…)
     * @param  string  $tag  a short label for the provider's statistics, never personal data
     *
     * @throws MessagingException
     */
    public function sendSms(string $phone, string $content, string $tag): void;
}
