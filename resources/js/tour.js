// Guided tour of the current page (steps from <x-tour>, config/tours.php).
import { driver } from 'driver.js';
import 'driver.js/dist/driver.css';

const visible = (el) => el && el.getClientRects().length > 0 && el.offsetHeight > 0;

function start(button) {
    const raw = JSON.parse(document.getElementById('tour-steps')?.textContent || '[]');

    // Drop steps whose element the role (or the current data) does not render: role rules stay in the views.
    const steps = raw
        .map((s) => ({ ...s, node: s.el ? document.querySelector(`[data-tour="${s.el}"]`) : null }))
        .filter((s) => !s.el || visible(s.node))
        .map((s) => ({ element: s.node ?? undefined, popover: { title: s.title, description: s.text } }));
    if (!steps.length) return;

    const tour = driver({
        steps,
        showProgress: true,
        progressText: '{{current}} de {{total}}',
        nextBtnText: 'Próximo',
        prevBtnText: 'Anterior',
        doneBtnText: 'Concluir',
        popoverClass: 'avenca-tour',
        // Closing at any step (done, Esc, X, overlay) counts as seen: the tour stops opening by itself.
        onDestroyed: () => markSeen(button),
    });
    tour.drive();
}

function markSeen(button) {
    if (!button.hasAttribute('data-tour-autostart')) return;
    button.removeAttribute('data-tour-autostart');
    fetch(button.dataset.tourSeenUrl, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify({ page: button.dataset.tourPage }),
    }).catch(() => {}); // Best effort: worst case it opens once more.
}

document.addEventListener('click', (e) => {
    const button = e.target.closest('[data-tour-open]');
    if (button) start(button);
});

document.addEventListener('DOMContentLoaded', () => {
    const button = document.querySelector('[data-tour-open][data-tour-autostart]');
    // Small delay: lets Livewire hydrate so the highlighted elements are in their final place.
    if (button) setTimeout(() => start(button), 400);
});
