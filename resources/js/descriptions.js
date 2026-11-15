// On a phone the dish descriptions are cut after two lines: "plus" opens the full text, "moins" closes it again.
// The toggle only shows when the text is really cut, so short descriptions and wide screens stay unchanged.
function refresh(root = document) {
    root.querySelectorAll('[data-description]:not(.is-expanded)').forEach(description => {
        const toggle = description.querySelector('[data-description-toggle]');
        toggle.hidden = true;
        toggle.hidden = description.scrollHeight <= description.clientHeight + 1;
    });
}

export function bindDescriptions(root = document) {
    refresh(root);
}

document.addEventListener('click', event => {
    const toggle = event.target.closest('[data-description-toggle]');
    if (!toggle) return;
    // A click on the card adds the dish to the cart, except on its buttons: this one only opens the text.
    event.preventDefault();
    const description = toggle.closest('[data-description]');
    const expanded = description.classList.toggle('is-expanded');
    toggle.setAttribute('aria-expanded', String(expanded));
    toggle.setAttribute('aria-label', expanded ? 'Réduire la description' : 'Lire toute la description');
    toggle.firstElementChild.textContent = expanded ? 'moins' : 'plus';
});

// The web font changes the line breaks once loaded.
document.fonts?.ready.then(() => refresh());

let resizeTimer = null;
window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => refresh(), 150);
});
