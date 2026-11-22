@php($old = fn (string $key, $default = null) => old($key, $default))
@php($type = $old('type', $promotion->type ?? 'discount'))
@php($rewardType = $old('reward_target_type', $promotion->exists ? ($promotion->reward_target_type ?? 'same') : 'same'))
@php($value = $promotion->exists ? ($promotion->value_type === 'percent' ? (string) $promotion->value : number_format($promotion->value / 100, 2, ',', '')) : '')
@php($limitDays = (bool) $old('limit_weekdays', $promotion->weekdays() !== null))
<x-restaurant-layout :title="$promotion->exists ? 'Modifier l’offre promotionnelle' : 'Nouvelle offre promotionnelle'" :admin="true">
<div class="section-heading"><div><p class="eyebrow">DES PRIX QUI DONNENT ENVIE</p><h1>{{ $promotion->exists ? 'Modifier « '.$promotion->name.' »' : 'Nouvelle offre' }}</h1></div><a href="{{ route('admin.card', ['offres' => 'promotions']) }}#offres">← Retour aux offres</a></div>
@unless($promotion->exists)@include('restaurant.admin.offer-tabs', ['active' => 'promotion'])@endunless
<form data-unsaved-warning method="post" action="{{ route('admin.promotions.save', $promotion->exists ? $promotion->id : null) }}" class="promotion-form" data-promotion-form>@csrf
<section class="panel"><h2>1. Le type d’offre</h2>
    <div class="promotion-types">
        <label class="promotion-type"><input type="radio" name="type" value="discount" @checked($type === 'discount')><strong>Remise sur des articles</strong><span>Le prix apparaît barré sur la carte. Ex. : « -5 % sur les desserts », « -1 € sur le bò bún ».</span></label>
        <label class="promotion-type"><input type="radio" name="type" value="buy_get" @checked($type === 'buy_get')><strong>Acheté = offert</strong><span>Ex. : « 1 entrée achetée = 1 boisson offerte », « 2 achetés = le 3e offert », « le 2e à -50 % ».</span></label>
        <label class="promotion-type"><input type="radio" name="type" value="order" @checked($type === 'order')><strong>Remise sur la commande</strong><span>Ex. : « -10 % dès 30 € d’achat », « 5 € offerts dès 40 € ».</span></label>
    </div>
</section>
<section class="panel"><h2>2. Présentation</h2>
    <label>Nom affiché aux clients<input name="name" value="{{ $old('name', $promotion->name) }}" required maxlength="255" placeholder="Boisson offerte pour une entrée achetée"></label>
    <label>Description (facultatif)<textarea name="description" rows="2" maxlength="2000" placeholder="Offre valable sur toutes nos boissons fraîches.">{{ $old('description', $promotion->description) }}</textarea></label>
    <input type="hidden" name="active" value="0"><label class="checkbox-label"><input type="checkbox" name="active" value="1" @checked($old('active', $promotion->active ?? true))> Offre active</label>
    <p class="muted">Une offre inactive est conservée mais ne s’applique plus.</p>
</section>
<section class="panel" data-promotion-show="discount buy_get"><h2>3. Les articles</h2>
    <p class="muted" data-promotion-show="discount">Les articles dont le prix baisse.</p>
    <p class="muted" data-promotion-show="buy_get">Les articles à acheter pour profiter de l’offre.</p>
    <div class="promotion-target">
        <div data-promotion-show="buy_get"><label>Nombre à acheter<input type="number" name="buy_quantity" min="1" max="20" value="{{ $old('buy_quantity', $promotion->buy_quantity ?? 1) }}"></label></div>
        @include('restaurant.admin.promotion-target', ['prefix' => 'target', 'kind' => $old('target_type', $promotion->target_type ?? 'all'), 'id' => $promotion->target_id, 'label' => 'Articles concernés', 'same' => false])
    </div>
    <div data-promotion-show="buy_get">
        <h3>Ce que le client reçoit</h3>
        <div class="promotion-target">
            <div><label>Nombre d’articles offerts ou remisés<input type="number" name="reward_quantity" min="1" max="20" value="{{ $old('reward_quantity', $promotion->reward_quantity ?? 1) }}"></label></div>
            @include('restaurant.admin.promotion-target', ['prefix' => 'reward', 'kind' => $rewardType, 'id' => $promotion->reward_target_id, 'label' => 'Parmi', 'same' => true])
        </div>
        <p class="muted">Le client doit ajouter l’article à son panier ; le moins cher est offert en premier. Avec « Les mêmes articles », « 1 acheté = 1 offert » demande 2 articles au panier.</p>
    </div>
    <p class="muted">Avec « Toute la carte », la remise s’applique aussi aux menus et formules. Avec une catégorie ou un plat, seuls les plats commandés à la carte sont concernés. Les offres groupées gardent toujours leur propre prix.</p>
