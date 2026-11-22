import { bindDescriptions } from './descriptions';
const currency = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
const money = cents => currency.format(cents / 100);
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

const selection = document.querySelector('[data-formula-selection]');
if (selection) {
    const options = JSON.parse(selection.querySelector('[data-formula-options]').textContent);
    const choices = [...selection.querySelectorAll('[data-formula-choice]')];
    const allScreens = [...selection.querySelectorAll('[data-formula-step]')];
    // A dish without any compatible side (its starch already in the bowl) skips the side screen.
    const chosenMain = () => options.find(p => p.id === Number(selected('main')?.value));
    let screens = allScreens;
    const activeScreens = () => allScreens.filter(screen => screen.dataset.formulaStep !== 'side' || !chosenMain() || chosenMain().side_ids.length > 0);
    const surface = selection.querySelector('[data-story-surface]');
    const previous = selection.querySelector('[data-story-previous]');
    const next = selection.querySelector('[data-story-next]');
    const submit = selection.querySelector('[data-formula-submit]');
    const status = selection.querySelector('[data-formula-status]');
    const pair = selection.dataset.pair === '1';
    const selected = code => choices.find(choice => choice.dataset.formulaChoice === code && choice.checked && !choice.disabled);
    let index = 0;
    let stepAnimation;
    let advanceTimer;
    const autoAdvance = window.matchMedia('(max-width: 700px)');
    reducedMotion.addEventListener('change', () => {
        if (reducedMotion.matches) stepAnimation?.cancel();
    });
    const update = () => {
        screens = activeScreens();
        index = Math.min(index, screens.length - 1);
        if (screens.some(screen => screen.dataset.formulaStep === 'main')) {
            const main = chosenMain();
            choices.filter(choice => choice.dataset.formulaChoice === 'side').forEach(choice => {
                choice.disabled = !main?.side_ids.includes(Number(choice.value));
                choice.closest('[data-product-card]').hidden = true;
                if (choice.disabled) choice.checked = false;
            });
        }
        allScreens.forEach(screen => {
            const shown = screen === screens[index];
            screen.hidden = !shown;
            screen.querySelectorAll('input[type="radio"]').forEach(input => { input.required = shown && !input.disabled; });
            screen.querySelector('[data-story-empty]').hidden = [...screen.querySelectorAll('input[type="radio"]')].some(input => !input.disabled);
        });
        selection.querySelectorAll('[data-product-group]').forEach(group => {
            const inputs = [...group.querySelectorAll('input')];
            const chosen = inputs.find(input => input.checked && !input.disabled);
            const button = group.querySelector('[data-choose-group]');
            button.disabled = !inputs.some(input => !input.disabled);
            group.hidden = button.disabled && group.closest('[data-formula-step]').dataset.formulaStep === 'side';
            button.setAttribute('aria-pressed', chosen ? 'true' : 'false');
            group.querySelector('[data-group-choice]').textContent = chosen ? options.find(p => p.id === Number(chosen.value)).variant_name ?? 'Sélectionné' : button.disabled ? 'Accompagnement indisponible' : '';
        });
        const complete = screens.every(screen => selected(screen.dataset.formulaStep));
        const current = selected(screens[index].dataset.formulaStep);
        const last = index === screens.length - 1;
        previous.disabled = index === 0;
        next.hidden = last;
        next.disabled = !current;
        submit.hidden = !last;
        submit.disabled = !complete;
        selection.querySelector('[data-story-progress]').textContent = 'Étape ' + (index + 1) + ' / ' + screens.length;
        selection.querySelector('[data-story-bar]').value = index + 1;
        status.textContent = last ? (complete ? 'Votre menu est prêt à être ajouté au panier.' : 'Complétez tous les choix pour ajouter au panier.') : current ? 'Votre choix est enregistré. Passez à la suite.' : 'Touchez un plat pour le choisir.';
        const names = screens.map(screen => options.find(p => p.id === Number(selected(screen.dataset.formulaStep)?.value))?.name).filter(Boolean);
        selection.querySelector('[data-formula-summary]').textContent = names.length ? names.join(' · ') : 'Aucun choix pour le moment.';
        const side = selected('side');
        const sidePrice = options.find(p => p.id === Number(side?.value));
        const price = Number(selection.dataset.basePrice) + (pair ? sidePrice?.sale_price ?? sidePrice?.price ?? 0 : 0);
        selection.querySelector('[data-formula-total]').textContent = money(price) + (pair && !side ? ' + accompagnement' : '');
        // Only the visible screen can measure whether its descriptions are cut.
        bindDescriptions(screens[index]);
    };
    const move = direction => {
        if (direction > 0 && !selected(screens[index].dataset.formulaStep)) {
            status.textContent = 'Choisissez un plat avant de passer à la suite.';
            return;
        }
        const destination = Math.max(0, Math.min(screens.length - 1, index + direction));
        if (destination === index) return;
        stepAnimation?.cancel();
        index = destination;
        update();
        const title = screens[index].querySelector('legend');
        title.focus({preventScroll: true});
        if (!reducedMotion.matches) {
            stepAnimation = screens[index].animate([{opacity: 0, transform: 'translateX(' + (direction * 16) + 'px)'}, {opacity: 1, transform: 'translateX(0)'}], {duration: 240, easing: 'cubic-bezier(.22, 1, .36, 1)'});
        }
        if (title.getBoundingClientRect().top < 0) title.scrollIntoView({block: 'start', behavior: reducedMotion.matches ? 'instant' : 'smooth'});
    };
    selection.querySelectorAll('[data-choose-group]').forEach(button => button.addEventListener('click', () => {
        const enabled = [...button.closest('[data-product-group]').querySelectorAll('input')].filter(input => !input.disabled);
        chooseVariant(options.filter(p => enabled.some(input => Number(input.value) === p.id)), product => {
            enabled.find(input => Number(input.value) === product.id).checked = true;
            update();
            // Phones: once a dish is chosen, the next screen comes by itself (the last one waits for "Ajouter au panier").
            if (autoAdvance.matches && index < screens.length - 1) {
                clearTimeout(advanceTimer);
                const step = index;
                advanceTimer = setTimeout(() => { if (index === step) move(1); }, 450);
            }
        }, pair, button);
    }));
    // A tap anywhere on a card chooses the dish, except on its own buttons ("plus / moins").
    selection.querySelectorAll('[data-story-card]').forEach(card => card.addEventListener('click', event => {
        if (event.target.closest('button, a')) return;
        card.querySelector('[data-choose-group]').click();
    }));
    previous.addEventListener('click', () => { clearTimeout(advanceTimer); move(-1); });
    next.addEventListener('click', () => move(1));
    selection.addEventListener('change', update);
    selection.addEventListener('submit', event => {
        update();
        if (index !== screens.length - 1 || submit.disabled) event.preventDefault();
    });
    // Horizontal gestures never replace vertical scrolling or a simple tap on a card.
    let gesture = null, suppressClickUntil = 0;
    surface.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0) return;
        gesture = {id: event.pointerId, x: event.clientX, y: event.clientY};
    });
    surface.addEventListener('pointerup', event => {
        if (!gesture || gesture.id !== event.pointerId) return;
        const dx = event.clientX - gesture.x, dy = event.clientY - gesture.y;
        gesture = null;
        if (Math.abs(dx) >= 65 && Math.abs(dx) > Math.abs(dy) * 1.5) {
            suppressClickUntil = Date.now() + 350;
            event.preventDefault();
            move(dx < 0 ? 1 : -1);
        }
    });
    surface.addEventListener('pointercancel', () => { gesture = null; });
    surface.addEventListener('click', event => {
        if (Date.now() < suppressClickUntil) { event.preventDefault(); event.stopPropagation(); }
    }, true);
    update();
}

