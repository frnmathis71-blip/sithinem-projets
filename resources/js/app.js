import { bindCatalogCards } from './dynamic-menus';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;

const slotGrid = document.querySelector('[data-slots-url]');
if (slotGrid) {
    let refreshing = false;
    const refresh = async () => {
        if (document.hidden || refreshing) return;
        refreshing = true;
        try {
            const response = await fetch(slotGrid.dataset.slotsUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!response.ok) throw new Error();
            const { slots, dates } = await response.json();
            // A pickup day that closed in the meantime loses its chip.
            document.querySelectorAll('[data-day-picker] .day-chip').forEach(chip => {
                const day = new URL(chip.href, location.href).searchParams.get('date');
                if (dates && !dates.some(open => open.date === day)) chip.remove();
            });
            // Only bookable slots are shown: the grid is rebuilt, keeping the customer's choice while it stays available.
            const chosen = slotGrid.querySelector('input[name="slot_id"]:checked')?.value;
            const open = slots.filter(slot => slot.selectable);
            const selectionLost = Boolean(chosen) && !open.some(slot => String(slot.id) === chosen);
            const legend = slotGrid.querySelector('legend');
            // Without a choice, the earliest slot is chosen, as on the cart's first display; a lost choice is left empty.
            const keep = selectionLost ? '' : chosen || String(open[0]?.id ?? '');
            slotGrid.replaceChildren(...(legend ? [legend] : []), ...open.map((slot, index) => {
                const label = document.createElement('label');
                const almostFull = slot.status === 'Presque complet';
                label.className = 'slot-option' + (almostFull ? ' almost-full' : '');
                label.dataset.slot = slot.id;
                const input = Object.assign(document.createElement('input'), { type: 'radio', name: 'slot_id', value: slot.id, required: true, checked: String(slot.id) === keep });
                const time = document.createElement('strong');
                time.textContent = slot.start;
                label.append(input, time);
                if (index === 0 || almostFull) {
                    const state = document.createElement('span');
                    state.className = 'slot-tag';
                    state.dataset.slotLabel = '';
                    state.textContent = almostFull ? 'Bientôt complet' : 'Au plus tôt';
                    label.append(state);
                }
                return label;
            }));
            if (!open.length) {
                const empty = document.createElement('p');
                empty.className = 'notice';
                empty.textContent = slots.length ? 'Plus aucun créneau disponible à cette date. Choisissez un autre jour.' : 'Le restaurant est fermé à cette date. Choisissez un autre jour.';
                slotGrid.append(empty);
            }
            const submit = slotGrid.closest('form')?.querySelector('button.button.full');
            if (submit && !open.length) submit.disabled = true;
            document.querySelector('[data-slot-update]').textContent = selectionLost ? 'Ce créneau vient de devenir indisponible. Choisissez un autre horaire.' : 'Disponibilité mise à jour. Vérification finale à la validation.';
        } catch {
            document.querySelector('[data-slot-update]').textContent = 'Actualisation indisponible. La disponibilité sera vérifiée à la validation.';
        } finally {
            refreshing = false;
        }
    };
    setInterval(refresh, 20000);
}

document.querySelector('[data-checkout]')?.addEventListener('submit', event => {
    const button = event.currentTarget.querySelector('button[type="submit"], button.button');
    if (button) { button.disabled = true; button.textContent = 'Enregistrement en cours…'; }
});

const feed = document.querySelector('[data-feed-url]');
if (feed) {
    const board = feed.querySelector('[data-board-orders]');
    const pendingBoard = document.querySelector('[data-pending-orders]');
    const seenOrders = new Set([...document.querySelectorAll('[data-board-orders] [data-order], [data-pending-orders] [data-order]')].map(card => card.dataset.order));
    const soundButton = document.querySelector('[data-order-sound]');
    const soundStatus = document.querySelector('[data-order-sound-status]');
    let audioContext;
    let soundEnabled = false;
    let refreshing = false;
    const chime = async () => {
        await audioContext.resume();
        if (audioContext.state !== 'running') throw new Error('Audio unavailable');
        [660, 880, 1100].forEach((frequency, index) => {
            const start = audioContext.currentTime + index * 0.18;
            const oscillator = audioContext.createOscillator();
            const gain = audioContext.createGain();
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0, start);
            gain.gain.linearRampToValueAtTime(0.18, start + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.001, start + 0.3);
            oscillator.connect(gain);
            gain.connect(audioContext.destination);
            oscillator.start(start);
            oscillator.stop(start + 0.32);
            oscillator.onended = () => { oscillator.disconnect(); gain.disconnect(); };
        });
    };
    const disableSound = (message) => {
        soundEnabled = false;
        soundButton.setAttribute('aria-pressed', 'false');
        soundButton.textContent = 'Activer le son';
        soundStatus.textContent = message;
    };
    soundButton?.addEventListener('click', async () => {
        if (soundEnabled) { disableSound('Alertes sonores désactivées.'); return; }
        soundButton.disabled = true;
        try {
            audioContext ??= new AudioContext();
            await chime();
            soundEnabled = true;
            soundButton.setAttribute('aria-pressed', 'true');
            soundButton.textContent = 'Désactiver le son';
            soundStatus.textContent = 'Son activé : une alerte retentira à chaque arrivée de nouvelles commandes.';
        } catch { disableSound('Son indisponible. Vérifiez les autorisations audio du navigateur puis réessayez.'); }
        finally { soundButton.disabled = false; }
    });
    const refresh = async () => {
        if (refreshing) return;
        refreshing = true;
        try {
            const response = await fetch(orderMode.feedUrl(feed.dataset.feedUrl), { headers: { Accept: 'application/json' }, cache: 'no-store', signal: AbortSignal.timeout(15000) });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (board && board.dataset.signature !== data.signature) {
                // Accepted orders on the board, orders still to accept beside it: both re-rendered together.
                const parts = [[board, data.html], [pendingBoard, data.pending_html]].filter(([target]) => target);
                const templates = parts.map(([, html]) => { const template = document.createElement('template'); template.innerHTML = html ?? ''; return template; });
                const ids = templates.flatMap(template => [...template.content.querySelectorAll('[data-order]')].map(card => card.dataset.order));
                const hasNewOrders = ids.some(id => !seenOrders.has(id));
                ids.forEach(id => seenOrders.add(id));
                const focused = parts.find(([target]) => target.contains(document.activeElement));
                const focusedId = focused ? document.activeElement.closest('[data-order]')?.dataset.order : null;
                parts.forEach(([target], index) => target.replaceChildren(templates[index].content));
                board.dataset.signature = data.signature;
                if (focusedId) {
                    const replacement = parts.flatMap(([target]) => [...target.querySelectorAll('[data-order]')]).find(card => card.dataset.order === focusedId);
                    replacement?.focus({ preventScroll: true });
                }
                if (hasNewOrders && soundEnabled) {
                    chime().catch(() => disableSound('Cliquez sur « Activer le son » pour réactiver les alertes.'));
                }
            }
            orderMode.receive(data.incoming);
            // The kitchen screen hides the orders waiting for acceptance: it only counts the accepted ones.
            const kitchen = document.documentElement.classList.contains('kitchen-screen');
            const count = kitchen ? (data.accepted ?? data.preparing) : data.preparing;
            feed.querySelector('[data-feed-message]').textContent = `${count} commande${count > 1 ? 's' : ''} ${kitchen ? 'à préparer' : 'en cours'}. Actualisation automatique toutes les 3 secondes.`;
            const dateLabel = document.querySelector('[data-board-date]');
            if (dateLabel) dateLabel.textContent = data.date_label;
        } catch { feed.querySelector('[data-feed-message]').textContent = 'Connexion interrompue. Nouvelle tentative automatique…'; }
        finally { refreshing = false; }
    };
    // "Prête" on an accepted order: sent without leaving the board, then the board is refreshed at once.
    // If the request fails, the form is submitted normally (the server answers with its message).
    document.addEventListener('submit', async event => {
        const form = event.target.closest?.('[data-quick-status]');
        if (!form) return;
        event.preventDefault();
        const button = form.querySelector('button');
        if (button) { button.disabled = true; button.textContent = 'Envoi…'; }
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(15000) });
            if (!response.ok) throw new Error();
            if (board) delete board.dataset.signature;
            await refresh();
        } catch { form.submit(); }
    });
    const orderMode = createOrderMode(refresh);
    refresh();
    setInterval(refresh, 3000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
}

