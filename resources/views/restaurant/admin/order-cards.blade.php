{{-- Accepted orders (and the rest) by pickup time; orders still to accept are in pending-orders, beside the board. --}}
{{-- Today's next pickup, in large: which orders leave next and in how long (counted down by app.js). --}}
@php($now = now('Europe/Paris'))
@php($nextGroup = ($scope ?? '') === 'active' && ($date ?? null) === $now->format('Y-m-d') ? $orders->whereIn('status', \App\Models\Order::ACTIVE)->groupBy(fn ($order) => substr($order->slot->starts_at, 0, 5))->sortKeys()->first(fn ($group, $start) => $start >= $now->copy()->subMinutes(20)->format('H:i')) : null)
@if($nextGroup)
@php($start = substr($nextGroup->first()->slot->starts_at, 0, 5))
@php($pickup = \Carbon\CarbonImmutable::parse($date.' '.$start, 'Europe/Paris'))
@php($minutes = (int) round($now->diffInMinutes($pickup, false)))
<section class="next-pickup" aria-label="Prochain retrait" data-next-pickup="{{ $pickup->toIso8601String() }}">
<div class="next-pickup-time"><span>Prochain retrait</span><strong>{{ $start }}</strong><em data-countdown>{{ $minutes > 0 ? 'dans '.$minutes.' min' : ($minutes === 0 ? 'maintenant' : 'depuis '.abs($minutes).' min') }}</em></div>
<ul class="next-pickup-orders">@foreach($nextGroup as $order)<li><a href="{{ route('admin.orders.show', $order) }}"><strong>{{ $order->label() }}</strong> {{ $order->customer_name }}<span @class(['badge', 'status-'.$order->status])>{{ \App\Models\Order::STATUSES[$order->status] }}</span></a></li>@endforeach</ul>
</section>
@endif
@forelse($orders->where('status', '!=', 'received') as $order)
@include('restaurant.admin.order-card')
@empty<div class="panel board-empty">@if($orders->contains('status', 'received'))<h2>Aucune commande acceptée</h2><p>Les commandes à accepter attendent dans la colonne de droite.</p>@else<h2>{{ $scope === 'active' ? 'Tout est à jour' : 'Aucune commande' }}</h2><p>{{ $scope === 'active' ? 'Aucune commande en cours pour cette journée.' : 'Aucune commande dans cette vue pour cette journée.' }}</p>@endif</div>@endforelse
