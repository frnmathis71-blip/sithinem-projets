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

<div class="checkout-grid">
<form class="panel" method="post" action="{{ route('admin.payments.update') }}">@csrf @method('PATCH')
    <h2>Interrupteurs principaux</h2>
    <label class="checkbox-label"><input type="checkbox" name="online_enabled" value="1" @checked(old('online_enabled', $settings->online_enabled))> Paiement en ligne par carte (SumUp)</label>
    <p class="muted">Coupe-circuit : décoché, le bouton de paiement en ligne disparaît immédiatement du site. Les paiements déjà commencés restent suivis.</p>
    <label class="checkbox-label"><input type="checkbox" name="onsite_enabled" value="1" @checked(old('onsite_enabled', $settings->onsite_enabled))> Paiement sur place au retrait</label>
    <label>Mode SumUp<select name="sumup_mode">@foreach(\App\Models\PaymentSetting::MODES as $mode => $label)<option value="{{ $mode }}" @selected(old('sumup_mode', $settings->sumup_mode) === $mode)>{{ $label }}{{ $credentials[$mode] ? '' : ' · identifiants manquants' }}</option>@endforeach</select></label>
    <p class="muted">En mode test, aucun vrai débit : utilisez le compte de test SumUp. Les commandes passées en test arrivent quand même en cuisine.</p>

    <h2>Règles</h2>
    <label class="checkbox-label"><input type="checkbox" name="onsite_requires_verified_phone" value="1" @checked(old('onsite_requires_verified_phone', $settings->onsite_requires_verified_phone))> Exiger un numéro de téléphone vérifié pour payer sur place</label>
    <p class="muted">Compte client : numéro vérifié par SMS{{ $verificationAvailable ? '' : ' (vérification SMS désactivée sur le serveur pour le moment)' }}. Client sans compte : vérification de son numéro à venir. La règle ne s’applique que si le client a une autre solution (payer en ligne ou vérifier son numéro) : sinon personne ne pourrait commander.</p>
    <label>Délai pour payer en ligne (minutes)<input type="number" name="payment_timeout_minutes" min="5" max="120" required value="{{ old('payment_timeout_minutes', $settings->payment_timeout_minutes) }}"></label>
    <p class="muted">Passé ce délai, la commande non payée est annulée et son créneau libéré. Un paiement qui arriverait après est remboursé automatiquement.</p>

    <h2>Affichage client</h2>
    <label>Message quand le paiement en ligne est désactivé<textarea name="online_disabled_message" rows="2" maxlength="500" required>{{ old('online_disabled_message', $settings->online_disabled_message) }}</textarea></label>
    <div class="two-fields"><div><label>Libellé · paiement en ligne<input name="online_label" maxlength="120" required value="{{ old('online_label', $settings->online_label) }}"></label></div><div><label>Description<input name="online_description" maxlength="255" value="{{ old('online_description', $settings->online_description) }}"></label></div></div>
    <div class="two-fields"><div><label>Libellé · paiement sur place<input name="onsite_label" maxlength="120" required value="{{ old('onsite_label', $settings->onsite_label) }}"></label></div><div><label>Description<input name="onsite_description" maxlength="255" value="{{ old('onsite_description', $settings->onsite_description) }}"></label></div></div>

    <h2>Notifications</h2>
    <label>Adresses e-mail d’alerte<input name="notification_emails" maxlength="500" placeholder="gerant@exemple.fr, compta@exemple.fr" value="{{ old('notification_emails', $settings->notification_emails) }}"></label>
    <label class="checkbox-label"><input type="checkbox" name="notify_success" value="1" @checked(old('notify_success', $settings->notify_success))> Prévenir à chaque paiement réussi</label>
    <label class="checkbox-label"><input type="checkbox" name="notify_failure" value="1" @checked(old('notify_failure', $settings->notify_failure))> Prévenir en cas de paiement échoué</label>
    <p class="muted">Les remboursements en échec et les paiements reçus après annulation sont toujours signalés à ces adresses.</p>
    <button class="button full">Enregistrer les paramètres</button>
</form>

<div>
<section class="panel"><h2>Connexion SumUp</h2>
    <p>Identifiants de production : <strong>{{ $credentials['live'] ? 'configurés' : 'manquants' }}</strong><br>Identifiants de test : <strong>{{ $credentials['test'] ? 'configurés' : 'manquants' }}</strong><br>Mode utilisé : <strong>{{ \App\Models\PaymentSetting::MODES[$settings->sumup_mode] }}</strong></p>
    <p class="muted">La clé API et le merchant code se règlent uniquement dans les variables d’environnement du serveur (SUMUP_API_KEY, SUMUP_MERCHANT_CODE, SUMUP_TEST_…) ; ils ne sont jamais affichés ici.</p>
    <form method="post" action="{{ route('admin.payments.test') }}">@csrf<button class="button secondary">Tester la connexion</button></form>
    <p class="muted">Adresse du webhook à déclarer : <code style="overflow-wrap:anywhere">{{ $webhookUrl }}</code>@unless(str_starts_with($webhookUrl, 'https://')) · <strong>doit être en HTTPS public</strong> : sans elle, les paiements sont confirmés par la page de retour et une vérification automatique toutes les 2 minutes.@endunless</p>
</section>
<section class="panel"><h2>Historique des modifications</h2>
    @forelse($changes as $change)
        <p><strong>{{ $labels[$change->field] ?? $change->field }}</strong> : {{ $change->old_value ?? '—' }} → {{ $change->new_value ?? '—' }}<br><small class="muted">{{ \Carbon\CarbonImmutable::parse($change->created_at, 'UTC')->timezone('Europe/Paris')->format('d/m/Y à H:i') }} · {{ trim(($change->first_name ?? '').' '.($change->name ?? '')) ?: ($change->email ?? 'Compte supprimé') }}</small></p>
    @empty<p class="muted">Aucune modification pour le moment.</p>@endforelse
</section>
</div>
</div>

<section class="panel"><h2>Derniers paiements en ligne</h2>
@if($recentPayments->isEmpty())<p class="muted">Aucun paiement en ligne pour le moment.</p>@else
<div style="overflow-x:auto"><table><thead><tr><th>Date</th><th>Commande</th><th>Montant</th><th>Statut</th><th>Référence SumUp</th><th></th></tr></thead><tbody>
@foreach($recentPayments as $payment)
<tr><td>{{ $payment->created_at->timezone('Europe/Paris')->format('d/m H:i') }}</td>
<td><a href="{{ route('admin.orders.show', $payment->order_id) }}">#{{ $payment->order_id }}</a> · {{ $payment->order->customer_name }}</td>
<td>{{ $money($payment->amount) }}</td>
<td>{{ \App\Models\Payment::STATUSES[$payment->status] ?? $payment->status }}{{ $payment->mode === 'test' ? ' (test)' : '' }}@if($payment->failure_reason)<br><small class="muted">{{ $payment->failure_reason }}</small>@endif</td>
<td><small>{{ $payment->checkout_reference }}@if($payment->transaction_code)<br>{{ $payment->transaction_code }}@endif</small></td>
<td>@if($payment->sumup_checkout_id)<form method="post" action="{{ route('admin.payments.recheck', $payment) }}">@csrf<button class="text-button">Re-vérifier le statut</button></form>@endif</td></tr>
@endforeach
</tbody></table></div>
@endif
</section>
</x-restaurant-layout>
