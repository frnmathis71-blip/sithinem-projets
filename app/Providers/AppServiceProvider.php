<?php

namespace App\Providers;

use App\Models\User;
use App\Services\PromotionService;
use App\Support\CategoryCodes;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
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
        // Named limiters keep the Windows application's counters apart from the website's.
        RateLimiter::for('desktop-login', fn (Request $request) => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('email:'.mb_strtolower((string) $request->input('email'))),
        ]);
        // Throttling runs before authentication, so each workstation is counted by its own bearer token.
        RateLimiter::for('desktop', fn (Request $request) => Limit::perMinute(600)->by('token:'.hash('sha256', $request->bearerToken() ?? 'ip:'.$request->ip())));
        self::configureUrls();
    }

    /**
     * In production, every absolute URL (password reset and verification e-mails, SMS, redirects) is built
     * on APP_URL, never on the Host header of the request: a forged Host would otherwise end up in the
     * reset link e-mailed to the account owner and hand the reset token to whoever controls that host.
     */
    public static function configureUrls(): void
    {
        if (! app()->isProduction() && ! config('site.force_https')) {
            return;
        }
        $root = (string) preg_replace('#^http://#', 'https://', rtrim((string) config('app.url'), '/'));
        if ($root !== '') {
            URL::forceRootUrl($root);
        }
        URL::forceScheme('https');
        config(['session.secure' => true]);
    }

    /**
     * Hosts the application answers to: the APP_URL domain and its "www." form, nothing else
     * (Laravel skips TrustHosts in local and tests).
     *
     * @return list<string>
     */
    public static function trustedHosts(): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return [];
        }
        $host = (string) preg_replace('/^www\./i', '', $host);

        return ['^(www\.)?'.preg_quote($host).'$'];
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
