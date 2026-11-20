<x-restaurant-layout title="Allergènes"><article class="panel legal-page allergen-page"><h1>Tableau des allergènes</h1>
<p>Retrouvez ci-dessous les allergènes à déclaration obligatoire présents dans nos plats et desserts. <strong>●</strong> signifie que l’allergène entre dans la recette ; « — » qu’il n’y entre pas.</p>
@foreach(config('allergens.tables') as $table)
<h2 id="allergenes-{{ \Illuminate\Support\Str::slug($table['title']) }}">{{ $table['title'] }}</h2>
<div class="allergen-scroll" role="region" aria-labelledby="allergenes-{{ \Illuminate\Support\Str::slug($table['title']) }}" tabindex="0">
<table class="allergen-table">
<thead><tr><th scope="col">{{ $table['title'] }}</th>@foreach($table['allergens'] as $allergen)<th scope="col">{{ $allergen }}</th>@endforeach</tr></thead>
<tbody>
@foreach($table['dishes'] as $dish => $present)
<tr><th scope="row">{{ $dish }}</th>@foreach($table['allergens'] as $index => $allergen)@if($present[$index] ?? false)<td class="allergen-yes"><span aria-hidden="true">●</span><span class="sr-only">Contient : {{ $allergen }}</span></td>@else<td class="allergen-no"><span aria-hidden="true">—</span><span class="sr-only">Sans {{ mb_strtolower($allergen) }}</span></td>@endif @endforeach</tr>
@endforeach
</tbody>
</table>
</div>
@endforeach
<h2>Bon à savoir</h2>
<p>Nos plats sont préparés dans une cuisine où sont manipulés l’ensemble de ces allergènes, ainsi que d’autres (céleri, moutarde, sulfites, lupin, mollusques) : des traces ne peuvent pas être exclues. Les recettes et les produits de nos fournisseurs peuvent évoluer.</p>
<p>En cas d’allergie ou d’intolérance, <strong>signalez-la dans le message de votre commande</strong> et n’hésitez pas à <a href="{{ route('contact') }}">nous contacter</a> avant de commander : notre équipe vous renseignera sur la composition exacte de chaque plat.</p>
<p class="muted">Informations mises à jour le {{ \Illuminate\Support\Carbon::parse(config('allergens.updated_at'))->translatedFormat('j F Y') }}.</p>
</article></x-restaurant-layout>