/**
 * "Mode commande": a full-screen green alert, with a looping sound, for each new order to pick up today,
 * until someone accepts or refuses it. Remembered on this device until someone switches it off.
 */
function createOrderMode(refresh) {
    const toggle = document.querySelector('[data-order-mode]');
    const overlay = document.querySelector('[data-order-alert]');
    const inactive = { feedUrl: url => url, receive: () => {} };
    if (!toggle || !overlay) return inactive;
    const storageKey = 'sithinem.order-mode';
    const seenKey = 'sithinem.order-mode.seen';
    const remembered = () => { try { return localStorage.getItem(storageKey) === 'on'; } catch { return false; } };
    const remember = on => { try { if (on) localStorage.setItem(storageKey, 'on'); else { localStorage.removeItem(storageKey); localStorage.removeItem(seenKey); } } catch { /* private browsing */ } };
    // Orders this device already showed or found on the board: kept across reloads (tablet asleep, tab reloaded by the
    // browser, back from an order's page…), so that orders already seen are never announced again.
    const loadSeen = () => { try { const ids = JSON.parse(localStorage.getItem(seenKey) ?? 'null'); return Array.isArray(ids) ? new Set(ids) : null; } catch { return null; } };
    const saveSeen = ids => { try { localStorage.setItem(seenKey, JSON.stringify([...ids])); } catch { /* private browsing */ } };
    const $ = selector => overlay.querySelector(selector);
    const status = document.querySelector('[data-order-mode-status]');
    const call = $('[data-order-alert-call]');
    const detail = $('[data-order-alert-detail]');
    const choice = $('[data-order-alert-choice]');
    const confirmBox = $('[data-order-alert-confirm]');
    const error = $('[data-order-alert-error]');
    const closeButton = $('[data-order-alert-close]');
    const euros = cents => (cents / 100).toLocaleString('fr-FR', { style: 'currency', currency: 'EUR' });
    let enabled = false;
    let primed = false;
    let sound;
    let wakeLock;
    let current = null;
    let queue = [];
    let announced = new Set();

    const say = message => { status.hidden = !message; status.textContent = message ?? ''; };
    const stopSound = () => { if (sound) { sound.pause(); sound.currentTime = 0; } };
    const playSound = () => {
        if (!sound) return;
        sound.currentTime = 0;
        sound.play().catch(() => say('Le son est bloqué par le navigateur : touchez la page une fois pour l’autoriser.'));
    };
    const keepAwake = async () => {
        try { if (enabled && !document.hidden && 'wakeLock' in navigator) wakeLock = await navigator.wakeLock.request('screen'); } catch { /* optional */ }
    };
    document.addEventListener('visibilitychange', keepAwake);

    const fill = order => {
        $('[data-order-alert-number]').textContent = order.label ?? `#${order.id}`;
        $('[data-order-alert-customer]').textContent = order.customer_name ?? '';
        $('[data-order-alert-source]').textContent = order.source_label;
        $('[data-order-alert-time]').textContent = order.slot.start;
        const phone = $('[data-order-alert-phone]');
        phone.textContent = order.phone ?? '';
        phone.hidden = !order.phone;
        if (order.phone) phone.href = `tel:${order.phone.replace(/[^+0-9]/g, '')}`;
        const message = $('[data-order-alert-message]');
        message.hidden = !order.customer_message;
        message.querySelector('p').textContent = order.customer_message ?? '';
        $('[data-order-alert-items]').replaceChildren(...order.items.map(item => {
            const line = document.createElement('li');
            const quantity = document.createElement('b');
            quantity.textContent = `${item.quantity} ×`;
            line.append(quantity, ` ${item.name}`);
            if (item.composition.length) {
                const parts = document.createElement('ul');
                parts.append(...item.composition.map(part => Object.assign(document.createElement('li'), { textContent: `${part.quantity} × ${part.name}` })));
                line.append(parts);
            }
            return line;
        }));
        $('[data-order-alert-total]').textContent = euros(order.total);
    };

    const showNext = () => {
        // Called by the poll and by the timer after an answer: never replace an order still on screen.
        if (current || !enabled || !queue.length) return;
        current = queue.shift();
        fill(current);
        call.hidden = false;
        detail.hidden = true;
        choice.hidden = false;
        confirmBox.hidden = true;
        error.hidden = true;
        closeButton.hidden = true;
        overlay.classList.remove('is-open');
        overlay.hidden = false;
        document.body.classList.add('order-alert-open');
        call.focus({ preventScroll: true });
        playSound();
    };

    const close = () => {
        stopSound();
        current = null;
        overlay.hidden = true;
        document.body.classList.remove('order-alert-open');
        if (enabled && queue.length) setTimeout(showNext, 400);
        else toggle.focus({ preventScroll: true });
    };

    const setStatus = async newStatus => {
        const order = current;
        overlay.querySelectorAll('.order-alert-button').forEach(button => { button.disabled = true; });
        error.hidden = true;
        try {
            const response = await fetch(toggle.dataset.statusUrl.replace('__ORDER__', order.id), {
                method: 'PATCH', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ status: newStatus, from_status: order.status }),
            });
            if (response.ok) { close(); refresh(); return; }
            const body = await response.json().catch(() => ({}));
            error.textContent = body.errors?.status?.[0] ?? (response.status === 419 ? 'Votre session a expiré : rechargez la page.' : 'Impossible de modifier cette commande. Ouvrez-la depuis la liste.');
            choice.hidden = true;
            confirmBox.hidden = true;
            closeButton.hidden = false;
            closeButton.focus();
        } catch {
            error.textContent = 'Connexion interrompue : la commande n’a pas été modifiée. Réessayez.';
        } finally {
            error.hidden = false;
            overlay.querySelectorAll('.order-alert-button').forEach(button => { button.disabled = false; });
        }
    };

    call.addEventListener('click', () => {
        stopSound();
        call.hidden = true;
        detail.hidden = false;
        overlay.classList.add('is-open');
        $('[data-order-alert-accept]').focus({ preventScroll: true });
    });
    $('[data-order-alert-accept]').addEventListener('click', () => setStatus('preparing'));
    $('[data-order-alert-refuse]').addEventListener('click', () => { choice.hidden = true; confirmBox.hidden = false; $('[data-order-alert-back]').focus(); });
    $('[data-order-alert-back]').addEventListener('click', () => { confirmBox.hidden = true; choice.hidden = false; $('[data-order-alert-refuse]').focus(); });
    $('[data-order-alert-refuse-confirm]').addEventListener('click', () => setStatus('cancelled'));
    closeButton.addEventListener('click', () => { close(); refresh(); });

    // Browsers only allow sound after a gesture on the page: play it once, muted, from that gesture.
    const loadSound = () => { sound ??= Object.assign(new Audio(toggle.dataset.sound), { loop: true, preload: 'auto' }); };
    const unlockSound = async () => {
        loadSound();
        if (!sound.paused) return true; // already ringing for an order
        sound.muted = true;
        let unlocked = true;
        try { await sound.play(); } catch { unlocked = false; }
        sound.pause();
        sound.currentTime = 0;
        sound.muted = false;
        return unlocked;
    };
    const unlockOnFirstTouch = () => {
        const unlock = async () => {
            if (!enabled || !(await unlockSound())) return;
            document.removeEventListener('pointerdown', unlock, true);
            document.removeEventListener('keydown', unlock, true);
            say('Mode commande activé : gardez cette page ouverte, chaque nouvelle commande du jour s’affichera en plein écran.');
        };
        document.addEventListener('pointerdown', unlock, true);
        document.addEventListener('keydown', unlock, true);
    };

    const enable = async ({ fromClick }) => {
        enabled = true;
        // Switched on now: orders already waiting are on the board and not announced. Back after a reload: only orders this
        // device has not seen yet are announced (all of them if nothing was remembered, rather than miss one).
        const seen = fromClick ? null : loadSeen();
        announced = seen ?? new Set();
        primed = !fromClick;
        loadSound();
        if (!fromClick) {
            // After a reload no gesture has happened yet (a muted test play would wrongly succeed): wait for the first touch.
            say('Mode commande toujours activé. Touchez la page une fois pour autoriser le son des alertes.');
            unlockOnFirstTouch();
        } else if (await unlockSound()) {
            say('Mode commande activé : gardez cette page ouverte, chaque nouvelle commande du jour s’affichera en plein écran.');
        } else {
            say('Mode commande activé, mais le son n’a pas pu être autorisé : vérifiez les réglages audio du navigateur.');
        }
        keepAwake();
        refresh();
    };

    toggle.addEventListener('change', () => {
        remember(toggle.checked);
        if (toggle.checked) { enable({ fromClick: true }); return; }
        enabled = false;
        queue = [];
        if (current) close();
        wakeLock?.release().catch(() => {});
        say(null);
    });
    toggle.checked = remembered();
    if (toggle.checked) enable({ fromClick: false });

    return {
        feedUrl(url) {
            if (!enabled) return url;
            const withIncoming = new URL(url, window.location.href);
            withIncoming.searchParams.set('incoming', '1');
            return withIncoming.toString();
        },
        receive(incoming) {
            if (!enabled || !Array.isArray(incoming)) return;
            const waiting = new Set(incoming.map(order => order.id));
            // First answer after a click: orders already waiting are on the board and not announced (after a reload, unseen ones are).
            incoming.forEach(order => {
                if (!announced.has(order.id) && primed) queue.push(order);
                announced.add(order.id);
            });
            primed = true;
            // Accepted or refused meanwhile (on another screen…): no longer announced, and no longer worth remembering.
            queue = queue.filter(order => waiting.has(order.id));
            announced = new Set([...announced].filter(id => waiting.has(id)));
            // Orders still on screen or in the queue are not answered yet: after a reload they must ring again.
            const pending = new Set([...queue.map(order => order.id), ...(current ? [current.id] : [])]);
            saveSeen([...announced].filter(id => !pending.has(id)));
            if (current && !call.hidden && !waiting.has(current.id)) close();
            else if (!current && queue.length) showNext();
        },
    };
}

