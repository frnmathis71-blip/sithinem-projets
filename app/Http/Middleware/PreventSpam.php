<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class PreventSpam
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->is('register', 'forgot-password', 'verifier-telephone*', 'commandes', 'panier', 'composer-mon-menu')) {
            abort_if($request->filled('website_url'), 422, 'Le formulaire n’a pas pu être envoyé.');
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

        return $next($request);
    }
}
