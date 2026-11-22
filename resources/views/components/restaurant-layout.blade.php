@props(['title' => 'Sithinem', 'admin' => false, 'description' => 'Votre cuisine préférée à emporter. Choisissez vos plats et réservez votre heure de retrait chez Sithinem.'])
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#263f32">
    <meta name="description" content="{{ $description }}">
    <title>{{ $title }} · Sithinem</title>
    @unless($admin)
    {{-- Link previews (Facebook, Instagram, WhatsApp, SMS…): the image must be an absolute URL. --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Sithinem">
    <meta property="og:locale" content="fr_FR">
    <meta property="og:title" content="{{ $title }} · Sithinem">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ url('/images/og-sithinem.png') }}">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Sithinem, traiteur asiatique : commandez en ligne, retirez vos plats à l’heure choisie.">
    <meta name="twitter:card" content="summary_large_image">
    @endunless
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-title" content="Sithinem">
    <link rel="manifest" href="/manifest.webmanifest">
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body @class(['restaurant', 'admin-body' => $admin])>
<a class="skip-link" href="#content">Aller au contenu</a>
@if($admin)
{{-- Back office: its own header, without the customer banner, navigation or footer. --}}
@php
$adminLinks = [
    ['route' => 'admin.orders', 'label' => 'Commandes', 'active' => ['admin.dashboard', 'admin.orders', 'admin.orders.show', 'admin.orders.ticket*'], 'icon' => 'M5 4h14v16H5zM8 8h8M8 12h8M8 16h5'],
    ['route' => 'admin.card', 'label' => 'Carte', 'active' => ['admin.card', 'admin.catalog*', 'admin.categories*'], 'icon' => 'M4 5h16v14H4zM8 5v14M11 9h6M11 13h6'],
    ['route' => 'admin.menu-rules', 'label' => 'Formules', 'active' => ['admin.menu-rules*'], 'icon' => 'M4 6h16M4 12h16M4 18h10M18 16v4M16 18h4'],
    ['route' => 'admin.archives', 'label' => 'Archives', 'active' => ['admin.archives*'], 'icon' => 'M3 4h18v4H3zM5 8v12h14V8M10 12h4'],
    ['route' => 'admin.slots', 'label' => 'Créneaux & capacité', 'active' => ['admin.slots*'], 'icon' => 'M12 7v5l3 2M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z'],
    ['route' => 'admin.calendar', 'label' => 'Calendrier', 'active' => ['admin.calendar'], 'icon' => 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4'],
    ['route' => 'admin.statistics', 'label' => 'Statistiques', 'active' => ['admin.statistics'], 'icon' => 'M5 20V11M10 20V5M15 20v-8M20 20v-4'],
    ['route' => 'admin.payments', 'label' => 'Encaissement', 'active' => ['admin.payments*'], 'icon' => 'M3 6h18v12H3zM3 10h18M7 15h4'],
    ['route' => 'admin.security', 'label' => 'Sécurité', 'active' => ['admin.security*'], 'icon' => 'M12 3l7 3v5c0 4.5-3 8.5-7 10c-4-1.5-7-5.5-7-10V6zM9 12l2 2l4-4'],
    ['route' => 'admin.contact', 'label' => 'Contact', 'active' => ['admin.contact*'], 'icon' => 'M6 3h3l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v3a2 2 0 0 1-2 2A16 16 0 0 1 4 5a2 2 0 0 1 2-2z'],
];
@endphp
{{-- Left sidebar on computers, compact top bar on tablets and phones. --}}
<aside class="admin-header">
    <a href="{{ route('admin.orders') }}" class="admin-brand"><img src="{{ asset('images/sithinem-logo.png') }}" alt="" width="48" height="48"><span><strong>Sithinem</strong><small>Administration</small></span></a>
    <form class="admin-search-trigger" method="get" action="{{ route('admin.search') }}" role="search" data-admin-search-trigger><label class="sr-only" for="admin-search-q">Rechercher une commande</label><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="admin-search-q" type="search" name="q" placeholder="Rechercher…" autocomplete="off"><kbd aria-hidden="true">Ctrl K</kbd></form>
    <nav class="admin-nav" aria-label="Administration">
        @foreach($adminLinks as $link)
            <a href="{{ route($link['route']) }}" @class(['active' => request()->routeIs(...$link['active'])]) @if(request()->routeIs(...$link['active'])) aria-current="page" @endif><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $link['icon'] }}"/></svg>{{ $link['label'] }}</a>
        @endforeach
    </nav>
    <div class="admin-actions">
        <a @class(['button', 'small', 'admin-new-order', 'active' => request()->routeIs('admin.orders.create')]) href="{{ route('admin.orders.create') }}">+ Nouvelle commande</a>
        <a class="admin-site-link" href="{{ route('home') }}">Voir le site</a>
        <form method="post" action="{{ route('logout') }}">@csrf<button class="button secondary small" data-test="admin-logout">Se déconnecter</button></form>
    </div>
