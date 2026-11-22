<x-restaurant-layout :title="$home ? 'Bienvenue à notre table' : (request()->routeIs('offers') ? 'Les offres' : 'La carte')">
@if($home)
@if($currentOrders->isNotEmpty())@include('restaurant.current-order')@endif
<div class="home-intro" data-home-intro>
    <section class="hero">
        <div class="hero-copy"><p class="eyebrow"><span class="little-dot"></span> VOTRE RENDEZ-VOUS GOURMAND</p><h1>Un voyage gourmand <em>aux saveurs de l’Asie.</em></h1><p>Commandez en ligne et choisissez librement votre jour et votre heure de retrait.</p><a class="button" href="#carte">Découvrir la carte</a></div>
        @include('restaurant.hero-carousel')
    </section>
</div>
@endif
<section id="carte" class="catalog-section">
    <div class="section-heading"><div><p class="eyebrow">À CHAQUE ENVIE, SA SAVEUR</p>@php($heading = $home ? 'h2' : 'h1')<{{ $heading }}>{{ request()->routeIs('offers') ? 'Nos offres du moment' : ($home ? 'Les favoris de notre table' : 'Qu’est-ce qui vous fait envie ?') }}</{{ $heading }}></div><span class="muted">À savourer chez vous. · <a href="{{ route('allergens') }}">Allergènes</a></span></div>
    @include('restaurant.catalog-navigation')
    @php($promotionService = app(\App\Services\PromotionService::class))
    @php($currentPromotions = $type === 'offer' ? $promotionService->all()->filter(fn ($promotion) => $promotion->current($promotionService->day())) : collect())
    @if($currentPromotions->isNotEmpty())
    {{-- Promotional offers apply by themselves in the cart: listed here so customers know about them. --}}
    <div class="promotion-cards">
        @foreach($currentPromotions as $promotion)
        <article class="promotion-card"><span class="promotion-value">{{ $promotion->valueLabel() === 'offert' ? 'Offert' : $promotion->valueLabel() }}</span><div><h3>{{ $promotion->name }}</h3><p>{{ $promotion->description ?: ucfirst($promotionService->summary($promotion)).'.' }}</p>@if($promotion->periodLabel())<span class="badge weekday">{{ $promotion->periodLabel() }}</span>@endif</div></article>
        @endforeach
        <p class="muted">Ces offres s’appliquent automatiquement dans votre panier sur les plats commandés à la carte.</p>
    </div>
    @endif
    @if(!$home && $type !== 'offer' && $items->isNotEmpty())
    @php($presentAllergens = $items->filter(fn ($item) => $item instanceof \App\Models\Product)->flatMap(fn ($item) => $item->allergenCodes() ?? [])->unique())
    @php($hasVeggie = $items->contains(fn ($item) => $item instanceof \App\Models\Product && $item->isVeggie()))
    @if($presentAllergens->isNotEmpty() || $hasVeggie)
    <div class="catalog-filters" data-catalog-filters role="group" aria-label="Filtrer les plats"><div class="catalog-filter-chips">
        @if($hasVeggie)<label class="filter-chip veggie"><input type="checkbox" value="veggie" data-filter-veggie> <img class="veggie-logo" src="{{ asset('images/veggie.svg') }}" alt=""> Végétarien</label>@endif
        @foreach(array_keys(\App\Models\Product::ALLERGENS) as $code)@if($presentAllergens->contains($code))<label class="filter-chip"><input type="checkbox" value="{{ $code }}" data-filter-allergen> Sans {{ mb_strtolower(\App\Models\Product::ALLERGENS[$code]) }}</label>@endif @endforeach
        <button type="button" class="text-button" data-filter-reset hidden>Tout afficher</button></div>
        <p class="muted catalog-filter-status" aria-live="polite" data-filter-status></p>
    </div>
    @endif
    @endif
    <div class="product-grid">
    @php($promotions = app(\App\Services\PromotionService::class))
    @forelse($items as $item)
        @php($kind = $item instanceof \App\Models\Offer ? 'offer' : ($item instanceof \App\Models\Menu ? 'menu' : 'product'))
        @php($variants = $kind === 'product' && $item->has_variants)
        @php($sale = $kind === 'product' ? $promotions->cardPrice($item) : null)
        @php($available = $variants ? $item->variants->contains(fn($variant) => $catalog->available($variant)) : $catalog->available($item))
        @php($allergenCodes = $kind === 'product' ? $item->allergenCodes() : null)
        <article class="product-card" @if($kind === 'product') data-catalog-card @endif data-filter-card @if($allergenCodes !== null) data-allergens="{{ implode(' ', $allergenCodes) }}" @endif @if($item instanceof \App\Models\Product && $item->isVeggie()) data-veggie @endif>
            @php($photo = $item->image ?: ($variants ? $item->variants->first(fn($v) => $v->available && $v->image)?->image : null))
            @if($photo)<img class="product-image" src="{{ Storage::disk('public')->url($photo) }}" alt="{{ $item->name }}" loading="lazy">@else<img class="product-image" src="{{ asset('images/product-placeholder.svg') }}" alt="Illustration — photo à venir" loading="lazy">@endif
            <div class="product-content"><span class="eyebrow">{{ ['product' => 'À LA CARTE', 'menu' => 'LE BON ACCORD', 'offer' => 'ÉDITION GOURMANDE'][$kind] }}</span><h3>{{ $item->name }}</h3>@if($sale && $sale['promotion'])<span class="badge promo">{{ $sale['promotion']->valueLabel() }} · {{ $sale['promotion']->name }}</span>@endif @if($kind === 'product')@foreach($promotions->badges($item) as $badge)<span class="badge promo">{{ $badge }}</span>@endforeach @endif@if($item->weekdayLabel())<span class="badge weekday">{{ $item->weekdayLabel() }}</span>@endif@php($veggie = $item instanceof \App\Models\Product && $item->isVeggie())@if($item->description && trim($item->description) !== trim($item->name))<p class="product-description" data-description>@if($veggie)<img class="veggie-logo" src="{{ asset('images/veggie.svg') }}" alt="Veggie" title="Plat veggie"> @endif{{ $item->description }}<button type="button" class="description-toggle" data-description-toggle aria-expanded="false" aria-label="Lire toute la description" hidden><span>plus</span></button></p>@elseif($veggie)<p class="product-description"><img class="veggie-logo" src="{{ asset('images/veggie.svg') }}" alt=""> Veggie</p>@endif
            @if($allergenCodes !== null)<p class="allergen-line">{{ $allergenCodes === [] ? 'Aucun des 14 allergènes majeurs' : 'Allergènes : '.collect($allergenCodes)->map(fn ($code) => mb_strtolower(\App\Models\Product::ALLERGENS[$code]))->join(', ') }}</p>@endif
            @if($kind !== 'product')<p class="composition">@foreach($catalog->composition($item) as $part){{ $part['quantity'] }} × {{ $part['name'] }}{{ !$loop->last ? ' · ' : '' }}@endforeach</p>@endif
            @if($kind === 'offer' && $item->ends_at)<small>Jusqu’au {{ $item->ends_at->timezone('Europe/Paris')->format('d/m/Y à H:i') }}</small>@endif
            @php($withSide = $kind === 'product' && !$variants && $item->requiresSide() && $available)
            <div @class(['product-bottom', 'has-choice' => $withSide])><strong>{{ $variants ? 'À partir de ' : '' }}@if($sale && $sale['promotion'])<s class="old-price">{{ number_format($sale['original'] / 100, 2, ',', ' ') }} €</s> <span class="sale-price">@endif{{ number_format(($sale['price'] ?? $item->price) / 100, 2, ',', ' ') }} €@if($sale && $sale['promotion'])</span>@endif</strong><form method="post" action="{{ route('cart.update') }}" @if($kind === 'product') data-product-add @endif>@csrf<input type="hidden" name="type" value="{{ $kind }}"><input type="hidden" name="id" value="{{ $item->id }}"><input type="hidden" name="quantity" value="1"><input type="hidden" name="mode" value="add"><button class="button small" @disabled(!$available) aria-label="Ajouter {{ $item->name }}{{ $withSide ? ' seul' : '' }} au panier">{{ $available ? ($withSide ? 'Ajouter seul' : 'Ajouter') : 'Indisponible' }}</button></form>@if($withSide)<a class="button small secondary" href="{{ route('menus.builder', ['product' => $item->id]) }}">Avec un accompagnement</a>@endif</div></div>
        </article>
    @empty
        @if($currentPromotions->isEmpty())
        <div class="empty-state"><x-empty-art/><h3>{{ $type === 'offer' ? 'De nouvelles offres se préparent' : 'La carte se prépare' }}</h3><p>{{ $type === 'offer' ? 'Découvrez nos plats et menus en attendant la prochaine occasion gourmande.' : 'Les plats seront bientôt disponibles. Revenez découvrir nos saveurs.' }}</p>@if($type === 'offer')<a class="button" href="{{ route('menu') }}">Voir la carte</a>@endif</div>
        @endif
    @endforelse
    </div>
    @if($home)<p><a class="button secondary" href="{{ route('menu') }}">Voir toute la carte</a></p>@endif
    {{-- Inside the section so an in-place category change brings the matching options along. --}}
    @if($type === 'product')
    <script type="application/json" data-catalog-options>@json(app(\App\Services\DynamicMenuService::class)->options())</script>
    @include('restaurant.variant-dialog')
    @endif
</section>
<section class="bottom-cta"><div><p class="eyebrow">VOTRE SOIRÉE, EN PLUS SIMPLE</p><h2>Vous choisissez.<br>Nous cuisinons.</h2></div><p>Réservez un créneau disponible. Votre commande vous attendra au restaurant.</p><a class="button light" href="{{ route('cart') }}">Préparer mon retrait</a></section>
</x-restaurant-layout>
