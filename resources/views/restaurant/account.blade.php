@php($money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €')
@php($smsCheck = (bool) config('services.phone_verification.enabled'))
@php($displayName = trim(($user->first_name ?? '').' '.$user->name))
@php($initials = mb_strtoupper(mb_substr($user->first_name ?: $user->name, 0, 1).($user->first_name ? mb_substr($user->name, 0, 1) : '')))
<x-restaurant-layout title="Mon compte">
{{-- Account header: who is signed in, since when, and the two things a customer comes here for. --}}
<section class="account-hero">
    <span class="account-avatar" aria-hidden="true">{{ $initials }}</span>
    <div class="account-hero-text">
        <p class="eyebrow">RAVIS DE VOUS RETROUVER</p>
        <h1>Bonjour {{ $user->first_name ?: $user->name }}</h1>
        <p class="account-meta">
            <span>{{ $user->email }}</span>
            @if($user->created_at)<span aria-hidden="true">·</span><span>Client depuis {{ $user->created_at->locale('fr')->translatedFormat('F Y') }}</span>@endif
            @if($user->role === 'admin')<span class="badge account-badge-admin">Administrateur</span>@endif
        </p>
    </div>
    <div class="account-hero-actions">
        <a class="button" href="{{ route('menu') }}">Commander</a>
        <a class="button secondary" href="{{ route('orders.index') }}">Mes commandes</a>
    </div>
</section>

<dl class="account-stats">
    <div><dt>Commandes passées</dt><dd>{{ $stats['orders'] }}</dd></div>
    <div><dt>Total commandé</dt><dd>{{ $money($stats['spent']) }}</dd></div>
    <div><dt>Votre plat préféré</dt><dd class="account-favorite">{{ $stats['favorite'] ?? '—' }}</dd></div>
</dl>

@if($activeOrder)
<a class="account-active-order" href="{{ route('orders.show', $activeOrder) }}">
    <span class="opening-dot" aria-hidden="true"></span>
    <span><strong>Commande {{ $activeOrder->label() }} · {{ \App\Models\Order::STATUSES[$activeOrder->status] }}</strong>
    <span>Retrait {{ $activeOrder->slot->date->locale('fr')->translatedFormat('l j F') }} à {{ \App\Services\SlotService::clock(\Carbon\CarbonImmutable::parse($activeOrder->slot->date->format('Y-m-d').' '.$activeOrder->slot->starts_at)) }}</span></span>
    <span class="account-active-link">Suivre ma commande →</span>
</a>
@endif

<div class="account-grid">
    <div class="account-main">
        <form class="panel account-card" method="post" action="{{ route('account.update') }}">@csrf @method('PATCH')
            <div class="account-card-head"><h2>Mes informations</h2><p class="muted">Utilisées pour préparer et vous remettre vos commandes.</p></div>
            <div class="two-fields">
                <div><label for="account-first-name">Prénom</label><input id="account-first-name" name="first_name" autocomplete="given-name" maxlength="255" value="{{ old('first_name', $user->first_name) }}"></div>
                <div><label for="account-name">Nom</label><input id="account-name" name="name" autocomplete="family-name" maxlength="255" required value="{{ old('name', $user->name) }}"></div>
            </div>
            <label for="account-phone">Téléphone pour le retrait</label>
            <input id="account-phone" name="phone" type="tel" autocomplete="tel" placeholder="06 12 34 56 78" value="{{ old('phone', preg_match('/^\+33(\d{9})$/', (string) $user->phone, $local) ? trim(chunk_split('0'.$local[1], 2, ' ')) : $user->phone) }}" aria-describedby="account-phone-help">
            <p id="account-phone-help" class="account-field-help">
                @if($smsCheck)
                    @if($user->phone && $user->phone_verified_at)<span class="account-status ok">Numéro vérifié</span>@elseif($user->phone)<span class="account-status warn">Numéro non vérifié</span>@endif
                    <a href="{{ route('phone.show') }}">{{ $user->phone_verified_at ? 'Modifier mon numéro' : 'Vérifier mon numéro' }}</a>
                @else
                    Le restaurant vous appelle à ce numéro en cas de question sur votre commande.
                @endif
            </p>
            <label for="account-email">Adresse e-mail</label>
            <div class="account-readonly"><input id="account-email" type="email" value="{{ $user->email }}" readonly aria-describedby="account-email-help"><a href="{{ route('profile.edit') }}">Modifier</a></div>
            <p id="account-email-help" class="account-field-help">Votre identifiant de connexion. Sa modification demande votre mot de passe.</p>
            <div class="account-form-foot"><button class="button">Enregistrer les modifications</button></div>
        </form>

        <section class="panel account-card">
            <div class="account-card-head account-card-head-row"><h2>Mes dernières commandes</h2>@if($recentOrders->isNotEmpty())<a href="{{ route('orders.index') }}">Tout voir</a>@endif</div>
            @forelse($recentOrders as $order)
                <div class="account-order">
                    <a href="{{ route('orders.show', $order) }}" class="account-order-link">
                        <span class="account-order-main"><strong>Commande {{ $order->label() }}</strong><span>{{ $order->slot->date->format('d/m/Y') }} · {{ substr($order->slot->starts_at, 0, 5) }}</span></span>
                        <span class="badge status-{{ $order->status }}">{{ \App\Models\Order::STATUSES[$order->status] }}</span>
                        <strong class="account-order-total">{{ $money($order->total) }}</strong>
                    </a>
                    @if(in_array($order->status, ['completed', 'cancelled', 'ready'], true))
                    <form method="post" action="{{ route('orders.reorder', $order) }}">@csrf<button class="button small secondary" aria-label="Recommander les articles de la commande {{ $order->label() }}">↻ Recommander</button></form>
                    @endif
                </div>
            @empty
                <div class="account-empty"><p>Vous n’avez pas encore commandé en ligne.</p><a class="button small" href="{{ route('menu') }}">Découvrir la carte</a></div>
            @endforelse
        </section>
    </div>

    <aside class="account-side">
        <section class="panel account-card">
            <div class="account-card-head"><h2>Connexion & sécurité</h2></div>
            <ul class="account-settings">
                <li><span><strong>Adresse e-mail</strong><small>{{ $user->email }}</small></span><a href="{{ route('profile.edit') }}">Modifier</a></li>
                <li><span><strong>Mot de passe</strong><small>Changez-le régulièrement</small></span><a href="{{ route('security.edit') }}">Modifier</a></li>
                <li><span><strong>Double authentification</strong><small>@if($user->two_factor_confirmed_at)<span class="account-status ok">Activée</span>@else<span class="account-status">Non activée</span>@endif</small></span><a href="{{ route('security.edit') }}">{{ $user->two_factor_confirmed_at ? 'Gérer' : 'Activer' }}</a></li>
                <li><span><strong>Clés d’accès</strong><small>{{ $passkeys === 0 ? 'Aucune clé enregistrée' : $passkeys.' clé'.($passkeys > 1 ? 's' : '').' enregistrée'.($passkeys > 1 ? 's' : '') }}</small></span><a href="{{ route('security.edit') }}">{{ $passkeys === 0 ? 'Ajouter' : 'Gérer' }}</a></li>
            </ul>
        </section>

        @if($user->role === 'admin')
        <section class="panel account-card account-admin">
            <div class="account-card-head"><h2>Administration</h2><p class="muted">Commandes, carte, créneaux et réglages du restaurant.</p></div>
            <a class="button full" href="{{ route('admin.dashboard') }}">Ouvrir l’administration</a>
        </section>
        @endif

        <section class="panel account-card">
            <div class="account-card-head"><h2>Mes données</h2><p class="muted">Vos informations ne servent qu’à vos commandes. Aucune publicité, aucun traceur.</p></div>
            <ul class="account-links">
                <li><a href="{{ route('privacy') }}">Politique de confidentialité</a></li>
                <li><a href="{{ route('allergens') }}">Tableau des allergènes</a></li>
                <li><a href="{{ route('contact') }}">Contacter le restaurant</a></li>
                <li><a class="account-danger" href="{{ route('profile.edit') }}#supprimer-mon-compte">Supprimer mon compte</a></li>
            </ul>
        </section>

        <form method="post" action="{{ route('logout') }}" class="account-logout">@csrf<button class="button secondary full">Me déconnecter</button></form>
    </aside>
</div>
</x-restaurant-layout>