</aside>
<dialog class="admin-search" data-admin-search data-url="{{ route('admin.search') }}" aria-label="Rechercher une commande">
    <form method="dialog" class="admin-search-box" role="search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" placeholder="N° de commande, nom, téléphone…" autocomplete="off" aria-label="Numéro, nom ou téléphone" aria-controls="admin-search-results" data-admin-search-input><kbd>Échap</kbd></form>
    <ul id="admin-search-results" class="search-results" role="listbox" aria-label="Résultats" data-admin-search-results></ul>
    <p class="admin-search-help" data-admin-search-help>« 12 » : les commandes N°12 des derniers jours · « 12-221126 » : la N°12 du 22/11/2026 · « 221126 » : toute la journée · un nom ou un téléphone.</p>
</dialog>
@else
@php($onlinePayment = app(\App\Services\PaymentService::class)->onlineAvailable())
<div class="announcement"><span class="announcement-long">CUISINÉ AVEC CŒUR · À EMPORTER UNIQUEMENT · {{ $onlinePayment ? 'PAIEMENT EN LIGNE OU AU RETRAIT' : 'PAIEMENT AU RETRAIT' }}</span><span class="announcement-short" aria-hidden="true">À EMPORTER · {{ $onlinePayment ? 'PAIEMENT EN LIGNE OU AU RETRAIT' : 'PAIEMENT AU RETRAIT' }}</span></div>
<header class="site-header" data-site-header>
    <a href="{{ route('home') }}" class="brand" aria-label="Sithinem, accueil"><img class="brand-logo" src="{{ asset('images/sithinem-logo.png') }}" alt="Sithinem Traiteur" width="96" height="96"></a>
    <nav class="main-nav" id="main-nav" aria-label="Navigation principale">
        <a href="{{ route('home') }}" @class(['active' => request()->routeIs('home')])>Accueil</a>
        <a href="{{ route('menu') }}" @class(['active' => request()->routeIs('menu')])>La carte</a>
        @if(request()->routeIs('offers') || app(\App\Services\PromotionService::class)->hasCurrentOffers())<a href="{{ route('offers') }}" @class(['active' => request()->routeIs('offers')])>Les offres</a>@endif
        <a href="{{ route('contact') }}" @class(['active' => request()->routeIs('contact')])>Contact</a>
        @auth
            <a href="{{ route('orders.index') }}">Mes commandes</a>
            <a href="{{ route('account') }}">Mon compte</a>
            @if(auth()->user()->role === 'admin')<a href="{{ route('admin.dashboard') }}">Administration</a>@endif
        @else
            <a href="{{ route('login') }}">Connexion</a>
        @endauth
    </nav>
    {{-- Phones: the navigation opens from this button (shown only once the script is ready). --}}
    <button type="button" class="nav-toggle" data-nav-toggle aria-expanded="false" aria-controls="main-nav" hidden><span class="nav-toggle-icon" aria-hidden="true"></span><span data-nav-toggle-label>Menu</span></button>
    @php($cartCount = array_sum(session('cart', [])))
    <a @class(['button', 'cart-link', 'has-items' => $cartCount > 0]) href="{{ route('cart') }}" aria-label="Mon panier, {{ $cartCount }} article(s)">Mon panier <span aria-hidden="true">{{ $cartCount }}</span></a>