// Menu made of steps (kids' menu…): one screen per step, a step following a dish only offers what that dish allows.
const stepMenu = document.querySelector('[data-step-menu]');
if (stepMenu) {
    const screens = [...stepMenu.querySelectorAll('[data-step-screen]')];
    const previous = stepMenu.querySelector('[data-story-previous]');
    const next = stepMenu.querySelector('[data-story-next]');
    const submit = stepMenu.querySelector('[data-formula-submit]');
    const status = stepMenu.querySelector('[data-formula-status]');
    const inputs = screen => [...screen.querySelectorAll('input[type="checkbox"]')];
    const checked = screen => inputs(screen).filter(input => input.checked && !input.disabled);
    const byRank = rank => screens.find(screen => screen.dataset.rank === String(rank));
    let index = 0;
    // Companions allowed by the dishes chosen at the step this one depends on (null: every product of the step).
    const allowed = screen => {
        if (!screen.dataset.dependsOn) return null;
        const dishes = byRank(screen.dataset.dependsOn);
        if (!dishes) return [];
        return checked(dishes).flatMap(input => JSON.parse(input.closest('[data-step-option]').dataset.allows));
    };
    const valid = screen => {
        const count = checked(screen).length;
        return count === 0 ? screen.dataset.required !== '1' : count >= Number(screen.dataset.min) && count <= Number(screen.dataset.max);
    };
    // Included articles (no choice): those following a dish only show once the dish allows them.
    const includedItems = [...stepMenu.querySelectorAll('[data-included-item]')];
    const includedNow = () => includedItems.filter(item => {
        if (!item.dataset.dependsOn) return true;
        const dishes = byRank(item.dataset.dependsOn);
        return !!dishes && checked(dishes).some(input => JSON.parse(input.closest('[data-step-option]').dataset.allows).includes(Number(item.dataset.id)));
    });
    const update = () => {
        const shownItems = includedNow();
        includedItems.forEach(item => { item.hidden = !shownItems.includes(item); });
        shownItems.forEach((item, position) => { item.textContent = item.dataset.name + (position < shownItems.length - 1 ? ', ' : ''); });
        const none = stepMenu.querySelector('[data-included-none]');
        if (none) none.hidden = shownItems.length > 0;
        if (!screens.length) {
            // Everything is included: nothing to choose.
            stepMenu.querySelector('[data-formula-summary]').textContent = shownItems.map(item => item.dataset.name).join(' · ');
            return;
        }
        // Changing the dish drops the companions it does not allow.
        screens.forEach(screen => {
            const ids = allowed(screen);
            inputs(screen).forEach(input => {
                const shown = ids === null || ids.includes(Number(input.value));
                input.disabled = !shown;
                input.closest('[data-step-option]').hidden = !shown;
                if (!shown) input.checked = false;
            });
            screen.querySelector('[data-step-empty]').hidden = inputs(screen).some(input => !input.disabled);
        });
        screens.forEach((screen, position) => { screen.hidden = position !== index; });
        const screen = screens[index];
        const last = index === screens.length - 1;
        const complete = screens.every(valid);
        previous.hidden = false;
        previous.disabled = index === 0;
        next.hidden = last;
        next.disabled = !valid(screen);
        submit.hidden = !last;
        submit.disabled = !complete;
        stepMenu.querySelector('[data-story-progress]').textContent = 'Étape ' + (index + 1) + ' / ' + screens.length;
        stepMenu.querySelector('[data-story-bar]').value = index + 1;
        const missing = screens.find(other => !valid(other));
        status.textContent = last && complete ? 'Votre menu est prêt à être ajouté au panier.'
            : !valid(screen) ? (screen.dataset.required === '1' || checked(screen).length ? (screen.dataset.max === '1' ? 'Touchez un article pour le choisir.' : 'Choisissez ' + (screen.dataset.min === screen.dataset.max ? screen.dataset.min : 'entre ' + screen.dataset.min + ' et ' + screen.dataset.max) + ' articles pour continuer.') : '')
            : last ? 'Complétez l’étape « ' + missing.dataset.title + ' » pour ajouter le menu.' : checked(screen).length ? 'Votre choix est enregistré. Passez à la suite.' : 'Étape facultative : vous pouvez passer à la suite.';
        const parts = screens.flatMap(other => checked(other).map(input => {
            const option = input.closest('[data-step-option]');
            return option.dataset.name + (Number(option.dataset.supplement) > 0 ? ' (+' + money(Number(option.dataset.supplement)) + ')' : '');
        }));
        const included = shownItems.length ? 'Inclus : ' + shownItems.map(item => item.dataset.name).join(', ') : '';
        stepMenu.querySelector('[data-formula-summary]').textContent = [parts.join(' · '), included].filter(Boolean).join(' · ') || 'Aucun choix pour le moment.';
        const supplements = screens.flatMap(checked).reduce((sum, input) => sum + Number(input.closest('[data-step-option]').dataset.supplement), 0);
        stepMenu.querySelector('[data-formula-total]').textContent = money(Number(stepMenu.dataset.basePrice) + supplements);
    };
    const move = direction => {
        if (!screens.length || (direction > 0 && !valid(screens[index]))) return;
        const destination = Math.max(0, Math.min(screens.length - 1, index + direction));
        if (destination === index) return;
        index = destination;
        update();
        const title = screens[index].querySelector('legend');
        title.focus({preventScroll: true});
        if (title.getBoundingClientRect().top < 0) title.scrollIntoView({block: 'start', behavior: reducedMotion.matches ? 'instant' : 'smooth'});
    };
    stepMenu.addEventListener('change', event => {
        const input = event.target;
        const screen = input.closest('[data-step-screen]');
        if (input.checked && screen) {
            const max = Number(screen.dataset.max);
            // One choice: the new one replaces the previous. Several: no more than the maximum.
            if (max === 1) inputs(screen).forEach(other => { if (other !== input) other.checked = false; });
            else if (checked(screen).length > max) { input.checked = false; status.textContent = 'Vous avez déjà choisi ' + max + ' produits à cette étape.'; return; }
        }
        update();
    });
    previous.addEventListener('click', () => move(-1));
    next.addEventListener('click', () => move(1));
    stepMenu.addEventListener('submit', event => {
        update();
        if (!screens.every(valid)) event.preventDefault();
    });
    update();
}

