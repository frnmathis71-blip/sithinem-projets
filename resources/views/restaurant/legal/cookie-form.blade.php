<form method="post" action="{{ route('cookies.save') }}" class="inline-form">@csrf
<button class="button secondary" name="choice" value="rejected" aria-label="Refuser les cookies facultatifs">Refuser<span class="cookie-extra">&nbsp;les cookies facultatifs</span></button>
<button class="button secondary" name="choice" value="accepted" aria-label="Accepter les cookies facultatifs">Accepter<span class="cookie-extra">&nbsp;les cookies facultatifs</span></button>
</form>
