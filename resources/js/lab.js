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
    const pic = e.target.closest('[data-pic]');
    if (pic) {
        const g = JSON.parse(pic.dataset.pic), d = document.getElementById('pic');
        d.querySelector('.lt img').src = g.light; d.querySelector('.dk img').src = g.dark;
        d.querySelector('a.lt').href = g.light; d.querySelector('a.dk').href = g.dark;
        d.querySelectorAll('img').forEach((i) => { i.alt = g.caption; });
        d.querySelector('figcaption').textContent = g.caption;
        document.getElementById('pic-t').textContent = g.title;
        d.querySelector('[data-pic-play]').href = g.play;
        openOverlay('pic');
        return;
    }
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

// The rule in pictures: one slide at a time on a phone (scroll-snap), arrows and keys move by one slide.
document.addEventListener('DOMContentLoaded', () => {
    const track = $('[data-track]');
    if (!track) return;
    const slides = [...track.querySelectorAll('[data-slide]')];
    const at = $('[data-track-at]');
    const step = () => (slides[1] ? slides[1].offsetLeft - slides[0].offsetLeft : track.clientWidth) || 1;
    const index = () => Math.round(track.scrollLeft / step());
    const go = (i) => slides[Math.max(0, Math.min(slides.length - 1, i))]?.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'start' });
    $('[data-track-prev]')?.addEventListener('click', () => go(index() - 1));
    $('[data-track-next]')?.addEventListener('click', () => go(index() + 1));
    track.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowRight') { e.preventDefault(); go(index() + 1); }
        if (e.key === 'ArrowLeft') { e.preventDefault(); go(index() - 1); }
    });
    track.addEventListener('scroll', () => { if (at) at.textContent = `${index() + 1}/${slides.length}`; }, { passive: true });
    const hash = location.hash.slice(1);
    const start = hash && document.getElementById(hash);
    if (start && slides.includes(start)) start.scrollIntoView({ block: 'start', inline: 'start' });
});

// Share cards: on a phone that can share files, send the picture itself with the link (WhatsApp, X…).
document.addEventListener('DOMContentLoaded', () => {
    const btns = document.querySelectorAll('[data-share-pic]');
    if (!btns.length || !navigator.canShare) return;
    btns.forEach((b) => {
        b.hidden = false;
        b.addEventListener('click', async () => {
            try {
                const blob = await (await fetch(b.dataset.sharePic)).blob();
                const file = new File([blob], 'tradegenome-lab.jpg', { type: blob.type || 'image/jpeg' });
                const data = { files: [file], text: `${b.dataset.shareText} ${b.dataset.shareUrl}` };
                if (navigator.canShare(data)) await navigator.share(data);
                else await navigator.share({ text: b.dataset.shareText, url: b.dataset.shareUrl });
            } catch (_) { /* closed by the visitor */ }
        });
    });
});
