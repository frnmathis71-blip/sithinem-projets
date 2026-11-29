@php($total = number_format($order->total / 100, 2, ',', ' ').' €')
@if($order->status === 'ready')
{{-- Ready orders only wait to be collected: shown small, with the number, the name, the price and a button to complete them. --}}
<article class="panel rush-order rush-order-compact ready" style="--order-accent: {{ $order->accent() }}" data-order="{{ $order->id }}">
<span class="order-number">{{ $order->label() }}</span><a class="rush-order-link rush-order-name" href="{{ route('admin.orders.show', $order) }}">{{ $order->customer_name }}</a><span class="rush-order-price">{{ $total }}</span>
<form method="post" action="{{ route('admin.orders.status', $order) }}" data-quick-status>@csrf @method('PATCH')<input type="hidden" name="status" value="completed"><input type="hidden" name="from_status" value="{{ $order->status }}"><button class="button small secondary">Terminée</button></form>
</article>
@else
<article class="panel rush-order {{ $order->status }}" style="--order-accent: {{ $order->accent() }}" data-order="{{ $order->id }}">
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
<div class="total-row"><strong>{{ $total }}</strong><span class="rush-order-actions">
@if($order->status === 'preparing')
<form method="post" action="{{ route('admin.orders.status', $order) }}" data-quick-status>@csrf @method('PATCH')<input type="hidden" name="status" value="ready"><input type="hidden" name="from_status" value="{{ $order->status }}"><button class="button small">Prête</button></form>
@endif
{{-- Stretched over the whole card (CSS), so a click anywhere but on "Prête" still opens the order. --}}
<a class="rush-order-link" href="{{ route('admin.orders.show', $order) }}">Voir le détail<span class="sr-only"> de la commande {{ $order->label() }}</span></a>
</span></div>
</article>
@endif
