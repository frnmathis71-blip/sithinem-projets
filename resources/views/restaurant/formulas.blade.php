<x-restaurant-layout :title="$group ? $group['name'] : 'Menus'">
<section id="carte" class="catalog-section"><div class="section-heading"><div><p class="eyebrow">LE BON ACCORD</p><h1>{{ $group ? $group['name'] : 'Nos menus' }}</h1><p>{{ $groups->isNotEmpty() ? 'Choisissez une catégorie de menus.' : 'Choisissez votre formule, puis les saveurs qui vous font envie.' }}</p></div></div>
@include('restaurant.catalog-navigation', ['type' => 'menu'])
@if($groups->isNotEmpty())
{{-- Kiosk-style tiles: one per menu category, the formulas open on a tap. --}}
<div class="menu-tiles">@foreach($groups as $tile)<a class="menu-tile" href="{{ route('menus.index', ['categorie' => $tile['key']]) }}#carte" data-catalog-switch>@if($tile['image'])<img src="{{ Storage::disk('public')->url($tile['image']) }}" alt="" loading="lazy">@else<span class="menu-tile-art" aria-hidden="true">{{ mb_strtoupper(mb_substr($tile['name'], 0, 1)) }}</span>@endif<span class="menu-tile-label"><strong>{{ $tile['name'] }}</strong><small>{{ $tile['rules']->count() }} {{ $tile['rules']->count() > 1 ? 'formules' : 'formule' }} · Voir</small></span></a>@endforeach</div>
@else
@if($group)<p><a class="button secondary menu-back" href="{{ route('menus.index') }}#carte" data-catalog-switch>← Retour aux catégories</a></p>@endif
<div class="product-grid">@forelse($rules as $rule)<article class="product-card"><div class="product-content"><span class="eyebrow">FORMULE À PERSONNALISER</span><h2>{{ $rule->label() }}</h2>@if($rule->description)<p>{{ $rule->description }}</p>@endif<p>{{ $rule->categoryLabel() }}</p>@if(in_array('main', $rule->categories()))<p class="muted">Accompagnement au choix compris.</p>@elseif(in_array('chef_main', $rule->categories()))<p class="muted">Garniture du chef déjà incluse.</p>@endif<div class="product-bottom"><strong>{{ number_format($rule->price / 100, 2, ',', ' ') }} €</strong>@if(in_array($rule->id, $unavailable ?? [], true))<button class="button small" disabled>Momentanément indisponible</button>@else<a class="button small" href="{{ route('menus.show', $rule) }}">Choisir ce menu</a>@endif</div></div></article>
@empty<div class="empty-state"><h2>Les menus se préparent</h2><p>Découvrez les produits à la carte en attendant nos prochaines formules.</p><a class="button" href="{{ route('menu') }}">Voir la carte</a></div>@endforelse</div>
@endif
</section>
</x-restaurant-layout>
