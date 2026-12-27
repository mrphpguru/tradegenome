// The backtest waiting screen (mockup 127, owner 26 Dec 2026: "people love to wait", "put our tradegenome logo"). The
// logo's eye reads the strategy: its trades come in as a strand from the right, pass through the eye as the logo's
// candles, take the colour of their result there and leave as decoded strand on the left. At the end the eye opens and
// the trades settle into the profit line; the logo's dot becomes its last point.
//
// It only shows what the test runner reported: <div data-test-wait='{"phase", "n": trades so far, "each": trades per step, "trades": [[day, net], …]}'>
// (a search, mockup 129, says "unit": "days" and a "key" that changes when the strand starts on something else)
// holding [data-tw=canvas], [data-tw=count], [data-tw=of], [data-tw=day]. phase: queued | reading | trades | checking | done;
// the last two know every trade, before them the strand ahead is still open.
// The page changes the attribute (a Livewire poll) and the drawing catches up smoothly.

// The logo's eye, the shapes of tgshell.js MARK (centre 255,256; 310 wide)
const LIDS = ['M193 192Q140 215 110 256Q140 297 193 320Q150 256 193 192Z', 'M318 192Q370 215 400 256Q370 297 318 320Q361 256 318 192Z'];
const DOT = [380, 155, 20];
const LOGO = [[205, 262, 287, 249, 297], [229, 248, 280, 235, 290], [253, 252, 274, 242, 283], [277, 222, 256, 207, 269], [301, 205, 236, 193, 248]];
const CX = 255, CY = 256;
const TOKENS = { up: '--tg-go', dn: '--tg-stop', idle: '--tg-off', accent: '--tg-accent', ink: '--tg-ink', soft: '--tg-ink-3' };
const ease = (x) => (x <= 0 ? 0 : x >= 1 ? 1 : x * x * (3 - 2 * x));
const mix = (a, b, m) => a + (b - a) * m;
const hash = (i) => { const x = Math.sin(i * 127.1 + 11.7) * 43758.5453; return x - Math.floor(x); };