document.querySelector('[data-enable-push]')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    const status = document.querySelector('[data-push-status]');
    button.disabled = true;
    try {
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.isSecureContext) throw new Error('Utilisez un navigateur compatible et une connexion HTTPS.');
        if (await Notification.requestPermission() !== 'granted') throw new Error('Les notifications ne sont pas autorisées. Vous pouvez modifier ce choix dans les réglages du navigateur.');
        await navigator.serviceWorker.register('/sw.js');
        const registration = await navigator.serviceWorker.ready;
        const key = button.dataset.key.replace(/-/g, '+').replace(/_/g, '/');
        const applicationServerKey = Uint8Array.from(atob(key + '='.repeat((4 - key.length % 4) % 4)), char => char.charCodeAt(0));
        const subscription = await registration.pushManager.getSubscription() ?? await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey });
        const response = await fetch(button.dataset.url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, body: JSON.stringify(subscription.toJSON()) });
        if (!response.ok) throw new Error('Impossible d’enregistrer cet appareil. Réessayez.');
        status.textContent = 'Notifications activées sur cet appareil.';
    } catch (error) { status.textContent = error.message; }
    finally { button.disabled = false; }
});

const variantsToggle = document.querySelector('[data-variants-toggle]');
const syncVariants = () => {
    if (!variantsToggle) return;
    const panel = document.querySelector('[data-variants-panel]');
    panel.hidden = !variantsToggle.checked;
    panel.querySelectorAll('input, select').forEach(input => {
        input.disabled = !variantsToggle.checked;
        input.required = variantsToggle.checked && input.hasAttribute('data-variant-required');
    });
    const price = document.querySelector('[data-base-price]');
    if (price) { price.disabled = variantsToggle.checked; price.required = !variantsToggle.checked; }
};
variantsToggle?.addEventListener('change', syncVariants);
document.querySelector('[data-add-variant]')?.addEventListener('click', () => {
    const rows = document.querySelector('[data-variant-rows]');
    const indices = [...rows.querySelectorAll('input[name]')].map(input => Number(input.name.match(/\[(\d+)\]/)?.[1] ?? -1));
    const index = Math.max(-1, ...indices) + 1;
    rows.insertAdjacentHTML('beforeend', document.querySelector('[data-variant-template]').innerHTML.replaceAll('__INDEX__', String(index)));
    syncVariants();
});
document.querySelector('[data-variant-rows]')?.addEventListener('click', event => {
    event.target.closest('[data-remove-variant]')?.closest('[data-variant-row]').remove();
});
syncVariants();
const offerProductToggle = document.querySelector('[data-offer-product-toggle]');
const syncOfferProduct = () => {
    if (!offerProductToggle) return;
    const fields = document.querySelector('[data-offer-product-fields]');
    fields.hidden = !offerProductToggle.checked;
    fields.querySelectorAll('input, textarea').forEach(input => { input.disabled = !offerProductToggle.checked; });
};
offerProductToggle?.addEventListener('change', syncOfferProduct);
syncOfferProduct();
const noEndDate = document.querySelector('[data-no-end-date]');
const syncEndDate = () => {
    if (!noEndDate) return;
    const end = document.querySelector('[data-offer-end]');
    end.disabled = noEndDate.checked;
    end.required = !noEndDate.checked;
};
noEndDate?.addEventListener('change', syncEndDate);
syncEndDate();
const weekdayToggle = document.querySelector('[data-weekday-toggle]');
const syncWeekdays = () => {
    if (!weekdayToggle) return;
    const days = document.querySelector('[data-weekday-days]');
    days.hidden = !weekdayToggle.checked;
    days.querySelectorAll('input').forEach((input) => { input.disabled = !weekdayToggle.checked; });
};
weekdayToggle?.addEventListener('change', syncWeekdays);
syncWeekdays();
// A dish placed in a category reserved for menus is sold only in menus: it is offered the sides reserved for menus.
const productCategory = document.querySelector('[data-product-category]');
const syncMenuOnly = () => {
    if (!productCategory) return;
    const menuOnly = productCategory.selectedOptions[0]?.dataset.menuOnly === '1';
    const menuType = productCategory.selectedOptions[0]?.dataset.menuType ?? '';
    document.querySelector('[data-menu-only-note]').hidden = !menuOnly;
    document.querySelectorAll('[data-sides-classic]').forEach(element => { element.hidden = menuOnly; });
    document.querySelector('[data-sides-menu-only]').hidden = !menuOnly;
    document.querySelectorAll('[data-side-choice]').forEach(label => {
        const shown = (label.dataset.menuOnly === '1') === menuOnly && (!menuOnly || label.dataset.menuType === menuType);
        label.hidden = !shown;
        label.querySelector('input').disabled = !shown;
    });
};
productCategory?.addEventListener('change', syncMenuOnly);
syncMenuOnly();