const admin = document.querySelector('[data-formula-admin]');
if (admin) {
    const categories = [...admin.querySelectorAll('[name="categories[]"]')];
    const main = categories.find(input => input.value === 'main');
    const chef = categories.find(input => input.value === 'chef_main');
    const update = changed => {
        if (changed === main && main.checked) chef.checked = false;
        if (changed === chef && chef.checked) main.checked = false;
        admin.querySelector('[data-formula-side-note]').textContent = main.checked ? 'Accompagnement ajouté automatiquement après le plat classique.' : chef.checked ? 'Garniture du chef incluse : aucun choix d’accompagnement séparé.' : 'Cette formule ne demande aucun accompagnement séparé.';
        categories[0].setCustomValidity(categories.some(input => input.checked) ? '' : 'Choisissez au moins une catégorie.');
    };
    categories.forEach(input => input.addEventListener('change', () => update(input)));
    update();

    // Classic formula (dish types), menu type (Menu enfant…: nothing to set up) or custom steps: only the chosen part is sent.
    const modes = [...admin.querySelectorAll('[data-formula-mode]')];
    const stepRows = admin.querySelector('[data-step-rows]');
    // Numbers, arrows, the number of articles (not for an included step) and the dish a side follows, as on the server.
    const renumber = () => {
        const rows = [...(stepRows?.querySelectorAll('[data-step-row]') ?? [])];
        let dish = null;
        rows.forEach((row, index) => {
            row.querySelector('[data-step-number]').textContent = index + 1;
            row.querySelector('[data-step-up]').disabled = index === 0;
            row.querySelector('[data-step-down]').disabled = index === rows.length - 1;
            row.querySelector('[data-step-remove]')?.toggleAttribute('disabled', rows.length === 1);
            row.querySelector('[data-step-count]').hidden = row.querySelector('[data-step-choice]').value === 'included';
            const code = row.querySelector('[data-step-category]').selectedOptions[0]?.dataset.code;
            const follows = row.querySelector('[data-step-follows]');
            follows.hidden = !(code === 'side' && dish);
            follows.textContent = code === 'side' && dish ? 'Selon le plat choisi à l’étape ' + dish + '.' : '';
            if (code === 'main' || code === 'chef_main') dish = index + 1;
        });
    };
    const syncMode = () => {
        const chosen = modes.find(input => input.checked);
        const mode = chosen?.value ?? 'categories';
        const classic = admin.querySelector('[data-formula-categories]');
        const typePanel = admin.querySelector('[data-formula-type]');
        const stepPanel = admin.querySelector('[data-formula-steps]');
        if (!classic || !stepPanel || !typePanel) return;
        classic.hidden = mode !== 'categories';
        stepPanel.hidden = mode !== 'steps';
        typePanel.hidden = !mode.startsWith('type:');
        classic.querySelectorAll('input').forEach(input => { input.disabled = mode !== 'categories'; });
        stepPanel.querySelectorAll('[data-step-rows] input, [data-step-rows] select').forEach(input => { input.disabled = mode !== 'steps'; });
        typePanel.querySelectorAll('[data-type-list]').forEach(list => {
            const shown = mode === 'type:' + list.dataset.typeList;
            list.hidden = !shown;
            list.querySelectorAll('select').forEach(select => { select.disabled = !shown; });
        });
    };
    modes.forEach(input => input.addEventListener('change', syncMode));
    admin.querySelector('[data-add-step]')?.addEventListener('click', () => {
        const indices = [...stepRows.querySelectorAll('input[name]')].map(input => Number(input.name.match(/\[(\d+)\]/)?.[1] ?? -1));
        stepRows.insertAdjacentHTML('beforeend', admin.querySelector('[data-step-template]').innerHTML.replaceAll('__INDEX__', String(Math.max(-1, ...indices) + 1)));
        renumber();
        syncMode();
    });
    stepRows?.addEventListener('click', event => {
        const row = event.target.closest('[data-step-row]');
        if (event.target.closest('[data-remove-step]') && stepRows.querySelectorAll('[data-step-row]').length > 1) row.remove();
        if (event.target.closest('[data-step-up]') && row.previousElementSibling) row.previousElementSibling.before(row);
        if (event.target.closest('[data-step-down]') && row.nextElementSibling) row.nextElementSibling.after(row);
        renumber();
    });
    stepRows?.addEventListener('change', renumber);
    renumber();
    syncMode();

    // The position is a rank within the chosen menu category: the list follows the category.
    const categorySelect = admin.querySelector('[data-menu-category-select]');
    const position = admin.querySelector('select[name="position"]');
    if (categorySelect && position) {
        const counts = JSON.parse(categorySelect.dataset.ruleCounts || '{}');
        const initial = { category: categorySelect.value, html: position.innerHTML };
        const rank = (index, count) => {
            const label = (index === 0 ? '1re' : (index + 1) + 'e') + ' position';
            if (count <= 1) return label;
            return label + (index === 0 ? ' (en premier)' : index === count - 1 ? ' (en dernier)' : '');
        };
        categorySelect.addEventListener('change', () => {
            if (categorySelect.value === initial.category) { position.innerHTML = initial.html; return; }
            const count = (categorySelect.value === 'new' ? 0 : counts[categorySelect.value] || 0) + 1;
            position.replaceChildren(...Array.from({ length: count }, (_, index) => new Option(rank(index, count), index, false, index === count - 1)));
        });
    }
}