</header>
@endif
<main id="content" @class(['page-shell', 'admin-shell' => $admin])>
    @if(config('restaurant.demo'))<p class="muted">Carte de démonstration · Produits et tarifs d’exemple.</p>@endif
    @if(session('success'))@if($admin)<div class="toast" role="status" data-toast><span>{{ session('success') }}</span><button type="button" aria-label="Fermer le message" data-toast-close>×</button></div>@else<div class="notice success" role="status">{{ session('success') }}</div>@endif @endif
    @if(session('error'))<div class="notice error" role="alert">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="notice error" role="alert"><strong>Vérifiez ces informations :</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(!$admin && request()->routeIs('home', 'menu', 'menus.*', 'offers', 'cart', 'checkout'))@include('restaurant.menu-proposal')@endif
    {{ $slot }}
</main>
@unless($admin)<aside class="cart-drawer" aria-label="Votre panier" data-cart-drawer data-url="{{ route('cart.update') }}" hidden><div class="cart-drawer-panel" tabindex="-1" data-cart-drawer-content></div></aside>@endunless
@if(!$admin && !request()->routeIs('cart', 'checkout', 'menus.show', 'menus.builder'))
{{-- Phones: the cart stays one tap away, with its subtotal, as soon as it holds something (shown by app.js after an add). --}}
<a class="mobile-cart" href="{{ route('cart') }}" data-mobile-cart @if(($cartCount ?? 0) === 0) hidden @endif>
<span class="mobile-cart-count" aria-hidden="true">{{ $cartCount }}</span>
<span>Voir mon panier</span>
<strong class="mobile-cart-total" data-mobile-cart-total>@if(($cartCount ?? 0) > 0){{ number_format(app(\App\Services\CatalogService::class)->summary(session('cart', []))['total'] / 100, 2, ',', ' ') }} €@endif</strong>
</a>
@endif
@if($admin)
<footer class="admin-footer"><span>Sithinem · Administration</span><a href="{{ route('home') }}">Voir le site</a></footer>
@else
<footer class="site-footer">
    <div class="footer-intro"><a class="footer-brand" href="{{ route('home') }}"><img src="{{ asset('images/sithinem-logo.png') }}" alt="Sithinem Traiteur" width="72" height="72" loading="lazy"></a><p>Les saveurs d’Asie, cuisinées avec cœur et à emporter.</p></div>
    <nav class="footer-links" aria-label="Découvrir"><strong>Découvrir</strong><a href="{{ route('menu') }}">La carte</a><a href="{{ route('menus.index') }}">Nos menus</a>@if(app(\App\Services\PromotionService::class)->hasCurrentOffers())<a href="{{ route('offers') }}">Les offres</a>@endif<a href="{{ route('allergens') }}">Allergènes</a><a href="{{ route('contact') }}">Contact</a></nav>
    <div class="footer-links"><strong>Votre retrait</strong><span>Retrait sur rendez-vous</span><span>{{ ($onlinePayment ?? false) ? 'Paiement en ligne ou sur place' : 'Paiement sur place lors du retrait' }}</span></div>
    <nav class="footer-links" aria-label="Informations légales"><strong>Informations</strong><a href="{{ route('legal-notice') }}">Mentions légales</a><a href="{{ route('privacy') }}">Confidentialité / RGPD</a><a href="{{ route('sales-terms') }}">CGV</a><a href="{{ route('terms') }}">CGU</a><a href="{{ route('cookies') }}">Gérer les cookies</a></nav>
    <div class="footer-copy"><p>© {{ date('Y') }} Sithinem · Traiteur asiatique</p><img class="halal-logo" src="{{ asset('images/halal.svg') }}" alt="Halal" width="56" height="56" loading="lazy"></div>
</footer>
@endif
@include('restaurant.cookie-banner')
</body>
</html>