// The home intro fills the rest of the window, whatever the height of the banner and header above it.
const homeIntro = document.querySelector('[data-home-intro]');
if (homeIntro) {
    const fit = () => homeIntro.style.setProperty('--intro-top', `${Math.round(homeIntro.getBoundingClientRect().top + window.scrollY)}px`);
    fit();
    window.addEventListener('resize', fit);
}

// Home carousel: turns every 3 seconds, pauses on hover, focus or hidden tab.
const carousel = document.querySelector('[data-hero-carousel]');
if (carousel) {
    const slides = [...carousel.querySelectorAll('.hero-slide')];
    const dots = [...carousel.querySelectorAll('[data-carousel-dot]')];
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let active = 0;
    let timer = null;
    // With reduced motion, slides only change when the visitor picks one.
    const paused = reducedMotion;
    let held = false;

    const show = (index, direction = 1) => {
        if (index === active) return;
        const current = slides[active];
        const next = slides[index];
        // Place the incoming slide on the side it comes from, without animating that jump.
        next.classList.add('no-transition');
        next.classList.remove('from-left', 'from-right');
        next.classList.add(direction > 0 ? 'from-right' : 'from-left');
        void next.offsetWidth;
        next.classList.remove('no-transition', 'from-left', 'from-right');
        next.classList.add('is-active');
        next.inert = false;
        current.classList.remove('is-active', 'from-left', 'from-right');
        current.classList.add(direction > 0 ? 'from-left' : 'from-right');
        current.inert = true;
        dots.forEach((dot, i) => (i === index ? dot.setAttribute('aria-current', 'true') : dot.removeAttribute('aria-current')));
        active = index;
    };
    const schedule = () => {
        clearInterval(timer);
        timer = paused || held || document.hidden ? null : setInterval(() => show((active + 1) % slides.length), 3000);
    };

    dots.forEach((dot, i) => dot.addEventListener('click', () => {
        show(i, i > active ? 1 : -1);
        schedule();
    }));
    // Hovering or focusing a slide holds it, so a link never moves away under the pointer.
    carousel.addEventListener('pointerenter', (event) => { if (event.pointerType === 'mouse') { held = true; schedule(); } });
    carousel.addEventListener('pointerleave', () => { held = false; schedule(); });
    carousel.addEventListener('focusin', () => { held = true; schedule(); });
    carousel.addEventListener('focusout', (event) => { if (!carousel.contains(event.relatedTarget)) { held = false; schedule(); } });
    document.addEventListener('visibilitychange', schedule);

    let touchX = null;
    carousel.addEventListener('touchstart', (event) => { touchX = event.touches[0].clientX; }, { passive: true });
    carousel.addEventListener('touchend', (event) => {
        const distance = touchX === null ? 0 : event.changedTouches[0].clientX - touchX;
        touchX = null;
        if (Math.abs(distance) < 40) return;
        show((active + (distance < 0 ? 1 : -1) + slides.length) % slides.length, distance < 0 ? 1 : -1);
        schedule();
    }, { passive: true });

    schedule();
}

// Menu categories switch in place: only the menu section changes, without reloading or jumping to the top.
// The home page keeps normal links, so its hero never sits above another page's address.
if (document.querySelector('#carte') && location.pathname !== '/') {
    let shownUrl = location.href.split('#')[0];
    const switchCatalog = async (url, push) => {
        const current = document.querySelector('#carte');
        current.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' } });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector('#carte');
            if (!response.ok || !next) throw new Error();
            const chipFocused = document.activeElement?.closest('.category-links');
            const fromTile = document.activeElement?.matches('[data-catalog-switch]');
            current.replaceWith(next);
            // Keep the header link of the page shown (La carte / Les offres) highlighted.
            const mainNav = page.querySelector('.main-nav');
            if (mainNav) document.querySelector('.main-nav')?.replaceWith(mainNav);
            bindCatalogCards(next);
            centerActiveTab(next.querySelector('.category-links'));
            measureSticky();
            bindCatalogFilters(next);
            document.title = page.title;
            shownUrl = url.split('#')[0];
            if (push) history.pushState({ catalog: true }, '', shownUrl);
            if (chipFocused) next.querySelector('.category-links .active')?.focus({ preventScroll: true });
            // A menu category tile or « Retour » was used: the focus goes to the first link of what replaced it.
            else if (fromTile) next.querySelector('[data-catalog-switch]')?.focus({ preventScroll: true });
            // Bring the section back into view only when the visitor had scrolled past its top.
            if (next.getBoundingClientRect().top < 0) next.scrollIntoView({ block: 'start' });
        } catch {
            location.href = url;
        }
    };
    document.addEventListener('click', (event) => {
        // Category chips, and in the "Menus" tab the category tiles and their « Retour » button.
        const link = event.target.closest('.category-links a, a[data-catalog-switch]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.origin !== location.origin) return;
        event.preventDefault();
        // « Tout voir » lists every category in its own section: a chip then scrolls to it instead of filtering.
        if (scrollToSection(link)) return;
        if (link.href.split('#')[0] !== shownUrl) switchCatalog(link.href, true);
    });
    window.addEventListener('popstate', () => {
        if (location.href.split('#')[0] !== shownUrl) switchCatalog(location.href, false);
    });
}

