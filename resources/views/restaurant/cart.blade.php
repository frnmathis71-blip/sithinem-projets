@php($staffOrder = request()->routeIs('admin.orders.create'))
<x-restaurant-layout :title="$staffOrder ? 'Commande téléphone / comptoir' : 'Mon panier'" :admin="$staffOrder">
@if($staffOrder)
<div class="admin-page-head"><div><p class="eyebrow">PRISE DE COMMANDE</p><h1>Commande téléphone / comptoir</h1><p class="muted">Aucun compte client n’est nécessaire. Les horaires et capacités habituels s’appliquent.</p></div><a href="{{ route('menu') }}" class="button">+ Ajouter des articles</a></div>
<ol class="staff-steps"><li @class(['done' => $lines])><span>1</span>Articles depuis la carte</li><li><span>2</span>Client : nom et téléphone</li><li><span>3</span>Date et créneau de retrait</li><li><span>4</span>Enregistrer, puis encaisser au retrait</li></ol>
@elseif(auth()->user()?->role === 'admin')
<div class="notice"><a class="button" href="{{ route('admin.orders.create', request()->only('date')) }}">Enregistrer ce panier pour un client · Téléphone / Comptoir</a></div>
@endif
@unless($staffOrder)<div class="section-heading"><div><p class="eyebrow">ENCORE UN PEU AVANT DE SE RÉGALER</p><h1>Votre panier</h1></div><a href="{{ route('menu') }}">← Continuer mes achats</a></div>@endunless
@if(!$lines)
    @if($staffOrder)<div class="empty-state"><x-empty-art kind="bag"/><h2>Aucun article pour le moment</h2><p>Ajoutez les plats, menus et offres demandés par le client depuis la carte, puis revenez sur cette page.</p><a class="button" href="{{ route('menu') }}">Ajouter des articles</a></div>
    @else<div class="empty-state"><x-empty-art kind="bag"/><h2>Une petite faim ?</h2><p>Votre panier attend ses premières saveurs.</p><a class="button" href="{{ route('menu') }}">Découvrir la carte</a></div>@endif
@else
<div class="checkout-grid"><section class="panel"><h2>{{ $staffOrder ? 'Articles de la commande' : 'Votre sélection' }}</h2>
@foreach($lines as $line)
    <div class="cart-row"><div><h3>{{ $line['name'] }}</h3><p>@if($line['original_price'] ?? null)<s class="old-price">{{ number_format($line['original_price'] / 100, 2, ',', ' ') }} €</s> @endif{{ number_format($line['price'] / 100, 2, ',', ' ') }} € / unité</p>@if($line['promotion'] ?? null)<span class="badge promo">{{ $line['promotion'] }}</span>@endif
    @foreach($line['composition'] as $part)<small>{{ $part['name'] }}@if(($part['supplement'] ?? 0) > 0) (+{{ number_format($part['supplement'] / 100, 2, ',', ' ') }} €)@endif{{ !$loop->last ? ' · ' : '' }}</small>@endforeach
    @if($line['item']?->weekdayLabel())<span class="badge weekday">{{ $line['item']->weekdayLabel() }}</span>@endif
    @if(!$line['available'])<span class="badge danger">Indisponible — à retirer et recomposer</span>@endif</div>
    <form method="post" action="{{ route('cart.update') }}" class="inline-form">@csrf <x-spam-trap /><input type="hidden" name="key" value="{{ $line['key'] }}"><span class="quantity-stepper" role="group" aria-label="Quantité de {{ $line['name'] }}"><button name="quantity" value="{{ $line['quantity'] - 1 }}" aria-label="{{ $line['quantity'] > 1 ? 'Une de moins' : 'Retirer' }} : {{ $line['name'] }}">{{ $line['quantity'] > 1 ? '−' : '' }}@if($line['quantity'] <= 1)<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M7 7l1 13h8l1-13M9 7V4h6v3"/></svg>@endif</button><span class="quantity-value" aria-live="polite">{{ $line['quantity'] }}</span><button name="quantity" value="{{ $line['quantity'] + 1 }}" aria-label="Une de plus : {{ $line['name'] }}" @disabled($line['quantity'] >= 50 || !$line['available'])>+</button></span><button class="text-button" name="quantity" value="0" aria-label="Retirer {{ $line['name'] }}">Retirer</button></form><strong>{{ number_format($line['price'] * $line['quantity'] / 100, 2, ',', ' ') }} €</strong></div>
@endforeach
@foreach($discounts as $discount)
    <div class="cart-row promo-row"><div><h3>{{ $discount['name'] }}</h3>@foreach($discount['composition'] as $part)<small>{{ $part['quantity'] }} × {{ $part['name'] }}{{ !$loop->last ? ' · ' : '' }}</small>@endforeach</div><strong>{{ number_format($discount['unit_price'] / 100, 2, ',', ' ') }} €</strong></div>
