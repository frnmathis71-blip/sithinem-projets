@php($date = fn ($model) => $model->deleted_at?->timezone('Europe/Paris')->format('d/m/Y'))
@php($used = fn (string $kind, int $id) => ($count = $orders[$kind][$id] ?? 0) === 0 ? 'Jamais commandé' : 'Dans '.$count.' commande'.($count > 1 ? 's' : ''))
<x-restaurant-layout title="Archives" :admin="true">
    <div class="section-heading">
        <div><p class="eyebrow">RIEN NE SE PERD</p><h1>Archives</h1><p>Plats, offres et formules retirés de la vente. Les anciennes commandes les conservent tels qu’ils ont été vendus. Restaurez-les après les avoir vérifiés ou modifiés.</p></div>
        <a href="{{ route('admin.card') }}">← Retour à la carte</a>
    </div>

    <section class="card-group">
        <div class="section-heading"><h2>Formules de menu</h2><span class="muted">{{ $formulas->count() }} archivée(s)</span></div>
        <div class="order-list">@forelse($formulas as $rule)
            <div class="panel order-summary"><div><h3>{{ $rule->label() }}</h3><p>{{ $rule->categoryLabel() }}</p><span class="badge">Archivée le {{ $date($rule) }}</span> <span class="badge">{{ $used('formula', $rule->id) }}</span></div><strong>{{ number_format($rule->price / 100, 2, ',', ' ') }} € <a class="button small" href="{{ route('admin.archives.show', ['formula', $rule->id]) }}">Restaurer</a></strong></div>
        @empty<p class="muted">Aucune formule archivée.</p>@endforelse</div>
    </section>

    <section class="card-group">
        <div class="section-heading"><h2>Plats et articles</h2><span class="muted">{{ $products->count() }} archivé(s)</span></div>
        <div class="order-list">@forelse($products as $product)
            <div class="panel order-summary"><div><h3>{{ $product->name }}</h3>@if($product->description && trim($product->description) !== trim($product->name))<p>{{ Str::limit($product->description, 100) }}</p>@endif<span class="badge">Archivé le {{ $date($product) }}</span> <span class="badge">{{ $used('product', $product->id) }}</span>@if($product->offer_only) <span class="badge">Réservé aux offres</span>@endif</div><strong>{{ $product->has_variants ? 'À partir de ' : '' }}{{ number_format($product->price / 100, 2, ',', ' ') }} € <a class="button small" href="{{ route('admin.archives.show', ['product', $product->id]) }}">Restaurer</a></strong></div>
        @empty<p class="muted">Aucun plat archivé.</p>@endforelse</div>
    </section>

    <section class="card-group">
        <div class="section-heading"><h2>Offres</h2><span class="muted">{{ $offers->count() }} archivée(s)</span></div>
        <div class="order-list">@forelse($offers as $offer)
            <div class="panel order-summary"><div><h3>{{ $offer->name }}</h3><p>{{ $offer->ends_at ? 'Prévue jusqu’au '.$offer->ends_at->timezone('Europe/Paris')->format('d/m/Y à H:i') : 'Sans date de fin' }}</p><span class="badge">Archivée le {{ $date($offer) }}</span> <span class="badge">{{ $used('offer', $offer->id) }}</span></div><strong>{{ number_format($offer->price / 100, 2, ',', ' ') }} € <a class="button small" href="{{ route('admin.archives.show', ['offer', $offer->id]) }}">Restaurer</a></strong></div>
        @empty<p class="muted">Aucune offre archivée.</p>@endforelse</div>
    </section>
</x-restaurant-layout>
