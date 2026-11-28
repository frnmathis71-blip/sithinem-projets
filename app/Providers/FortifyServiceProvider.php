<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public const LOGIN_PER_MINUTE = 5;

    public const LOGIN_PER_ACCOUNT_HOUR = 30;

    public const LOGIN_PER_IP_MINUTE = 20;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // "Mot de passe oublié" answers the same for an unknown address as for an account, so the form
        // cannot be used to find out who is a customer. Only the throttling message stays an error.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn ($app, array $parameters) => new class($parameters['status'] ?? null) implements FailedPasswordResetLinkRequestResponse
        {
            public function __construct(private ?string $status) {}

            public function toResponse($request)
            {
                if ($this->status === Password::RESET_THROTTLED) {
                    throw ValidationException::withMessages([Fortify::email() => [__($this->status)]]);
                }

                return $request->wantsJson()
                    ? new JsonResponse(['message' => __(Password::RESET_LINK_SENT)], 200)
                    : back()->with('status', __(Password::RESET_LINK_SENT));
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn () => view('pages::auth.login'));
        Fortify::verifyEmailView(fn () => view('pages::auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('pages::auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('pages::auth.confirm-password'));
        Fortify::registerView(fn () => view('pages::auth.register'));
        Fortify::resetPasswordView(fn () => view('pages::auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('pages::auth.forgot-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            // A crafted request may send the e-mail as an array: counted as an empty address instead of a 500 error.
            $email = $request->input(Fortify::username());
            $email = Str::transliterate(Str::lower(is_string($email) ? $email : ''));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(self::LOGIN_PER_MINUTE)->by($email.'|'.$ip),
                // Distributed brute force on one account, whatever the IP address (proxies, botnet).
                Limit::perHour(self::LOGIN_PER_ACCOUNT_HOUR)->by('login-account:'.$email),
                // One address trying many accounts (password spraying).
                Limit::perMinute(self::LOGIN_PER_IP_MINUTE)->by('login-ip:'.$ip),
            ];
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
