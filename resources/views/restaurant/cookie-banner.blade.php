@if(!in_array(request()->cookie('site_cookie_choice'), ['v1:accepted', 'v1:rejected'], true) && !request()->routeIs('cookies'))
<aside class="cookie-banner" aria-labelledby="cookie-title">
<div class="cookie-head"><span class="cookie-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3a9 9 0 1 0 9 9 3 3 0 0 1-3.5-3A3 3 0 0 1 14 5.5 3 3 0 0 1 12 3Z"/><circle cx="8.5" cy="10.5" r=".9"/><circle cx="10" cy="15.5" r=".9"/><circle cx="15" cy="14.5" r=".9"/></svg></span>
<div><p class="cookie-eyebrow">Confidentialité</p><h2 id="cookie-title">Vos préférences de cookies</h2></div></div>
<p>Seuls les cookies nécessaires au panier, à la connexion et à la sécurité sont utilisés. Aucun traceur publicitaire ni mesure d’audience n’est actif.</p>
@include('restaurant.legal.cookie-form')
<a class="cookie-details" href="{{ route('cookies') }}">Détails et paramètres</a></aside>
@endif