</section>
<section class="panel"><h2><span data-promotion-show="discount buy_get">4.</span><span data-promotion-show="order">3.</span> La remise</h2>
    <div class="two-fields">
        <label>Type de remise<select name="value_type"><option value="percent" @selected($old('value_type', $promotion->value_type ?? 'percent') === 'percent')>Pourcentage (%)</option><option value="amount" @selected($old('value_type', $promotion->value_type) === 'amount')>Montant (€)</option></select></label>
        <label>Valeur<input name="value" inputmode="decimal" value="{{ $old('value', $value) }}" required placeholder="10"></label>
    </div>
    <p class="muted" data-promotion-show="buy_get">100 % = article offert ; 50 % = article à moitié prix.</p>
    <p class="muted" data-promotion-show="discount">Remise appliquée à chaque article ; si plusieurs remises concernent un même article, seule la plus avantageuse s’applique.</p>
    <p class="muted" data-promotion-show="order">Remise appliquée sur le total, après les autres offres. Si plusieurs remises sur la commande sont possibles, seule la plus avantageuse s’applique.</p>
</section>
<section class="panel"><h2>Conditions</h2>
    <div class="two-fields">
        <label>Montant minimum du panier en euros (facultatif)<input name="min_total" inputmode="decimal" value="{{ $old('min_total', $promotion->min_total ? number_format($promotion->min_total / 100, 2, ',', '') : '') }}" placeholder="30"></label>
        <label data-promotion-show="buy_get">Nombre de fois maximum par commande (facultatif)<input type="number" name="max_per_order" min="1" max="50" value="{{ $old('max_per_order', $promotion->max_per_order) }}" placeholder="Sans limite"></label>
    </div>
    <div class="two-fields">
        <label>Début (facultatif)<input type="date" name="starts_on" value="{{ $old('starts_on', $promotion->starts_on?->format('Y-m-d')) }}"></label>
        <label>Fin incluse (facultatif)<input type="date" name="ends_on" value="{{ $old('ends_on', $promotion->ends_on?->format('Y-m-d')) }}"></label>
    </div>
    <p class="muted">Les dates et les jours s’appliquent au jour de retrait de la commande.</p>
    <input type="hidden" name="limit_weekdays" value="0">
    <label class="checkbox-label"><input type="checkbox" name="limit_weekdays" value="1" data-weekday-toggle @checked($limitDays)> Valable uniquement certains jours</label>
    <fieldset class="weekday-picker" data-weekday-days @if(!$limitDays) hidden @endif><legend>Jours de retrait concernés</legend>
        @foreach(\App\Models\CatalogItem::WEEKDAYS as $number => $day)<label class="weekday-chip"><input type="checkbox" name="available_weekdays[]" value="{{ $number }}" @checked(in_array($number, $old('available_weekdays', $promotion->weekdays() ?? [])))><span>{{ ucfirst($day) }}</span></label>@endforeach
    </fieldset>
    <button class="button full">{{ $promotion->exists ? 'Enregistrer l’offre' : 'Créer l’offre' }}</button>
</section>
</form>
@if($promotion->exists)
<details class="panel category-delete"><summary>Supprimer cette offre</summary><p>Les commandes déjà passées gardent leur remise. Pour l’arrêter seulement un temps, décochez plutôt « Offre active ».</p>
<form method="post" action="{{ route('admin.promotions.delete', $promotion) }}">@csrf @method('DELETE')<button class="button small secondary">Confirmer la suppression</button></form></details>
@endif
</x-restaurant-layout>