// Admin forms that change an order (add or remove an article, move the pickup) ask for a confirmation first.
document.addEventListener('submit', (event) => {
    const message = event.target.dataset?.confirm;
    if (message && !window.confirm(message)) event.preventDefault();
}, true);

// Customer order pages (home banner, « Mes commandes », an order): every 3 seconds they ask whether one of the
// customer's orders changed, and if so refresh their order sections in place, without reloading the page.
const tracker = document.querySelector('[data-order-tracking]');
if (tracker) {
    const url = tracker.dataset.orderTracking;
    let signature = tracker.dataset.signature;
    let checking = false;
    let timer = null;
    const typing = region => region.contains(document.activeElement) && document.activeElement.matches('input, textarea, select');
    const check = async () => {
        if (document.hidden || checking) return;
        checking = true;
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!response.ok) return;
            const latest = (await response.json()).signature;
            if (latest === signature) return;
            const page = await fetch(location.href, { headers: { Accept: 'text/html' }, cache: 'no-store' });
            if (!page.ok) return;
            const next = new DOMParser().parseFromString(await page.text(), 'text/html');
            const regions = [...document.querySelectorAll('[data-live-region]')];
            if (regions.some(typing)) return; // Try again once the customer has finished typing.
            for (const region of regions) {
                const fresh = next.querySelector(`[data-live-region="${region.dataset.liveRegion}"]`);
                if (fresh) region.replaceWith(document.importNode(fresh, true)); else region.remove();
            }
            signature = latest;
            // Nothing left to follow (the order was collected or cancelled): stop asking.
            if (!document.querySelector('[data-order-tracking]')) clearInterval(timer);
        } catch {
            // Offline for a moment: the next check will catch up.
        } finally {
            checking = false;
        }
    };
    timer = setInterval(check, 3000);
    document.addEventListener('visibilitychange', check);
}

// Phones: the main navigation folds behind a "Menu" button in a one-line header.
const siteHeader = document.querySelector('[data-site-header]');
const navToggle = siteHeader?.querySelector('[data-nav-toggle]');
if (siteHeader && navToggle) {
    const setOpen = open => {
        siteHeader.classList.toggle('nav-open', open);
        navToggle.setAttribute('aria-expanded', String(open));
        navToggle.querySelector('[data-nav-toggle-label]').textContent = open ? 'Fermer' : 'Menu';
    };
    navToggle.hidden = false;
    siteHeader.dataset.navReady = '';
    navToggle.addEventListener('click', () => setOpen(!siteHeader.classList.contains('nav-open')));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && siteHeader.classList.contains('nav-open')) { setOpen(false); navToggle.focus(); }
    });
    document.addEventListener('click', event => {
        if (siteHeader.classList.contains('nav-open') && !siteHeader.contains(event.target)) setOpen(false);
    });
}

// Category tabs: the active tab is scrolled into view, so the page you are on is never hidden off-screen.
function centerActiveTab(tabs, smooth = false) {
    const active = tabs?.querySelector('a.active');
    if (active && tabs.scrollWidth > tabs.clientWidth) {
        const tab = active.getBoundingClientRect(), bar = tabs.getBoundingClientRect();
        tabs.scrollTo({ left: tabs.scrollLeft + (tab.left + tab.width / 2) - (bar.left + bar.width / 2), behavior: smooth ? 'smooth' : 'instant' });
    }
}
document.querySelectorAll('.category-links').forEach(tabs => centerActiveTab(tabs));

// The category chips stay under the header while the menu scrolls: their offsets follow the real heights.
function measureSticky() {
    const header = document.querySelector('[data-site-header]');
    const sticky = header && getComputedStyle(header).position === 'sticky';
    document.documentElement.style.setProperty('--header-h', `${sticky ? Math.round(header.getBoundingClientRect().height) : 0}px`);
    const chips = document.querySelector('#carte .category-links');
    document.documentElement.style.setProperty('--chips-h', `${chips ? Math.round(chips.getBoundingClientRect().height) : 0}px`);
}
measureSticky();
window.addEventListener('resize', measureSticky);

// Category sections of « Tout voir »: the chip of the section being read lights up (scroll spy).
const chipFor = group => [...document.querySelectorAll('#carte .category-links a')].find(link => {
    const url = new URL(link.href, location.href);
    return url.pathname === '/menu' && (url.searchParams.get('category') ?? '') === group;
});
function scrollToSection(link) {
    if (!link.closest('.category-links') || !document.querySelector('[data-catalog-group]')) return false;
    const url = new URL(link.href, location.href);
    if (url.pathname !== '/menu') return false;
    const group = url.searchParams.get('category');
    const target = group ? document.getElementById('rubrique-' + group) : document.querySelector('#carte');
    if (!target) return false;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    target.scrollIntoView({ block: 'start', behavior: reduced ? 'instant' : 'smooth' });
    setActiveChip(link);
    return true;
}
function setActiveChip(link) {
    const tabs = link?.closest('.category-links');
    if (!tabs || link.classList.contains('active')) return;
    tabs.querySelectorAll('a.active').forEach(other => { other.classList.remove('active'); other.removeAttribute('aria-current'); });
    link.classList.add('active');
    link.setAttribute('aria-current', 'true');
    centerActiveTab(tabs, true);
}
let spyFrame = 0;
window.addEventListener('scroll', () => {
    if (spyFrame) return;
    spyFrame = requestAnimationFrame(() => {
        spyFrame = 0;
        const headings = [...document.querySelectorAll('[data-catalog-group]')].filter(heading => !heading.hidden);
        if (!headings.length) return;
        const line = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--header-h')) + parseInt(getComputedStyle(document.documentElement).getPropertyValue('--chips-h')) + 24;
        const current = headings.filter(heading => heading.getBoundingClientRect().top <= line).pop();
        setActiveChip(chipFor(current ? current.dataset.catalogGroup : ''));
    });
}, { passive: true });

