<?php

namespace App\Providers;

use App\Contracts\EmailSender;
use App\Contracts\SmsSender;
use App\Mail\Transport\ApiMailTransport;
use App\Models\User;
use App\Services\BrevoService;
use App\Services\PromotionService;
use App\Support\CategoryCodes;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CategoryCodes::class);
        $this->app->scoped(PromotionService::class);
        // E-mail and SMS provider: changing it only means binding another implementation here.
        $this->app->singleton(BrevoService::class);
        $this->app->bind(EmailSender::class, BrevoService::class);
        $this->app->bind(SmsSender::class, BrevoService::class);
        // The production password rule asks api.pwnedpasswords.com whether a password leaked. Laravel waits
        // up to 30 s: on a host with slow or filtered outgoing traffic, sign-up then outlasted the web
        // server's limit (503) while PHP still created the account. The check is skipped on failure anyway.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier($app->make(HttpFactory::class), self::PWNED_TIMEOUT));
    }

    public const PWNED_TIMEOUT = 3;

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        Mail::extend('brevo', fn () => new ApiMailTransport($this->app->make(EmailSender::class)));
        // Inactive accounts are erased after the retention period, counted from the last sign-in.
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                if ($event->user->role === 'admin') {
                    Log::channel('security')->notice('admin_login', ['user_id' => $event->user->id, 'ip' => request()->ip()]);
                }
            }
        });
        $this->logSecurityEvents();
        if (app()->isProduction() || config('site.force_https')) {
            // Every generated link (password reset e-mails included) uses APP_URL, never the request's Host
            // or X-Forwarded-Host header: a forged header could otherwise send a reset token to another site.
            URL::forceRootUrl((string) preg_replace('#^http://#', 'https://', rtrim((string) config('app.url'), '/')));
            URL::forceScheme('https');
            config(['session.secure' => true]);
        }
    }

    /**
     * Security trail (failed sign-ins, lockouts, password resets) to investigate an incident. Never the password.
     */
    private function logSecurityEvents(): void
    {
        Event::listen(Failed::class, function (Failed $event) {
            $email = $event->credentials['email'] ?? null;
            Log::channel('security')->warning('login_failed', [
                'email' => is_string($email) ? mb_substr(User::normalizeEmail($email), 0, 255) : null,
                'known_account' => $event->user !== null,
                'ip' => request()->ip(),
            ]);
        });
        Event::listen(Lockout::class, fn (Lockout $event) => Log::channel('security')->warning('lockout', [
            'path' => $event->request->path(),
            'ip' => $event->request->ip(),
        ]));
        Event::listen(PasswordReset::class, fn (PasswordReset $event) => Log::channel('security')->notice('password_reset', [
            'user_id' => $event->user->getAuthIdentifier(),
            'ip' => request()->ip(),
        ]));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
