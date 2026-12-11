// Public strategy lab (doc 111, mockup 111 v2): overlays, theme, share copy and the one replay player.
const $ = (s, r = document) => r.querySelector(s);
const tok = (n) => getComputedStyle(document.documentElement).getPropertyValue('--tg-' + n).trim();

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
    const r = e.target.closest('[data-replay]');
    if (r) player.start(+r.dataset.replay, false);
    const ch = e.target.closest('[data-challenge]');
    if (ch) player.start(+ch.dataset.challenge, true);
    const pick = e.target.closest('[data-choice]');
    if (pick) player.answer(pick.dataset.choice);
    if (e.target.closest('[data-player-next]')) player.step(1);
    if (e.target.closest('[data-player-prev]')) player.step(-1);
});

document.addEventListener('DOMContentLoaded', () => {
    const o = $('[data-open-on-load]');
    if (o) openOverlay(o.dataset.openOnLoad);
});

const player = {
    data: null, i: 0, entry: 0, challenge: false, cut: null,
    async start(entryMs, challenge) {
        const page = $('[data-lab-page]');
        const d = openOverlay('player');
        if (!page || !d) return;
        this.entry = entryMs; this.challenge = challenge; this.i = 0;
        $('#player-t').textContent = challenge ? 'Would you take it?' : 'Replay';
        $('[data-player-step]').textContent = 'Loading…';
        $('[data-player-replay]').classList.toggle('lab-hidden', challenge);
        $('[data-player-challenge]').classList.toggle('lab-hidden', !challenge);
        d.querySelectorAll('[data-choice]').forEach((b) => { b.disabled = false; b.removeAttribute('aria-pressed'); });
        const url = page.dataset.replayBase.replace(/\/0$/, '/' + entryMs);
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        this.data = res.ok ? await res.json() : null;
        if (!this.data) { $('[data-player-step]').textContent = 'This replay is not available.'; return; }
        this.steps = (this.data.story?.steps || []).filter((s) => s.ms);
        if (challenge) {
            this.cut = this.data.pause_ms || this.steps.at(-1)?.ms;
            this.draw(this.cut);
            $('[data-player-step]').textContent = 'A real past trade, paused at the setup. Would you take it?';
        } else this.step(0);
    },
    step(dir) {
        if (!this.data || !this.steps.length) return;
        this.i = Math.max(0, Math.min(this.steps.length - 1, this.i + dir));
        const s = this.steps[this.i];
        const last = this.i === this.steps.length - 1;
        this.draw(last ? null : s.ms);
        $('[data-player-step]').textContent = `${this.i + 1}. ${s.step}: ${s.text}`;
        $('[data-player-count]').textContent = `${this.i + 1} / ${this.steps.length}`;
    },
    async answer(choice) {
        const page = $('[data-lab-page]');
        const root = page.closest('[wire\\:id]');
        document.querySelectorAll('[data-choice]').forEach((b) => { b.disabled = true; b.setAttribute('aria-pressed', b.dataset.choice === choice); });
        let crowd = null;
        try { crowd = await window.Livewire.find(root.getAttribute('wire:id')).answer(this.entry, choice); } catch (_) { /* shown without the crowd */ }
        this.draw(null);
        const end = this.steps.at(-1);
        const took = crowd && crowd.total ? ` Players who took it: ${crowd.take_pct} % (n = ${crowd.total}).` : '';
        $('[data-player-step]').textContent = `You chose to ${choice}. What happened: ${end ? end.text : 'see the chart'}.${took}`;
    },
    draw(untilMs) {
        const cv = $('[data-player-canvas]');
        const ctx = cv.getContext('2d');
        const bars = this.data.bars.filter((b) => untilMs == null || b[0] <= untilMs);
        const all = this.data.bars;
        const per = Math.max(1, Math.ceil(all.length / 120));
        const group = (list) => {
            const out = [];
            for (let k = 0; k < list.length; k += per) {
                const g = list.slice(k, k + per);
                out.push([g[0][0], +g[0][1], Math.max(...g.map((b) => +b[2])), Math.min(...g.map((b) => +b[3])), +g.at(-1)[4]]);
            }
            return out;
        };
        const full = group(all), shown = group(bars);
        const lvls = (this.data.story?.levels || []).filter((l) => l.price != null && (untilMs == null || (l.from_ms ?? 0) <= untilMs));
        const hi = Math.max(...full.map((b) => b[2]), ...lvls.map((l) => +l.price));
        const lo = Math.min(...full.map((b) => b[3]), ...lvls.map((l) => +l.price));
        const W = cv.width, H = cv.height, pad = 10, cw = (W - 2 * pad) / full.length;
        const y = (p) => pad + (H - 2 * pad) * (hi - p) / ((hi - lo) || 1);
        ctx.clearRect(0, 0, W, H);
        const t0 = full[0][0], t1 = full.at(-1)[0] || t0 + 1;
        const x = (ms) => pad + (W - 2 * pad) * (ms - t0) / ((t1 - t0) || 1);
        ctx.font = '11px ' + tok('ui');
        for (const l of lvls) {
            ctx.strokeStyle = l.kind === 'sl' ? tok('stop') : l.kind === 'entry' ? tok('accent') : tok('ink-3');
            ctx.setLineDash(l.kind === 'entry' || l.kind === 'sl' ? [] : [4, 4]);
            const a = x(Math.max(t0, l.from_ms ?? t0)), b = x(Math.min(t1, l.to_ms ?? t1));
            ctx.beginPath(); ctx.moveTo(a, y(+l.price)); ctx.lineTo(Math.max(a + 20, b), y(+l.price)); ctx.stroke();
            ctx.fillStyle = ctx.strokeStyle; ctx.fillText(l.label || '', a + 2, y(+l.price) - 3);
        }
        ctx.setLineDash([]);
        shown.forEach((b, k) => {
            const up = b[4] >= b[1];
            ctx.strokeStyle = ctx.fillStyle = up ? tok('up') : tok('dn');
            const cx = pad + k * cw + cw / 2;
            ctx.beginPath(); ctx.moveTo(cx, y(b[2])); ctx.lineTo(cx, y(b[3])); ctx.stroke();
            ctx.fillRect(cx - Math.max(1, cw * 0.35), y(Math.max(b[1], b[4])), Math.max(2, cw * 0.7), Math.max(1, Math.abs(y(b[1]) - y(b[4]))));
        });
    },
};
