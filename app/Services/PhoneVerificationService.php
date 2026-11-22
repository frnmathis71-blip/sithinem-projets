<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Exceptions\MessagingException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Phone numbers are verified with one-time codes generated, stored (hashed) and checked here; the provider only delivers the SMS. */
class PhoneVerificationService
{
    public function __construct(private readonly SmsSender $sms) {}

    public function simulated(): bool
    {
        return app()->environment('local') && config('services.phone_verification.simulate') === true;
    }

    public function previewCode(?string $phone): ?string
    {
        if (! $this->simulated() || ! $phone) {
            return null;
        }
        $code = Cache::get('local-phone-preview-'.hash('sha256', $phone));

        return is_string($code) ? $code : null;
    }

    private function assertSimulationEnvironment(): void
    {
        if (config('services.phone_verification.simulate') && ! app()->environment('local')) {
            throw ValidationException::withMessages(['phone' => 'La configuration du service SMS est invalide. Contactez le restaurant.']);
        }
    }

    public function normalize(string $phone): string
    {
        $phone = preg_replace('/[\s.()\-]/', '', trim($phone)) ?? '';
        if (str_starts_with($phone, '00')) {
            $phone = '+'.substr($phone, 2);
        }
        if (preg_match('/^0[1-9][0-9]{8}$/D', $phone)) {
            $phone = '+33'.substr($phone, 1);
        }
        if (! preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Saisissez un numéro français à 10 chiffres ou un numéro avec son indicatif international.']);
        }

        return $phone;
    }

    /**
     * Verification codes only go to French numbers (mainland and overseas): a premium-rate foreign number
     * would otherwise let anyone run up the SMS bill ("SMS pumping").
     */
    public const SMS_COUNTRY_CODES = ['33', '262', '269', '508', '590', '594', '596', '681', '687', '689'];

    /** @param string $phone a normalized number (+...) */
    public function assertTextable(string $phone): void
    {
        foreach (self::SMS_COUNTRY_CODES as $code) {
            if (str_starts_with($phone, '+'.$code)) {
                return;
            }
        }

        throw ValidationException::withMessages(['phone' => 'La vérification par SMS est réservée aux numéros français (métropole et outre-mer).']);
    }

    /** @param int|string $who the account id, or "guest-<session id>" for a customer ordering without an account */
    public function limit(string $action, int|string $who, string $phone, string $ip): void
    {
        $who = (string) $who;
        $limits = $action === 'send' ? [['user', $who, 1, 60], ['daily-user', $who, 10, 86400], ['phone', $phone, 5, 3600], ['ip', $ip, 20, 3600]] : [['user', $who, 5, 600], ['phone', $phone, 10, 600], ['ip', $ip, 50, 600]];
        foreach ($limits as [$scope, $value, $max, $seconds]) {
            $key = 'phone-'.$action.'-'.$scope.'-'.hash('sha256', $value);
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['phone' => 'Trop de tentatives. Réessayez dans '.RateLimiter::availableIn($key).' secondes.']);
            }
            RateLimiter::hit($key, $seconds);
        }
    }

    /** Codes expire after this many minutes, and allow this many wrong attempts. */
    public const CODE_TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /**
     * Sends a new one-time code: 6 digits, stored hashed only, replacing any previous code for this number.
     */
    public function send(string $phone): void
    {
        $this->assertTextable($phone);
        $this->assertSimulationEnvironment();
        $simulated = $this->simulated();
        if (! $simulated && ! $this->sms->smsConfigured()) {
            throw ValidationException::withMessages(['phone' => 'La vérification SMS est momentanément indisponible. Contactez le restaurant.']);
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = now()->addMinutes(self::CODE_TTL_MINUTES);
        Cache::put($this->key('code', $phone), $this->digest($phone, $code), $expires);
        Cache::put($this->key('attempts', $phone), 0, $expires);
        if ($simulated) {
            Cache::put('local-phone-preview-'.hash('sha256', $phone), $code, $expires);
            Log::channel('single')->info('Simulation SMS locale', ['phone' => $phone, 'code' => $code]);

            return;
        }
        try {
            $this->sms->sendSms($phone, 'Sithinem : votre code de vérification est '.$code.'. Il expire dans '.self::CODE_TTL_MINUTES.' minutes. Ne le communiquez à personne.', 'phone-verification');
        } catch (MessagingException $exception) {
            $this->forget($phone);
            report($exception);

            throw ValidationException::withMessages(['phone' => 'Le SMS n’a pas pu être envoyé. Vérifiez le numéro ou réessayez plus tard.']);
        }
    }

    /** True only once for the right code: a used, expired or exhausted code is gone. */
    public function check(string $phone, string $code): bool
    {
        $this->assertSimulationEnvironment();

        return (bool) Cache::lock($this->key('lock', $phone), 10)->block(5, function () use ($phone, $code) {
            $expected = Cache::get($this->key('code', $phone));
            if (! is_string($expected)) {
                return false;
            }
            $attempts = (int) Cache::increment($this->key('attempts', $phone));
            if ($attempts > self::MAX_ATTEMPTS) {
                $this->forget($phone);

                return false;
            }
            if (! hash_equals($expected, $this->digest($phone, $code))) {
                if ($attempts >= self::MAX_ATTEMPTS) {
                    $this->forget($phone);
                }

                return false;
            }
            $this->forget($phone);

            return true;
        });
    }

    private function forget(string $phone): void
    {
        Cache::forget($this->key('code', $phone));
        Cache::forget($this->key('attempts', $phone));
        Cache::forget('local-phone-preview-'.hash('sha256', $phone));
    }

    private function key(string $kind, string $phone): string
    {
        return 'phone-otp-'.$kind.'-'.hash('sha256', $phone);
    }

    /** Keyed hash: a leaked cache table does not reveal the codes, even by trying the million combinations. */
    private function digest(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }
}