function chooseVariant(products, onChoose, showPrice, trigger) {
    if (!products.length) return;
    if (products.length === 1) { onChoose(products[0]); return; }
    const dialog = document.querySelector('[data-variant-dialog]');
    const grid = dialog.querySelector('[data-variant-grid]');
    dialog.querySelector('h2').textContent = products[0].group_name;
    // Under the name: how many choices and, for the menu card, the lowest price.
    const sub = dialog.querySelector('[data-variant-sub]');
    const prices = products.map(product => product.sale_price ?? product.price).filter(Number.isFinite);
    sub.textContent = products.length + ' déclinaisons' + (showPrice && prices.length ? ' · à partir de ' + money(Math.min(...prices)) : '');
    sub.hidden = false;
    grid.replaceChildren(...products.map(product => {
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'variant-card';
        const image = document.createElement('img');
        image.src = product.image_url; image.alt = '';
        image.draggable = false;
        image.decoding = 'async';
        image.loading = 'lazy';
        const text = document.createElement('span');
        text.className = 'variant-card-text';
        const label = document.createElement('strong'); label.textContent = product.variant_name || product.name;
        if (product.veggie_logo) { const logo = document.createElement('img'); logo.className = 'veggie-logo'; logo.src = product.veggie_logo; logo.alt = 'Veggie'; logo.title = 'Veggie'; label.prepend(logo, ' '); }
        text.append(label);
        if (showPrice) {
            const price = document.createElement('span');
            price.className = 'variant-card-price';
            // Promotional price: the usual one struck through before it.
            if (product.sale_price < product.price) { const old = document.createElement('s'); old.className = 'old-price'; old.textContent = money(product.price); price.append(old, ' '); }
            price.append(money(product.sale_price ?? product.price));
            text.append(price);
        }
        const action = document.createElement('span');
        action.className = 'variant-card-action';
        action.setAttribute('aria-hidden', 'true');
        action.textContent = 'Choisir';
        button.setAttribute('aria-label', (product.variant_name || product.name) + (showPrice ? ', ' + money(product.sale_price ?? product.price) : ''));
        button.append(image, text, action);
        button.addEventListener('click', () => { dialog.close(); onChoose(product); });
        return button;
    }));
    dialog.onclose = () => trigger?.focus({preventScroll: true});
    dialog.querySelector('[data-variant-close]').onclick = () => dialog.close();
    // A click on the dimmed page around the window closes it (the backdrop belongs to the dialog element).
    dialog.onclick = event => {
        if (event.target !== dialog) return;
        const box = dialog.getBoundingClientRect();
        if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close();
    };
    dialog.showModal();
    // The browser would focus (and outline) the first choice: the window itself takes the focus instead.
    dialog.focus({preventScroll: true});
}

