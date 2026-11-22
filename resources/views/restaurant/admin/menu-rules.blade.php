<x-restaurant-layout title="Formules de menu" :admin="true">
<div class="section-heading"><div><p class="eyebrow">VOS FORMULES, LEURS ENVIES</p><h1>Formules de menu</h1><p>Définissez les catégories et le prix. Vos clients choisissent d’abord une catégorie de menus, puis leur formule.</p></div><a class="button" href="{{ route('admin.menu-rules.create') }}">Créer une formule +</a></div>
@if($rules->isEmpty() && $menuCategories->isEmpty())
<div class="empty-state"><x-empty-art/><h2>Votre première formule</h2><p>Choisissez sa catégorie de menus et ses plats, donnez-lui un nom et fixez son prix.</p><a class="button" href="{{ route('admin.menu-rules.create') }}">Créer une formule</a></div>
@endif
@php($categoryCount = $menuCategories->count())
@foreach($menuCategories as $menuCategory)
@php($categoryRules = $byCategory->get($menuCategory->id, collect()))
<section class="menu-category-admin" id="categorie-{{ $menuCategory->id }}">
    <div class="section-heading"><div class="menu-category-title">@if($menuCategory->image)<img class="menu-category-thumb" src="{{ Storage::disk('public')->url($menuCategory->image) }}" alt="">@endif<div><h2>{{ $menuCategory->name }}</h2><span class="muted">{{ \App\Support\DisplayOrder::label($loop->index, $categoryCount) }} · {{ $categoryRules->count() }} {{ $categoryRules->count() > 1 ? 'formules' : 'formule' }}</span></div></div>
        <div class="inline-form">
            <form method="post" action="{{ route('admin.menu-categories.move', $menuCategory) }}">@csrf<input type="hidden" name="direction" value="up"><button class="button small secondary" @disabled($loop->first) aria-label="Monter « {{ $menuCategory->name }} »">↑ Monter</button></form>
            <form method="post" action="{{ route('admin.menu-categories.move', $menuCategory) }}">@csrf<input type="hidden" name="direction" value="down"><button class="button small secondary" @disabled($loop->last) aria-label="Descendre « {{ $menuCategory->name }} »">↓ Descendre</button></form>
            <a class="button small secondary" href="{{ route('admin.menu-categories.edit', $menuCategory) }}">{{ $menuCategory->image ? '✎ Modifier (nom, photo)' : '✎ Modifier · ajouter une photo' }}</a>
            <a class="button small" href="{{ route('admin.menu-rules.create', ['categorie' => $menuCategory->id]) }}">Ajouter une formule</a>
        </div>
    </div>
    <div class="order-list">@forelse($categoryRules as $rule)@include('restaurant.admin.menu-rule-row')@empty<p class="muted">Aucune formule dans cette catégorie pour l’instant : elle n’apparaît pas encore sur le site.</p>@endforelse</div>
</section>
@endforeach
@php($otherRules = $byCategory->get(0, collect()))
@if($otherRules->isNotEmpty())
<section class="menu-category-admin" id="categorie-autres">
    <div class="section-heading"><div><h2>{{ $menuCategories->isEmpty() ? 'Vos formules' : 'Directement dans l’onglet Menus' }}</h2>@if($menuCategories->isNotEmpty())<span class="muted">Formules sans catégorie : vos clients les voient directement dans l’onglet Menus, après les catégories. Ouvrez une formule pour lui choisir une catégorie.</span>@endif</div></div>
    <div class="order-list">@foreach($otherRules as $rule)@include('restaurant.admin.menu-rule-row')@endforeach</div>
</section>
@endif
<section class="menu-category-admin" id="types-de-menus">
    <div class="section-heading"><div><h2>Types de menus</h2><span class="muted">Menu enfant, menu étudiant… Chaque type a ses propres catégories, réservées aux menus : leurs articles ne se vendent jamais seuls. Dans une formule, choisissez le type : le client choisira un article de chaque catégorie, dans l’ordre.</span></div></div>
    <div class="order-list">
    @foreach($menuTypes as $menuType)
        <div class="panel">
            <form class="filter-form" method="post" action="{{ route('admin.menu-types.save', $menuType) }}">@csrf<label>Nom du type<input name="name" value="{{ $menuType->name }}" required maxlength="100"></label><button class="button small secondary">Renommer</button></form>
            <p>{{ $menuType->categories->isEmpty() ? 'Aucune catégorie' : $menuType->categories->pluck('name')->implode(' → ') }}</p>
            <p class="muted">Ajoutez les articles de ces catégories depuis la <a href="{{ route('admin.card') }}">carte</a> (« Ajouter un plat + », puis choisissez la catégorie).</p>
            <details class="category-delete"><summary>Supprimer « {{ $menuType->name }} »</summary><p>Ses catégories et leurs articles restent réservés aux menus ; ses formules gardent leurs étapes.</p><form method="post" action="{{ route('admin.menu-types.delete', $menuType) }}">@csrf @method('DELETE')<button class="button small secondary">Confirmer la suppression</button></form></details>
        </div>
    @endforeach
        <form class="panel" method="post" action="{{ route('admin.menu-types.save') }}">@csrf
            <h3>Nouveau type de menu</h3>
            <label>Nom<input name="name" required maxlength="100" placeholder="Menu midi"></label>
            <fieldset><legend>Catégories créées avec lui</legend>@foreach(\App\Services\MenuTypeService::DEFAULT_CATEGORIES as $code => $label)<label class="checkbox-label"><input type="checkbox" name="categories[]" value="{{ $code }}" checked> {{ $label }}</label>@endforeach</fieldset>
            <p class="muted">Pour « Menu midi », les catégories s’appellent « Plat midi », « Accompagnement midi »… Vous pourrez les renommer sur la page de la carte.</p>
            <button class="button small">Créer le type de menu</button>
        </form>
    </div>
</section>
<p><a href="{{ route('admin.card') }}">← Retour à la carte</a></p>
</x-restaurant-layout>
