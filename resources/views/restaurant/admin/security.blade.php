<x-restaurant-layout title="Sécurité du compte" :admin="true">
<div class="section-heading"><div><p class="eyebrow">VOTRE COMPTE</p><h1>Double authentification</h1></div></div>

@if($state !== 'enabled' && $required)
<div class="notice error" role="alert"><strong>Obligatoire pour accéder à l’administration.</strong> Les commandes, les coordonnées de vos clients et les remboursements sont protégés par un code à usage unique en plus du mot de passe. Activez la double authentification pour continuer.</div>
@elseif($state !== 'enabled')
<div class="notice" role="status"><strong>Facultative, mais recommandée.</strong> Vous pouvez utiliser l’administration sans elle ; l’activer protège les commandes, les coordonnées de vos clients et les remboursements même si votre mot de passe est volé.</div>
@endif

<div class="checkout-grid">
@if($state === 'off')
<section class="panel">
    <h2>Activer la double authentification</h2>
    <p>À chaque connexion, en plus de votre mot de passe, vous saisirez un code à 6 chiffres généré par une application sur votre téléphone. Un mot de passe volé ne suffit plus pour entrer.</p>
    <p class="muted">Installez d’abord une application d’authentification : Google Authenticator, Microsoft Authenticator, 1Password, Bitwarden…</p>
    <form method="post" action="{{ route('admin.security.enable') }}">@csrf<button class="button">Commencer l’activation</button></form>
</section>
@elseif($state === 'pending')
<section class="panel">
    <h2>1. Scannez ce QR code</h2>
    <p>Dans votre application d’authentification, choisissez « Ajouter un compte », puis scannez :</p>
    <div style="background:#fff;padding:12px;display:inline-block;border-radius:8px;line-height:0">{!! $qrCode !!}</div>
    <p class="muted">Impossible de scanner ? Saisissez cette clé dans l’application :<br><code style="font-size:1.05em;letter-spacing:.08em;user-select:all">{{ trim(chunk_split($secret, 4, ' ')) }}</code></p>
    <form method="post" action="{{ route('admin.security.enable') }}">@csrf<p class="muted">Changement de téléphone en cours de route ?</p><button class="button secondary small">Générer un nouveau QR code</button></form>
</section>
<form class="panel" method="post" action="{{ route('admin.security.confirm') }}">@csrf
    <h2>2. Saisissez le code affiché</h2>
    <p>L’application affiche un code à 6 chiffres qui change toutes les 30 secondes.</p>
    <label>Code à 6 chiffres<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus></label>
    <button class="button">Activer la double authentification</button>
</form>
@else
<section class="panel">
    <h2>Double authentification active</h2>
    <p>Un code de votre application d’authentification vous est demandé à chaque connexion.</p>
    @if($recoveryCodes !== [])
        <h3>Vos codes de secours</h3>
        <p>Notez-les ou imprimez-les maintenant et rangez-les en lieu sûr : <strong>ils ne seront plus affichés</strong>. Chacun permet une seule connexion si vous perdez votre téléphone.</p>
        <ul style="columns:2;font-family:ui-monospace,monospace;font-size:1.05em;list-style:none;padding:0">
            @foreach($recoveryCodes as $code)<li style="user-select:all">{{ $code }}</li>@endforeach
        </ul>
        <button type="button" class="button secondary small" onclick="window.print()">Imprimer les codes</button>
    @endif
</section>
<section class="panel">
    <h2>Codes de secours</h2>
    <p>Codes perdus ou presque tous utilisés ? Créez-en de nouveaux : les anciens cessent aussitôt de fonctionner.</p>
    <form method="post" action="{{ route('admin.security.codes') }}">@csrf<button class="button secondary">Créer de nouveaux codes de secours</button></form>
    <h2 style="margin-top:2rem">Désactiver</h2>
    <p>{{ $required ? 'Sans double authentification, l’administration vous sera fermée jusqu’à sa réactivation. Pour changer de téléphone, désactivez puis réactivez-la aussitôt.' : 'Votre compte ne sera plus protégé que par son mot de passe.' }}</p>
    <form method="post" action="{{ route('admin.security.disable') }}" data-confirm="Désactiver la double authentification ?">@csrf @method('DELETE')<button class="button secondary">Désactiver la double authentification</button></form>
</section>
@endif
</div>
</x-restaurant-layout>
