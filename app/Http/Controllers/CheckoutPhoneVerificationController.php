<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PhoneVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * SMS verification of the customer's phone from the checkout form itself, to unlock paying on site, with or without
 * an account. The checkout fields are sent back so nothing typed is lost.
 * - Account: the number becomes the verified phone of the account (pending_phone → phone, as on the account page).
 * - Guest: the verified number is kept in the session ("verified_guest_phones"), read by
 *   PaymentService::guestPhoneVerifiedAt.
 */
class CheckoutPhoneVerificationController extends Controller
{
    private const KEPT_INPUT = ['first_name', 'last_name', 'email', 'phone', 'slot_id', 'customer_message', 'payment_method'];

    public function send(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        abort_unless(config('services.phone_verification.enabled'), 404);
        $data = $request->validate(['phone' => 'required|string|max:30'], ['phone.required' => 'Indiquez votre numéro de téléphone.']);
        $user = $request->user();
        $phone = $verification->normalize($data['phone']);
        $verification->assertTextable($phone);
        $verification->limit('send', $this->who($request), $phone, $request->ip() ?? '');
        $verification->send($phone);
        if ($user instanceof User) {
            $user->forceFill(['pending_phone' => $phone])->save();
        } else {
            $request->session()->put('guest_pending_phone', $phone);
        }

        return $this->backToCart($request)->with('success', 'Un code vous a été envoyé par SMS.');
    }

    public function check(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        abort_unless(config('services.phone_verification.enabled'), 404);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{4,10}$/D']], [
            'code.required' => 'Saisissez le code reçu par SMS.', 'code.regex' => 'Le code reçu par SMS ne contient que des chiffres.',
        ]);
        $user = $request->user();
        $phone = $user instanceof User ? $user->fresh()?->pending_phone : $request->session()->get('guest_pending_phone');
        if (! is_string($phone) || $phone === '') {
            throw ValidationException::withMessages(['code' => 'Demandez d’abord un code SMS.']);
        }
        $verification->limit('check', $this->who($request), $phone, $request->ip() ?? '');
        if (! $verification->check($phone, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Code incorrect ou expiré. Réessayez ou demandez un nouveau code.']);
        }
        if ($user instanceof User) {
            // Conditional update: an in-flight check never approves a number replaced meanwhile.
            $updated = User::query()->whereKey($user->id)->where('pending_phone', $phone)
                ->update(['phone' => $phone, 'phone_verified_at' => now(), 'pending_phone' => null]);
            if (! $updated) {
                throw ValidationException::withMessages(['code' => 'Le numéro a changé. Demandez un nouveau code.']);
            }
        } else {
            $verified = array_filter((array) $request->session()->get('verified_guest_phones', []), 'is_string');
            $request->session()->put('verified_guest_phones', array_slice([...$verified, $phone => now()->toIso8601String()], -5, preserve_keys: true));
            $request->session()->forget('guest_pending_phone');
        }

        return $this->backToCart($request, ['phone' => $phone])->with('success', 'Votre numéro est vérifié. Vous pouvez confirmer votre commande.');
    }

    /** Rate limits: per account, as on the account page, or per browser session for a guest. */
    private function who(Request $request): int|string
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : 'guest-'.$request->session()->getId();
    }

    /** @param array<string, string> $override */
    private function backToCart(Request $request, array $override = []): RedirectResponse
    {
        $date = $request->input('date');

        return redirect()->route('cart', is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? ['date' => $date] : [])
            ->withInput([...$request->only(self::KEPT_INPUT), ...$override]);
    }
}