// Called again after the menu switches category in place, for the cards it brings.
export function bindCatalogCards(root = document) {
    bindDescriptions(root);
    const catalogData = root.querySelector('[data-catalog-options]');
    if (!catalogData) return;
    const products = JSON.parse(catalogData.textContent);
    root.querySelectorAll('form[data-product-add]').forEach(form => {
        const genericId = Number(form.elements.id.value);
        form.addEventListener('submit', event => {
            if (form.dataset.chosen) return;
            const variants = products.filter(p => p.group_id === genericId);
            if (!variants.length) return;
            // Let the current submission finish when no selection dialog is needed.
            // requestSubmit() inside a submit handler is ignored by the browser.
            if (variants.length === 1) {
                form.elements.id.value = variants[0].id;
                return;
            }
            event.preventDefault();
            chooseVariant(variants, product => {
                form.elements.id.value = product.id;
                form.dataset.chosen = '1';
                form.requestSubmit();
            }, true, form.querySelector('button'));
        });
        const card = form.closest('[data-catalog-card]');
        const sheet = root.querySelector('[data-product-sheet]');
        // The dish name becomes a button: keyboard users open the sheet as a tap on the card does.
        const title = card.querySelector('h3');
        if (sheet && title && !title.querySelector('button')) {
            const opener = document.createElement('button');
            opener.type = 'button';
            opener.className = 'product-title-button';
            opener.dataset.sheetOpen = '';
            opener.append(...title.childNodes);
            opener.setAttribute('aria-haspopup', 'dialog');
            title.append(opener);
        }
        card.addEventListener('click', event => {
            if (event.target.closest('[data-sheet-open]')) { openSheet(sheet, card, form, products, genericId); return; }
            if (event.target.closest('button, a, input, form')) return;
            if (sheet) openSheet(sheet, card, form, products, genericId);
            else if (!form.querySelector('button').disabled) form.requestSubmit();
        });
    });
}

