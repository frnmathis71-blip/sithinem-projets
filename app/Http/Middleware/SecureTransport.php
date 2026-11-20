<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecureTransport
{
    public function handle(Request $request, Closure $next): Response
    {
        // Do not advertise the exact PHP version to scanners, on redirects too.
        header_remove('X-Powered-By');
        $enforced = app()->isProduction() || config('site.force_https');
        // Use the configured canonical origin, not the incoming Host header.
        $origin = preg_replace('#^http://#', 'https://', rtrim((string) config('app.url'), '/'));
        $canonicalHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        // Another domain served by the same site (sithinem.fr without "www", a demo alias): pages link and post to
        // APP_URL, so the browser blocks the forms (CSP form-action 'self') and the scripts (CORS) there.
        // The API keeps answering on any host: SumUp's webhook and the printing agent's bearer token must not be redirected.
        $foreignHost = $canonicalHost !== '' && strtolower($request->getHost()) !== $canonicalHost && ! $request->is('api/*');
        if ($enforced && (! $request->isSecure() || $foreignHost)) {
            return redirect()->away($origin.$request->getRequestUri(), 308);
        }
        $response = $next($request);
        if ($enforced && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        // Scripts stay unrestricted for Livewire and Alpine; the policy closes plugins, base hijacking, framing and foreign form targets.
        // SumUp: the order form redirects to its hosted payment page, which browsers check against form-action.
        $response->headers->set('Content-Security-Policy', "object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self' https://checkout.sumup.com https://*.sumup.com".($enforced ? '; upgrade-insecure-requests' : ''));
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        if ($request->is('admin*', 'mon-compte*', 'mes-commandes*', 'panier', 'commande', 'verifier-telephone*', 'settings*', 'api/*')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
