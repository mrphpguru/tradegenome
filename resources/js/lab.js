// Public strategy lab (doc 111, mockup 111 v2): overlays, theme and share copy. A trade's replay is its own page
// (lab-story.js: Sentinel's Story view on a real chart).
const $ = (s, r = document) => r.querySelector(s);

function openOverlay(id) {
    const d = document.getElementById(id);
    if (!d) return null;
    document.querySelectorAll('dialog[open]').forEach((o) => o !== d && o.close());
    if (!d.open) d.showModal();
    return d;
}

document.addEventListener('click', (e) => {
    const o = e.target.closest('[data-open]');
    if (o) { e.preventDefault(); openOverlay(o.dataset.open); return; }
    if (e.target.closest('[data-close]')) { e.target.closest('dialog')?.close(); return; }
    if (e.target.tagName === 'DIALOG') { e.target.close(); return; }
    const f = e.target.closest('[data-focus]');
    if (f) setTimeout(() => document.getElementById(f.dataset.focus)?.focus(), 150);
    const t = e.target.closest('[data-theme-toggle]');
    if (t) {
        const h = document.documentElement;
        h.dataset.theme = h.dataset.theme === 'light' ? 'dark' : 'light';
        try { localStorage.setItem('tg.theme', h.dataset.theme); } catch (_) { /* private mode */ }
    }
    const c = e.target.closest('[data-copy]');
    if (c) navigator.clipboard?.writeText(c.dataset.copy).then(() => { c.textContent = '✓ Copied'; });
});

document.addEventListener('DOMContentLoaded', () => {
    const o = $('[data-open-on-load]');
    if (o) openOverlay(o.dataset.openOnLoad);
});
