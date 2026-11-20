@php($archived = $archived ?? false)
<x-restaurant-layout :title="$archived ? 'Restaurer la formule' : ($rule->exists ? 'Modifier la formule' : 'Créer une formule')" :admin="true">
<div class="section-heading"><div><p class="eyebrow">{{ $archived ? 'RETOUR SUR LA CARTE' : 'UNE FORMULE À VOTRE IMAGE' }}</p><h1>{{ $archived ? 'Restaurer '.$rule->label() : ($rule->exists ? 'Modifier '.$rule->label() : 'Créer une formule') }}</h1></div>@if($archived)<a href="{{ route('admin.archives') }}">← Retour aux archives</a>@else<a href="{{ route('admin.menu-rules') }}">← Les formules</a>@endif</div>
@if($archived)<p class="notice">Cette formule est archivée depuis le {{ $rule->deleted_at?->timezone('Europe/Paris')->format('d/m/Y') }}. Vérifiez ou modifiez son prix et ses catégories, puis restaurez-la : elle sera de nouveau proposée si elle est active.</p>@endif
<form method="post" action="{{ $archived ? route('admin.archives.restore', ['formula', $rule->id]) : route('admin.menu-rules.save', $rule->exists ? $rule->id : null) }}" enctype="multipart/form-data" class="checkout-grid" data-formula-admin>@csrf
<section class="panel"><h2>Présentation et prix</h2>
@php($menuCategories = app(\App\Services\MenuCategoryService::class)->ordered())
@php($categoryChoice = (string) old('menu_category', $rule->menu_category_id ?? ''))
{{-- Ranks available in each category for the position list below (the formula itself counted once). --}}
@php($ruleCounts = \App\Models\MenuRule::query()->whereKeyNot($rule->id ?? 0)->get(['menu_category_id'])->countBy(fn ($entry) => (string) ($entry->menu_category_id ?? '')))
{{-- Product categories of each menu category ("Menu enfant" → Plat enfant, Accompagnement enfant…): its formulas are made of steps drawing only from them. --}}
@php($groupCategories = \App\Models\Category::query()->where('menu_only', true)->whereNotNull('menu_category_id')->orderBy('position')->orderBy('id')->get()->groupBy('menu_category_id')->map(fn ($categories) => $categories->map(fn ($category) => ['id' => $category->id, 'code' => $category->code, 'name' => $category->name])->values()))
<label>Catégorie<select name="menu_category" data-menu-category-select data-rule-counts="{{ json_encode($ruleCounts) }}" data-group-categories="{{ json_encode($groupCategories) }}">@foreach($menuCategories as $menuCategory)<option value="{{ $menuCategory->id }}" @selected($categoryChoice === (string) $menuCategory->id)>{{ $menuCategory->name }}</option>@endforeach<option value="" @selected($categoryChoice === '')>Aucune : directement dans l’onglet Menus</option><option value="new" @selected($categoryChoice === 'new')>+ Nouvelle catégorie</option></select></label>
<div class="menu-category-new"><p class="muted">La nouvelle catégorie est créée en même temps que la formule.</p><label>Nom de la nouvelle catégorie<input name="new_category_name" value="{{ old('new_category_name') }}" maxlength="255" placeholder="Formules plat du chef"></label><label>Photo de la catégorie (facultative) · JPG, PNG ou WebP<input type="file" name="new_category_image" accept="image/jpeg,image/png,image/webp"></label><p class="muted">Sans photo, la tuile garde un fond coloré avec l’initiale de la catégorie.</p></div>
<p class="muted">Vos clients voient d’abord les catégories en grandes tuiles, puis les formules de celle qu’ils choisissent.@if($menuCategories->isNotEmpty()) Nom, photo et ordre des catégories : page <a href="{{ route('admin.menu-rules') }}">Formules</a>.@endif</p>
<label>Nom de la formule<input name="name" value="{{ old('name', $rule->name) }}" required maxlength="255" placeholder="Menu du chef gourmand"></label><label>Description<textarea name="description" rows="3" maxlength="5000">{{ old('description', $rule->description) }}</textarea></label><label>Prix fixe en euros<input name="price" inputmode="decimal" value="{{ old('price', number_format($rule->price / 100, 2, '.', '')) }}" required></label><p class="muted">Le prix couvre tous les produits de la formule. Pour les tests, le prix initial est de 20 €.</p>@php($ruleIds = \App\Models\MenuRule::query()->where('menu_category_id', $rule->menu_category_id)->orderBy('position')->orderBy('id')->pluck('id'))@php($ruleRank = $ruleIds->search($rule->id))@php($ruleCount = $ruleIds->count() + ($ruleRank === false ? 1 : 0))@include('restaurant.admin.position-select', ['positionLabel' => 'Position dans sa catégorie', 'selected' => (int) old('position', $ruleRank === false ? $ruleCount - 1 : $ruleRank), 'count' => $ruleCount])
<input type="hidden" name="available" value="0"><label class="checkbox-label"><input type="checkbox" name="available" value="1" @checked(old('available', $rule->available))> Formule active</label><p class="muted">Une formule inactive ne peut plus être commandée ni proposée en conversion.</p>
<input type="hidden" name="visible" value="0"><label class="checkbox-label"><input type="checkbox" name="visible" value="1" @checked(old('visible', $rule->visible))> Visible dans l’onglet Menus</label><p class="muted">Une formule masquée mais active reste accessible par son lien et peut être proposée si elle fait économiser sur le panier.</p>
</section>
@php($ownCategories = $groupCategories->get((int) $categoryChoice, collect()))
@php($mode = $ownCategories->isNotEmpty() ? 'steps' : old('mode', $rule->uses_steps ? 'steps' : 'categories'))
@php($allCategories = \App\Models\Category::query()->orderBy('position')->orderBy('id')->get())
@php($stepRows = old('steps', $rule->exists ? $rule->menuSteps->map(fn ($step) => ['id' => $step->id, 'category_id' => $step->category_id, 'label' => $step->label, 'required' => $step->required, 'min_choices' => $step->min_choices, 'max_choices' => $step->max_choices, 'depends_on' => $step->depends_on])->all() : []))
@php($stepRows = array_values($stepRows ?: [['category_id' => '', 'label' => '', 'required' => true, 'min_choices' => 1, 'max_choices' => 1, 'depends_on' => '']]))
<section class="panel"><h2>Composition de la formule</h2>
{{-- A menu category with its own product categories ("Menu enfant"): nothing to set up, one article of each category, in order. --}}
<div data-simple-composition @if($ownCategories->isEmpty()) hidden @endif>
<p>Le client choisit un article dans chaque catégorie, dans cet ordre :</p>
<ol class="simple-steps" data-simple-steps>@foreach($ownCategories as $category)<li>{{ $loop->iteration }}. {{ $category['name'] }}</li>@endforeach</ol>
<p class="muted">Tous les articles disponibles de chaque catégorie sont proposés. Pour un plat, vous pouvez limiter les accompagnements depuis sa fiche. Pour changer les catégories de ce menu : page de la catégorie de menus (Formules → Modifier).</p>
</div>
<fieldset class="advanced-composition" style="border:0;padding:0;margin:0;min-width:0" data-advanced-composition @if($ownCategories->isNotEmpty()) hidden disabled @endif>
<fieldset><legend>Type de formule</legend>
<label class="checkbox-label"><input type="radio" name="mode" value="categories" data-formula-mode @checked($mode !== 'steps')> Par types de plats : un produit par type (entrée, plat, dessert…)</label>
<label class="checkbox-label"><input type="radio" name="mode" value="steps" data-formula-mode @checked($mode === 'steps')> Par étapes : chaque étape puise dans une catégorie (menu enfant, menu midi…)</label>
</fieldset>
<div data-formula-categories @if($mode === 'steps') hidden @endif>
<h3>Catégories de la formule</h3><p>Un produit par catégorie. Choisissez un plat classique <em>ou</em> un plat du chef ; les formules sans plat sont aussi possibles.</p><fieldset><legend class="sr-only">Catégories incluses</legend><div class="menu-category-grid">@foreach(\App\Services\DynamicMenuService::CATEGORIES as $code)<label class="menu-category"><input type="checkbox" name="categories[]" value="{{ $code }}" @checked(in_array($code, old('categories', $rule->exists ? $rule->categories() : [])))> {{ \App\Models\Category::LABELS[$code] }}</label>@endforeach</div></fieldset>
<p class="notice" data-formula-side-note aria-live="polite">Plat classique : accompagnement ajouté automatiquement. Plat du chef : garniture déjà incluse, aucun choix séparé.</p></div>
<div data-formula-steps @if($mode !== 'steps') hidden @endif>
<p>Le client passe les étapes dans l’ordre. Les produits des catégories « Réservées aux menus » ne sont vendus que de cette façon. Le prix du menu s’ajoute aux suppléments éventuels des produits choisis. Un produit indisponible disparaît des choix ; si une étape obligatoire n’a plus de choix, le menu devient indisponible.</p>
<div data-step-rows>@foreach($stepRows as $index => $step)@include('restaurant.admin.menu-step-fields', ['index' => $index, 'step' => $step])@endforeach</div>
<button type="button" class="button secondary small" data-add-step>Ajouter une étape +</button>
<p class="muted">Exemple du menu enfant : 1. Plat enfant (obligatoire, 1 choix) · 2. Accompagnement enfant, selon le plat de l’étape 1 · 3. Dessert enfant · 4. Boisson enfant.</p>
<template data-step-template>@include('restaurant.admin.menu-step-fields', ['index' => '__INDEX__', 'step' => []])</template>
</div>
</fieldset>
<button class="button full">{{ $archived ? 'Enregistrer et restaurer la formule' : 'Enregistrer la formule' }}</button></section>
</form>
@if($rule->exists && !$archived)<form class="mt-6" method="post" action="{{ route('admin.menu-rules.archive', $rule) }}">@csrf @method('DELETE')<button class="text-button">Archiver cette formule</button><p class="muted">Elle ne sera plus proposée. Les anciennes commandes seront conservées et vous pourrez la restaurer depuis les <a href="{{ route('admin.archives') }}">archives</a>.</p></form>@endif
</x-restaurant-layout>
