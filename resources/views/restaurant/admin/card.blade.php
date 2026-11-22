<x-restaurant-layout title="Gestion de la carte" :admin="true">
    <div class="section-heading">
        <div><p class="eyebrow">TOUTE VOTRE CARTE, AU MÊME ENDROIT</p><h1>La carte</h1></div>
        <div class="inline-form">
            <a class="button small" href="{{ route('admin.catalog.create', 'product') }}">Ajouter un plat +</a>
            <a class="button small secondary" href="{{ route('admin.menu-rules') }}">Créer un menu</a>
            <a class="button small secondary" href="{{ route('admin.catalog.create', 'offer') }}">Créer une offre</a>
            <a class="button small secondary" href="{{ route('admin.archives') }}">Archives</a>
        </div>
    </div>
    <details id="categories" class="panel card-categories">
        <summary>Modifier les catégories de nourriture</summary>
        <p class="muted">Une catégorie « Réservée aux menus » n’a pas d’onglet sur la carte : ses produits ne se vendent jamais seuls, uniquement dans un menu. Son « type de menu » (Menu enfant, Menu étudiant…) la place dans les formules de ce type ; les types se gèrent sur la page <a href="{{ route('admin.menu-rules') }}#types-de-menus">Formules</a>.</p>
        @php($menuTypes = \App\Models\MenuType::query()->orderBy('position')->orderBy('id')->get())
        <p class="muted">Les déclinaisons d’un plat partagent sa catégorie. Les onglets apparaissent sur la carte dans l’ordre ci-dessous, après « Tout voir » : utilisez les flèches ou choisissez directement une position, les autres se décalent automatiquement. Les onglets « Offres » et « Menus » se déplacent de la même façon.</p>
        @php($tabs = \App\Support\CatalogTabs::ordered($categories))
        @php($tabCount = count($tabs))
        @foreach($tabs as $rank => $tab)
            @php($tabKey = \App\Support\CatalogTabs::key($tab))
            @php($tabName = is_string($tab) ? \App\Support\CatalogTabs::LABELS[$tab] : $tab->name)
            <div @class(['category-rank', 'is-special' => is_string($tab)])>
                <span class="badge">{{ \App\Support\DisplayOrder::label($rank, $tabCount) }}</span>@if(is_string($tab))<strong>Onglet « {{ $tabName }} »</strong>@endif
                <form method="post" action="{{ route('admin.tabs.move', $tabKey) }}">@csrf<input type="hidden" name="direction" value="up"><button class="button small secondary" @disabled($rank === 0) aria-label="Monter « {{ $tabName }} » d’une position">↑ Monter</button></form>
                <form method="post" action="{{ route('admin.tabs.move', $tabKey) }}">@csrf<input type="hidden" name="direction" value="down"><button class="button small secondary" @disabled($rank === $tabCount - 1) aria-label="Descendre « {{ $tabName }} » d’une position">↓ Descendre</button></form>
            </div>
            @if(is_string($tab))
                <form class="filter-form" method="post" action="{{ route('admin.tabs.place', $tabKey) }}">
                    @csrf<p class="muted">{{ $tab === 'offers' ? 'Les offres du moment, créées plus bas sur cette page.' : 'Les formules de menu, gérées dans « Formules ».' }}</p>
                    @include('restaurant.admin.position-select', ['selected' => $rank, 'count' => $tabCount])
                    <button class="button small secondary">Enregistrer</button>
                </form>
                @continue
            @endif
            @php($category = $tab)
            <form class="filter-form" method="post" action="{{ route('admin.categories.save') }}">
                @csrf<input type="hidden" name="id" value="{{ $category->id }}">
                <label>Nom de la catégorie<input name="name" value="{{ $category->name }}" required maxlength="255"></label>
                <label>Type de produits<select name="code"><option value="">À classer</option>@foreach(\App\Models\Category::LABELS as $code => $label)<option value="{{ $code }}" @selected(($category->code ?? '') === $code)>{{ $label }}</option>@endforeach</select></label>@include('restaurant.admin.position-select', ['selected' => $rank, 'count' => $tabCount])
                <input type="hidden" name="menu_only" value="0"><label class="checkbox-label"><input type="checkbox" name="menu_only" value="1" @checked($category->menu_only)> Réservée aux menus</label>
                @if($menuTypes->isNotEmpty())<label>Type de menu<select name="menu_type_id"><option value="">Aucun</option>@foreach($menuTypes as $menuType)<option value="{{ $menuType->id }}" @selected($category->menu_type_id === $menuType->id)>{{ $menuType->name }}</option>@endforeach</select></label>@endif
                <button class="button small secondary">Enregistrer</button>
            </form>
            <details class="category-delete">
                <summary>Supprimer la catégorie « {{ $category->name }} »</summary>
                <p>Les produits de cette catégorie seront conservés dans « Sans catégorie » et désactivés, y compris leurs déclinaisons. Reclassez-les avant de les remettre en vente. Les commandes déjà enregistrées sont conservées.</p>
                <form method="post" action="{{ route('admin.categories.delete', $category) }}">
                    @csrf @method('DELETE')
                    <button class="button small secondary">Confirmer la suppression de « {{ $category->name }} »</button>
                </form>
            </details>
        @endforeach
        {{-- A new category goes just before "Menus" when that tab is last, otherwise at the end. --}}
        @php($newRank = end($tabs) === 'menus' ? $tabCount - 1 : $tabCount)
        <form class="filter-form" method="post" action="{{ route('admin.categories.save') }}">
            @csrf<label>Nouvelle catégorie<input name="name" required maxlength="255" placeholder="Entrées, plats, desserts…"></label>
            <label>Type de produits<select name="code"><option value="">À classer</option>@foreach(\App\Models\Category::LABELS as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>@include('restaurant.admin.position-select', ['selected' => $newRank, 'count' => $tabCount + 1])
            <input type="hidden" name="menu_only" value="0"><label class="checkbox-label"><input type="checkbox" name="menu_only" value="1"> Réservée aux menus</label>
            @if($menuTypes->isNotEmpty())<label>Type de menu<select name="menu_type_id"><option value="">Aucun</option>@foreach($menuTypes as $menuType)<option value="{{ $menuType->id }}">{{ $menuType->name }}</option>@endforeach</select></label>@endif
            <button class="button small">Ajouter la catégorie</button>
        </form>
    </details>
    @foreach($categories->map(fn($category) => ['id' => $category->id, 'name' => $category->name, 'menu_only' => $category->menu_only])->push(['id' => null, 'name' => 'Sans catégorie', 'menu_only' => false]) as $category)
        @php($group = $products->where('offer_only', false)->filter(fn ($product) => $product->displayCategoryId() === $category['id']))
        @if($group->isNotEmpty())
            <section class="card-group"><div class="section-heading"><h2>{{ $category['name'] }}@if($category['menu_only']) <span class="badge">Uniquement en menu</span>@endif</h2><span class="muted">{{ $group->count() }} plat(s) · glissez pour changer l’ordre</span></div><div class="order-list" data-sortable data-url="{{ route('admin.card.reorder') }}">@foreach($group as $product)@include('restaurant.admin.product-row')@endforeach</div></section>
        @endif
    @endforeach
    @if($products->where('offer_only', false)->isEmpty())<div class="empty-state"><x-empty-art/><h2>Ajoutez votre premier plat</h2><p>Vous pourrez ensuite lui ajouter des tailles, garnitures ou variantes.</p></div>@endif
    <section class="panel"><h2>Les formules de menu</h2><p>Vous choisissez les catégories et le prix de chaque formule. Vos clients personnalisent uniquement les produits.</p><a class="button" href="{{ route('admin.menu-rules') }}">Gérer les formules et leurs prix</a></section>
    @php($offerTab = request('offres') === 'promotions' ? 'promotions' : 'grouped')
    @php($promotionService = app(\App\Services\PromotionService::class))
    @php($today = $promotionService->day())
    <section class="card-group" id="offres">
        <div class="section-heading"><h2>Les offres</h2><a href="{{ $offerTab === 'promotions' ? route('admin.promotions.create') : route('admin.catalog.create', 'offer') }}">{{ $offerTab === 'promotions' ? 'Créer une offre promotionnelle +' : 'Créer une offre groupée +' }}</a></div>
        <nav class="offer-tabs" aria-label="Type d’offre">
            <a href="{{ route('admin.card') }}#offres" @class(['active' => $offerTab === 'grouped']) @if($offerTab === 'grouped') aria-current="page" @endif><strong>Offres groupées · {{ $offers->count() }}</strong><span>Plusieurs articles à un prix fixe</span></a>
            <a href="{{ route('admin.card', ['offres' => 'promotions']) }}#offres" @class(['active' => $offerTab === 'promotions']) @if($offerTab === 'promotions') aria-current="page" @endif><strong>Offres promotionnelles · {{ $promotions->count() }}</strong><span>Prix barré, article offert, remise sur la commande</span></a>
        </nav>
        @if($offerTab === 'grouped')
        <div class="order-list">@forelse($offers as $offer)<a class="panel order-summary" href="{{ route('admin.catalog.edit', ['offer', $offer->id]) }}"><div><h3>{{ $offer->name }}</h3><p>{{ $offer->ends_at ? 'Jusqu’au '.$offer->ends_at->timezone('Europe/Paris')->format('d/m/Y à H:i') : 'Sans date de fin' }}</p><span class="badge">{{ $offer->available ? 'Activée' : 'Indisponible' }}</span></div><strong>{{ number_format($offer->price / 100, 2, ',', ' ') }} € · Modifier</strong></a>@empty<p class="muted">Créez une offre à partir de vos plats ou d’un produit réservé à cette occasion.</p>@endforelse</div>
        @else
        <div class="promotion-list">@forelse($promotions as $promotion)
            @php($status = !$promotion->active ? 'Inactive' : ($promotion->ends_on && $promotion->ends_on->format('Y-m-d') < $today->format('Y-m-d') ? 'Terminée' : ($promotion->starts_on && $promotion->starts_on->format('Y-m-d') > $today->format('Y-m-d') ? 'À venir' : 'En cours')))
            <a class="panel order-summary promotion-item" href="{{ route('admin.promotions.edit', $promotion) }}"><div><h3>{{ $promotion->name }}</h3><p>{{ ucfirst($promotionService->summary($promotion)) }}</p>@if($promotion->periodLabel())<p class="muted">{{ $promotion->periodLabel() }}</p>@endif<span @class(['badge', 'promo' => $status === 'En cours', 'muted-badge' => $status !== 'En cours'])>{{ $status }}</span></div><strong>Modifier</strong></a>
        @empty<div class="empty-state"><x-empty-art kind="bag"/><h3>Aucune offre promotionnelle</h3><p>Prix barré, boisson offerte pour une entrée achetée, 2 achetés = le 3e offert, remise dès un montant d’achat…</p><a class="button" href="{{ route('admin.promotions.create') }}">Créer une offre promotionnelle</a></div>@endforelse</div>
        @endif
    </section>
    @if($products->where('offer_only', true)->isNotEmpty())<section class="card-group"><h2>Produits réservés aux offres</h2><p class="muted">Ces produits sont absents de la carte classique. Ils sont disponibles uniquement dans la composition d’une offre.</p><div class="order-list">@foreach($products->where('offer_only', true) as $product)@include('restaurant.admin.product-row')@endforeach</div></section>@endif
</x-restaurant-layout>
