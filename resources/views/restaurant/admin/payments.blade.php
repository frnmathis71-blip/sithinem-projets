@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
@php($labels = [
    'online_enabled' => 'Paiement en ligne', 'onsite_enabled' => 'Paiement sur place', 'sumup_mode' => 'Mode SumUp',
    'onsite_requires_verified_phone' => 'Vérification du téléphone pour payer sur place', 'payment_timeout_minutes' => 'Délai de paiement (min)',
    'online_disabled_message' => 'Message « paiement en ligne désactivé »', 'online_label' => 'Libellé paiement en ligne', 'online_description' => 'Description paiement en ligne',
    'onsite_label' => 'Libellé paiement sur place', 'onsite_description' => 'Description paiement sur place', 'notification_emails' => 'Adresses d’alerte',
    'notify_success' => 'Alerte paiement réussi', 'notify_failure' => 'Alerte paiement échoué',
])
<x-restaurant-layout title="Paramètres d’encaissement" :admin="true">
<div class="section-heading"><div><p class="eyebrow">PAIEMENT</p><h1>Paramètres d’encaissement</h1></div></div>

@if($failedRefunds->isNotEmpty())
<div class="notice error" role="alert"><strong>{{ $failedRefunds->count() }} remboursement(s) en échec</strong>
@foreach($failedRefunds as $refund)<p><a href="{{ route('admin.orders.show', $refund->payment->order_id) }}">Commande #{{ $refund->payment->order_id }}</a> · {{ $money($refund->amount) }} · {{ $refund->error }}</p>@endforeach</div>
@endif
@if($settings->online_enabled && !$credentials[$settings->sumup_mode])
<div class="notice error" role="alert">Le paiement en ligne est activé mais les identifiants SumUp du mode {{ \App\Models\PaymentSetting::MODES[$settings->sumup_mode] }} sont absents du serveur : il n’est pas proposé aux clients.</div>
@endif

@php($onlineReady = $settings->online_enabled && $credentials[$settings->sumup_mode])
<div class="kpi-row payment-overview">
<div @class(['kpi', 'is-ok' => $onlineReady, 'is-off' => !$onlineReady])><span>Paiement en ligne</span><strong>{{ $onlineReady ? 'Proposé' : 'Non proposé' }}</strong><small>{{ !$settings->online_enabled ? 'Coupé dans les réglages' : ($credentials[$settings->sumup_mode] ? 'Carte bancaire via SumUp' : 'Identifiants SumUp manquants') }}</small></div>
<div @class(['kpi', 'is-ok' => $settings->onsite_enabled, 'is-off' => !$settings->onsite_enabled])><span>Paiement sur place</span><strong>{{ $settings->onsite_enabled ? 'Proposé' : 'Non proposé' }}</strong><small>{{ $settings->onsite_requires_verified_phone ? 'Téléphone vérifié exigé' : 'Sans vérification du téléphone' }}</small></div>
<div @class(['kpi', 'is-warn' => $settings->sumup_mode === 'test'])><span>Mode SumUp</span><strong>{{ \App\Models\PaymentSetting::MODES[$settings->sumup_mode] }}</strong><small>{{ $settings->sumup_mode === 'test' ? 'Aucun vrai débit' : 'Paiements réels' }}</small></div>
</div>

