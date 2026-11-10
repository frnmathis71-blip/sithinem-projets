<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Google reCAPTCHA v2 checkbox, checked on the server before sign-in, sign-up and password reset requests. */
class RecaptchaService
{
    public const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function enabled(): bool
    {
        return filled(config('services.recaptcha.site_key')) && filled(config('services.recaptcha.secret_key'));
    }

    public function siteKey(): string
    {
        return (string) config('services.recaptcha.site_key');
    }

    public function passes(?string $token, ?string $ip): bool
    {
        if (! $this->enabled()) {
            return true;
        }
        if (blank($token)) {
            return false;
        }
        try {
            $response = Http::asForm()->timeout(5)->post(self::VERIFY_URL, [
                'secret' => config('services.recaptcha.secret_key'), 'response' => $token, 'remoteip' => $ip,
            ]);
        } catch (ConnectionException $exception) {
            // Google unreachable from the host: let the visitor through rather than locking every customer out.
            // The honeypot and rate limits still apply.
            report($exception);

            return true;
        }
        if (! $response->successful()) {
            report(new \RuntimeException('reCAPTCHA verification failed with HTTP '.$response->status()));

            return true;
        }

        return $response->json('success') === true;
    }
}
