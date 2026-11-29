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
    @if($formulaChoices !== [])
        <h3 class="phone-order-category">Formules</h3>
        <ul class="phone-order-list">
        @foreach($formulaChoices as $formula)
            <li class="phone-order-row"><span class="phone-order-label"><span>{{ $formula['name'] }}</span><small>{{ number_format($formula['price'] / 100, 2, ',', ' ') }} €</small></span>
                <button type="button" class="button secondary small" data-compose="{{ $formula['id'] }}">Composer</button></li>
        @endforeach
        </ul>
        <div class="phone-order-formulas" data-phone-formulas hidden><p class="staff-legend">Formules ajoutées</p><ul class="phone-order-list" data-phone-formula-list></ul></div>
    @endif
    @forelse($sections as $section)
        <h3 class="phone-order-category">{{ $section['name'] }}</h3>
        <ul class="phone-order-list">
        @foreach($section['items'] as $entry)
            @if(isset($entry['variants']))
                {{-- A dish with variants: its name, then every variant side by side, each with its own quantity. --}}
                <li class="phone-order-group"><p class="phone-order-group-name">{{ $entry['name'] }}</p>
                    <ul class="phone-order-variants">
                    @foreach($entry['variants'] as $item)
                        @include('restaurant.admin.phone-order-item', ['item' => $item, 'label' => $item['label']])
                    @endforeach
                    </ul>
                </li>
            @else
                @include('restaurant.admin.phone-order-item', ['item' => $entry, 'label' => $entry['name']])
            @endif
        @endforeach
        </ul>
    @empty
        <p class="notice">Aucun article disponible à cette date.</p>
    @endforelse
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
<dialog class="phone-order-dialog" data-phone-compose aria-labelledby="phone-compose-title">
    <form method="dialog">
        <h2 id="phone-compose-title" data-compose-title></h2>
        <div data-compose-steps></div>
        <p class="notice error" data-compose-error hidden role="alert"></p>
        <div class="phone-order-dialog-actions"><button type="button" class="button secondary" data-compose-cancel>Annuler</button><button type="button" class="button" data-compose-add>Ajouter · <span data-compose-price></span></button></div>
    </form>
