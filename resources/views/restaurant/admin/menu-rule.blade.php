@php($archived = $archived ?? false)
<x-restaurant-layout :title="$archived ? 'Restaurer la formule' : ($rule->exists ? 'Modifier la formule' : 'Créer une formule')" :admin="true">
<div class="section-heading"><div><p class="eyebrow">{{ $archived ? 'RETOUR SUR LA CARTE' : 'UNE FORMULE À VOTRE IMAGE' }}</p><h1>{{ $archived ? 'Restaurer '.$rule->label() : ($rule->exists ? 'Modifier '.$rule->label() : 'Créer une formule') }}</h1></div>@if($archived)<a href="{{ route('admin.archives') }}">← Retour aux archives</a>@else<a href="{{ route('admin.menu-rules') }}">← Les formules</a>@endif</div>
@if($archived)<p class="notice">Cette formule est archivée depuis le {{ $rule->deleted_at?->timezone('Europe/Paris')->format('d/m/Y') }}. Vérifiez ou modifiez son prix et ses catégories, puis restaurez-la : elle sera de nouveau proposée si elle est active.</p>@endif
<form method="post" action="{{ $archived ? route('admin.archives.restore', ['formula', $rule->id]) : route('admin.menu-rules.save', $rule->exists ? $rule->id : null) }}" enctype="multipart/form-data" class="checkout-grid" data-formula-admin data-unsaved-warning>@csrf
<section class="panel"><h2>Présentation et prix</h2>
@php($menuCategories = app(\App\Services\MenuCategoryService::class)->ordered())
@php($categoryChoice = (string) old('menu_category', $rule->menu_category_id ?? ''))
{{-- Ranks available in each category for the position list below (the formula itself counted once). --}}
@php($ruleCounts = \App\Models\MenuRule::query()->whereKeyNot($rule->id ?? 0)->get(['menu_category_id'])->countBy(fn ($entry) => (string) ($entry->menu_category_id ?? '')))
<label>Catégorie<select name="menu_category" data-menu-category-select data-rule-counts="{{ json_encode($ruleCounts) }}">@foreach($menuCategories as $menuCategory)<option value="{{ $menuCategory->id }}" @selected($categoryChoice === (string) $menuCategory->id)>{{ $menuCategory->name }}</option>@endforeach<option value="" @selected($categoryChoice === '')>Aucune : directement dans l’onglet Menus</option><option value="new" @selected($categoryChoice === 'new')>+ Nouvelle catégorie</option></select></label>
<div class="menu-category-new"><p class="muted">La nouvelle catégorie est créée en même temps que la formule.</p><label>Nom de la nouvelle catégorie<input name="new_category_name" value="{{ old('new_category_name') }}" maxlength="255" placeholder="Formules plat du chef"></label><label>Photo de la catégorie (facultative) · JPG, PNG ou WebP<input type="file" name="new_category_image" accept="image/jpeg,image/png,image/webp"></label><p class="muted">Sans photo, la tuile garde un fond coloré avec l’initiale de la catégorie.</p></div>
<p class="muted">Vos clients voient d’abord les catégories en grandes tuiles, puis les formules de celle qu’ils choisissent.@if($menuCategories->isNotEmpty()) Nom, photo et ordre des catégories : page <a href="{{ route('admin.menu-rules') }}">Formules</a>.@endif</p>
<label>Photo de la formule (facultative) · JPG, PNG ou WebP · 20 Mo maximum<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
@if($rule->image)<img class="edit-image" src="{{ Storage::disk('public')->url($rule->image) }}" alt="Photo actuelle de la formule"><label class="checkbox-label"><input type="checkbox" name="remove_image" value="1"> Retirer la photo</label>@else<p class="muted">Elle s’affiche sur la tuile de la formule dans l’onglet Menus. Sans photo, la tuile garde un fond coloré avec l’initiale.</p>@endif
<label>Nom de la formule<input name="name" value="{{ old('name', $rule->name) }}" required maxlength="255" placeholder="Menu du chef gourmand"></label><label>Description<textarea name="description" rows="3" maxlength="5000">{{ old('description', $rule->description) }}</textarea></label><label>Prix fixe<span class="with-unit" data-unit="€"><input name="price" inputmode="decimal" value="{{ old('price', number_format($rule->price / 100, 2, '.', '')) }}" required></span></label><p class="muted">Le prix couvre tous les produits de la formule. Pour les tests, le prix initial est de 20 €.</p>@php($ruleIds = \App\Models\MenuRule::query()->where('menu_category_id', $rule->menu_category_id)->orderBy('position')->orderBy('id')->pluck('id'))@php($ruleRank = $ruleIds->search($rule->id))@php($ruleCount = $ruleIds->count() + ($ruleRank === false ? 1 : 0))@include('restaurant.admin.position-select', ['positionLabel' => 'Position dans sa catégorie', 'selected' => (int) old('position', $ruleRank === false ? $ruleCount - 1 : $ruleRank), 'count' => $ruleCount])
<h3 class="form-subtitle">Disponibilité</h3>
<input type="hidden" name="available" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="available" value="1" @checked(old('available', $rule->available))><span><strong>Formule active</strong><small>Une formule inactive ne peut plus être commandée ni proposée en conversion.</small></span></label>
<input type="hidden" name="visible" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="visible" value="1" @checked(old('visible', $rule->visible))><span><strong>Visible dans l’onglet Menus</strong><small>Une formule masquée mais active reste accessible par son lien et peut être proposée si elle fait économiser sur le panier.</small></span></label>
<h3 class="form-subtitle">Aperçu côté client</h3>
<div class="formula-preview" data-formula-preview aria-live="polite">
<div class="menu-tile formula-preview-tile">@if($rule->image)<img src="{{ Storage::disk('public')->url($rule->image) }}" alt="" data-preview-image>@else<img alt="" data-preview-image hidden>@endif<span class="menu-tile-art" aria-hidden="true" data-preview-initial @if($rule->image) hidden @endif>{{ mb_strtoupper(mb_substr($rule->name ?: 'F', 0, 1)) }}</span><span class="menu-tile-label"><strong data-preview-name>{{ $rule->name ?: 'Nom de la formule' }}</strong><small><span data-preview-price>{{ number_format($rule->price / 100, 2, ',', ' ') }}</span> € · Composer</small></span></div>
<div class="formula-preview-card"><span class="eyebrow">FORMULE À PERSONNALISER</span><strong data-preview-name>{{ $rule->name ?: 'Nom de la formule' }}</strong><p data-preview-description @if(!$rule->description) hidden @endif>{{ $rule->description }}</p><p class="muted" data-preview-parts></p><p class="formula-preview-state" data-preview-state></p></div>
</div>
<p class="muted">L’aperçu se met à jour pendant la saisie ; rien n’est publié avant l’enregistrement.</p>
</section>
@php($menuTypes = app(\App\Services\MenuTypeService::class)->ordered()->filter(fn ($type) => $type->categories->isNotEmpty()))
@php($mode = (string) old('mode', $rule->menu_type_id && $menuTypes->contains('id', $rule->menu_type_id) ? 'type:'.$rule->menu_type_id : ($rule->uses_steps ? 'steps' : 'categories')))
@php($allCategories = \App\Models\Category::query()->orderBy('position')->orderBy('id')->get())
@php($stepRows = old('steps', $rule->exists ? $rule->menuSteps->map(fn ($step) => ['id' => $step->id, 'category_id' => $step->category_id, 'label' => $step->label, 'required' => $step->required, 'min_choices' => $step->min_choices, 'max_choices' => $step->max_choices, 'depends_on' => $step->depends_on, 'included' => $step->included])->all() : []))
@php($stepRows = array_values($stepRows ?: [['category_id' => '', 'label' => '', 'required' => true, 'min_choices' => 1, 'max_choices' => 1, 'depends_on' => '']]))
<section class="panel"><h2>Composition de la formule</h2>
<fieldset class="choice-cards"><legend>Type de formule</legend>
<label class="choice-card"><input type="radio" name="mode" value="categories" data-formula-mode @checked($mode === 'categories')><span><strong>Classique</strong><small>Un produit par type : entrée, plat, dessert…</small></span></label>
@foreach($menuTypes as $menuType)<label class="choice-card"><input type="radio" name="mode" value="type:{{ $menuType->id }}" data-formula-mode @checked($mode === 'type:'.$menuType->id)><span><strong>{{ $menuType->name }}</strong><small>{{ $menuType->categories->pluck('name')->join(', ', ' et ') }}</small></span></label>@endforeach
<label class="choice-card"><input type="radio" name="mode" value="steps" data-formula-mode @checked($mode === 'steps')><span><strong>Étapes personnalisées</strong><small>Avancé : vous composez chaque étape.</small></span></label>
<p class="muted">Pour créer un nouveau type (menu étudiant, menu midi…) : page <a href="{{ route('admin.menu-rules') }}#types-de-menus">Formules → Types de menus</a>.</p>
</fieldset>
{{-- A menu type (Menu enfant…): nothing to set up, one article of each of its categories, in order. --}}
<div data-formula-type @if(!str_starts_with($mode, 'type:')) hidden @endif>
<p>Pour chaque catégorie, dans l’ordre : le client choisit un article, ou tous les articles sont inclus d’office.</p>
@php($includedSteps = $rule->exists ? $rule->menuSteps->pluck('included', 'category_id') : collect())
@foreach($menuTypes as $menuType)
<ol class="simple-steps" data-type-list="{{ $menuType->id }}" @if($mode !== 'type:'.$menuType->id) hidden @endif>@foreach($menuType->categories as $category)<li><label>{{ $loop->iteration }}. {{ $category->name }}<select name="type_included[{{ $category->id }}]" @disabled($mode !== 'type:'.$menuType->id)><option value="0">Au choix (1 article)</option><option value="1" @selected((bool) old('type_included.'.$category->id, $includedSteps->get($category->id, false)))>Inclus (tous les articles)</option></select></label></li>@endforeach</ol>
@endforeach
<p class="muted">« Inclus » : tous les articles disponibles de la catégorie sont ajoutés au menu (par exemple deux nems et deux pik kaï). Pour un plat, vous pouvez limiter les accompagnements depuis sa fiche.</p>
</div>
<div data-formula-categories @if($mode !== 'categories') hidden @endif>
<h3 class="form-subtitle">Catégories de la formule</h3><p>Un produit par catégorie. Choisissez un plat classique <em>ou</em> un plat du chef ; les formules sans plat sont aussi possibles.</p><fieldset><legend class="sr-only">Catégories incluses</legend><div class="menu-category-grid">@foreach(\App\Services\DynamicMenuService::CATEGORIES as $code)<label class="menu-category"><input type="checkbox" name="categories[]" value="{{ $code }}" @checked(in_array($code, old('categories', $rule->exists ? $rule->categories() : [])))> {{ \App\Models\Category::LABELS[$code] }}</label>@endforeach</div></fieldset>
<p class="notice" data-formula-side-note aria-live="polite">Plat classique : accompagnement ajouté automatiquement. Plat du chef : garniture déjà incluse, aucun choix séparé.</p></div>
<div data-formula-steps @if($mode !== 'steps') hidden @endif>
<p>Le client passe les étapes dans l’ordre. Un accompagnement placé après un plat suit automatiquement les accompagnements autorisés pour ce plat.</p>
<div data-step-rows>@foreach($stepRows as $index => $step)@include('restaurant.admin.menu-step-fields', ['index' => $index, 'step' => $step])@endforeach</div>
<button type="button" class="button secondary small" data-add-step>Ajouter une étape +</button>
<template data-step-template>@include('restaurant.admin.menu-step-fields', ['index' => '__INDEX__', 'step' => []])</template>
</div>
<div class="form-savebar"><button class="button full">{{ $archived ? 'Enregistrer et restaurer la formule' : 'Enregistrer la formule' }}</button></div></section>
</form>
@if($rule->exists && !$archived)<form class="mt-6" method="post" action="{{ route('admin.menu-rules.archive', $rule) }}">@csrf @method('DELETE')<button class="text-button">Archiver cette formule</button><p class="muted">Elle ne sera plus proposée. Les anciennes commandes seront conservées et vous pourrez la restaurer depuis les <a href="{{ route('admin.archives') }}">archives</a>.</p></form>@endif
</x-restaurant-layout>
