<x-restaurant-layout title="Formules de menu" :admin="true">
<div class="section-heading"><div><p class="eyebrow">VOS FORMULES, LEURS ENVIES</p><h1>Formules de menu</h1><p>Définissez les catégories et le prix. Vos clients choisissent d’abord une catégorie de menus, puis leur formule.</p></div><a class="button" href="{{ route('admin.menu-rules.create') }}">Créer une formule +</a></div>
@if($rules->isEmpty() && $menuCategories->isEmpty())
<div class="empty-state"><h2>Votre première formule</h2><p>Choisissez sa catégorie de menus et ses plats, donnez-lui un nom et fixez son prix.</p><a class="button" href="{{ route('admin.menu-rules.create') }}">Créer une formule</a></div>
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
<p><a href="{{ route('admin.card') }}">← Retour à la carte</a></p>
</x-restaurant-layout>