// Back-office promotional offer form: only the fields of the chosen type and target are shown.
const promotionForm = document.querySelector('[data-promotion-form]');
if (promotionForm) {
    const refresh = () => {
        const type = promotionForm.querySelector('[name="type"]:checked')?.value;
        promotionForm.querySelectorAll('[data-promotion-show]').forEach(part => { part.hidden = !part.dataset.promotionShow.split(' ').includes(type); });
        promotionForm.querySelectorAll('[data-target-pick]').forEach(pick => {
            const kind = pick.querySelector('[data-target-kind]').value;
            pick.querySelectorAll('[data-target-for]').forEach(field => {
                field.hidden = field.dataset.targetFor !== kind;
                field.querySelector('select').required = !field.hidden && !field.closest('[hidden]');
            });
        });
    };
    promotionForm.addEventListener('change', refresh);
    refresh();
}

// Admin: "Copier" buttons put their value on the clipboard and confirm for a moment.
document.addEventListener('click', async event => {
    const button = event.target.closest('[data-copy]');
    if (!button) return;
    try {
        await navigator.clipboard.writeText(button.dataset.copy);
        const label = button.textContent;
        button.textContent = 'Copié ✓';
        setTimeout(() => { button.textContent = label; }, 1800);
    } catch {
        window.prompt('Copiez cette adresse :', button.dataset.copy);
    }
});

// Admin quick search: Ctrl+K (or ⌘K, or "/") opens a window that finds orders as you type.
const searchDialog = document.querySelector('[data-admin-search]');
if (searchDialog) {
    const input = searchDialog.querySelector('[data-admin-search-input]');
    const list = searchDialog.querySelector('[data-admin-search-results]');
    const help = searchDialog.querySelector('[data-admin-search-help]');
    const trigger = document.querySelector('[data-admin-search-trigger]');
    let timer, controller, active = -1;
    const items = () => [...list.querySelectorAll('a')];
    const highlight = index => {
        const links = items();
        active = links.length ? (index + links.length) % links.length : -1;
        links.forEach((link, i) => link.setAttribute('aria-selected', String(i === active)));
        links[active]?.scrollIntoView({ block: 'nearest' });
    };
    const open = (value = '') => {
        if (!searchDialog.open) searchDialog.showModal();
        input.value = value;
        input.focus();
        search();
    };
    const search = () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            const term = input.value.trim();
            help.hidden = term !== '';
            if (term === '') { list.replaceChildren(); return; }
            controller?.abort();
            controller = new AbortController();
            try {
                const response = await fetch(searchDialog.dataset.url + '?q=' + encodeURIComponent(term), { headers: { Accept: 'application/json' }, signal: controller.signal });
                if (!response.ok) throw new Error();
                const { results } = await response.json();
                list.replaceChildren(...(results.length ? results.map(result => {
                    const item = document.createElement('li');
                    const link = Object.assign(document.createElement('a'), { href: result.url });
                    link.setAttribute('role', 'option');
                    const label = Object.assign(document.createElement('strong'), { className: 'search-label', textContent: result.label });
                    const who = document.createElement('span');
                    who.append(Object.assign(document.createElement('b'), { textContent: result.customer }), Object.assign(document.createElement('small'), { textContent: result.pickup + ' · ' + result.number }));
                    const status = Object.assign(document.createElement('span'), { className: 'badge status-' + result.status_key, textContent: result.status });
                    const total = Object.assign(document.createElement('span'), { className: 'search-total', textContent: result.total });
                    link.append(label, who, status, total);
                    item.append(link);
                    return item;
                }) : [Object.assign(document.createElement('li'), { className: 'search-empty', textContent: 'Aucune commande ne correspond à « ' + term + ' ».' })]));
                highlight(0);
            } catch (error) {
                if (error.name !== 'AbortError') list.replaceChildren(Object.assign(document.createElement('li'), { className: 'search-empty', textContent: 'La recherche n’a pas abouti. Réessayez.' }));
            }
        }, 180);
    };
    input.addEventListener('input', search);
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); highlight(active + (event.key === 'ArrowDown' ? 1 : -1)); }
        if (event.key === 'Enter') { event.preventDefault(); const link = items()[active]; if (link) window.location.href = link.href; }
    });
    searchDialog.addEventListener('click', event => { if (event.target === searchDialog) searchDialog.close(); });
    trigger?.addEventListener('submit', event => { event.preventDefault(); open(trigger.querySelector('input').value); });
    trigger?.querySelector('input').addEventListener('focus', event => { event.target.blur(); open(event.target.value); });
    document.addEventListener('keydown', event => {
        const typing = event.target.closest('input, textarea, select, [contenteditable]');
        if (((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') || (event.key === '/' && !typing)) {
            event.preventDefault();
            open();
        }
    });
}

// Adding to the cart from the menu card: the page stays put and a side panel shows the cart.
const cartDrawer = document.querySelector('[data-cart-drawer]');
if (cartDrawer) {
    const content = cartDrawer.querySelector('[data-cart-drawer-content]');
    let lastFocus = null;
    const close = () => {
        cartDrawer.classList.remove('is-open');
        setTimeout(() => { cartDrawer.hidden = true; }, 220);
        document.documentElement.classList.remove('cart-drawer-open');
        lastFocus?.focus?.();
    };
    const open = html => {
        content.innerHTML = html;
        cartDrawer.hidden = false;
        requestAnimationFrame(() => cartDrawer.classList.add('is-open'));
        document.documentElement.classList.add('cart-drawer-open');
        content.focus();
    };
    const updateCounts = (count, total) => {
        document.querySelectorAll('.cart-link').forEach(link => {
            link.classList.toggle('has-items', count > 0);
            link.setAttribute('aria-label', 'Mon panier, ' + count + ' article(s)');
            const badge = link.querySelector('span');
            if (badge) {
                badge.textContent = count;
                badge.animate?.([{ transform: 'scale(1.35)' }, { transform: 'scale(1)' }], { duration: 320, easing: 'cubic-bezier(.22, 1, .36, 1)' });
            }
        });
        const mobile = document.querySelector('[data-mobile-cart]');
        if (mobile) {
            mobile.hidden = count === 0;
            mobile.querySelector('.mobile-cart-count').textContent = count;
            if (Number.isFinite(total)) mobile.querySelector('[data-mobile-cart-total]').textContent = (total / 100).toLocaleString('fr-FR', { style: 'currency', currency: 'EUR' });
        }
    };
    cartDrawer.addEventListener('click', event => {
        if (event.target === cartDrawer || event.target.closest('[data-cart-drawer-close]')) close();
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !cartDrawer.hidden) close(); });
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || form.closest('[data-cart-drawer]') || form.hasAttribute('data-no-drawer')) return;
        if (form.elements.mode?.value !== 'add' || new URL(form.action, location.href).pathname !== new URL(cartDrawer.dataset.url, location.href).pathname) return;
        event.preventDefault();
        const button = event.submitter ?? form.querySelector('button');
        lastFocus = button;
        button?.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form, event.submitter), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await response.json().catch(() => ({}));
            if (data.redirect) { location.href = data.redirect; return; }
            if (!response.ok || !data.html) { form.submit(); return; }
            updateCounts(data.count, data.total);
            open(data.html);
        } catch {
            form.submit();
        } finally {
            button?.removeAttribute('aria-busy');
            delete form.dataset.chosen;
        }
    });
}

