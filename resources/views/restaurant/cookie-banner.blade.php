{{-- Only necessary cookies are used: a slim notice is enough, without blocking the page. The full choice stays on /cookies. --}}
@if(!in_array(request()->cookie('site_cookie_choice'), ['v1:accepted', 'v1:rejected'], true) && !request()->routeIs('cookies'))
<aside class="cookie-banner" aria-label="Cookies">
<p>Ce site n’utilise que les cookies nécessaires au panier et à la connexion, sans aucun traceur. <a class="cookie-details" href="{{ route('cookies') }}">En savoir plus</a></p>
<form method="post" action="{{ route('cookies.save') }}" class="cookie-form">@csrf<button class="button small" name="choice" value="rejected" aria-label="Compris, fermer ce message sur les cookies">Compris</button></form>
</aside>
@endif