<div class="checkout-grid payment-settings">
<form class="panel settings-form" method="post" action="{{ route('admin.payments.update') }}" data-unsaved-warning>@csrf @method('PATCH')
    <fieldset class="settings-group"><legend>Moyens de paiement</legend>
    <input type="hidden" name="online_enabled" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="online_enabled" value="1" @checked(old('online_enabled', $settings->online_enabled))><span><strong>Paiement en ligne par carte (SumUp)</strong><small>Coupe-circuit : désactivé, le bouton de paiement en ligne disparaît immédiatement du site. Les paiements déjà commencés restent suivis.</small></span></label>
    <input type="hidden" name="onsite_enabled" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="onsite_enabled" value="1" @checked(old('onsite_enabled', $settings->onsite_enabled))><span><strong>Paiement sur place au retrait</strong><small>Le client règle au comptoir en venant chercher sa commande.</small></span></label>
    <label>Mode SumUp<select name="sumup_mode">@foreach(\App\Models\PaymentSetting::MODES as $mode => $label)<option value="{{ $mode }}" @selected(old('sumup_mode', $settings->sumup_mode) === $mode)>{{ $label }}{{ $credentials[$mode] ? '' : ' · identifiants manquants' }}</option>@endforeach</select></label>
    <p class="muted">En mode test, aucun vrai débit : utilisez le compte de test SumUp. Les commandes passées en test arrivent quand même en cuisine.</p>
    </fieldset>

    <fieldset class="settings-group"><legend>Règles</legend>
    <input type="hidden" name="onsite_requires_verified_phone" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="onsite_requires_verified_phone" value="1" @checked(old('onsite_requires_verified_phone', $settings->onsite_requires_verified_phone))><span><strong>Exiger un numéro de téléphone vérifié pour payer sur place</strong><small>Compte client : numéro vérifié par SMS{{ $verificationAvailable ? '' : ' (vérification SMS désactivée sur le serveur pour le moment)' }}. Client sans compte : vérification de son numéro à venir. La règle ne s’applique que si le client a une autre solution (payer en ligne ou vérifier son numéro) : sinon personne ne pourrait commander.</small></span></label>
    <label>Délai pour payer en ligne<span class="with-unit" data-unit="min"><input type="number" name="payment_timeout_minutes" min="5" max="120" required value="{{ old('payment_timeout_minutes', $settings->payment_timeout_minutes) }}"></span></label>
    <p class="muted">Entre 5 et 120 minutes. Passé ce délai, la commande non payée est annulée et son créneau libéré. Un paiement qui arriverait après est remboursé automatiquement.</p>
    </fieldset>

    <fieldset class="settings-group"><legend>Affichage client</legend>
    <label>Message quand le paiement en ligne est désactivé<textarea name="online_disabled_message" rows="2" maxlength="500" required>{{ old('online_disabled_message', $settings->online_disabled_message) }}</textarea></label>
    <div class="payment-preview" aria-label="Textes des choix de paiement">
    <div class="payment-preview-card"><p class="eyebrow">Choix « en ligne »</p><label>Libellé<input name="online_label" maxlength="120" required value="{{ old('online_label', $settings->online_label) }}"></label><label>Description<input name="online_description" maxlength="255" value="{{ old('online_description', $settings->online_description) }}"></label></div>
    <div class="payment-preview-card"><p class="eyebrow">Choix « sur place »</p><label>Libellé<input name="onsite_label" maxlength="120" required value="{{ old('onsite_label', $settings->onsite_label) }}"></label><label>Description<input name="onsite_description" maxlength="255" value="{{ old('onsite_description', $settings->onsite_description) }}"></label></div>
    </div>
    </fieldset>

    <fieldset class="settings-group"><legend>Notifications</legend>
    <label>Adresses e-mail d’alerte<input name="notification_emails" maxlength="500" placeholder="gerant@exemple.fr, compta@exemple.fr" value="{{ old('notification_emails', $settings->notification_emails) }}"></label>
    <p class="muted">Plusieurs adresses possibles, séparées par des virgules. Les remboursements en échec et les paiements reçus après annulation y sont toujours signalés.</p>
    <input type="hidden" name="notify_success" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="notify_success" value="1" @checked(old('notify_success', $settings->notify_success))><span><strong>Prévenir à chaque paiement réussi</strong></span></label>
    <input type="hidden" name="notify_failure" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="notify_failure" value="1" @checked(old('notify_failure', $settings->notify_failure))><span><strong>Prévenir en cas de paiement échoué</strong></span></label>
    </fieldset>
    <div class="form-savebar"><button class="button">Enregistrer les paramètres</button></div>
</form>

