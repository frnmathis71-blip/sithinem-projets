<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdmin
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user?->role === 'admin', 403);
        // Two-factor authentication is optional (enabled from Administration > Sécurité) unless
        // site.admin_two_factor requires it; its own setup page (admin.security*) always stays open.
        if (config('site.admin_two_factor') && ! $user->hasEnabledTwoFactorAuthentication() && ! $request->routeIs('admin.security*')) {
            abort_if($request->expectsJson(), 403, 'Activez la double authentification pour accéder à l’administration.');

            return redirect()->route('admin.security');
        }

        return $next($request);
    }
}
