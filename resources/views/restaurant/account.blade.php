@php
    $user = auth()->user();
    $smsCheck = (bool) config('services.phone_verification.enabled');
    $verification = app(\App\Services\PhoneVerificationService::class);
    $pending = $user->pending_phone;
    $verified = $user->phone && $user->phone_verified_at;
    $hasCart = (array) session('cart', []) !== [];
    // +33612345678 → 06 12 34 56 78, other numbers as stored.
    $displayPhone = fn (?string $phone): string => $phone && preg_match('/^\+33(\d{9})$/', $phone, $m) ? trim(chunk_split('0'.$m[1], 2, ' ')) : (string) $phone;
@endphp
<x-restaurant-layout title="Mon compte">
<div class="section-heading account-heading">
    <div>
        <p class="eyebrow">RAVIS DE VOUS RETROUVER</p>
        <h1>{{ $user->first_name ? 'Bonjour '.$user->first_name : 'Mon compte' }}</h1>
        <p class="muted">Vos informations, votre téléphone et la sécurité de votre compte, au même endroit.</p>
    </div>
    <div class="account-actions">
        <a class="button secondary" href="{{ route('orders.index') }}">Mes commandes</a>
        @if($hasCart)<a class="button" href="{{ route('cart') }}">Finaliser ma commande</a>@endif
    </div>
</div>

<div class="account-grid">
    <form class="panel account-card" method="post" action="{{ route('account.update') }}">
        @csrf @method('PATCH')
        <h2>Mes informations</h2>
        <p class="muted">Elles figurent sur vos commandes pour que le restaurant vous reconnaisse au retrait.</p>
        <div class="two-fields">
            <label>Prénom<input name="first_name" autocomplete="given-name" maxlength="255" value="{{ old('first_name', $user->first_name) }}"></label>
            <label>Nom<input name="name" autocomplete="family-name" maxlength="255" required value="{{ old('name', $user->name) }}"></label>
        </div>
        @unless($smsCheck)
            <label>Téléphone<input name="phone" type="tel" autocomplete="tel" maxlength="30" value="{{ old('phone', $user->phone) }}" placeholder="06 12 34 56 78"></label>
        @endunless
        <button class="button">Enregistrer</button>
    </form>

    @if($smsCheck)
    <section class="panel account-card" id="telephone" aria-labelledby="telephone-title">
        <div class="account-card-head">
            <h2 id="telephone-title">Mon téléphone</h2>
            @if($pending)
                <span class="account-status pending">Code envoyé</span>
            @elseif($verified)
                <span class="account-status ok">Vérifié</span>
            @else
                <span class="account-status todo">À vérifier</span>
            @endif
        </div>
        <p class="muted">Un numéro vérifié permet de payer sur place et au restaurant de vous joindre au sujet de votre commande.</p>

        @if($verification->simulated() && ($simulationCode = $verification->previewCode($pending)))
            <p class="notice">Simulation locale : aucun SMS n’est envoyé. <strong>Code de vérification : <span class="verification-preview">{{ $simulationCode }}</span></strong></p>
        @endif

        @if($verified && !$pending)
            <p class="account-phone">{{ $displayPhone($user->phone) }}</p>
        @endif

        @if($pending)
            <form method="post" action="{{ route('phone.check') }}" class="account-code-form">
                @csrf <x-spam-trap />
                <label for="verification-code">Code reçu par SMS au {{ $displayPhone($pending) }}</label>
                <input id="verification-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,10}" minlength="4" maxlength="10" required autofocus placeholder="6 chiffres" @error('code') aria-invalid="true" aria-describedby="verification-code-error" @enderror>
                @error('code')<p class="field-error" id="verification-code-error">{{ $message }}</p>@enderror
                <button class="button">Valider le code</button>
            </form>
        @endif

        @php $sendForm = !$pending && !$verified; @endphp
        @unless($sendForm)<details class="account-more" @error('phone') open @enderror><summary>{{ $pending ? 'Renvoyer le code ou changer de numéro' : 'Changer de numéro' }}</summary>@endunless
        <form method="post" action="{{ route('phone.send') }}">
            @csrf <x-spam-trap />
            <label for="verification-phone">{{ $verified && !$pending ? 'Nouveau numéro' : 'Numéro de téléphone mobile' }}</label>
            <input id="verification-phone" type="tel" name="phone" autocomplete="tel" maxlength="30" required value="{{ old('phone', $pending ?? ($verified ? '' : $user->phone)) }}" placeholder="06 12 34 56 78" @error('phone') aria-invalid="true" aria-describedby="verification-phone-error" @enderror>
            @error('phone')<p class="field-error" id="verification-phone-error">{{ $message }}</p>@enderror
            <button class="button {{ $sendForm ? '' : 'secondary' }}">{{ $pending ? 'Renvoyer un code' : 'Recevoir un code par SMS' }}</button>
            <p class="muted">Numéros français uniquement (métropole et outre-mer). Une minute minimum entre deux envois.</p>
        </form>
        @unless($sendForm)</details>@endunless
    </section>
    @endif

    <section class="panel account-card">
        <h2>Connexion &amp; sécurité</h2>
        <ul class="account-links">
            <li><a href="{{ route('profile.edit') }}"><span><strong>Adresse e-mail</strong><small>{{ $user->email }}</small></span><span aria-hidden="true">›</span></a></li>
            <li><a href="{{ route('security.edit') }}"><span><strong>Mot de passe et double authentification</strong><small>Protégez l’accès à votre compte</small></span><span aria-hidden="true">›</span></a></li>
        </ul>
        <div class="account-session">
            @if($user->role === 'admin')<a class="button" href="{{ route('admin.dashboard') }}">Ouvrir l’administration</a>@endif
            <form method="post" action="{{ route('logout') }}">@csrf<button class="button secondary">Me déconnecter</button></form>
        </div>
    </section>
</div>
</x-restaurant-layout>
