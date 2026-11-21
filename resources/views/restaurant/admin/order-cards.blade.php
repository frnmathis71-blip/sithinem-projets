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
@forelse($orders as $order)
<a class="panel rush-order {{ $order->status }}" style="--order-accent: {{ $order->accent() }}" data-order="{{ $order->id }}" href="{{ route('admin.orders.show', $order) }}">
<div class="rush-order-top"><strong class="pickup-clock">{{ substr($order->slot->starts_at, 0, 5) }}</strong><span class="rush-order-badges"><span @class(['badge', 'status-'.$order->status])>{{ \App\Models\Order::STATUSES[$order->status] }}</span>@if($order->paid_at)<span class="badge paid">{{ $order->payment_method === 'online' ? 'Payée en ligne' : 'Encaissée' }}</span>@endif</span></div>
<h2><span class="order-number">{{ $order->label() }}</span> {{ $order->customer_name }}</h2>
<span class="order-source">{{ ['phone' => 'Téléphone', 'counter' => 'Comptoir'][$order->source] ?? 'Site internet' }}</span>
@include('restaurant.customer-message')
<ul class="rush-items">
@foreach($order->items as $item)
    {{-- Kitchen board: the dishes only; a promotion is a price, not something to cook. --}}
    @continue($item->item_type === 'promotion')
    <li>
        <b>{{ $item->quantity }} ×</b> {{ $item->name }}
        @if($item->item_type !== 'product' && $item->composition)
            <ul>
                @foreach($item->composition as $part)
                    <li>{{ $part['quantity'] }} × {{ $part['name'] }}</li>
                @endforeach
            </ul>
        @endif
    </li>
@endforeach
</ul>
<div class="total-row"><strong>{{ number_format($order->total / 100, 2, ',', ' ') }} €</strong><span>Voir le détail</span></div>
</a>
@empty<div class="panel board-empty"><h2>{{ $scope === 'active' ? 'Tout est à jour' : 'Aucune commande' }}</h2><p>{{ $scope === 'active' ? 'Aucune commande en cours pour cette journée.' : 'Aucune commande dans cette vue pour cette journée.' }}</p></div>@endforelse
