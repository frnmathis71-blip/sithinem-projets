<?php

namespace App\Http\Controllers;

use App\Services\PhoneVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * SMS verification of the phone of a customer ordering without an account, from the checkout form itself: the
 * verified number is kept in the session ("verified_guest_phones"), where PaymentService::guestPhoneVerifiedAt reads it
 * to allow paying on site. The checkout fields are sent back so nothing typed is lost.
 */
class GuestPhoneVerificationController extends Controller
{
    private const KEPT_INPUT = ['first_name', 'last_name', 'phone', 'slot_id', 'customer_message', 'payment_method'];

    public function send(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate(['phone' => 'required|string|max:30'], ['phone.required' => 'Indiquez votre numéro de téléphone.']);
        $phone = $verification->normalize($data['phone']);
        $verification->assertTextable($phone);
        $verification->limit('send', 'guest-'.$request->session()->getId(), $phone, $request->ip() ?? '');
        $verification->send($phone);
        $request->session()->put('guest_pending_phone', $phone);

        return $this->backToCart($request)->with('success', 'Un code vous a été envoyé par SMS.');
    }

    public function check(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{4,10}$/D']], [
            'code.required' => 'Saisissez le code reçu par SMS.', 'code.regex' => 'Le code reçu par SMS ne contient que des chiffres.',
        ]);
        $phone = $request->session()->get('guest_pending_phone');
        if (! is_string($phone)) {
            throw ValidationException::withMessages(['code' => 'Demandez d’abord un code SMS.']);
        }
        $verification->limit('check', 'guest-'.$request->session()->getId(), $phone, $request->ip() ?? '');
        if (! $verification->check($phone, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Code incorrect ou expiré. Réessayez ou demandez un nouveau code.']);
        }
        $verified = array_filter((array) $request->session()->get('verified_guest_phones', []), 'is_string');
        $request->session()->put('verified_guest_phones', array_slice([...$verified, $phone => now()->toIso8601String()], -5, preserve_keys: true));
        $request->session()->forget('guest_pending_phone');

        return $this->backToCart($request, ['phone' => $phone])->with('success', 'Votre numéro est vérifié. Vous pouvez confirmer votre commande.');
    }

    private function guard(Request $request): void
    {
        abort_unless(config('services.phone_verification.enabled'), 404);
        // An account verifies its number on its own page.
        abort_if($request->user() !== null, 404);
    }

    /** @param array<string, string> $override */
    private function backToCart(Request $request, array $override = []): RedirectResponse
    {
        $date = $request->input('date');

        return redirect()->route('cart', is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? ['date' => $date] : [])
            ->withInput([...$request->only(self::KEPT_INPUT), ...$override]);
    }
}