// Menu card filters: vegetarian, without an allergen. Dishes whose allergens are not filled in are hidden as soon as an allergen is excluded.
function bindCatalogFilters(root = document) {
    const catalogFilters = root.querySelector('[data-catalog-filters]');
    if (!catalogFilters) return;
    const cards = [...root.querySelectorAll('[data-filter-card]')];
    const headings = [...root.querySelectorAll('[data-catalog-group]')];
    const status = catalogFilters.querySelector('[data-filter-status]');
    const reset = catalogFilters.querySelector('[data-filter-reset]');
    const count = catalogFilters.querySelector('[data-filter-count]');
    const inputs = [...catalogFilters.querySelectorAll('input')];
    const storageKey = 'sithinem-menu-filters';
    try { const saved = JSON.parse(sessionStorage.getItem(storageKey) ?? '[]'); inputs.forEach(input => { input.checked = saved.includes(input.value); }); } catch { /* private browsing: filters start empty */ }
    const apply = () => {
        const veggie = catalogFilters.querySelector('[data-filter-veggie]')?.checked;
        const excluded = inputs.filter(input => input.matches('[data-filter-allergen]') && input.checked).map(input => input.value);
        let shown = 0;
        cards.forEach(card => {
            const known = card.hasAttribute('data-allergens');
            const allergens = (card.dataset.allergens ?? '').split(' ').filter(Boolean);
            const visible = (!veggie || card.hasAttribute('data-veggie')) && (!excluded.length || (known && !excluded.some(code => allergens.includes(code))));
            card.hidden = !visible;
            if (visible) shown++;
        });
        // A section title without any dish left disappears with its dishes.
        headings.forEach(heading => { heading.hidden = !cards.some(card => card.dataset.group === heading.dataset.catalogGroup && !card.hidden); });
        const chosen = inputs.filter(input => input.checked).length;
        const active = chosen > 0;
        reset.hidden = !active;
        if (count) { count.hidden = !active; count.textContent = String(chosen); }
        if (active) catalogFilters.open = true;
        status.textContent = !active ? '' : shown === 0 ? 'Aucun plat ne correspond à ces filtres dans cette rubrique.' : shown + ' plat' + (shown > 1 ? 's' : '') + ' correspond' + (shown > 1 ? 'ent' : '') + (excluded.length ? ' (les plats sans information sur les allergènes sont masqués).' : '.');
        try { sessionStorage.setItem(storageKey, JSON.stringify(inputs.filter(input => input.checked).map(input => input.value))); } catch { /* not saved */ }
    };
    inputs.forEach(input => input.addEventListener('change', apply));
    reset.addEventListener('click', () => { inputs.forEach(input => { input.checked = false; }); apply(); });
    apply();
}
bindCatalogFilters();

// Back office: confirmation messages leave by themselves (later when long, never while hovered or focused).
document.querySelectorAll('[data-toast]').forEach(toast => {
    let timer;
    const leave = () => { toast.classList.add('is-leaving'); setTimeout(() => toast.remove(), 260); };
    const start = () => { clearTimeout(timer); timer = setTimeout(leave, Math.min(10000, 4000 + toast.textContent.length * 40)); };
    toast.querySelector('[data-toast-close]')?.addEventListener('click', leave);
    toast.addEventListener('mouseenter', () => clearTimeout(timer));
    toast.addEventListener('mouseleave', start);
    toast.addEventListener('focusin', () => clearTimeout(timer));
    start();
});

// Forms marked data-unsaved-warning: leaving the page with unsaved changes asks for confirmation.
const watchedForms = [...document.querySelectorAll('form[data-unsaved-warning]')];
if (watchedForms.length) {
    const snapshot = form => JSON.stringify([...new FormData(form)].filter(([name]) => name !== '_token').map(([name, value]) => [name, value instanceof File ? value.name : value]));
    const initial = new Map(watchedForms.map(form => [form, snapshot(form)]));
    let submitting = false;
    watchedForms.forEach(form => form.addEventListener('submit', () => { submitting = true; }));
    window.addEventListener('beforeunload', event => {
        if (submitting || !watchedForms.some(form => snapshot(form) !== initial.get(form))) return;
        event.preventDefault();
        event.returnValue = '';
    });
}

// Opening hours: "Copier sur les autres jours" applies a day's state and hours to the whole week.
document.querySelectorAll('[data-copy-hours]').forEach(button => button.addEventListener('click', () => {
    const row = button.closest('[data-hours-row]');
    const [open, start, end] = ['input[role=switch]', 'input[name$="[starts_at]"]', 'input[name$="[ends_at]"]'].map(selector => row.querySelector(selector));
    document.querySelectorAll('[data-hours-row]').forEach(other => {
        if (other === row) return;
        other.querySelector('input[role=switch]').checked = open.checked;
        other.querySelector('input[name$="[starts_at]"]').value = start.value;
        other.querySelector('input[name$="[ends_at]"]').value = end.value;
    });
    button.textContent = 'Copié ✓ · pensez à enregistrer';
    setTimeout(() => { button.textContent = 'Copier sur les autres jours'; }, 2500);
}));

// Service board: "Prochain retrait" counts down every 20 seconds (the board itself is re-rendered by the feed).
const updateCountdowns = () => document.querySelectorAll('[data-next-pickup]').forEach(block => {
    const minutes = Math.round((new Date(block.dataset.nextPickup) - Date.now()) / 60000);
    const label = block.querySelector('[data-countdown]');
    label.textContent = minutes > 0 ? 'dans ' + minutes + ' min' : minutes === 0 ? 'maintenant' : 'depuis ' + -minutes + ' min';
    block.classList.toggle('is-soon', minutes <= 10 && minutes >= 0);
    block.classList.toggle('is-late', minutes < 0);
});
if (document.querySelector('[data-board-orders]')) {
    updateCountdowns();
    setInterval(updateCountdowns, 20000);
    new MutationObserver(updateCountdowns).observe(document.querySelector('[data-board-orders]'), { childList: true });
}

// Kitchen screen: high contrast, large type, nothing but the orders. Remembered on this device.
const kitchenButton = document.querySelector('[data-kitchen-screen]');
if (kitchenButton) {
    const set = on => {
        document.documentElement.classList.toggle('kitchen-screen', on);
        kitchenButton.setAttribute('aria-pressed', String(on));
        kitchenButton.textContent = on ? 'Quitter l’écran cuisine' : 'Écran cuisine';
        try { localStorage.setItem('sithinem-kitchen-screen', on ? '1' : '0'); } catch { /* not remembered */ }
    };
    let saved = false;
    try { saved = localStorage.getItem('sithinem-kitchen-screen') === '1'; } catch { /* default off */ }
    set(saved);
    kitchenButton.addEventListener('click', () => {
        const on = !document.documentElement.classList.contains('kitchen-screen');
        set(on);
        if (on) document.documentElement.requestFullscreen?.().catch(() => {});
        else if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    });
}

