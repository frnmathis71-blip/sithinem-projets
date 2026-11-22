<div class="product-row-item" data-sort-id="{{ $product->id }}" draggable="true">
<span class="drag-handle" title="Glisser pour changer l’ordre sur la carte" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="6" r="1.6"/><circle cx="15" cy="6" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="18" r="1.6"/><circle cx="15" cy="18" r="1.6"/></svg></span>
<a class="panel order-summary product-row" href="{{ route('admin.catalog.edit', ['product', $product->id]) }}">
    @php($photo = $product->image ?: $product->variants->first(fn ($variant) => $variant->image)?->image)
    @if($photo)<img class="row-thumb" src="{{ Storage::disk('public')->url($photo) }}" alt="" loading="lazy">@else<span class="row-thumb placeholder" aria-hidden="true">{{ mb_substr($product->name, 0, 1) }}</span>@endif
    <div><h3>{{ $product->name }}</h3>@if($product->weekdayLabel())<span class="badge weekday">{{ $product->weekdayLabel() }}</span>@endif@if($product->display_category_id && $product->display_category_id !== (int) $product->category_id && isset(\App\Models\Category::LABELS[$product->categoryCode() ?? '']))<span class="badge">{{ \App\Models\Category::LABELS[$product->categoryCode()] }}</span>@endif
        @if($product->has_variants)<div class="variant-summary">@foreach($product->variants as $variant)<span>{{ $variant->variant_label }} · {{ number_format($variant->price / 100, 2, ',', ' ') }} €{{ !$variant->available ? ' · indisponible' : '' }}</span>@endforeach</div>@elseif($product->description && trim($product->description) !== trim($product->name))<p>{{ Str::limit($product->description, 100) }}</p>@endif
    </div>
    <span @class(['badge', 'danger' => !$product->available])>{{ $product->available ? ($product->has_variants ? $product->variants->count().' déclinaisons' : 'En vente') : 'Indisponible' }}</span>
    <strong>{{ $product->has_variants ? 'À partir de ' : '' }}{{ number_format($product->price / 100, 2, ',', ' ') }} € <span class="row-edit">Modifier</span></strong>
</a>
<div class="product-row-tools">
<form method="post" action="{{ route('admin.card.availability', $product) }}" data-stock-form>@csrf @method('PATCH')<input type="hidden" name="available" value="{{ $product->available ? 0 : 1 }}"><button type="submit" class="stock-toggle" role="switch" aria-checked="{{ $product->available ? 'true' : 'false' }}" aria-label="{{ $product->name }} en vente"><span aria-hidden="true"></span><b>{{ $product->available ? 'En vente' : 'En rupture' }}</b></button></form>
<span class="sort-buttons"><button type="button" data-sort-move="-1" aria-label="Monter {{ $product->name }}">↑</button><button type="button" data-sort-move="1" aria-label="Descendre {{ $product->name }}">↓</button></span>
</div>
</div>
