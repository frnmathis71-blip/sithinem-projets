<nav class="category-links" aria-label="Catégories de la carte">
<a href="{{ route('menu') }}#carte" @class(['active' => $type === 'product' && !request('category')])>Tout voir</a>
{{-- "Offres" and "Menus" are placed among the categories in the order chosen in the back-office. --}}
@foreach(\App\Support\CatalogTabs::ordered($categories) as $tab)
@if($tab === 'offers')<a href="{{ route('offers') }}#carte" @class(['active' => $type === 'offer'])>Offres</a>
@elseif($tab === 'menus')<a href="{{ route('menus.index') }}#carte" @class(['active' => $type === 'menu'])>Menus</a>
@else<a href="{{ route('menu', ['category' => $tab->id]) }}#carte" @class(['active' => $type === 'product' && (string) request('category') === (string) $tab->id])>{{ $tab->name }}</a>@endif
@endforeach
</nav>