// Back-office menu card: drag a dish (or use ↑ ↓) to change its place in its category; the order is saved at once.
const toast = message => {
    document.querySelectorAll('[data-toast]').forEach(old => old.remove());
    const box = Object.assign(document.createElement('div'), { className: 'toast', role: 'status' });
    box.dataset.toast = '';
    box.append(Object.assign(document.createElement('span'), { textContent: message }));
    document.body.append(box);
    setTimeout(() => { box.classList.add('is-leaving'); setTimeout(() => box.remove(), 260); }, 3500);
};
document.querySelectorAll('[data-sortable]').forEach(list => {
    let dragged = null;
    const save = async () => {
        const ids = [...list.querySelectorAll(':scope > [data-sort-id]')].map(item => Number(item.dataset.sortId));
        try {
            const response = await fetch(list.dataset.url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ ids }) });
            if (!response.ok) throw new Error();
            toast('Ordre de la carte enregistré.');
        } catch {
            toast('L’ordre n’a pas pu être enregistré. Rechargez la page.');
        }
    };
    list.addEventListener('dragstart', event => {
        dragged = event.target.closest('[data-sort-id]');
        if (!dragged || dragged.parentElement !== list) { dragged = null; return; }
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', dragged.dataset.sortId);
        requestAnimationFrame(() => dragged?.classList.add('is-dragging'));
    });
    list.addEventListener('dragover', event => {
        if (!dragged) return;
        event.preventDefault();
        const over = event.target.closest('[data-sort-id]');
        if (!over || over === dragged || over.parentElement !== list) return;
        const box = over.getBoundingClientRect();
        list.insertBefore(dragged, event.clientY > box.top + box.height / 2 ? over.nextSibling : over);
    });
    list.addEventListener('drop', event => { if (dragged) event.preventDefault(); });
    list.addEventListener('dragend', () => {
        if (!dragged) return;
        dragged.classList.remove('is-dragging');
        dragged = null;
        save();
    });
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-sort-move]');
        if (!button) return;
        const item = button.closest('[data-sort-id]');
        const target = Number(button.dataset.sortMove) < 0 ? item.previousElementSibling : item.nextElementSibling?.nextElementSibling ?? null;
        if (Number(button.dataset.sortMove) < 0 && !target) return;
        if (Number(button.dataset.sortMove) > 0 && !item.nextElementSibling) return;
        list.insertBefore(item, target);
        button.focus();
        save();
    });
});

// "En vente / En rupture" switch of the menu card list, without reloading the page.
document.querySelectorAll('[data-stock-form]').forEach(form => form.addEventListener('submit', async event => {
    event.preventDefault();
    const button = form.querySelector('button');
    button.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
        const data = await response.json();
        if (!response.ok) throw new Error();
        button.setAttribute('aria-checked', String(data.available));
        button.querySelector('b').textContent = data.available ? 'En vente' : 'En rupture';
        form.elements.available.value = data.available ? '0' : '1';
        const row = form.closest('[data-sort-id]');
        const badge = row?.querySelector('.product-row > .badge');
        if (badge && !badge.textContent.includes('déclinaisons')) { badge.textContent = data.available ? 'En vente' : 'Indisponible'; badge.classList.toggle('danger', !data.available); }
        toast(data.message);
    } catch {
        form.submit();
    } finally {
        button.removeAttribute('aria-busy');
    }
}));

// Formula form: live preview of the tile and card the customer will see.
const formulaPreview = document.querySelector('[data-formula-preview]');
if (formulaPreview) {
    const form = formulaPreview.closest('form');
    const image = formulaPreview.querySelector('[data-preview-image]');
    const initial = formulaPreview.querySelector('[data-preview-initial]');
    let objectUrl = null;
    const render = () => {
        const name = form.elements.name.value.trim() || 'Nom de la formule';
        formulaPreview.querySelectorAll('[data-preview-name]').forEach(node => { node.textContent = name; });
        initial.textContent = name.charAt(0).toUpperCase();
        const price = Number.parseFloat(form.elements.price.value.replace(',', '.'));
        formulaPreview.querySelector('[data-preview-price]').textContent = Number.isFinite(price) ? price.toFixed(2).replace('.', ',') : '—';
        const description = form.elements.description.value.trim();
        const descriptionNode = formulaPreview.querySelector('[data-preview-description]');
        descriptionNode.textContent = description;
        descriptionNode.hidden = description === '';
        const mode = form.querySelector('[data-formula-mode]:checked');
        const parts = mode?.value === 'categories'
            ? [...form.querySelectorAll('input[name="categories[]"]:checked')].map(input => input.closest('label').textContent.trim())
            : [mode?.closest('label').querySelector('small')?.textContent.trim() ?? ''];
        formulaPreview.querySelector('[data-preview-parts]').textContent = parts.filter(Boolean).join(' · ') || 'Choisissez sa composition à droite.';
        const active = form.querySelector('input[name="available"][type=checkbox]')?.checked;
        const visible = form.querySelector('input[name="visible"][type=checkbox]')?.checked;
        formulaPreview.querySelector('[data-preview-state]').textContent = !active ? 'Inactive : les clients ne peuvent pas la commander.' : !visible ? 'Masquée de l’onglet Menus (accessible par son lien).' : 'Visible et commandable.';
        formulaPreview.classList.toggle('is-off', !active || !visible);
    };
    form.addEventListener('input', render);
    form.addEventListener('change', event => {
        if (event.target.name === 'image' && event.target.files?.[0]) {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(event.target.files[0]);
            image.src = objectUrl;
            image.hidden = false;
            initial.hidden = true;
        }
        if (event.target.name === 'remove_image') {
            image.hidden = event.target.checked;
            initial.hidden = !event.target.checked;
        }
        render();
    });
    render();
}

// Cart: changing a quantity or adding a suggestion reloads the page; it comes back where the customer was.
const cartScrollKey = 'sithinem-cart-scroll';
document.addEventListener('submit', event => {
    if (event.target.closest?.('.cart-row, .cart-suggestions')) {
        try { sessionStorage.setItem(cartScrollKey, String(window.scrollY)); } catch { /* not kept */ }
    }
});
try {
    const saved = sessionStorage.getItem(cartScrollKey);
    if (saved !== null) {
        sessionStorage.removeItem(cartScrollKey);
        if (document.querySelector('.cart-row')) window.scrollTo({ top: Number(saved), behavior: 'instant' });
    }
} catch { /* private browsing */ }

