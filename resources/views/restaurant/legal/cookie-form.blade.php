<form method="post" action="{{ route('cookies.save') }}" class="inline-form cookie-form">@csrf
<button class="button secondary cookie-refuse" name="choice" value="rejected" aria-label="Refuser les cookies facultatifs">Refuser<span class="cookie-extra">&nbsp;les cookies facultatifs</span></button>
<button class="button cookie-accept" name="choice" value="accepted" aria-label="Accepter les cookies facultatifs">Accepter<span class="cookie-extra">&nbsp;les cookies facultatifs</span></button>
</form>