@endforeach
@foreach($hints as $hint)<p class="notice promo-hint">{{ $hint }}</p>@endforeach
@if(($suggestions ?? collect())->isNotEmpty())
{{-- Desserts and drinks not yet in the cart: one tap adds one, and the page comes back here. --}}
<div class="cart-suggestions"><h3>Pour accompagner votre commande</h3><ul>@foreach($suggestions as $suggestion)<li><img src="{{ $suggestion->image ? Storage::disk('public')->url($suggestion->image) : asset('images/product-placeholder.svg') }}" alt="" loading="lazy" width="96" height="72"><span class="cart-suggestion-name">{{ $suggestion->displayName() }}</span><span class="cart-suggestion-price">{{ number_format((app(\App\Services\PromotionService::class)->cardPrice($suggestion)['price'] ?? $suggestion->price) / 100, 2, ',', ' ') }} €</span><form method="post" action="{{ route('cart.update') }}" data-no-drawer>@csrf<input type="hidden" name="type" value="product"><input type="hidden" name="id" value="{{ $suggestion->id }}"><input type="hidden" name="quantity" value="1"><input type="hidden" name="mode" value="add"><button class="cart-suggestion-add" aria-label="Ajouter {{ $suggestion->displayName() }} au panier">+</button></form></li>@endforeach</ul></div>
@endif
<div class="total-row"><span>Total</span><strong>{{ number_format($total / 100, 2, ',', ' ') }} €</strong></div><p class="payment-note">{{ !$staffOrder && $paymentMethods['online']['allowed'] ? 'Paiement en ligne ou sur place lors du retrait.' : 'Paiement sur place lors du retrait.' }}</p></section>
<section class="panel"><p class="eyebrow">{{ $staffOrder ? 'CLIENT ET RETRAIT' : 'VOTRE RENDEZ-VOUS' }}</p><h2>{{ $staffOrder ? 'Retrait du client' : 'Choisir mon retrait' }}</h2><p class="muted">Créneaux de 20 minutes.</p>
@if($weekdays === [])<div class="notice error" role="alert">Les articles de votre panier ne sont pas proposés le même jour de la semaine. Retirez-en un pour choisir une date de retrait.</div>@elseif($weekdays !== null)<p class="notice">Votre panier contient des articles proposés uniquement certains jours : seules les dates compatibles sont affichées.</p>@endif
{{-- Pickup days as chips (« Aujourd’hui », « Demain », « Ven. 28 nov. »): one tap shows that day's slots. --}}
@php($today = \Carbon\CarbonImmutable::now($settings->timezone)->startOfDay())
<nav class="day-picker" aria-label="Date de retrait" data-day-picker><p class="staff-legend day-picker-title">Date de retrait</p><div class="day-chips">@forelse($bookingDates as $day)@php($moment = \Carbon\CarbonImmutable::parse($day['date'], $settings->timezone)->locale('fr'))<a href="{{ route($staffOrder ? 'admin.orders.create' : 'cart', ['date' => $day['date']]) }}" @class(['day-chip', 'active' => $date === $day['date']]) @if($date === $day['date']) aria-current="date" @endif aria-label="{{ ucfirst($day['label']) }}"><span>{{ $moment->isSameDay($today) ? 'Aujourd’hui' : ($moment->isSameDay($today->addDay()) ? 'Demain' : ucfirst(rtrim($moment->translatedFormat('D'), '.')).'.') }}</span><strong>{{ $moment->format('j') }}</strong><small>{{ rtrim($moment->translatedFormat('M'), '.') }}</small></a>@empty<p class="notice">Aucune date ouverte à la réservation pour le moment.</p>@endforelse</div></nav>
<form method="post" action="{{ route($staffOrder ? 'admin.orders.store' : 'orders.store') }}" data-checkout>@csrf <x-spam-trap /><input type="hidden" name="idempotency_key" value="{{ session('checkout_key') }}"><input type="hidden" name="date" value="{{ $date }}">
@if($staffOrder)
<input type="hidden" name="expected_total" value="{{ $total }}">
<fieldset class="staff-client"><legend>Client</legend>
<div class="two-fields"><div><label for="customer-name">Nom du client</label><input id="customer-name" name="customer_name" maxlength="255" required value="{{ old('customer_name') }}" autocomplete="off"></div>
<div><label for="phone">Téléphone pour le retrait</label><input id="phone" type="tel" name="phone" autocomplete="off" maxlength="30" required value="{{ old('phone') }}" placeholder="06 12 34 56 78"></div></div>
<label for="source">Origine de la commande</label><select id="source" name="source"><option value="phone" @selected(old('source') === 'phone')>Téléphone</option><option value="counter" @selected(old('source') === 'counter')>Comptoir</option></select>
</fieldset>
<p class="staff-legend">Créneau de retrait</p>
@endif
<fieldset class="slot-grid" data-slots-url="{{ route('slots', ['date' => $date]) }}"><legend class="sr-only">Heure de retrait</legend>
{{-- Only the slots that can still be booked are offered; the others are not shown at all. --}}
@forelse(collect($slots)->where('selectable', true) as $slot)<label @class(['slot-option', 'almost-full' => $slot['status'] === 'Presque complet']) data-slot="{{ $slot['id'] }}"><input type="radio" name="slot_id" value="{{ $slot['id'] }}" @checked(old('slot_id') ? (string) old('slot_id') === (string) $slot['id'] : $loop->first) required><strong>{{ $slot['start'] }}</strong>@if($slot['status'] === 'Presque complet')<span class="slot-tag" data-slot-label>Bientôt complet</span>@elseif($loop->first)<span class="slot-tag" data-slot-label>Au plus tôt</span>@endif</label>@empty<p class="notice" data-slot-empty>{{ $slots ? 'Plus aucun créneau disponible à cette date. Choisissez un autre jour.' : 'Le restaurant est fermé à cette date. Choisissez un autre jour.' }}</p>@endforelse
</fieldset><p class="muted" data-slot-update aria-live="polite">La disponibilité est vérifiée à la validation.</p>
@php($customer = auth()->user())
@php($smsCheck = (bool) config('services.phone_verification.enabled'))
{{-- How the customer may pay comes from PaymentService::allowedPaymentMethods: card for anyone, on site with a verified phone. --}}
@php($methods = $staffOrder ? [] : $paymentMethods)
@php($phoneCheck ??= ['verify' => false, 'pending' => null, 'verified' => null])
{{-- Paying on site with an unverified phone: the number is verified by SMS right here, with or without an account. --}}
@php($smsVerify = !$staffOrder && $phoneCheck['verify'])
@php($canPay = $staffOrder || $smsVerify || collect($methods)->contains('allowed', true))
@if(!$staffOrder && !$customer && $canPay)
<fieldset class="staff-client guest-client"><legend>Vos coordonnées</legend>
<p class="muted">Commandez sans compte, ou <a href="{{ route('login') }}">connectez-vous</a> pour retrouver vos commandes.</p>
<div class="two-fields"><div><label for="first-name">Prénom</label><input id="first-name" name="first_name" maxlength="120" required autocomplete="given-name" value="{{ old('first_name') }}"></div>
<div><label for="last-name">Nom</label><input id="last-name" name="last_name" maxlength="120" required autocomplete="family-name" value="{{ old('last_name') }}"></div></div>
<label for="email">Adresse e-mail</label><input id="email" type="email" name="email" autocomplete="email" maxlength="255" required value="{{ old('email') }}" placeholder="vous@exemple.fr" aria-describedby="email-help">
<p id="email-help" class="muted">La confirmation de votre commande vous est envoyée à cette adresse.</p>
<label for="phone">Téléphone pour le retrait</label><input id="phone" type="tel" name="phone" autocomplete="tel" maxlength="30" required value="{{ old('phone', $phoneCheck['verified'] ?? $phoneCheck['pending']) }}" placeholder="06 12 34 56 78">
@if($phoneCheck['verified'])<p class="muted">Numéro vérifié : {{ $phoneCheck['verified'] }}</p>@endif
</fieldset>
@endif
@if($staffOrder || $customer || $canPay)
<label for="customer-message">{{ $staffOrder ? 'Consignes du client (facultatif)' : 'Message pour le restaurant (facultatif)' }}</label>
<textarea id="customer-message" name="customer_message" rows="4" maxlength="1000" aria-describedby="customer-message-help" placeholder="Ex. : sans oignons dans le plat de poulet. Précisez le plat concerné et toute allergie.">{{ old('customer_message') }}</textarea>
<p id="customer-message-help" class="muted">Allergies, ingrédient à retirer ou autre précision · 1 000 caractères maximum · <a href="{{ route('allergens') }}" target="_blank" rel="noopener">Voir le tableau des allergènes</a></p>
@if($staffOrder || !$customer)
@elseif($smsCheck && $customer->phone_verified_at)
<p>Téléphone vérifié : {{ $customer->phone }} · <a href="{{ route('account') }}#telephone">Modifier</a></p>
<input type="hidden" name="phone" value="{{ $customer->phone }}">
@else
<label for="phone">Téléphone pour le retrait</label><input id="phone" type="tel" name="phone" autocomplete="tel" maxlength="30" required value="{{ old('phone', $phoneCheck['pending'] ?? $customer->phone) }}" placeholder="06 12 34 56 78">
@endif
@if($staffOrder)
<p class="payment-note">Paiement sur place lors du retrait.</p>
@elseif($canPay)
@php($method = old('payment_method', $methods['onsite']['allowed'] || ($smsVerify && !$methods['online']['allowed']) ? 'onsite' : 'online'))
<fieldset class="payment-choice"><legend>Paiement</legend>
@foreach(['online', 'onsite'] as $key)
@php($option = $methods[$key])
@php($selectable = $option['allowed'] || ($key === 'onsite' && $smsVerify))
<label @class(['payment-option', 'unavailable' => !$selectable])><input type="radio" name="payment_method" value="{{ $key }}" @checked($selectable && $method === $key) @disabled(!$selectable) required><span>@if($key === 'online')<span style="display:flex;flex-direction:row;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap"><strong>{{ $option['label'] }}</strong><span class="card-logos" style="display:inline-flex;flex-direction:row;gap:4px;{{ $option['allowed'] ? '' : 'opacity:.5' }}" aria-label="Cartes acceptées : CB, Visa, Mastercard">@foreach(['cb' => 'CB', 'visa' => 'Visa', 'mastercard' => 'Mastercard'] as $file => $brand)<img src="{{ asset('images/cards/'.$file.'.svg') }}" alt="{{ $brand }}" width="38" height="24" loading="lazy">@endforeach</span></span>@else<strong>{{ $option['label'] }}</strong>@endif<small>{{ $option['allowed'] ? $option['description'] : ($key === 'onsite' && $smsVerify ? 'Vérifiez votre numéro par SMS pour payer sur place.' : $option['reason']) }}</small></span></label>
@endforeach
</fieldset>
@if($smsVerify)
{{-- Shown once "on site" is chosen (CSS): the buttons send the checkout form to the verification routes, which give the typed fields back. --}}
<div class="phone-check" data-phone-check>
<p><strong>Vérification de votre numéro</strong><br><span class="muted">Le paiement sur place est réservé aux numéros vérifiés. Recevez un code par SMS au numéro saisi ci-dessus (numéros français uniquement).</span></p>
@if($phoneCheck['pending'])
<label for="sms-code">Code reçu sur {{ $phoneCheck['pending'] }}</label>
<input id="sms-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,10}" minlength="4" maxlength="10">
<button class="button full" formaction="{{ route('checkout-phone.check') }}" formnovalidate>Vérifier mon numéro</button>
<button class="text-button" formaction="{{ route('checkout-phone.send') }}" formnovalidate>Renvoyer un code</button>
@else
<button class="button full" formaction="{{ route('checkout-phone.send') }}" formnovalidate>Recevoir un code par SMS</button>
@endif
@if(app(\App\Services\PhoneVerificationService::class)->simulated() && ($simulationCode = app(\App\Services\PhoneVerificationService::class)->previewCode($phoneCheck['pending'])))<p class="notice">Simulation locale : code <strong class="verification-preview">{{ $simulationCode }}</strong></p>@endif
</div>
@endif
@endif
@if($canPay)
<button class="button full" @if($smsVerify) data-needs-verification @endif @disabled(!collect($slots)->contains('selectable', true) || collect($lines)->contains('available', false))>{{ $staffOrder ? 'Enregistrer la commande' : 'Confirmer ma commande' }} · {{ number_format($total / 100, 2, ',', ' ') }} €</button>
@if(!$staffOrder)<p class="muted">En confirmant, vous acceptez nos <a href="{{ route('sales-terms') }}">conditions générales de vente</a>.</p>@endif
@if(!$staffOrder && $methods['online']['allowed'])<p class="muted">Avec le paiement en ligne, vous êtes redirigé vers la page sécurisée de SumUp ; la commande est transmise au restaurant dès le paiement confirmé.</p>@endif
@else
<div class="notice" role="status">@foreach($methods as $option)<p>{{ $option['label'] }} : {{ $option['reason'] }}</p>@endforeach</div>
@if($smsCheck)<a class="button full" href="{{ route('account') }}#telephone">Vérifier mon téléphone</a><p class="muted">Votre panier sera conservé.</p>@endif
@endif
@else<p>{{ $paymentMethods['onsite']['reason'] ?? 'Connectez-vous pour confirmer votre commande.' }} Votre panier sera conservé.</p><a href="{{ route('login') }}" class="button full">Me connecter</a><a href="{{ route('register') }}" class="text-button">Créer un compte</a>@endif
</form></section></div>
@endif
</x-restaurant-layout>
