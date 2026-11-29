@php($admin = request()->routeIs('admin.*'))
@php($payment = app(\App\Services\PaymentService::class)->summary($order))
@php($paymentNote = implode(' · ', $payment['lines']).'.')
@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
@php($editable = $admin && $order->isActive())
<x-restaurant-layout :title="'Commande '.$order->label()" :admin="$admin">
@if($admin)
<a class="back-link" href="{{ route('admin.orders', ['date' => $order->slot->date->format('Y-m-d')]) }}">← Commandes du {{ $order->slot->date->format('d/m/Y') }}</a>
<div class="admin-page-head">
    <div><p class="eyebrow">{{ $order->number }}</p><h1>Commande {{ $order->label() }}</h1>
        <p class="order-pills"><span @class(['badge', 'status-'.$order->status])>{{ \App\Models\Order::STATUSES[$order->status] }}</span><span @class(['badge', 'paid' => $payment['settled'] && $order->paid_at])>{{ $payment['label'] }}</span><span class="badge">{{ ['phone' => 'Téléphone', 'counter' => 'Comptoir'][$order->source] ?? 'Site internet' }}</span></p></div>
</div>
@include('restaurant.customer-message')
@if($order->paid_at && $order->status !== 'cancelled' && ($payment['due_on_site'] > 0 || $payment['to_refund'] > 0))
<div class="notice error" role="status">Commande modifiée après paiement : le client a payé {{ $money((int) $order->paid_amount) }} pour un total de {{ $money($order->total) }}. {{ $payment['due_on_site'] > 0 ? 'Reste à encaisser sur place : '.$money($payment['due_on_site']) : 'À rembourser : '.$money($payment['to_refund']) }}.</div>
@endif
@php($failedRefunds = \App\Models\PaymentRefund::query()->whereIn('payment_id', $order->payments->pluck('id'))->where('status', 'failed')->get())
@foreach($failedRefunds as $refund)
<div class="notice error" role="alert"><p>Le remboursement de {{ $money($refund->amount) }} ({{ $refund->reason }}) a échoué : {{ $refund->error }}</p><form method="post" action="{{ route('admin.refunds.retry', $refund) }}">@csrf<button class="button small">Réessayer le remboursement</button></form></div>
@endforeach
<div class="order-detail-grid">
    <div class="order-main">
        <section class="panel"><h2>Articles</h2>
            @foreach($order->items as $item)
                <div @class(['cart-row', 'promo-row' => $item->item_type === 'promotion'])><div><h3>{{ $item->item_type === 'promotion' ? $item->name : $item->quantity.' × '.$item->name }}</h3>@if($item->pricing_snapshot['promotion'] ?? null)<span class="badge promo">{{ $item->pricing_snapshot['promotion'] }} · au lieu de {{ $money($item->pricing_snapshot['original_price']) }}</span>@endif @if($item->item_type !== 'product')<p>@foreach($item->composition as $part){{ $part['quantity'] }} × {{ $part['name'] }}@if(($part['supplement'] ?? 0) > 0) (+{{ number_format($part['supplement'] / 100, 2, ',', ' ') }} €)@endif{{ !$loop->last ? ' · ' : '' }}@endforeach</p>@endif</div>
                    <strong>{{ $money($item->quantity * $item->unit_price) }}</strong>
                </div>
            @endforeach
            <div class="total-row"><span>Total</span><strong>{{ $money($order->total) }}</strong></div><p class="payment-note">{{ $paymentNote }}</p>
        </section>
        @if($editable)
        {{-- Closed by default: the order is only changed after opening "Modifier la commande". --}}
        <details class="panel order-edit" @if(request()->has('jour') || $errors->hasAny(['item', 'slot_id', 'order'])) open @endif>
            <summary>Modifier la commande</summary>
            <div class="order-edit-body">
                <section><h3>Articles</h3>
                    @foreach($order->items as $item)
                        <div class="cart-row"><div><h3>{{ $item->quantity }} × {{ $item->name }}</h3></div><strong>{{ $money($item->quantity * $item->unit_price) }}</strong>
                            @if($order->items->count() > 1)<form method="post" action="{{ route('admin.orders.items.remove', [$order, $item->id]) }}" data-confirm="Retirer {{ $item->quantity }} × {{ $item->name }} de la commande ? Le total passera à {{ $money($order->total - $item->quantity * $item->unit_price) }}.">@csrf @method('DELETE')<button class="text-button danger-link">Retirer</button></form>@endif
                        </div>
                    @endforeach
                    <form class="order-add-item" method="post" action="{{ route('admin.orders.items.add', $order) }}" data-confirm="Ajouter cet article à la commande ? Le total sera recalculé.">@csrf
                        <p class="eyebrow">AJOUTER UN ARTICLE</p>
                        <div class="inline-form"><label class="sr-only" for="add-item">Article</label><select id="add-item" name="item" required><option value="">Choisir un plat ou une offre…</option>@foreach($addChoices as $choice)<option value="{{ $choice['key'] }}" @selected(old('item') === $choice['key'])>{{ $choice['label'] }}</option>@endforeach</select>
                        <label class="sr-only" for="add-quantity">Quantité</label><input id="add-quantity" class="quantity" type="number" name="quantity" min="1" max="50" value="{{ old('quantity', 1) }}" required><button class="button small">Ajouter</button></div>
                    </form>
                </section>
                <section class="order-reschedule"><h3>Heure de retrait</h3>
                <p class="muted">Le client est prévenu par email{{ app(\App\Services\CustomerNotifier::class)->smsEnabled() ? ' et par SMS' : '' }} de la nouvelle heure.</p>
                <form method="get" action="{{ route('admin.orders.show', $order) }}" class="inline-form"><label class="sr-only" for="reschedule-day">Jour</label><select id="reschedule-day" name="jour">@foreach($rescheduleDates as $day)<option value="{{ $day['date'] }}" @selected($day['date'] === $rescheduleDate)>{{ $day['label'] }}</option>@endforeach</select><button class="button secondary small">Afficher</button></form>
                <form method="post" action="{{ route('admin.orders.reschedule', $order) }}" data-confirm="Déplacer le retrait de la commande {{ $order->label() }} ? Le client recevra la nouvelle heure.">@csrf @method('PATCH')
                    <fieldset class="slot-grid"><legend class="sr-only">Nouveau créneau</legend>
                        @forelse($rescheduleSlots as $slot)<label @class(['slot-option', 'current-slot' => $slot['id'] === $order->time_slot_id])><input type="radio" name="slot_id" value="{{ $slot['id'] }}" required @checked($slot['id'] === $order->time_slot_id)><strong>{{ $slot['start'] }}</strong><span>{{ $slot['id'] === $order->time_slot_id ? 'Heure actuelle' : 'Reste '.$money((int) $slot['remaining']) }}</span></label>@empty<p class="notice">Aucun créneau à venir ce jour-là.</p>@endforelse
                    </fieldset>
                    @if($rescheduleSlots)<button class="button full">Enregistrer la nouvelle heure</button>@endif
                </form>
                </section>
            </div>
        </details>
        @endif
    </div>
    <div class="order-side">
        <section class="panel order-actions"><p class="eyebrow">RETRAIT AU RESTAURANT</p>@include('restaurant.pickup-actions')
            <p class="order-customer"><strong>{{ $order->customer_name }}</strong>@if($order->phone)<a href="tel:{{ preg_replace('/[^+0-9]/', '', $order->phone) }}">{{ $order->phone }}</a>@endif @if($order->customer_email)<a href="mailto:{{ $order->customer_email }}">{{ $order->customer_email }}</a>@endif</p>
            @include('restaurant.order-steps')
            @php($moves = array_values(array_diff(\App\Models\Order::TRANSITIONS[$order->status] ?? [], ['cancelled'])))
            @php($steps = array_keys(\App\Models\Order::TRACKING))
            @php($next = $steps[(int) array_search($order->status, $steps, true) + 1] ?? null)
            @if($moves)<div class="status-actions">@foreach($moves as $move)<form method="post" action="{{ route('admin.orders.status', $order) }}">@csrf @method('PATCH')<input type="hidden" name="status" value="{{ $move }}"><input type="hidden" name="from_status" value="{{ $order->status }}"><button @class(['button', 'full', 'secondary' => $move !== $next])>{{ ['preparing' => ['ready' => 'Revenir à « Acceptée »'][$order->status] ?? 'Accepter la commande', 'ready' => $order->status === 'completed' ? 'Revenir à « Prête »' : 'Marquer comme prête', 'completed' => 'Terminer · retirée ✓'][$move] }}</button></form>@endforeach</div>@endif
            @php($printing = app(\App\Services\OrderPrintingService::class))
            @if($printing->configured() && $printing->settings()['printer'] !== null)
                <form method="post" action="{{ route('admin.orders.print-one', $order) }}">@csrf<input type="hidden" name="request" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="button secondary full">Imprimer le ticket</button></form>
                <a class="text-button" href="{{ route('admin.orders.ticket', $order) }}" target="_blank" rel="noopener">Voir le ticket</a>
            @else
                <a class="text-button" href="{{ route('admin.orders.ticket', $order) }}" target="_blank" rel="noopener">Imprimer ou voir le ticket</a>
            @endif
            @if(\App\Models\RestaurantSetting::query()->find(1)?->lao_ticket_button)
                <a class="button secondary full" href="{{ route('admin.orders.ticket-lao', [$order, 'print' => 1]) }}" target="_blank" rel="noopener" data-lao-ticket>Ticket en laotien · ພາສາລາວ</a>
            @endif
            @if(in_array($order->status, [...\App\Models\Order::ACTIVE, 'awaiting_payment'], true))<details class="danger-zone"><summary>Annuler la commande</summary><p class="muted">Le montant du créneau sera libéré. La commande reste dans l’historique.@if($payment['online_paid'] > 0) <strong>Le client sera remboursé de {{ $money($payment['online_paid']) }} sur sa carte.</strong>@endif Une commande annulée ne peut pas être rétablie.</p><form method="post" action="{{ route('admin.orders.status', $order) }}">@csrf @method('PATCH')<input type="hidden" name="status" value="cancelled"><input type="hidden" name="from_status" value="{{ $order->status }}"><button class="button secondary full danger">Confirmer l’annulation</button></form></details>@endif
        </section>
        @if($order->payments->isNotEmpty())
        <section class="panel"><h3>Paiement en ligne</h3><ul class="payment-list">@foreach($order->payments->sortByDesc('id') as $attempt)<li><strong>{{ $attempt->checkout_reference }}</strong> · {{ $money($attempt->amount) }} · {{ \App\Models\Payment::STATUSES[$attempt->status] ?? $attempt->status }}{{ $attempt->mode === 'test' ? ' (test)' : '' }}@if($attempt->transaction_code)<br><small>Transaction {{ $attempt->transaction_code }}</small>@endif
            @foreach($attempt->refunds as $refund)<br><small>Remboursement {{ $money($refund->amount) }} · {{ \App\Models\PaymentRefund::STATUSES[$refund->status] }} · {{ $refund->reason }}</small>@endforeach
            @if($attempt->sumup_checkout_id)<form method="post" action="{{ route('admin.payments.recheck', $attempt) }}">@csrf<button class="text-button">Re-vérifier le statut</button></form>@endif</li>@endforeach</ul></section>
        @endif
        <section class="panel"><h3>Suivi de la commande</h3><ol class="timeline">@foreach($histories as $history)<li><strong>{{ \App\Models\Order::HISTORY_LABELS[$history->to_status] ?? $history->to_status }}</strong><span>{{ \Carbon\CarbonImmutable::parse($history->created_at, 'UTC')->timezone('Europe/Paris')->format('d/m à H:i') }}</span></li>@endforeach</ol></section>
    </div>
