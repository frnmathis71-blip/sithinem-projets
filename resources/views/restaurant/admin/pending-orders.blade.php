{{-- Orders not accepted yet ("Reçue"): kept apart from the accepted ones, beside the board, oldest pickup first. --}}
@php($pending = $orders->where('status', 'received'))
<h2 id="pending-heading">À accepter @if($pending->isNotEmpty())<span class="badge status-received">{{ $pending->count() }}</span>@endif</h2>
@forelse($pending as $order)
@include('restaurant.admin.order-card')
@empty<p class="muted">Aucune commande en attente d’acceptation.</p>@endforelse
