<?php

namespace App\Http\Controllers;

use App\Exceptions\SumUpException;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentSetting;
use App\Services\PaymentService;
use App\Services\RestaurantLock;
use App\Services\SumUpService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Admin tab "Paramètres d’encaissement". SumUp credentials stay in the environment: only their state is shown. */
class PaymentSettingsController extends Controller
{
    private const BOOLEANS = ['online_enabled', 'onsite_enabled', 'onsite_requires_verified_phone', 'notify_success', 'notify_failure'];

    public function __construct(private PaymentService $payments, private SumUpService $sumup) {}

    public function index(): View
    {
        return view('restaurant.admin.payments', [
            'settings' => PaymentSetting::current(),
            'credentials' => ['test' => $this->sumup->configured('test'), 'live' => $this->sumup->configured('live')],
            'webhookUrl' => route('payments.sumup.webhook'),
            'verificationAvailable' => (bool) config('services.phone_verification.enabled'),
            'changes' => DB::table('payment_setting_changes')->leftJoin('users', 'users.id', '=', 'payment_setting_changes.user_id')
                ->orderByDesc('payment_setting_changes.id')->limit(30)
                ->get(['payment_setting_changes.*', 'users.first_name', 'users.name', 'users.email']),
            'recentPayments' => Payment::query()->with('order')->latest('id')->limit(50)->get(),
            'failedRefunds' => PaymentRefund::query()->with('payment')->where('status', 'failed')->latest('id')->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        foreach (self::BOOLEANS as $field) {
            $request->merge([$field => $request->boolean($field)]);
        }
        $data = $request->validate([
            ...array_fill_keys(self::BOOLEANS, 'required|boolean'),
            'sumup_mode' => ['required', Rule::in(SumUpService::MODES)],
            'payment_timeout_minutes' => 'required|integer|min:5|max:120',
            'online_disabled_message' => 'required|string|max:500',
            'online_label' => 'required|string|max:120', 'online_description' => 'nullable|string|max:255',
            'onsite_label' => 'required|string|max:120', 'onsite_description' => 'nullable|string|max:255',
            'notification_emails' => 'nullable|string|max:500',
        ], [], [
            'payment_timeout_minutes' => 'délai de paiement', 'online_disabled_message' => 'message de paiement en ligne désactivé',
            'online_label' => 'libellé du paiement en ligne', 'onsite_label' => 'libellé du paiement sur place', 'notification_emails' => 'adresses e-mail',
        ]);
        $data['online_description'] = (string) ($data['online_description'] ?? '');
        $data['onsite_description'] = (string) ($data['onsite_description'] ?? '');
        $data['notification_emails'] = $this->emails($data['notification_emails'] ?? null);
        $this->assertCoherent($data);

        $changed = app(RestaurantLock::class)->run(function () use ($data, $request) {
            $settings = PaymentSetting::query()->lockForUpdate()->findOrFail(1);
            $changes = [];
            foreach ($data as $field => $value) {
                $old = $settings->getAttribute($field);
                if ((string) (is_bool($old) ? (int) $old : $old) !== (string) (is_bool($value) ? (int) $value : $value)) {
                    $changes[] = ['user_id' => $request->user()?->id, 'field' => $field, 'old_value' => $this->display($old), 'new_value' => $this->display($value), 'created_at' => now()];
                }
            }
            $settings->update($data);
            DB::table('payment_setting_changes')->insert($changes);

            return count($changes);
        });

        return back()->with('success', $changed ? 'Paramètres d’encaissement enregistrés ('.$changed.' modification'.($changed > 1 ? 's' : '').').' : 'Aucune modification.');
    }

    /** "Tester la connexion": one read at SumUp with the credentials of the mode in use. */
    public function test(): RedirectResponse
    {
        $mode = PaymentSetting::current()->sumup_mode;
        $result = $this->sumup->testConnection($mode);

        return back()->with($result['ok'] ? 'success' : 'error', 'Mode '.PaymentSetting::MODES[$mode].' : '.$result['message']);
    }

    /** "Re-vérifier le statut": reads the checkout again at SumUp. */
    public function recheck(Payment $payment): RedirectResponse
    {
        try {
            $payment = $this->payments->sync($payment);
        } catch (SumUpException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Paiement '.$payment->checkout_reference.' : '.Payment::STATUSES[$payment->status].' chez SumUp.');
    }

    public function retryRefund(PaymentRefund $refund): RedirectResponse
    {
        $refund = $this->payments->sendRefund($refund);

        return back()->with($refund->status === 'done' ? 'success' : 'error', $refund->status === 'done' ? 'Remboursement effectué.' : 'Le remboursement a de nouveau échoué : '.$refund->error);
    }

    /**
     * Refuses the combinations that would leave customers without a way to pay, or fail silently.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertCoherent(array $data): void
    {
        $errors = [];
        if (! $data['online_enabled'] && ! $data['onsite_enabled']) {
            $errors['onsite_enabled'] = 'Gardez au moins un moyen de paiement actif : sinon plus personne ne pourrait commander sur le site. Pour couper le paiement en ligne, activez le paiement sur place.';
        }
        if ($data['online_enabled'] && ! $this->sumup->configured($data['sumup_mode'])) {
            $errors['online_enabled'] = 'Les identifiants SumUp '.($data['sumup_mode'] === 'live' ? 'de production' : 'de test').' ne sont pas configurés sur le serveur : le paiement en ligne ne peut pas être activé dans ce mode.';
        }
        if (($data['notify_success'] || $data['notify_failure']) && $data['notification_emails'] === null) {
            $errors['notification_emails'] = 'Indiquez au moins une adresse e-mail pour recevoir les alertes de paiement, ou décochez-les.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Comma separated, lower case, each one checked. */
    private function emails(?string $value): ?string
    {
        $emails = array_values(array_unique(array_filter(array_map(fn (string $email) => mb_strtolower(trim($email)), preg_split('/[,;\s]+/', (string) $value) ?: []))));
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages(['notification_emails' => '« '.$email.' » n’est pas une adresse e-mail valide.']);
            }
        }
        if (count($emails) > 10) {
            throw ValidationException::withMessages(['notification_emails' => '10 adresses au maximum.']);
        }

        return $emails === [] ? null : implode(', ', $emails);
    }

    private function display(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'Oui' : 'Non',
            $value === null => null,
            default => mb_substr((string) $value, 0, 500),
        };
    }
}
