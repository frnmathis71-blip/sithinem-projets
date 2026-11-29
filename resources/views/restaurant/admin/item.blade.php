@php($archived = $archived ?? false)
<x-restaurant-layout :title="$archived ? 'Restaurer un article' : 'Éditer la carte'" :admin="true">
    <div class="section-heading"><div><p class="eyebrow">{{ $archived ? 'RETOUR SUR LA CARTE' : 'LE SOIN DU DÉTAIL' }}</p><h1>{{ $archived ? 'Restaurer '.$item->name : ($item->exists ? 'Modifier '.$item->name : ['product' => 'Nouveau plat', 'menu' => 'Nouveau menu', 'offer' => 'Nouvelle offre'][$kind]) }}</h1></div>@if($archived)<a href="{{ route('admin.archives') }}">← Retour aux archives</a>@else<a href="{{ route('admin.card') }}">← Retour à la carte</a>@endif</div>
    @if($kind === 'offer' && !$item->exists && !$archived)@include('restaurant.admin.offer-tabs', ['active' => 'grouped'])@endif
    @if($archived)<p class="notice">{{ $kind === 'offer' ? 'Cette offre est archivée' : 'Ce plat est archivé' }} depuis le {{ $item->deleted_at?->timezone('Europe/Paris')->format('d/m/Y') }}. Vérifiez ou modifiez les informations ci-dessous{{ $kind === 'offer' ? ', notamment la période de validité et la composition,' : '' }} puis restaurez-{{ $kind === 'offer' ? 'la' : 'le' }} : {{ $kind === 'offer' ? 'elle sera' : 'il sera' }} de nouveau proposé{{ $kind === 'offer' ? 'e' : '' }} à la vente si {{ $kind === 'offer' ? 'elle est disponible' : 'il est disponible' }}.</p>@endif
    <form data-unsaved-warning method="post" action="{{ $archived ? route('admin.archives.restore', [$kind, $item->id]) : route('admin.catalog.save', [$kind, $item->id]) }}" enctype="multipart/form-data" class="checkout-grid">
        @csrf
        <section class="panel">
            <h2>Présentation</h2>
            <label>Nom<input name="name" value="{{ old('name', $item->name) }}" required maxlength="255"></label>
            <label>Nom en laotien <small>(facultatif, ticket laotien)</small><input name="name_lo" lang="lo" value="{{ old('name_lo', $item->name_lo) }}" maxlength="255" placeholder="ເຝີ"></label>
            <label>Description<textarea name="description" rows="4" maxlength="5000">{{ old('description', $item->description) }}</textarea></label>
            <div class="two-fields">
                <label>Prix en euros<input name="price" inputmode="decimal" value="{{ old('price', $item->exists ? number_format($item->price / 100, 2, '.', '') : '') }}" placeholder="12,50" data-base-price @required(!old('has_variants', $item->has_variants ?? false))></label>
                <label>Disponibilité<select name="available"><option value="1" @selected(old('available', $item->available ?? true))>Disponible</option><option value="0" @selected(!old('available', $item->available ?? true))>Indisponible</option></select></label>
            </div>
            @if($kind === 'product')
                @php($saleCategories = $categories->where('menu_only', false))
                <label>Type de plat<select name="category_id" data-product-category><option value="">Sans catégorie</option>@foreach(\App\Models\Category::LABELS as $code => $label)@php($typed = $saleCategories->firstWhere('code', $code))@php($value = $typed?->id ?? 'type:'.$code)<option value="{{ $value }}" @selected((string) old('category_id', $item->category_id) === (string) $value)>{{ $label }}</option>@endforeach<optgroup label="Catégories personnalisées">@foreach($saleCategories->filter(fn($category) => !$category->code || $saleCategories->firstWhere('code', $category->code)?->id !== $category->id) as $category)<option value="{{ $category->id }}" @selected((string) old('category_id', $item->category_id) === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup>@if($categories->where('menu_only', true)->isNotEmpty())<optgroup label="Réservées aux menus">@foreach($categories->where('menu_only', true) as $category)<option value="{{ $category->id }}" data-menu-only="1" data-menu-type="{{ $category->menu_type_id }}" @selected((string) old('category_id', $item->category_id) === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup>@endif</select></label>
                <p class="notice" data-menu-only-note @if(!$item->menuOnly()) hidden @endif>Uniquement en menu : ce produit n’apparaît pas sur la carte et ne se vend jamais seul. Il est proposé dans les étapes des menus qui puisent dans sa catégorie (menu enfant…). Son prix ci-dessus n’est pas facturé : seul le supplément éventuel s’ajoute au prix du menu.</p>
                <label>Supplément dans un menu à étapes, en euros<input name="menu_supplement" inputmode="decimal" value="{{ old('menu_supplement', number_format(($item->menu_supplement ?? 0) / 100, 2, '.', '')) }}" placeholder="0,00"></label>
                <p class="muted">Ajouté au prix du menu quand le client choisit ce produit dans une étape (0 € par défaut). Ce choix s’applique aussi à ses déclinaisons.</p>
                <label>Afficher dans la catégorie<select name="display_category_id"><option value="">Celle de son type de plat</option>@foreach($saleCategories as $category)<option value="{{ $category->id }}" @selected((string) old('display_category_id', $item->display_category_id) === (string) $category->id)>{{ $category->name }}</option>@endforeach</select></label>
                <p class="muted">Le type de plat règle les accompagnements et les formules ; la catégorie d’affichage choisit la rubrique de la carte (par exemple un plat du chef affiché dans « Desserts »).</p>
                <input type="hidden" name="offer_only" value="0">
                <label class="checkbox-label"><input type="checkbox" name="offer_only" value="1" @checked(old('offer_only', $item->offer_only ?? false))> Réserver ce produit aux offres</label>
                <p class="muted">Il ne sera pas vendu seul ni inclus dans un menu classique. Ce choix s’applique aussi à ses déclinaisons.</p>
                <input type="hidden" name="veggie" value="0">
                <label class="checkbox-label"><input type="checkbox" name="veggie" value="1" @checked(old('veggie', $item->veggie ?? false))> <img class="veggie-logo" src="{{ asset('images/veggie.svg') }}" alt=""> Plat veggie</label>
                <p class="muted">Le logo veggie s’affiche dans la description du plat sur la carte. Pour un plat à déclinaisons, cochez plutôt les déclinaisons concernées.</p>
                @php($allergensKnown = (bool) old('allergens_known', $item->exists ? $item->allergens !== null : false))
                @php($allergenChoice = old('allergens', $item->allergens ?? []))
                <fieldset class="allergen-fields">
                    <legend>Allergènes</legend>
                    <input type="hidden" name="allergens_known" value="0"><label class="switch-row"><input type="checkbox" role="switch" name="allergens_known" value="1" @checked($allergensKnown)><span><strong>Allergènes renseignés pour ce plat</strong><small>Cochez ci-dessous ceux qui entrent dans la recette (aucun coché = aucun des 14). Tant que ce n’est pas activé, le plat est masqué quand un client filtre la carte par allergène. Les déclinaisons suivent le plat.</small></span></label>
                    <div class="allergen-chips">@foreach(\App\Models\Product::ALLERGENS as $code => $label)<label class="allergen-chip"><input type="checkbox" name="allergens[]" value="{{ $code }}" @checked(in_array($code, $allergenChoice, true))> {{ $label }}</label>@endforeach</div>
                </fieldset>
            @endif
            @php($limitDays = (bool) old('limit_weekdays', $item->weekdays() !== null))
            <input type="hidden" name="limit_weekdays" value="0">
            <label class="checkbox-label"><input type="checkbox" name="limit_weekdays" value="1" data-weekday-toggle @checked($limitDays)> Valable uniquement certains jours</label>
            <fieldset class="weekday-picker" data-weekday-days @if(!$limitDays) hidden @endif><legend>Jours de retrait possibles</legend>
                @foreach(\App\Models\CatalogItem::WEEKDAYS as $number => $day)<label class="weekday-chip"><input type="checkbox" name="available_weekdays[]" value="{{ $number }}" @checked(in_array($number, old('available_weekdays', $item->weekdays() ?? [])))><span>{{ ucfirst($day) }}</span></label>@endforeach
                <p class="muted">{{ $kind === 'offer' ? 'L’offre' : 'Le plat' }} reste visible sur la carte avec la mention « Uniquement le … », mais ne peut être retiré que ces jours-là.@if($kind === 'product') Ce choix s’applique aussi aux déclinaisons.@endif</p>
            </fieldset>
            <label>Photo · JPG, PNG ou WebP · 20 Mo maximum · compression automatique<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
            @if($item->image)<img class="edit-image" src="{{ Storage::disk('public')->url($item->image) }}" alt="Photo actuelle"><label class="checkbox-label"><input type="checkbox" name="remove_image" value="1"> Retirer la photo</label>@endif
            <button class="button full">{{ $archived ? 'Enregistrer et restaurer' : 'Enregistrer' }} {{ ['product' => 'le plat', 'menu' => 'le menu', 'offer' => 'l’offre'][$kind] }}</button>
        </section>
        <section class="panel">
            @if($kind === 'product')
                <h2>Déclinaisons du plat</h2>
                <details class="panel" data-sides-panel @if($item->menuOnly()) open @endif><summary>Accompagnements autorisés</summary>
                <div data-sides-classic @if($item->menuOnly()) hidden @endif><p>Dans les menus, le plat classique exige un accompagnement. À la carte, il est facultatif. Le plat du chef inclut déjà sa garniture et ignore ces restrictions. Ce réglage est partagé par les déclinaisons.</p>
                <input type="hidden" name="restricted_sides" value="0"><label class="checkbox-label"><input type="checkbox" name="restricted_sides" value="1" @checked(old('restricted_sides', $item->restricted_sides))> Limiter aux accompagnements cochés</label></div>
                <p data-sides-menu-only @if(!$item->menuOnly()) hidden @endif>Plat réservé aux menus : cochez les accompagnements que le client pourra choisir avec ce plat. Si vous n’en cochez aucun, tous les accompagnements du menu sont proposés.</p>
                @foreach($products->filter(fn($p) => $p->categoryCode() === 'side') as $side)<label class="checkbox-label" data-side-choice data-menu-only="{{ $side->menuOnly() ? '1' : '0' }}" data-menu-type="{{ $side->menuTypeId() }}" @if($side->menuOnly() !== $item->menuOnly() || $side->menuTypeId() !== $item->menuTypeId()) hidden @endif><input type="checkbox" name="compatible_side_ids[]" value="{{ $side->id }}" @checked(in_array($side->id, old('compatible_side_ids', $item->compatible_side_ids ?? []))) @disabled($side->menuOnly() !== $item->menuOnly() || $side->menuTypeId() !== $item->menuTypeId())> {{ $side->displayName() }}</label>@endforeach
                <p class="muted" data-sides-classic @if($item->menuOnly()) hidden @endif>Restriction activée sans choix : le plat sera uniquement disponible seul à la carte.</p></details>
                <input type="hidden" name="has_variants" value="0">
                <label class="checkbox-label"><input type="checkbox" name="has_variants" value="1" data-variants-toggle @checked(old('has_variants', $item->has_variants ?? false))> Proposer plusieurs déclinaisons</label>
                <p class="muted">Exemples : « Petite », « Grande », « Poulet », « Grand · légumes ». Chaque déclinaison a son propre prix. Le client choisit une déclinaison avant de l’ajouter au panier.</p>
                @php($variantRows = old('variants', $item->exists ? $item->variants->map(fn($variant) => ['id' => $variant->id, 'label' => $variant->variant_label, 'price' => number_format($variant->price / 100, 2, '.', ''), 'available' => $variant->available ? '1' : '0', 'veggie' => $variant->veggie, 'image' => $variant->image])->all() : []))
                @php($variantRows = $variantRows ?: [['id' => '', 'label' => '', 'price' => '', 'available' => '1']])
                <div data-variants-panel>
                    <div data-variant-rows>@foreach($variantRows as $index => $variant)@include('restaurant.admin.variant-fields', ['index' => $index, 'variant' => $variant])@endforeach</div>
                    <button type="button" class="button secondary small" data-add-variant>Ajouter une déclinaison +</button>
                    <p class="muted">Retirer une déclinaison la désactive pour les prochains achats. Les commandes existantes sont conservées.</p>
                </div>
                <template data-variant-template>@include('restaurant.admin.variant-fields', ['index' => '__INDEX__', 'variant' => ['id' => '', 'label' => '', 'price' => '', 'available' => '1']])</template>
            @else
                <h2>Composition</h2>
                <p class="muted">Choisissez les produits et leurs quantités. Pour un plat à déclinaisons, sélectionnez la déclinaison précise.</p>
                @foreach($products as $product)<label class="composition-row"><span>{{ $product->displayName() }}{{ $product->offer_only ? ' · réservé aux offres' : '' }}{{ !$product->available ? ' · indisponible' : '' }}</span><input class="quantity" name="composition[{{ $product->id }}]" type="number" min="0" max="50" value="{{ old('composition.'.$product->id, $composition[$product->id] ?? 0) }}"></label>@endforeach
                @if($kind === 'offer')
                    <div class="offer-product-create">
                        <input type="hidden" name="create_offer_product" value="0">
                        <label class="checkbox-label"><input type="checkbox" name="create_offer_product" value="1" data-offer-product-toggle @checked(old('create_offer_product', false))> Créer un produit spécialement pour cette offre</label>
                        <div data-offer-product-fields>
                            <p class="muted">Ce nouveau produit ne sera pas ajouté à la carte classique. Il sera inclus dans cette offre à l’enregistrement.</p>
                            <label>Nom du produit spécifique<input name="offer_product[name]" value="{{ old('offer_product.name') }}" maxlength="255"></label>
                            <label>Description du produit spécifique<textarea name="offer_product[description]" rows="2" maxlength="5000">{{ old('offer_product.description') }}</textarea></label>
                            <div class="two-fields"><label>Prix de référence en euros<input name="offer_product[price]" value="{{ old('offer_product.price') }}" inputmode="decimal" placeholder="8,50"></label><label>Quantité incluse<input name="offer_product[quantity]" type="number" min="1" max="50" value="{{ old('offer_product.quantity', 1) }}"></label></div>
                            <p class="muted">Le prix facturé reste le prix global de l’offre.</p>
                        </div>
                    </div>
                    <h2 class="mt-6">Période de validité</h2>
                    <label>Début<input type="datetime-local" name="starts_at" required value="{{ old('starts_at', $item->starts_at?->timezone('Europe/Paris')->format('Y-m-d\TH:i') ?? now('Europe/Paris')->format('Y-m-d\TH:i')) }}"></label>
                    <input type="hidden" name="no_end_date" value="0">
                    <label class="checkbox-label"><input type="checkbox" name="no_end_date" value="1" data-no-end-date @checked(old('no_end_date', $item->exists && $item->ends_at === null))> Pas de date de fin</label>
                    <label>Fin<input type="datetime-local" name="ends_at" data-offer-end @required(!old('no_end_date', $item->exists && $item->ends_at === null)) value="{{ old('ends_at', $item->ends_at?->timezone('Europe/Paris')->format('Y-m-d\TH:i')) }}"></label>
                    <p class="muted">Heure de Paris. Vous pouvez arrêter une offre sans date de fin en la rendant indisponible.</p>
                @endif
            @endif
        </section>
    </form>
    @if($item->exists && !$archived)<form class="mt-6" method="post" action="{{ route('admin.catalog.archive', [$kind, $item->id]) }}">@csrf @method('DELETE')<button class="text-button">Archiver cet article</button><p class="muted">Il ne sera plus proposé à la vente. Les anciennes commandes seront conservées et vous pourrez le restaurer depuis les <a href="{{ route('admin.archives') }}">archives</a>.</p></form>@endif
</x-restaurant-layout>