</div>
@else
{{-- Checked every 3 seconds while the order is on its way: this part is refreshed in place when the restaurant changes it. --}}
{{-- A guest (no account) only gets this summary: no live tracking, no history. --}}
@php($guest = $order->isGuest())
<div data-live-region="order" @if($order->isFollowed() && !$guest) data-order-tracking="{{ route('orders.live') }}" data-signature="{{ \App\Models\Order::liveSignature((int) auth()->id()) }}" @endif>
@include('restaurant.customer-message')
<div class="section-heading"><div><p class="eyebrow">{{ $order->number }}</p><h1>{{ $guest && $order->isActive() ? 'Merci, votre commande '.$order->label().' est enregistrée' : ($guest && $order->status === 'awaiting_payment' ? 'Commande '.$order->label().' · paiement en attente' : 'Commande '.$order->label()) }}</h1></div>@unless($guest && $order->isActive())<span @class(['badge', 'status-'.$order->status])>{{ \App\Models\Order::STATUSES[$order->status] }}</span>@endunless</div>
@if($order->status === 'awaiting_payment' && !$order->paid_at)
<div class="notice payment-pending" role="status"><p>Votre commande attend son paiement en ligne. Votre créneau reste réservé jusqu’à {{ app(\App\Services\PaymentService::class)->deadline($order)->timezone('Europe/Paris')->format('H:i') }} ; sans paiement, la commande sera annulée.</p><form method="post" action="{{ route('orders.pay', $order) }}">@csrf<button class="button">Payer maintenant · {{ $money($order->total) }}</button></form></div>
@endif
@unless($guest)
<section class="panel order-tracking">
    <p class="eyebrow">SUIVI EN DIRECT</p>
    @include('restaurant.order-steps')
    <p class="order-tracking-message" aria-live="polite">{{ \App\Models\Order::TRACKING[$order->status] ?? ($order->status === 'cancelled' ? 'Cette commande a été annulée. Contactez-nous pour toute question.' : 'Votre commande sera transmise au restaurant dès réception du paiement.') }}</p>
