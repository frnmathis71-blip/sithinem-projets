<x-restaurant-layout :title="'Modifier « '.$menuCategory->name.' »'" :admin="true">
<div class="section-heading"><div><p class="eyebrow">CATÉGORIE DE MENUS</p><h1>Modifier « {{ $menuCategory->name }} »</h1><p>Vos clients voient cette catégorie comme une grande tuile dans l’onglet Menus.</p></div><a href="{{ route('admin.menu-rules') }}#categorie-{{ $menuCategory->id }}">← Les formules</a></div>
<form method="post" action="{{ route('admin.menu-categories.save', $menuCategory) }}" enctype="multipart/form-data" class="checkout-grid">@csrf
<section class="panel"><h2>Nom et position</h2>
    <label>Nom de la catégorie<input name="name" value="{{ old('name', $menuCategory->name) }}" required maxlength="255"></label>
    @include('restaurant.admin.position-select', ['positionLabel' => 'Position parmi les catégories', 'selected' => (int) old('position', $rank), 'count' => $count])
    @php($reserved = \App\Models\Category::query()->where('menu_only', true)->orderBy('position')->orderBy('id')->get())
    @if($reserved->isNotEmpty())
    <input type="hidden" name="product_categories_sent" value="1">
    <fieldset><legend>Produits de ces menus</legend>
        <p class="muted">Cochez les catégories réservées aux menus qui composent les formules de « {{ $menuCategory->name }} » (par exemple Plat enfant, Accompagnement enfant… pour « Menu enfant »). Ses formules se composent alors par étapes, uniquement avec ces catégories.</p>
        @foreach($reserved as $category)<label class="checkbox-label"><input type="checkbox" name="product_categories[]" value="{{ $category->id }}" @checked(in_array($category->id, array_map('intval', old('product_categories', $reserved->where('menu_category_id', $menuCategory->id)->modelKeys())), true))> {{ $category->name }}@if($category->menu_category_id && $category->menu_category_id !== $menuCategory->id) <span class="muted">· aujourd’hui dans une autre catégorie de menus</span>@endif</label>@endforeach
    </fieldset>
    @endif
    <button class="button full">Enregistrer</button>
</section>
<section class="panel" id="photo"><h2>Photo de la tuile</h2>
    <div class="menu-tile menu-tile-preview">@if($menuCategory->image)<img src="{{ Storage::disk('public')->url($menuCategory->image) }}" alt="">@else<span class="menu-tile-art" aria-hidden="true">{{ mb_strtoupper(mb_substr($menuCategory->name, 0, 1)) }}</span>@endif<span class="menu-tile-label"><strong>{{ $menuCategory->name }}</strong><small>Aperçu de la tuile</small></span></div>
    <label>{{ $menuCategory->image ? 'Changer la photo' : 'Ajouter une photo' }} · JPG, PNG ou WebP · 20 Mo maximum<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
    @if($menuCategory->image)<label class="checkbox-label"><input type="checkbox" name="remove_image" value="1"> Retirer la photo (la tuile reprend son fond coloré)</label>@else<p class="muted">Sans photo, la tuile garde un fond coloré avec l’initiale de la catégorie.</p>@endif
    <button class="button full">Enregistrer la photo</button>
</section>
</form>
<section class="panel mt-6"><h2>Supprimer la catégorie</h2>
@if($ruleCount === 0)
    <p>Cette catégorie ne contient aucune formule.</p>
    <form method="post" action="{{ route('admin.menu-categories.delete', $menuCategory) }}">@csrf @method('DELETE')<button class="button small secondary">Supprimer « {{ $menuCategory->name }} »</button></form>
@else
    <details class="category-delete">
        <summary>Supprimer « {{ $menuCategory->name }} »</summary>
        <p>Elle contient encore {{ $ruleCount }} {{ $ruleCount > 1 ? 'formules' : 'formule' }}. Elles ne seront pas supprimées : elles apparaîtront directement dans l’onglet Menus.</p>
        <form method="post" action="{{ route('admin.menu-categories.delete', $menuCategory) }}">@csrf @method('DELETE')<input type="hidden" name="confirmed" value="1"><button class="button small secondary">Oui, supprimer « {{ $menuCategory->name }} »</button></form>
    </details>
@endif
</section>
</x-restaurant-layout>
