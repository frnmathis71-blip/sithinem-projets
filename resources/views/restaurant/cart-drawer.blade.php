{{-- Content of the side panel opened after adding to the cart from the menu card. --}}
@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
<div class="cart-drawer-head"><p class="cart-drawer-added" role="status"><span aria-hidden="true">✓</span> Ajouté à votre panier</p><button type="button" class="cart-drawer-close" data-cart-drawer-close aria-label="Fermer le panier">×</button></div>
<ul class="cart-drawer-lines">
@foreach($summary['lines'] as $line)
<li @class(['just-added' => $line['key'] === $added])><span class="cart-drawer-qty">{{ $line['quantity'] }} ×</span><span class="cart-drawer-name">{{ $line['name'] }}</span><strong>{{ $money($line['price'] * $line['quantity']) }}</strong></li>
@endforeach
</ul>
@include('restaurant.menu-proposal')
<div class="cart-drawer-foot">
<p class="cart-drawer-total"><span>Sous-total</span><strong>{{ $money($summary['total']) }}</strong></p>
<p class="muted">Les offres en cours et le créneau de retrait se choisissent dans le panier.</p>
<a class="button full" href="{{ route('cart') }}">Voir mon panier et commander</a>
<button type="button" class="text-button cart-drawer-continue" data-cart-drawer-close>Continuer mes achats</button>
</div>
