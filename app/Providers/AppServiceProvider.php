<?php

namespace App\Providers;

use App\Models\User;
use App\Services\PromotionService;
use App\Support\CategoryCodes;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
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
        // Inactive accounts are erased after the retention period, counted from the last sign-in.
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });
        // A password reset (forgotten password) also signs the Windows workstations out.
        Event::listen(PasswordReset::class, function (PasswordReset $event) {
            if ($event->user instanceof User) {
                $event->user->revokeDesktopTokens();
            }
        });
        // Named limiters keep the Windows application's counters apart from the website's.
        RateLimiter::for('desktop-login', fn (Request $request) => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('email:'.mb_strtolower((string) $request->input('email'))),
        ]);
        // Throttling runs before authentication, so each workstation is counted by its own bearer token.
        RateLimiter::for('desktop', fn (Request $request) => Limit::perMinute(600)->by('token:'.hash('sha256', $request->bearerToken() ?? 'ip:'.$request->ip())));
        if (app()->isProduction() || config('site.force_https')) {
            // Every generated link (password reset e-mails included) uses APP_URL, never the request's Host
            // or X-Forwarded-Host header: a forged header could otherwise send a reset token to another site.
            URL::forceRootUrl((string) preg_replace('#^http://#', 'https://', rtrim((string) config('app.url'), '/')));
            URL::forceScheme('https');
            config(['session.secure' => true]);
        }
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