</dialog>
<style>
.restaurant .phone-order { display:grid; grid-template-columns:minmax(0,1.6fr) minmax(0,1fr); gap:20px; align-items:start; }
.restaurant .phone-order-side { position:sticky; top:20px; }
.restaurant .phone-order-category { font-size:.95rem; margin:22px 0 6px; }
.restaurant .phone-order-list { list-style:none; padding:0; margin:0; }
.restaurant .phone-order-row { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:8px 10px; border-bottom:1px solid var(--line); border-radius:8px; }
.restaurant .phone-order-row.selected { background:#edf1e4; }
.restaurant .phone-order-row label, .restaurant .phone-order-label { display:flex; flex-direction:column; margin:0; cursor:pointer; }
.restaurant .phone-order-row .composition { display:block; font-size:.78rem; color:var(--muted); }
.restaurant .phone-order-formulas { margin-top:12px; }
.restaurant .phone-order-dialog { margin:auto; width:min(560px, calc(100vw - 32px)); max-height:calc(100vh - 48px); border:0; border-radius:16px; padding:24px; }
.restaurant .phone-order-dialog::backdrop { background:rgba(0,0,0,.35); }
.restaurant .phone-order-dialog fieldset { border:0; padding:0; margin:0 0 18px; }
.restaurant .phone-order-dialog legend { font-weight:700; margin-bottom:6px; }
.restaurant .phone-order-dialog legend small { font-weight:400; color:var(--muted); }
.restaurant .phone-order-choice { display:flex; align-items:center; gap:10px; padding:8px 10px; border:1px solid var(--line); border-radius:8px; margin:0 0 6px; cursor:pointer; }
.restaurant .phone-order-choice:has(input:checked) { background:#edf1e4; border-color:var(--ink); }
.restaurant .phone-order-choice input { margin:0; width:auto; }
.restaurant .phone-order-choice small { margin-left:auto; color:var(--muted); }
.restaurant .phone-order-dialog-actions { display:flex; justify-content:flex-end; gap:10px; margin-top:12px; }
.restaurant .phone-order-row small { color:var(--muted); }
.restaurant .phone-order-stepper { display:flex; align-items:center; gap:6px; flex:none; }
.restaurant .phone-order-stepper input { width:3.4em; text-align:center; margin:0; padding:6px 2px; }
.restaurant .phone-order-group { padding:10px 0 12px; border-bottom:1px solid var(--line); }
.restaurant .phone-order-group-name { margin:0 10px 8px; font-weight:600; }
.restaurant .phone-order-variants { list-style:none; padding:0; margin:0; display:grid; grid-template-columns:repeat(auto-fill, minmax(230px, 1fr)); gap:8px; }
.restaurant .phone-order-variants .phone-order-row { border:1px solid var(--line); }
@media (max-width: 900px) { .restaurant .phone-order { grid-template-columns:1fr; } .restaurant .phone-order-side { position:static; } }
</style>
<script>
(() => {
    const form = document.querySelector('[data-phone-order]');
    if (!form) return;
    const euros = cents => (cents / 100).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
    const formulaChoices = @json($formulaChoices);
    const formulaList = form.querySelector('[data-phone-formula-list]');
    const added = [];
    // Price of a composed formula: the formula's price plus the supplement of each product chosen.
    const formulaPrice = (formula, choices) => formula.price + formula.steps.reduce((sum, step) => sum + (choices[step.key] ?? [])
        .reduce((stepSum, id) => stepSum + (step.options.find(option => option.id === id)?.supplement ?? 0), 0), 0);
    const renderFormulas = () => {
        if (!formulaList) return;
        formulaList.replaceChildren();
        added.forEach((entry, index) => {
            const row = document.createElement('li');
            row.className = 'phone-order-row selected';
            row.dataset.phoneFormula = '';
            row.dataset.price = formulaPrice(entry.formula, entry.choices);
            const label = document.createElement('span');
            label.className = 'phone-order-label';
            const name = document.createElement('span');
            name.textContent = entry.formula.name;
            const detail = document.createElement('span');
            detail.className = 'composition';
            detail.textContent = entry.formula.steps.flatMap(step => step.included ? step.options.map(option => option.name)
                : (entry.choices[step.key] ?? []).map(id => step.options.find(option => option.id === id)?.name ?? '')).filter(Boolean).join(' · ');
            const price = document.createElement('small');
            price.textContent = euros(Number(row.dataset.price));
            label.append(name, detail, price);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'button secondary small';
            remove.textContent = 'Retirer';
            remove.addEventListener('click', () => { added.splice(index, 1); renderFormulas(); refresh(); });
            const hidden = document.createElement('span');
            const input = (field, value) => { const element = document.createElement('input'); element.type = 'hidden'; element.name = `formulas[${index}]${field}`; element.value = value; hidden.append(element); };
            input('[rule_id]', entry.formula.id);
            Object.entries(entry.choices).forEach(([key, ids]) => ids.forEach(id => input(`[choices][${key}][]`, id)));
            label.append(hidden);
            row.append(label, remove);
            formulaList.append(row);
        });
        form.querySelector('[data-phone-formulas]').hidden = added.length === 0;
    };

    // Composing dialog: one fieldset per step; a step depending on a dish only offers what the chosen dish allows.
    const dialog = document.querySelector('[data-phone-compose]');
    let composing = null;
    const chosenIn = step => [...dialog.querySelectorAll(`[name="compose-${step.key}"]:checked`)].map(input => Number(input.value));
    const allowedBy = step => {
        if (!step.depends_on) return null;
        const dish = composing.steps.find(other => other.rank === step.depends_on);
        if (!dish) return null;
        const ids = chosenIn(dish);
        if (ids.length === 0) return [];
        return dish.options.filter(option => ids.includes(option.id)).flatMap(option => option.allows);
    };
    const renderSteps = () => {
        const container = dialog.querySelector('[data-compose-steps]');
        const previous = Object.fromEntries(composing.steps.map(step => [step.key, chosenIn(step)]));
        container.replaceChildren();
        composing.steps.forEach(step => {
            const allowed = allowedBy(step);
            const options = step.options.filter(option => allowed === null || allowed.includes(option.id));
            const fieldset = document.createElement('fieldset');
            const legend = document.createElement('legend');
            legend.textContent = step.title + ' ';
            const hint = document.createElement('small');
            hint.textContent = step.included ? '(inclus)' : (step.max > 1 ? `(${step.min === step.max ? step.min : step.min + ' à ' + step.max} au choix)` : (step.required ? '' : '(facultatif)'));
            legend.append(hint);
            fieldset.append(legend);
            if (step.key === 'side' && step.depends_on && allowed !== null && allowed.length === 0) {
                const note = document.createElement('p');
                note.className = 'muted';
                note.textContent = previous[composing.steps.find(other => other.rank === step.depends_on)?.key]?.length ? 'Ce plat est servi sans accompagnement.' : 'Choisissez d’abord le plat.';
                fieldset.append(note);
            }
            if (step.included) {
                const note = document.createElement('p');
                note.className = 'muted';
                note.textContent = options.map(option => option.name).join(', ') || 'Rien à ajouter.';
                fieldset.append(note);
                container.append(fieldset);
                return;
            }
            options.forEach(option => {
                const label = document.createElement('label');
                label.className = 'phone-order-choice';
                const input = document.createElement('input');
                input.type = step.max > 1 ? 'checkbox' : 'radio';
                input.name = `compose-${step.key}`;
                input.value = option.id;
                input.checked = (previous[step.key] ?? []).includes(option.id);
                const name = document.createElement('span');
                name.textContent = option.name;
                label.append(input, name);
                if (option.supplement > 0) { const extra = document.createElement('small'); extra.textContent = '+ ' + euros(option.supplement); label.append(extra); }
                fieldset.append(label);
            });
            container.append(fieldset);
        });
        dialog.querySelector('[data-compose-price]').textContent = euros(formulaPrice(composing, currentChoices()));
    };
    const currentChoices = () => Object.fromEntries(composing.steps.filter(step => !step.included).map(step => [step.key, chosenIn(step)]).filter(([, ids]) => ids.length > 0));
    form.addEventListener('click', event => {
        const button = event.target.closest('[data-compose]');
        if (!button) return;
        composing = formulaChoices.find(formula => String(formula.id) === button.dataset.compose);
        dialog.querySelector('[data-compose-title]').textContent = composing.name;
        dialog.querySelector('[data-compose-error]').hidden = true;
        dialog.querySelector('[data-compose-steps]').replaceChildren();
        renderSteps();
        dialog.showModal();
    });
    dialog?.addEventListener('change', renderSteps);
    dialog?.querySelector('[data-compose-cancel]').addEventListener('click', () => dialog.close());
    dialog?.querySelector('[data-compose-add]').addEventListener('click', () => {
        const choices = currentChoices();
        const missing = composing.steps.find(step => {
            if (step.included) return false;
            const count = (choices[step.key] ?? []).length;
            const allowed = allowedBy(step);
            const needed = step.required || (step.key === 'side' && allowed !== null && allowed.length > 0);
            return count === 0 ? needed && (allowed === null || allowed.length > 0) : count < step.min || count > step.max;
        });
        if (missing) {
            const error = dialog.querySelector('[data-compose-error]');
            error.textContent = `« ${missing.title} » : ${missing.min === missing.max ? 'choisissez ' + missing.min : 'choisissez entre ' + missing.min + ' et ' + missing.max} article${missing.max > 1 ? 's' : ''}.`;
            error.hidden = false;
            return;
        }
        added.push({ formula: composing, choices });
        dialog.close();
        renderFormulas();
        refresh();
    });
    // Formulas already added (form sent back with an error, or another day chosen).
    @json($formulas).forEach(entry => {
        const formula = formulaChoices.find(candidate => String(candidate.id) === String(entry.rule_id));
        if (!formula) return;
        const choices = Object.fromEntries(Object.entries(entry.choices ?? {}).map(([key, ids]) => [key, [].concat(ids).map(Number)]));
        added.push({ formula, choices });
    });
    renderFormulas();

    const refresh = () => {
        let total = 0;
        form.querySelectorAll('[data-phone-item]').forEach(row => {
            const input = row.querySelector('input');
            const quantity = Math.max(0, Math.min(50, parseInt(input.value, 10) || 0));
            row.classList.toggle('selected', quantity > 0);
            total += quantity * Number(row.dataset.price);
        });
        form.querySelectorAll('[data-phone-formula]').forEach(row => { total += Number(row.dataset.price); });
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
            if (name.startsWith('items[') ? value !== '0' && value !== '' : (name.startsWith('formulas[') || ['customer_name', 'customer_message'].includes(name)) && value !== '') params.append(name, value);
        }
        window.location.href = `${link.pathname}?${params}`;
    }));
    refresh();
})();
</script>
</x-restaurant-layout>