</section>
@endunless
<div class="checkout-grid order-summary-grid"><section class="panel"><h2>Votre sélection</h2>@foreach($order->items as $item)<div @class(['cart-row', 'promo-row' => $item->item_type === 'promotion'])><div><h3>{{ $item->item_type === 'promotion' ? $item->name : $item->quantity.' × '.$item->name }}</h3>@if($item->pricing_snapshot['promotion'] ?? null)<span class="badge promo">{{ $item->pricing_snapshot['promotion'] }} · au lieu de {{ $money($item->pricing_snapshot['original_price']) }}</span>@endif @if($item->item_type !== 'product')<p>@foreach($item->composition as $part){{ $part['quantity'] }} × {{ $part['name'] }}@if(($part['supplement'] ?? 0) > 0) (+{{ number_format($part['supplement'] / 100, 2, ',', ' ') }} €)@endif{{ !$loop->last ? ' · ' : '' }}@endforeach</p>@endif</div><strong>{{ $money($item->quantity * $item->unit_price) }}</strong></div>@endforeach<div class="total-row"><span>Total</span><strong>{{ $money($order->total) }}</strong></div><p class="payment-note">{{ $paymentNote }}</p>@if(!$admin && !$guest && in_array($order->status, ['completed', 'cancelled', 'ready'], true))<form class="mt-6" method="post" action="{{ route('orders.reorder', $order) }}">@csrf<button class="button secondary">↻ Recommander ces articles</button><p class="muted">Ils sont ajoutés à votre panier aux prix du jour ; vous choisissez ensuite un nouveau créneau.</p></form>@endif
</section>
<section class="panel"><p class="eyebrow">RETRAIT AU RESTAURANT</p>@include('restaurant.pickup-actions')<p>{{ $order->customer_name }}@if($order->phone)<br><a href="tel:{{ preg_replace('/[^+0-9]/', '', $order->phone) }}">{{ $order->phone }}</a>@endif</p>
@if($guest)<p class="muted">Présentez-vous au restaurant à l’heure de retrait en donnant votre nom ou le numéro de commande. Sans compte, la commande ne peut pas être suivie en ligne : <a href="{{ route('register') }}">créez un compte</a> pour suivre vos prochaines commandes.</p>@else<h3 class="mt-6">Historique</h3><ol class="timeline">@foreach($histories as $history)<li><strong>{{ \App\Models\Order::HISTORY_LABELS[$history->to_status] ?? $history->to_status }}</strong><span>{{ \Carbon\CarbonImmutable::parse($history->created_at, 'UTC')->timezone('Europe/Paris')->format('d/m à H:i') }}</span></li>@endforeach</ol><a href="{{ route('orders.index') }}">← Toutes les commandes</a>@endif</section></div>
</div>
@endif
</x-restaurant-layout>