// Dish sheet, as on the big ordering sites: large photo, whole description, allergens, quantity, then « Ajouter ».
function openSheet(sheet, card, form, products, genericId) {
    const $ = selector => sheet.querySelector(selector);
    const image = card.querySelector('.product-image');
    $('[data-sheet-image]').src = image?.currentSrc || image?.src || '';
    $('[data-sheet-image]').alt = image?.alt ?? '';
    $('[data-sheet-title]').textContent = card.querySelector('h3')?.textContent.trim() ?? '';
    $('[data-sheet-badges]').replaceChildren(...[...card.querySelectorAll('.product-content > .badge')].map(badge => badge.cloneNode(true)));
    const description = card.querySelector('.product-description')?.cloneNode(true);
    description?.querySelector('[data-description-toggle]')?.remove();
    $('[data-sheet-description]').replaceChildren(...(description ? description.childNodes : []));
    $('[data-sheet-description]').hidden = !description;
    const allergens = card.querySelector('.allergen-line')?.textContent ?? '';
    $('[data-sheet-allergens]').textContent = allergens;
    $('[data-sheet-allergens]').hidden = !allergens;
    // Dishes with variants choose theirs afterwards: no quantity here, the price shown is « à partir de ».
    const single = products.filter(product => product.group_id === genericId).length <= 1;
    const unit = single ? products.find(product => product.id === genericId) : null;
    const unitPrice = unit ? (unit.sale_price ?? unit.price) : null;
    let quantity = 1;
    const stepper = $('[data-sheet-stepper]');
    stepper.hidden = !single;
    const actions = $('[data-sheet-actions]');
    const disabled = form.querySelector('button').disabled;
    const buttons = [...card.querySelectorAll('.product-bottom form button, .product-bottom > a.button')].map(source => {
        const proxy = document.createElement(source.tagName === 'A' ? 'a' : 'button');
        proxy.className = source.className.replace('small', '').trim();
        if (source.tagName === 'A') { proxy.href = source.href; proxy.textContent = source.textContent; return proxy; }
        proxy.type = 'button';
        proxy.disabled = disabled;
        proxy.dataset.label = source.textContent.trim();
        proxy.addEventListener('click', () => {
            form.elements.quantity.value = String(quantity);
            sheet.close();
            form.requestSubmit();
            // The request already read the form: the card's own button adds one portion again.
            setTimeout(() => { form.elements.quantity.value = '1'; }, 0);
        });
        return proxy;
    });
    actions.replaceChildren(...buttons);
    const render = () => {
        $('[data-sheet-quantity]').textContent = String(quantity);
        $('[data-sheet-less]').disabled = quantity <= 1;
        $('[data-sheet-more]').disabled = quantity >= 20;
        buttons.filter(button => button.tagName === 'BUTTON').forEach(button => {
            button.textContent = disabled ? 'Indisponible' : button.dataset.label + (unitPrice !== null ? ' · ' + money(unitPrice * quantity) : '');
        });
    };
    $('[data-sheet-less]').onclick = () => { quantity = Math.max(1, quantity - 1); render(); };
    $('[data-sheet-more]').onclick = () => { quantity = Math.min(20, quantity + 1); render(); };
    $('[data-sheet-close]').onclick = () => sheet.close();
    sheet.onclick = event => {
        if (event.target !== sheet) return;
        const box = sheet.getBoundingClientRect();
        if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) sheet.close();
    };
    const trigger = document.activeElement;
    sheet.onclose = () => { if (trigger instanceof HTMLElement && document.contains(trigger)) trigger.focus({preventScroll: true}); };
    render();
    sheet.showModal();
    sheet.scrollTop = 0;
    sheet.focus({preventScroll: true});
}

bindCatalogCards();
