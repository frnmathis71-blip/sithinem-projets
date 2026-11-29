<x-restaurant-layout title="Créneaux & capacité" :admin="true">
@php($day = \Carbon\CarbonImmutable::parse($date))
@php($euros = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
@php($totalUsed = collect($slots)->sum('used'))
@php($totalCapacity = collect($slots)->sum('capacity'))
@php($totalOrders = collect($slots)->sum('count'))
@php($openSlots = collect($slots)->filter(fn ($slot) => !$slot['manually_closed'] && $slot['status'] !== 'Fermé' && $slot['remaining'] > 0)->count())
<div class="section-heading"><div><p class="eyebrow">CHARGE DE PRÉPARATION</p><h1>Créneaux & capacité</h1></div><a href="{{ route('admin.calendar') }}">Calendrier d’ouverture →</a></div>

<section class="panel day-bar" aria-label="Journée affichée">
<div class="day-bar-title"><p class="admin-date">{{ $day->locale('fr')->translatedFormat('l j F Y') }}</p>
<span @class(['status-pill', 'ok' => $hours['open'], 'off' => !$hours['open']])>{{ $hours['open'] ? 'Service de '.$hours['start'].' à '.$hours['end'] : 'Restaurant fermé' }}</span>@if($hours['reason'])<span class="muted">{{ $hours['reason'] }}</span>@endif</div>
<nav class="segmented day-links" aria-label="Changer de journée"><a href="{{ route('admin.slots', ['date' => $day->subDay()->format('Y-m-d')]) }}">← Veille</a><a href="{{ route('admin.slots') }}" @class(['active' => $day->isToday()])>Aujourd’hui</a><a href="{{ route('admin.slots', ['date' => $day->addDay()->format('Y-m-d')]) }}">Lendemain →</a></nav>
@if($serviceSlots > 0)
<form method="post" action="{{ route('admin.slots.service') }}" class="service-switch" data-confirm="{{ $serviceClosed ? 'Rouvrir le service ? Les '.$serviceSlots.' créneau(x) restant(s) seront de nouveau proposés aux clients, y compris ceux fermés un par un.' : 'Fermer le service ? Les '.$serviceSlots.' créneau(x) restant(s) de cette journée ne seront plus proposés aux clients. Les commandes déjà passées sont conservées.'.($openOrders->isNotEmpty() ? ' Attention : '.$openOrders->count().' commande(s) sont encore en cours (reçues, acceptées ou prêtes).' : '') }}">@csrf @method('PATCH')
<input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="closed" value="{{ $serviceClosed ? 0 : 1 }}">
<button @class(['button', 'small', 'secondary danger' => ! $serviceClosed])>{{ $serviceClosed ? 'Rouvrir le service' : 'Fermer le service' }}</button>
</form>
@endif
@error('date')<p class="notice error">{{ $message }}</p>@enderror
@php($serviceOver = $serviceClosed || $serviceSlots === 0)
@if($serviceOver && $openOrders->isNotEmpty())
{{-- End of service: orders never collected or never completed stay as they are, the admin decides (cancel or complete). --}}
<div class="notice error open-orders" role="alert"><strong>{{ $openOrders->count() }} commande{{ $openOrders->count() > 1 ? 's' : '' }} encore en cours pour ce service</strong>
<p>Le service est {{ $serviceClosed ? 'fermé' : 'terminé' }}, mais ces commandes ne sont pas terminées. Ouvrez-les pour les terminer si elles ont été retirées, ou les annuler.</p>
<ul>@foreach($openOrders as $openOrder)<li><a href="{{ route('admin.orders.show', $openOrder) }}">{{ $openOrder->label() }} · {{ $openOrder->customer_name }}</a> · retrait {{ substr($openOrder->slot->starts_at, 0, 5) }} · {{ \App\Models\Order::STATUSES[$openOrder->status] }}</li>@endforeach</ul></div>
@endif
<form method="get" class="day-picker"><label><span class="sr-only">Date du service</span><input type="date" name="date" required value="{{ $date }}" onchange="this.form.requestSubmit()"></label><button class="button secondary small">Afficher</button></form>
</section>

@if(count($slots))
<div class="kpi-row">
<div class="kpi"><span>Montant réservé</span><strong>{{ $euros($totalUsed) }}</strong><small>sur {{ $euros($totalCapacity) }} de capacité</small></div>
<div class="kpi"><span>Commandes</span><strong>{{ $totalOrders }}</strong><small>sur {{ count($slots) }} créneaux</small></div>
<div class="kpi"><span>Créneaux disponibles</span><strong>{{ $openSlots }}</strong><small>{{ count($slots) - $openSlots }} complet(s) ou fermé(s)</small></div>
</div>
@endif

@unless($hours['open'])<p class="notice">Le restaurant est fermé ce jour-là : aucun client ne peut réserver ces créneaux. Pour ouvrir exceptionnellement, passez par le <a href="{{ route('admin.calendar') }}">calendrier d’ouverture</a>.</p>@endunless

<div class="slots-admin-grid">
@forelse($slots as $slot)
@php($load = $slot['capacity'] > 0 ? $slot['used'] / $slot['capacity'] : ($slot['used'] > 0 ? 1 : 0))
<article @class(['panel', 'slot-card', 'closed' => $slot['manually_closed'] || $slot['status'] === 'Fermé', 'has-orders' => $slot['count'] > 0])>
<header class="slot-card-head"><h2>{{ $slot['start'] }}</h2><span @class(['badge', 'danger' => $slot['remaining'] === 0 || $slot['manually_closed']])>{{ $slot['status'] }}</span></header>
<p class="capacity-count"><strong>{{ $euros($slot['used']) }}</strong> / {{ $euros($slot['capacity']) }}</p>
<progress @class(['high' => $load >= 0.8 && $load < 1, 'full' => $load >= 1]) value="{{ min($slot['used'], $slot['capacity']) }}" max="{{ max(1, $slot['capacity']) }}" aria-label="Charge du créneau {{ $slot['start'] }}"></progress>
<p class="slot-meta"><span>{{ $euros($slot['remaining']) }} disponibles</span>@if($slot['count'] > 0)<a href="{{ route('admin.orders', ['slot' => $slot['id'], 'date' => $date, 'view' => 'all']) }}">{{ $slot['count'] }} commande{{ $slot['count'] > 1 ? 's' : '' }} →</a>@else<span>Aucune commande</span>@endif</p>
@if($slot['used'] > $slot['capacity'])<p class="notice error">Dépassement de {{ $euros($slot['used'] - $slot['capacity']) }}. Les commandes existantes sont conservées ; aucune nouvelle commande ne sera acceptée.</p>@endif
@if($slot['count'] > 0 && $slot['status'] === 'Fermé')<p class="notice error">Des commandes existent sur ce créneau fermé. Contactez les clients si nécessaire.</p>@endif
<details class="slot-edit" @if($slot['capacity_override'] !== null || $slot['manually_closed']) data-customised @endif><summary>Régler ce créneau @if($slot['capacity_override'] !== null)<span class="badge">Personnalisé</span>@endif</summary>
<form class="slot-form" method="post" action="{{ route('admin.slots.update', $slot['id']) }}">@csrf @method('PATCH')
<label>Capacité de ce créneau<span class="with-unit" data-unit="€"><input type="number" name="amount_capacity_override" min="0" max="200000" step="0.01" value="{{ $slot['capacity_override'] === null ? '' : number_format($slot['capacity_override'] / 100, 2, '.', '') }}" placeholder="{{ number_format($settings->default_amount_capacity / 100, 2, ',', ' ') }} (par défaut)"></span></label>
<p class="muted small-hint">Laissez vide pour reprendre la capacité par défaut.</p>
<input type="hidden" name="manually_closed" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="manually_closed" value="1" @checked($slot['manually_closed'])><span><strong>Fermer ce créneau</strong></span></label>
<button class="button secondary full">Enregistrer</button></form>
</details>
</article>
@empty<div class="empty-state"><x-empty-art kind="calendar"/><h2>Pas de service ce jour-là</h2><p>Ouvrez exceptionnellement cette date dans le <a href="{{ route('admin.calendar') }}">calendrier</a> pour proposer des créneaux.</p></div>@endforelse
</div>

<div class="checkout-grid slots-settings">
<form class="panel" method="post" action="{{ route('admin.settings') }}">@csrf @method('PATCH')
<h2>Montant maximal par créneau</h2>
<p>Le montant total de commandes que la cuisine peut préparer en 20 minutes. Par exemple, 200 € permettent 20 commandes à 5 € ou 2 commandes à 100 €.</p>
<label>Capacité par défaut (par tranche de 20 minutes)<span class="with-unit" data-unit="€"><input type="number" name="default_amount_capacity" min="0" max="200000" step="0.01" required value="{{ old('default_amount_capacity', number_format($settings->default_amount_capacity / 100, 2, '.', '')) }}"></span></label>
<p class="muted">0 € bloque les nouvelles commandes. Ce plafond s’applique aux créneaux sans réglage personnalisé.</p>
<h2>Impression des tickets</h2>
<label>Imprimer automatiquement chaque ticket<span class="with-unit" data-unit="min"><input type="number" name="print_lead_minutes" min="0" max="240" step="1" required value="{{ old('print_lead_minutes', $settings->print_lead_minutes) }}"></span></label>
<p class="muted">Minutes avant l’heure de retrait. Une commande passée plus tard est imprimée dès son arrivée ; 0 imprime à l’heure du retrait.</p>
@error('print_lead_minutes')<p class="notice error">{{ $message }}</p>@enderror
<input type="hidden" name="lao_ticket_button" value="0">
<label class="checkbox-label"><input type="checkbox" name="lao_ticket_button" value="1" @checked(old('lao_ticket_button', $settings->lao_ticket_button))> Afficher le bouton « Ticket en laotien » dans le détail des commandes</label>
<p class="muted">Imprime le ticket avec le nom des plats en laotien (champ « Nom en laotien » de chaque plat, menu ou offre ; nom français à défaut).</p>
<button class="button">Enregistrer les réglages</button></form>
<section class="panel"><h2>Bon à savoir</h2><ul class="hint-list">
<li>Les commandes annulées libèrent leur montant.</li>
<li>Les commandes terminées restent comptabilisées dans la charge du créneau.</li>
<li>Baisser le plafond ne supprime aucune commande déjà acceptée.</li>
<li>Un créneau fermé manuellement n’est plus proposé aux clients, même s’il reste de la place.</li>
</ul></section>
</div>
</x-restaurant-layout>
