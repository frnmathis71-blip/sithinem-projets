<x-restaurant-layout title="Rechercher une commande" :admin="true">
<div class="section-heading"><div><p class="eyebrow">RECHERCHE</p><h1>Rechercher une commande</h1></div></div>
<form class="panel search-page-form" method="get" action="{{ route('admin.search') }}" role="search"><label for="search-page-q">Numéro, nom ou téléphone</label><div class="inline-form"><input id="search-page-q" type="search" name="q" value="{{ $term }}" placeholder="12, 12-221126, Dupont, 06 12…" autofocus><button class="button">Rechercher</button></div><p class="muted">« 12 » trouve les commandes N°12 des derniers jours, « 221126 » toutes celles du 22/11/2026.</p></form>
@if($term !== '')
<ul class="search-results panel">
@forelse($results as $result)
<li><a href="{{ $result['url'] }}"><strong class="search-label">{{ $result['label'] }}</strong><span><b>{{ $result['customer'] }}</b><small>{{ $result['pickup'] }} · {{ $result['number'] }}</small></span><span class="badge status-{{ $result['status_key'] }}">{{ $result['status'] }}</span><span class="search-total">{{ $result['total'] }}</span></a></li>
@empty<li class="search-empty">Aucune commande ne correspond à « {{ $term }} ».</li>@endforelse
</ul>
@endif
</x-restaurant-layout>
