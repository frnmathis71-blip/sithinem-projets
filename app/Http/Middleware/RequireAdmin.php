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
        // A stolen password alone must not open the back-office: two-factor authentication is required first.
        if (config('site.admin_two_factor') && ! $user->hasEnabledTwoFactorAuthentication()) {
            abort_if($request->expectsJson(), 403, 'Activez la double authentification pour accéder à l’administration.');

            return redirect()->to(route('security.edit').'#double-authentification');
        }

        return $next($request);
    }
}