<div class="side-stack">
<section class="panel"><h2>Connexion SumUp</h2>
    <ul class="check-list">
        <li><span>Identifiants de production</span><span @class(['status-pill', 'ok' => $credentials['live'], 'off' => !$credentials['live']])>{{ $credentials['live'] ? 'configurés' : 'manquants' }}</span></li>
        <li><span>Identifiants de test</span><span @class(['status-pill', 'ok' => $credentials['test'], 'off' => !$credentials['test']])>{{ $credentials['test'] ? 'configurés' : 'manquants' }}</span></li>
        <li><span>Mode utilisé</span><strong>{{ \App\Models\PaymentSetting::MODES[$settings->sumup_mode] }}</strong></li>
    </ul>
    <form method="post" action="{{ route('admin.payments.test') }}">@csrf<button class="button secondary full">Tester la connexion</button></form>
    <p class="muted">La clé API et le merchant code se règlent uniquement dans les variables d’environnement du serveur (SUMUP_API_KEY, SUMUP_MERCHANT_CODE, SUMUP_TEST_…) ; ils ne sont jamais affichés ici.</p>
    <p class="field-caption">Adresse du webhook à déclarer</p>
    <div class="copy-field"><code>{{ $webhookUrl }}</code><button type="button" class="button small secondary" data-copy="{{ $webhookUrl }}">Copier</button></div>
    @unless(str_starts_with($webhookUrl, 'https://'))<p class="muted"><strong>Doit être en HTTPS public</strong> : sans elle, les paiements sont confirmés par la page de retour et une vérification automatique toutes les 2 minutes.</p>@endunless
</section>
<section class="panel"><h2>Historique des modifications</h2>
    @if($changes->isEmpty())<p class="muted">Aucune modification pour le moment.</p>@else
    <ol class="change-log">
    @foreach($changes as $change)
        <li><strong>{{ $labels[$change->field] ?? $change->field }}</strong><span class="change-values"><s>{{ $change->old_value ?? '—' }}</s> → {{ $change->new_value ?? '—' }}</span><small class="muted">{{ \Carbon\CarbonImmutable::parse($change->created_at, 'UTC')->timezone('Europe/Paris')->format('d/m/Y à H:i') }} · {{ trim(($change->first_name ?? '').' '.($change->name ?? '')) ?: ($change->email ?? 'Compte supprimé') }}</small></li>
    @endforeach
    </ol>@endif
</section>
</div>
</div>

<section class="panel"><h2>Derniers paiements en ligne</h2>
@if($recentPayments->isEmpty())<p class="muted">Aucun paiement en ligne pour le moment.</p>@else
<div class="table-scroll"><table><thead><tr><th>Date</th><th>Commande</th><th>Montant</th><th>Statut</th><th>Référence SumUp</th><th></th></tr></thead><tbody>
@foreach($recentPayments as $payment)
<tr><td>{{ $payment->created_at->timezone('Europe/Paris')->format('d/m H:i') }}</td>
<td><a href="{{ route('admin.orders.show', $payment->order_id) }}">#{{ $payment->order_id }}</a> · {{ $payment->order->customer_name }}</td>
<td>{{ $money($payment->amount) }}</td>
<td><span class="badge status-payment-{{ $payment->status }}">{{ \App\Models\Payment::STATUSES[$payment->status] ?? $payment->status }}</span>{{ $payment->mode === 'test' ? ' (test)' : '' }}@if($payment->failure_reason)<br><small class="muted">{{ $payment->failure_reason }}</small>@endif</td>
<td><small>{{ $payment->checkout_reference }}@if($payment->transaction_code)<br>{{ $payment->transaction_code }}@endif</small></td>
<td>@if($payment->sumup_checkout_id)<form method="post" action="{{ route('admin.payments.recheck', $payment) }}">@csrf<button class="text-button">Re-vérifier le statut</button></form>@endif</td></tr>
@endforeach
</tbody></table></div>
@endif
</section>
</x-restaurant-layout>
