<?php

namespace App\Http\Middleware;

use App\Services\RecaptchaService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class PreventSpam
{
    /** Account forms: honeypot, reCAPTCHA when configured, and a tight limit for sign-up and reset emails. */
    private const ACCOUNT_FORMS = ['login', 'register', 'forgot-password'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->is(...self::ACCOUNT_FORMS, ...['verifier-telephone*', 'commandes', 'panier', 'composer-mon-menu'])) {
            abort_if($request->filled('website_url'), 422, 'Le formulaire n’a pas pu être envoyé.');
            // Sign-in attempts are already limited per email by Fortify.
            if (! $request->is('login')) {
                $sensitive = $request->is('register', 'forgot-password');
                $key = 'anti-spam:'.hash('sha256', ($request->ip() ?? '').'|'.$request->path());
                $maximum = $sensitive ? 5 : 60;
                if (RateLimiter::tooManyAttempts($key, $maximum)) {
                    $retry = RateLimiter::availableIn($key);
                    $minutes = max(1, (int) ceil($retry / 60));

                    return response()->view('errors.page', [
                        'code' => 429, 'title' => 'Trop de demandes',
                        'message' => "Trop d’envois depuis cette connexion. Patientez environ {$minutes} minute".($minutes > 1 ? 's' : '').' avant de réessayer.',
                    ], 429)->header('Retry-After', (string) $retry);
                }
                RateLimiter::hit($key, $sensitive ? 600 : 60);
            }
            if ($request->is(...self::ACCOUNT_FORMS) && ! app(RecaptchaService::class)->passes($request->input('g-recaptcha-response'), $request->ip())) {
                return back()->withInput($request->except('password', 'password_confirmation', 'g-recaptcha-response'))
                    ->withErrors(['captcha' => 'Cochez la case « Je ne suis pas un robot » puis réessayez.']);
            }
        }

        return $next($request);
    }
}
