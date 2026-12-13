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

// Try it yourself (doc 111 §10.13): every dial setting was tested overnight; the page only looks the cell up. The drawer
// arrives with Livewire after the guess, so everything is delegated.
const tryIt = (box) => {
    if (!box) return;
    const { dials, cells } = JSON.parse(box.querySelector('[data-tryit-cells]').textContent);
    const base = cells[dials.map((d) => `${d.id}=${d.default}`).join('|')];
    const R = (v) => `${v > 0 ? '+' : v < 0 ? '−' : ''}${Math.abs(v).toFixed(1)} R`;
    const out = (k) => box.querySelector(`[data-out="${k}"]`);
    const key = dials.map((d) => `${d.id}=${box.querySelector(`input[data-dial="${d.id}"]:checked`)?.value}`).join('|');
    const c = cells[key];
    const net = out('net_r');
    net.textContent = c ? R(c.net_r) : 'not tested';
    net.className = 'mono ' + (c ? (c.net_r >= 0 ? 'up' : 'dn') : '');
    out('trades').textContent = c ? `${c.trades} · ${Math.round(c.win_pct)} % won` : '—';
    out('worst_drop_r').textContent = c && c.worst_drop_r != null ? R(c.worst_drop_r) : '—';
    out('vs').textContent = c && base && c !== base ? `As written: ${R(base.net_r)}. This setting: ${R(c.net_r - base.net_r)} compared with that.` : (c && c === base ? 'This is the rule as written.' : '');
};
document.addEventListener('change', (e) => { if (e.target.closest('[data-dial]')) tryIt(e.target.closest('[data-tryit]')); });
document.addEventListener('click', (e) => { if (e.target.closest('[data-open="tryit"]')) tryIt(document.querySelector('[data-tryit]')); });

// Share clicks counted for the owner's stats (doc 111 §10.15): a beacon with the button's name and the page, nothing else.
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-count]');
    if (!b || !navigator.sendBeacon) return;
    const f = new FormData();
    f.append('m', b.dataset.count);
    f.append('s', b.dataset.countS || '');
    navigator.sendBeacon(`${location.origin}/lab/count`, f);
});