export function mountTestWait(root) {
    const canvas = root.querySelector('[data-tw=canvas]');
    if (!canvas || root.twMounted) return;
    root.twMounted = true;
    const g = canvas.getContext('2d'), part = (k) => root.querySelector(`[data-tw=${k}]`);
    const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const lids = LIDS.map((d) => new Path2D(d));
    let W = 0, H = 0, C = {}, S = {}, sum = [0], lo = 0, hi = 1;
    let key, pos = 0, live = 0, open = 0, pulse = 0, spin = 0, vel = 1, drag = null, last = performance.now(), frame = 0;

    const read = () => {
        try { S = JSON.parse(root.dataset.testWait || '{}'); } catch { S = {}; }
        S.trades = S.trades || [];
        S.each = S.each || 1;
        S.unit = S.unit ?? 'trades'; // '' = no count, the page has it already
        if (S.key !== key) { key = S.key; pos = 0; }
        S.all = S.phase === 'checking' || S.phase === 'done'; // every trade is known
        sum = [0];
        for (const t of S.trades) sum.push(sum[sum.length - 1] + Number(t[1] || 0));
        lo = Math.min(...sum); hi = Math.max(...sum, lo + 1e-6);
        if (still) { pos = S.trades.length; live = S.trades.length ? 1 : 0; open = S.phase === 'done' ? 1 : 0; draw(0); }
    };
    const paint = () => {
        const probe = document.createElement('i');
        root.append(probe);
        for (const [k, v] of Object.entries(TOKENS)) { probe.style.color = `var(${v})`; C[k] = getComputedStyle(probe).color; }
        probe.remove();
        if (still) draw(0);
    };
    const size = () => {
        const q = Math.min(3, window.devicePixelRatio || 1);
        W = canvas.clientWidth; H = canvas.clientHeight;
        canvas.width = W * q; canvas.height = H * q;
        g.setTransform(q, 0, 0, q, 0, 0);
        if (still) draw(0);
    };
    const say = (k, v) => { const e = part(k); if (e && e.textContent !== v) e.textContent = v; };
    const line = (x1, y1, x2, y2, w) => { g.lineWidth = w; g.beginPath(); g.moveTo(x1, y1); g.lineTo(x2, y2); g.stroke(); };

    function draw(dt) {
        const now = performance.now() / 1000, n = S.trades.length, s = Math.min(W * 0.62 / 310, H / 235), cx = W / 2, cy = H * 0.5 + 8 * s;
        const m = ease(open), eye = 1 - m;
        const blinkAt = now % 3.7, blink = still || live > 0.5 ? 1 : 1 - 0.94 * Math.max(0, 1 - Math.abs(blinkAt - 0.14) / 0.12);
        const look = still ? 0 : (1 - live) * 7 * s * (S.phase === 'reading' ? ((now * 0.9) % 1) * 2 - 1 : Math.sin(now * 0.8));
        g.clearRect(0, 0, W, H);
        g.lineCap = 'round';

        // where trade i stands on the strand: spread out inside the eye, tight outside it
        const gap = 24 * s, tight = Math.max(4.5, 8 * s), edge = 3 * gap;
        const X = (u) => cx + Math.sign(u) * (Math.abs(u) <= 3 ? Math.abs(u) * gap : edge + (Math.abs(u) - 3) * tight);
        const amp = Math.min(H * 0.2, 44 * s);
        const wave = (x) => Math.sin(spin + (x - cx) * 0.055) * amp;
        const outside = (x) => ease((Math.abs(x - cx) - 100 * s) / (40 * s)); // the strand fades out behind the lids
        const pad = 10, LX = (i) => pad + (i + 0.5) * (W - 2 * pad) / Math.max(1, n), LY = (v) => H - 14 - ((v - lo) / (hi - lo)) * (H - 28);

        // the two strands
        if (eye > 0.01) for (const side of [1, -1]) for (let x = 0; x < W; x += 3) {
            const a = outside(x) * eye;
            if (a < 0.02) continue;
            const z = side * Math.cos(spin + (x - cx) * 0.055);
            g.globalAlpha = a * (0.3 + 0.35 * (z + 1));
            g.strokeStyle = x < cx && live > 0.5 ? C.accent : C.soft;
            line(x, cy + side * wave(x), x + 3, cy + side * wave(x + 3), 1.4 + 0.9 * (z + 1));
        }
        // its steps: one per trade
        const reach = Math.ceil(W / 2 / tight) + 4, from = m > 0 ? 0 : Math.floor(pos) - reach, to = m > 0 ? n - 1 : Math.ceil(pos) + reach;
        const thick = Math.min(4, Math.max(1.6, (W - 2 * pad) / Math.max(1, n) * 0.62));
        for (let i = from; i <= to; i++) {
            const u = i - pos, x = X(u), known = i >= 0 && i < n && u < 0.5, real = live > 0.5 ? i >= 0 && (i < n || !S.all) : true;
            const inside = ease(1 - (Math.abs(x - cx) - 66 * s) / (10 * s));
            const w = wave(x), tall = (13 + 9 * hash(i)) * s, cyc = cy - 9 * s * Math.max(-3, Math.min(3, u)) + (hash(i + 9) - 0.5) * 12 * s;
            let a = (inside * live + outside(x)) * (real ? 1 : 0), y1 = mix(cy - w, cyc - tall, inside), y2 = mix(cy + w, cyc + tall, inside);
            let px = x, wide = mix(Math.max(1.6, tight * 0.36), 12 * s, inside), wick = inside * 10 * s * eye;
            if (m > 0) { px = mix(x, LX(i), m); y1 = mix(y1, LY(sum[i]), m); y2 = mix(y2, LY(sum[i + 1]), m); wide = mix(wide, thick, m); a = mix(Math.min(1, a), 1, m); }
            if (a < 0.02 || px < -8 || px > W + 8) continue;
            g.globalAlpha = Math.min(1, a) * (known ? 1 : 0.75);
            g.fillStyle = g.strokeStyle = known ? (S.trades[i][1] > 0 ? C.up : C.dn) : C.idle;
            const top = Math.min(y1, y2), tallPx = Math.max(1.5, Math.abs(y2 - y1));
            g.beginPath(); g.roundRect(px - wide / 2, top, wide, tallPx, Math.min(wide / 2, 2)); g.fill();
            if (wick > 0.5) { g.fillRect(px - 1.5 * s, top - wick, 3 * s, wick); g.fillRect(px - 1.5 * s, top + tallPx, 3 * s, wick); }
        }
        // the logo's eye
        if (eye > 0.01) {
            const grad = g.createLinearGradient(110, 0, 400, 0);
            grad.addColorStop(0, C.up); grad.addColorStop(1, C.accent);
            g.save();
            g.translate(cx, cy); g.scale(s, s);
            g.globalAlpha = eye;
            lids.forEach((lid, k) => { g.save(); g.translate((k ? 1 : -1) * 90 * m, 0); g.scale(1 + 0.35 * m, blink * (1 + 0.35 * m)); g.translate(-CX, -CY); g.fillStyle = grad; g.fill(lid); g.restore(); });
            if (live < 1) {
                g.globalAlpha = eye * (1 - live);
                g.fillStyle = C.up; g.translate(look / s, 0); g.scale(1, blink); g.translate(-CX, -CY);
                for (const [x, b, e, w1, w2] of LOGO) { g.fillRect(x - 6, b, 12, e - b); g.fillRect(x - 1.5, w1, 3, w2 - w1); }
            }
            g.restore();
        }
        // its dot beats with every trade, and ends as the last point of the profit line
        if (n || eye > 0) {
            const at = Math.min(n, Math.round(pos)) - 1, hot = pulse > 0.05 && at >= 0;
            const x = mix(cx + (DOT[0] - CX) * s, LX(n - 1), m), y = mix(cy + (DOT[1] - CY) * s, LY(sum[n]), m);
            if (m > 0) { g.globalAlpha = m * 0.6; g.strokeStyle = C.soft; g.setLineDash([3, 4]); line(pad, LY(0), W - pad, LY(0), 1); g.setLineDash([]); }
            g.globalAlpha = 1; g.fillStyle = hot || m > 0.5 ? ((m > 0.5 ? sum[n] : S.trades[at][1]) > 0 ? C.up : C.dn) : C.accent;
            g.beginPath(); g.arc(x, y, mix(DOT[2] * s, 5, m) * (1 + 0.3 * pulse), 0, 7); g.fill();
        }
        g.globalAlpha = 1;

        const shown = Math.min(n, Math.floor(pos + 0.5));
        const seen = shown >= n ? S.n || n : shown * S.each;
        const unit = seen === 1 ? S.unit.slice(0, -1) : S.unit;
        say('count', live > 0.3 && n && unit ? String(seen) : '');
        say('of', live > 0.3 && n && unit ? (S.all ? (shown < n ? ` of ${S.n || n} ${S.unit}` : ` ${unit}`) : ` ${unit} so far`) : '');
        say('day', live > 0.3 && shown ? S.trades[shown - 1][0] : '');
    }

    const tick = (t) => {
        if (!root.isConnected) return;
        frame = requestAnimationFrame(tick);
        const dt = Math.min(0.05, Math.max(0, (t - last) / 1000));
        last = t;
        if (document.hidden || !W) return;
        const n = S.trades.length, before = Math.floor(pos + 0.5);
        live += ((n ? 1 : 0) - live) * Math.min(1, dt * 4);
        // polls bring trades in bursts: the strand moves on evenly and catches up in about a poll's time
        if (n && live > 0.6) pos += Math.min(n - pos, Math.max(3, (n - pos) / (S.phase === 'done' ? 0.7 : 2.8)) * dt);
        if (Math.floor(pos + 0.5) > before) pulse = 1;
        pulse *= Math.exp(-dt * 6);
        if (S.phase === 'done' && n && n - pos < 0.6) open = Math.min(1, open + dt / 1.5);
        if (S.phase !== 'done') open = 0;
        if (drag === null) vel += (1 - vel) * dt * 1.6;
        spin -= vel * dt * 1.5;
        draw(dt);
    };
    canvas.addEventListener('pointerdown', (e) => { drag = e.clientX; });
    addEventListener('pointermove', (e) => { if (drag !== null) { vel = -(e.clientX - drag) * 0.5; drag = e.clientX; } });
    for (const k of ['pointerup', 'pointercancel']) addEventListener(k, () => { drag = null; });
    new ResizeObserver(size).observe(canvas);
    new MutationObserver(read).observe(root, { attributes: true, attributeFilter: ['data-test-wait'] });
    new MutationObserver(paint).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', paint);
    paint(); size(); read();
    if (!still) frame = requestAnimationFrame(tick);
    root.twReplay = () => { pos = live = open = 0; };
}

const mountAll = () => document.querySelectorAll('[data-test-wait]').forEach(mountTestWait);
mountAll();
new MutationObserver(mountAll).observe(document.documentElement, { childList: true, subtree: true });
