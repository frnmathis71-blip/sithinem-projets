<x-restaurant-layout title="Mentions légales">
<article class="panel legal-page"><h1>Mentions légales</h1>
@if(!config('site.operator') || !config('site.address') || !config('site.privacy_email') || !config('site.host') || !config('site.siret') || !config('site.publication_director'))
<p class="notice">Document en cours de finalisation : les informations de l’éditeur et de l’hébergeur doivent être complétées avant l’ouverture du service.</p>
@endif
<h2>Éditeur du site</h2>
<p>{{ config('site.operator') ?: 'À renseigner' }}<br>Adresse : {{ config('site.address') ?: 'À renseigner' }}<br>SIRET : {{ config('site.siret') ?: 'À renseigner' }}<br>Contact : {{ config('site.privacy_email') ?: 'À renseigner' }}</p>
<p>Directeur de la publication : {{ config('site.publication_director') ?: 'À renseigner' }}</p>
<h2>Hébergement</h2><p>{{ config('site.host') ?: 'À renseigner' }}</p>
<h2>Propriété intellectuelle</h2><p>Les textes, photographies, logos et éléments graphiques du site appartiennent à l’éditeur ou sont utilisés avec l’autorisation de leurs titulaires. Toute reproduction sans autorisation est interdite, sauf exception légale.</p>
<h2>Données personnelles</h2><p>Consultez la <a href="{{ route('privacy') }}">politique de confidentialité</a> et la page <a href="{{ route('cookies') }}">cookies</a>.</p></article>
</x-restaurant-layout>
