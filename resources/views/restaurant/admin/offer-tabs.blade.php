{{-- The two kinds of offers share one entry point: a grouped offer (several dishes at a fixed price) or a promotional offer. --}}
<nav class="offer-tabs" aria-label="Type d’offre">
    <a href="{{ route('admin.catalog.create', 'offer') }}" @class(['active' => $active === 'grouped']) @if($active === 'grouped') aria-current="page" @endif><strong>Offre groupée</strong><span>Plusieurs articles à un prix fixe</span></a>
    <a href="{{ route('admin.promotions.create') }}" @class(['active' => $active === 'promotion']) @if($active === 'promotion') aria-current="page" @endif><strong>Offre promotionnelle</strong><span>Prix barré, article offert, remise sur la commande</span></a>
</nav>
