@php($today = \Carbon\CarbonImmutable::now($settings->timezone)->startOfDay())
<x-restaurant-layout title="Commande téléphone" :admin="true">
<div class="admin-page-head">
    <div><p class="eyebrow">PRISE DE COMMANDE</p><h1>Commande téléphone</h1><p class="muted">Les articles, le nom du client et son créneau. Paiement sur place au retrait.</p></div>
    <div class="board-head-actions"><a class="button secondary small" href="{{ route('admin.orders') }}">← Retour aux commandes</a></div>
</div>
@if($errors->any())<div class="notice error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('admin.orders.phone.store') }}" class="phone-order" data-checkout data-phone-order>@csrf
<input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
<section class="panel phone-order-items" aria-labelledby="phone-order-items-title">
    <h2 id="phone-order-items-title">Articles</h2>
    @forelse($sections as $section)
        <h3 class="phone-order-category">{{ $section['name'] }}</h3>
        <ul class="phone-order-list">
        @foreach($section['items'] as $item)
            @php($quantity = max(0, min(50, (int) ($quantities[$item['key']] ?? 0))))
            <li @class(['phone-order-row', 'selected' => $quantity > 0]) data-phone-item data-price="{{ $item['price'] }}">
                <label for="qty-{{ str_replace(':', '-', $item['key']) }}"><span>{{ $item['name'] }}</span><small>{{ number_format($item['price'] / 100, 2, ',', ' ') }} €</small></label>
                <span class="phone-order-stepper">
                    <button type="button" class="button secondary small icon-only" data-step="-1" aria-label="Retirer un « {{ $item['name'] }} »">−</button>
                    <input id="qty-{{ str_replace(':', '-', $item['key']) }}" type="number" name="items[{{ $item['key'] }}]" value="{{ $quantity }}" min="0" max="50" inputmode="numeric">
                    <button type="button" class="button secondary small icon-only" data-step="1" aria-label="Ajouter un « {{ $item['name'] }} »">+</button>
                </span>
            </li>
        @endforeach
        </ul>
    @empty
        <p class="notice">Aucun article disponible à cette date.</p>
    @endforelse
    <p class="muted">Une formule à composer ? Utilisez la <a href="{{ route('admin.orders.create') }}">prise de commande complète</a>.</p>
</section>
<section class="panel phone-order-side" aria-labelledby="phone-order-client-title">
    <h2 id="phone-order-client-title">Client et retrait</h2>
    <label for="customer-name">Nom du client</label>
    <input id="customer-name" name="customer_name" maxlength="255" required value="{{ $customerName }}" autocomplete="off">
    <nav class="day-picker" aria-label="Date de retrait"><p class="staff-legend day-picker-title">Date de retrait</p><div class="day-chips">
    @forelse($bookingDates as $day)
        @php($moment = \Carbon\CarbonImmutable::parse($day['date'], $settings->timezone)->locale('fr'))
        <a href="{{ route('admin.orders.phone', ['date' => $day['date']]) }}" data-phone-day="{{ $day['date'] }}" @class(['day-chip', 'active' => $date === $day['date']]) @if($date === $day['date']) aria-current="date" @endif aria-label="{{ ucfirst($day['label']) }}"><span>{{ $moment->isSameDay($today) ? 'Aujourd’hui' : ($moment->isSameDay($today->addDay()) ? 'Demain' : ucfirst(rtrim($moment->translatedFormat('D'), '.')).'.') }}</span><strong>{{ $moment->format('j') }}</strong><small>{{ rtrim($moment->translatedFormat('M'), '.') }}</small></a>
    @empty
        <p class="notice">Aucune date ouverte à la réservation pour le moment.</p>
    @endforelse
    </div></nav>
    <p class="staff-legend">Créneau de retrait</p>
    <fieldset class="slot-grid"><legend class="sr-only">Heure de retrait</legend>
    @forelse($slots as $slot)
        <label @class(['slot-option', 'almost-full' => $slot['status'] === 'Presque complet'])><input type="radio" name="slot_id" value="{{ $slot['id'] }}" @checked(old('slot_id') ? (string) old('slot_id') === (string) $slot['id'] : $loop->first) required><strong>{{ $slot['start'] }}</strong>@if($slot['status'] === 'Presque complet')<span class="slot-tag">Bientôt complet</span>@endif</label>
    @empty
        <p class="notice">Plus aucun créneau disponible à cette date. Choisissez un autre jour.</p>
    @endforelse
    </fieldset>
    <label for="customer-message">Consignes du client (facultatif)</label>
    <textarea id="customer-message" name="customer_message" rows="3" maxlength="1000" placeholder="Ex. : sans oignons, allergie aux arachides…">{{ $customerMessage }}</textarea>
    <div class="total-row"><span>Total</span><strong data-phone-total>0,00 €</strong></div>
    <p class="payment-note">Paiement sur place lors du retrait.</p>
    <button class="button full" @disabled($slots === [])>Enregistrer la commande</button>
</section>
</form>
<style>
.restaurant .phone-order { display:grid; grid-template-columns:minmax(0,1.6fr) minmax(0,1fr); gap:20px; align-items:start; }
.restaurant .phone-order-side { position:sticky; top:20px; }
.restaurant .phone-order-category { font-size:.95rem; margin:22px 0 6px; }
.restaurant .phone-order-list { list-style:none; padding:0; margin:0; }
.restaurant .phone-order-row { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:8px 10px; border-bottom:1px solid var(--line); border-radius:8px; }
.restaurant .phone-order-row.selected { background:#edf1e4; }
.restaurant .phone-order-row label { display:flex; flex-direction:column; margin:0; cursor:pointer; }
.restaurant .phone-order-row small { color:var(--muted); }
.restaurant .phone-order-stepper { display:flex; align-items:center; gap:6px; flex:none; }
.restaurant .phone-order-stepper input { width:3.4em; text-align:center; margin:0; padding:6px 2px; }
@media (max-width: 900px) { .restaurant .phone-order { grid-template-columns:1fr; } .restaurant .phone-order-side { position:static; } }
</style>
<script>
(() => {
    const form = document.querySelector('[data-phone-order]');
    if (!form) return;
    const euros = cents => (cents / 100).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
    const refresh = () => {
        let total = 0;
        form.querySelectorAll('[data-phone-item]').forEach(row => {
            const input = row.querySelector('input');
            const quantity = Math.max(0, Math.min(50, parseInt(input.value, 10) || 0));
            row.classList.toggle('selected', quantity > 0);
            total += quantity * Number(row.dataset.price);
        });
        form.querySelector('[data-phone-total]').textContent = euros(total);
    };
    form.addEventListener('click', event => {
        const step = event.target.closest('[data-step]');
        if (!step) return;
        const input = step.closest('[data-phone-item]').querySelector('input');
        input.value = Math.max(0, Math.min(50, (parseInt(input.value, 10) || 0) + Number(step.dataset.step)));
        refresh();
    });
    form.addEventListener('input', refresh);
    // Changing the day reloads the page (dishes and slots depend on it): keep what was already typed.
    form.querySelectorAll('[data-phone-day]').forEach(link => link.addEventListener('click', event => {
        event.preventDefault();
        const params = new URLSearchParams({ date: link.dataset.phoneDay });
        for (const [name, value] of new FormData(form)) {
            if (name.startsWith('items[') ? value !== '0' && value !== '' : ['customer_name', 'customer_message'].includes(name) && value !== '') params.append(name, value);
        }
        window.location.href = `${link.pathname}?${params}`;
    }));
    refresh();
})();
</script>
</x-restaurant-layout>
