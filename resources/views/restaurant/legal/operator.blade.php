@if(!config('site.operator') || !config('site.address') || !config('site.privacy_email') || !config('site.host'))
<p class="notice">Document en cours de finalisation : les informations de l’exploitant et de l’hébergement doivent être complétées avant l’ouverture du service.</p>
@endif
<p>Exploitant : {{ config('site.operator') ?: 'À renseigner' }}<br>Adresse : {{ config('site.address') ?: 'À renseigner' }}<br>Contact : {{ config('site.privacy_email') ?: 'À renseigner' }}<br>Hébergement : {{ config('site.host') ?: 'À renseigner' }}</p>
