<x-restaurant-layout title="Vérifier mon téléphone">
    <div class="section-heading"><div><p class="eyebrow">VOTRE NUMÉRO DE CONTACT</p><h1>Vérifier mon téléphone</h1></div></div>
    <section class="panel">
        @if(app(\App\Services\PhoneVerificationService::class)->simulated())
            <p class="notice">Simulation locale : aucun SMS n’est envoyé. Retrouvez le code dans storage/logs/laravel.log (valable 10 minutes).
                @if($simulationCode = app(\App\Services\PhoneVerificationService::class)->previewCode(auth()->user()->pending_phone))
                    <strong>Code de vérification : <span class="verification-preview">{{ $simulationCode }}</span></strong>
                @endif
            </p>
        @endif
        <p>Confirmez votre numéro par SMS avant votre première commande. Votre panier est conservé.</p>
        @if(auth()->user()->phone_verified_at)<p>Numéro vérifié : {{ auth()->user()->phone }}</p>@endif
        <form method="post" action="{{ route('phone.send') }}">
            @csrf <x-spam-trap />
            <label for="verification-phone">Téléphone</label>
            <input id="verification-phone" type="tel" name="phone" autocomplete="tel" maxlength="30" required value="{{ old('phone', auth()->user()->pending_phone ?? auth()->user()->phone) }}" placeholder="06 12 34 56 78">
            <p class="muted">Seuls les numéros français (métropole et outre-mer) peuvent être vérifiés par SMS.</p>
            <button class="button">{{ auth()->user()->pending_phone ? 'Envoyer ou renvoyer un code SMS' : 'Recevoir un code SMS' }}</button>
            <p class="muted">Patientez au moins une minute entre deux envois.</p>
        </form>
        @if(auth()->user()->pending_phone)
            <form method="post" action="{{ route('phone.check') }}">
                @csrf <x-spam-trap />
                <label for="verification-code">Code reçu sur {{ auth()->user()->pending_phone }}</label>
                <input id="verification-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,10}" minlength="4" maxlength="10" required>
                <button class="button">Vérifier mon numéro</button>
            </form>
        @endif
        <a href="{{ route('cart') }}">Revenir au panier</a>
    </section>
</x-restaurant-layout>
