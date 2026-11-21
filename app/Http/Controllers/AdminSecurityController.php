<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/**
 * The administrator's two-factor authentication, managed from the back-office with Fortify's own actions.
 * The only admin page open without two-factor authentication (RequireAdmin sends there); every route asks
 * for the password again (password.confirm), like Fortify's.
 */
class AdminSecurityController extends Controller
{
    public function show(Request $request): View
    {
        $user = $this->user($request);
        $state = match (true) {
            $user->hasEnabledTwoFactorAuthentication() => 'enabled',
            $user->two_factor_secret !== null => 'pending',
            default => 'off',
        };

        return view('restaurant.admin.security', [
            'state' => $state,
            'required' => (bool) config('site.admin_two_factor'),
            'qrCode' => $state === 'pending' ? $user->twoFactorQrCodeSvg() : null,
            'secret' => $state === 'pending' ? decrypt((string) $user->two_factor_secret) : null,
            // Shown once, right after they were generated: never kept in the session.
            'recoveryCodes' => $state === 'enabled' && $request->session()->get('show_recovery_codes') ? $user->recoveryCodes() : [],
        ]);
    }

    /** Starts (or starts again) the setup: a new secret, waiting for a first code from the application. */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        $user = $this->user($request);
        if ($user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('admin.security');
        }
        $enable($user, true);

        return redirect()->route('admin.security');
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{3}\s?\d{3}\s*$/']], [
            'code.required' => 'Saisissez le code à 6 chiffres affiché par votre application.',
            'code.regex' => 'Le code comporte 6 chiffres.',
        ]);
        try {
            $confirm($this->user($request), (string) preg_replace('/\s+/', '', $data['code']));
        } catch (ValidationException) {
            return back()->withErrors(['code' => 'Ce code ne correspond pas. Vérifiez l’heure de votre téléphone et saisissez le code affiché en ce moment.']);
        }

        return redirect()->route('admin.security')->with('show_recovery_codes', true)
            ->with('success', 'Double authentification activée. Notez vos codes de secours avant de quitter cette page.');
    }

    public function recoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($user->hasEnabledTwoFactorAuthentication(), 422, 'Activez d’abord la double authentification.');
        $generate($user);

        return redirect()->route('admin.security')->with('show_recovery_codes', true)
            ->with('success', 'Nouveaux codes de secours créés : les anciens ne fonctionnent plus.');
    }

    public function disable(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        $disable($this->user($request));

        return redirect()->route('admin.security')->with('success', config('site.admin_two_factor')
            ? 'Double authentification désactivée. Réactivez-la pour retrouver l’accès à l’administration.'
            : 'Double authentification désactivée.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
