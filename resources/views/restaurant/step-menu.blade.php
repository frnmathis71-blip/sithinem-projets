{{-- A menu made of steps (kids' menu, lunch menu…): one screen per step, in order. The server checks every choice again. --}}
@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
{{-- Included steps offer no choice: their articles come with the menu (only those allowed by the dish, when they follow it). --}}
@php($included = array_values(array_filter($steps, fn ($entry) => $entry['step']->included)))
@php($steps = array_values(array_filter($steps, fn ($entry) => !$entry['step']->included)))
<x-restaurant-layout :title="$rule->label()">
<div class="section-heading story-heading"><div><p class="eyebrow">VOTRE MENU, À VOTRE GOÛT</p><h1>{{ $rule->label() }}</h1>@if($rule->description)<p>{{ $rule->description }}</p>@endif @php($menuSale = app(\App\Services\PromotionService::class)->menuPrice($rule->price))@if($menuSale['promotion'])<p><span class="badge promo">{{ $menuSale['promotion']->valueLabel() }} · {{ $menuSale['promotion']->name }}</span> <span class="muted">Remise appliquée dans le panier.</span></p>@endif</div><a href="{{ ($rule->menu_category_id ? route('menus.index', ['categorie' => $rule->menu_category_id]) : route('menus.index')) }}">← Les menus</a></div>
<form method="post" action="{{ route('menus.add') }}" class="formula-story" data-step-menu data-base-price="{{ $rule->price }}">@csrf
<input type="hidden" name="rule_id" value="{{ $rule->id }}"><input type="hidden" name="menu_steps" value="1">
@if($included)<div class="notice included-items" data-included-items><strong>Inclus dans le menu :</strong> @foreach($included as $entry)@foreach($entry['options'] as $option)<span data-included-item data-id="{{ $option['id'] }}" data-name="{{ $option['name'] }}" data-depends-on="{{ $entry['step']->depends_on }}">{{ $option['name'] }}{{ $loop->parent->last && $loop->last ? '' : ', ' }}</span>@endforeach @endforeach<span data-included-none hidden>selon le plat choisi</span></div>@endif
<div class="story-progress" @if(count($steps) < 2) hidden @endif><span data-story-progress aria-live="polite">Étape 1 / {{ count($steps) }}</span><progress data-story-bar max="{{ count($steps) }}" value="1" aria-label="Progression dans le menu"></progress></div>
<noscript><p class="notice">Sans JavaScript, toutes les étapes s’affichent : faites un choix dans chacune puis ajoutez le menu au panier.</p></noscript>
<div class="story-surface">
@foreach($steps as $entry)
@php($step = $entry['step'])
<fieldset class="story-screen" data-step-screen data-rank="{{ $entry['rank'] }}" data-required="{{ $step->required ? '1' : '0' }}" data-min="{{ $step->minimum() }}" data-max="{{ $step->maximum() }}" data-depends-on="{{ $step->depends_on }}" data-title="{{ $step->title() }}">
<legend tabindex="-1">{{ $step->title() }}</legend>
<p class="muted">{{ $step->customerHint() }}{{ $step->depends_on ? ' · selon le plat choisi' : '' }}{{ $step->required ? '' : ' · vous pouvez passer cette étape' }}</p>
<div class="story-product-grid">
@foreach($entry['options'] as $option)
<label class="story-product" data-step-option data-allows="{{ json_encode($option['allows']) }}" data-name="{{ $option['name'] }}" data-supplement="{{ $option['supplement'] }}">
<input type="checkbox" name="steps[{{ $step->id }}][]" value="{{ $option['id'] }}" @checked(in_array((string) $option['id'], array_map('strval', (array) old('steps.'.$step->id, [])), true))>
<span class="story-card-body"><span class="story-image-wrap"><img src="{{ $option['image_url'] }}" alt="{{ $option['has_photo'] ? $option['name'] : '' }}" width="640" height="420" draggable="false" loading="lazy">@if(!$option['has_photo'])<span class="story-photo-note">Photo à venir</span>@endif<span class="story-check" aria-hidden="true">✓</span></span>
<span class="story-product-name">@if($option['veggie_logo'])<img class="veggie-logo" src="{{ $option['veggie_logo'] }}" alt="Veggie" title="Veggie"> @endif{{ $option['name'] }}</span>
@if($option['description'])<span class="story-product-note">{{ $option['description'] }}</span>@endif
@if($option['supplement'] > 0)<span class="story-product-note"><strong>+ {{ $money($option['supplement']) }}</strong></span>@endif</span>
</label>
@endforeach
</div>
<p class="notice" data-step-empty hidden>Aucun choix n’est proposé avec le plat sélectionné. Revenez à l’étape précédente pour choisir un autre plat.</p>
</fieldset>
@endforeach
</div>
<footer class="story-controls"><div class="story-recap"><div data-formula-summary aria-live="polite">Aucun choix pour le moment.</div><strong data-formula-total>{{ $money($rule->price) }}</strong></div><div class="story-buttons"><button type="button" class="button secondary" data-story-previous hidden>Précédent</button><button type="button" class="button" data-story-next hidden>Suivant →</button><button class="button" data-formula-submit>Ajouter au panier</button></div><p class="muted" data-formula-status aria-live="polite"></p></footer>
</form></x-restaurant-layout>
