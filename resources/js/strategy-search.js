// "Find a better version" (mockup 129, owner 26 Dec 2026): draws what a search really did, from the data the page carries.
//   [data-search]  the map: every test a dot, profit up, a smaller worst fall to the right; the versions; the winner in the
//                  logo's eye. {phase: before | run | done, base, versions: [{n, net, fall}], tests: [{f, n, k, c, w}], now, best, end, next, levels}
//   [data-lane]    one changed setting: money at each of its values, the safe zone, a slider
//   [data-exam]    the running total of the old and the new version (or of one, base null), the exam days shaded; names = what the two parts are called
// A poll changes the attributes; the drawing follows. Colours are classes in app.css (.tg-find), never here.

const NS = 'http://www.w3.org/2000/svg';
const EYE = 'M-25 0Q0 -24 25 0Q0 24 -25 0Z';
// the page's money: ₹, $ (a USDT perpetual) or R (a chart rule without a wallet), as the server's RuleDraftList::money
const unit = () => (document.querySelector('[data-unit]') || {}).dataset?.unit || '₹';
const inr = (v, sign = true) => { const u = unit(), s = v < 0 ? '−' : v > 0 && sign ? '+' : ''; return u === 'R' ? `${s}${Math.abs(v).toFixed(1)} R` : s + u + Math.abs(Math.round(v)).toLocaleString('en-IN'); };
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
const read = (el, k) => { try { return JSON.parse(el.dataset[k]); } catch { return null; } };

function mountMap(root) {
    if (root.findMounted) return;
    root.findMounted = true;
    const box = root.querySelector('[data-find=map]'), cap = root.querySelector('[data-find=cap]');
    let S = read(root, 'search'), level = S.phase === 'done' ? S.levels : 0, pick = null, turn = 0, spot = () => [0, 0], timer = 0;

    const draw = () => {
        const W = box.clientWidth, H = W > 560 ? Math.min(500, W * 0.66) : W * 0.8, tests = S.tests, base = S.versions.find((v) => v.n === S.base);
        if (!W) return;
        const all = [...S.versions.map((v) => [v.fall, v.net]), ...tests.map((t) => [t.f, t.n])];
        const falls = all.map((a) => a[0]), nets = all.map((a) => a[1]);
        const f1 = Math.max(1, ...falls) * 1.04, f0 = Math.min(...(falls.length ? falls : [0]), f1 * 0.75) * 0.72;
        let hi = Math.max(0, ...nets), lo = Math.min(0, ...nets);
        const room = Math.max(unit() === '₹' ? 1000 : 10, hi - lo) * (S.phase === 'before' ? 0.35 : 0.1);
        hi += room; lo -= room * 0.4;
        const x = (f) => 14 + (1 - (f - f0) / (f1 - f0)) * (W - 56), y = (p) => 26 + ((hi - p) / (hi - lo)) * (H - 56), R = W > 560 ? 4.5 : 3.2;
        spot = (t) => [x(t.f), y(t.n)];
        const zone = base ? `<rect class="zone" x="${x(base.fall)}" y="0" width="${W - x(base.fall)}" height="${Math.max(0, y(base.net))}"/><text class="q" x="${W - 10}" y="17" text-anchor="end">better than v${S.base}</text>` : '';
        const names = [];
        const versions = S.versions.map((v) => {
            const [a, b] = [x(v.fall), y(v.net)];
            let at = b + 4;
            while (names.some(([p, q]) => Math.abs(p - a) < 26 && Math.abs(q - at) < 13)) at += 13;
            names.push([a, at]);
            return `<circle class="ver" cx="${a}" cy="${b}" r="${R + 1.5}"/><text class="v" x="${a > W - 40 ? a - 9 : a + 9}" y="${at}" ${a > W - 40 ? 'text-anchor="end"' : ''}>v${v.n}</text>`;
        }).join('');
        box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" height="${H}" role="img" aria-label="Map of ${tests.length} tests: higher earns more, further right has a smaller worst fall">
            ${zone}<line class="ax" x1="0" x2="${W}" y1="${y(0)}" y2="${y(0)}"/><text x="10" y="${y(0) - 6}">${unit() === 'R' ? '0 R' : unit() + '0'} profit</text><text x="10" y="17">↑ earns more</text><text x="${W - 10}" y="${H - 9}" text-anchor="end">falls less →</text>
            <g>${tests.map((t) => `<circle class="dot" cx="${x(t.f).toFixed(1)}" cy="${y(t.n).toFixed(1)}" r="${R}"/>`).join('')}</g>${versions}<g data-over></g></svg>`;
        paint();
    };

    const paint = () => {
        const over = box.querySelector('[data-over]');
        if (!over) return;
        const done = S.phase === 'done', last = done && level === S.levels;
        box.querySelectorAll('.dot').forEach((c, i) => {
            const t = S.tests[i], on = done && t.k > level;
            c.setAttribute('class', 'dot' + (!done || !level ? '' : on ? (last && t.k === 9 ? ' win' : ' live') : ' out'));
        });
        const label = (at, text, gap) => { const left = at[0] < 120; return `<text class="v" x="${left ? at[0] + gap : at[0] - gap}" y="${at[1] + 4}" text-anchor="${left ? 'start' : 'end'}">${text}</text>`; };
        let h = '';
        if (done && last && S.tests[S.best]) {
            const at = spot(S.tests[S.best]);
            h += S.end ? `<path class="eye" transform="translate(${at[0]} ${at[1]})" d="${EYE}"/>${label(at, 'version ' + S.next, 31)}` : pick === null ? `<circle class="pick" cx="${at[0]}" cy="${at[1]}" r="9"/>${label(at, 'best try', 15)}` : '';
        }
        if (pick !== null && S.tests[pick]) { const at = spot(S.tests[pick]); h += `<circle class="pick" cx="${at[0]}" cy="${at[1]}" r="9"/>`; }
        over.innerHTML = h;
        const t = pick !== null && S.tests[pick], now = S.now?.length ? S.now[turn % S.now.length] : null;
        cap.innerHTML = S.phase === 'before' ? '<span>Your versions so far, on the same days. Each test adds a dot, and the best place is the top right corner.</span>'
            : S.phase === 'run' ? (now ? `<span>Trying now, everything else as in version ${S.base}</span><b>${esc(now.words)}</b>` : '<span>Each test adds a dot. The best place is the top right corner.</span>')
                : t ? `<b>${esc(t.c)}</b><span><span class="n ${t.n > 0 ? 'up' : 'dn'}">${inr(t.n)}</span>, worst fall <span class="n">${inr(t.f, false)}</span></span><span class="w">${t.o ? `Out at check ${t.o}. ` : ''}${esc(t.w)}</span>`
                    : '<span>Tap any dot to see its combination and why it was removed.</span>';
        root.querySelectorAll('[data-tile]').forEach((e) => {
            const v = now?.set?.[e.dataset.tile], b = e.querySelector('b'), text = v ?? e.dataset.own;
            if (b.textContent !== text) b.textContent = text;
            e.classList.toggle('lit', v !== undefined);
        });
    };

    const show = (n) => {
        level = n;
        root.querySelectorAll('[data-level][aria-pressed]').forEach((b) => b.setAttribute('aria-pressed', String(+b.dataset.level === level)));
        paint();
    };
    box.addEventListener('click', (e) => {
        if (S.phase !== 'done') return;
        const o = box.getBoundingClientRect(), X = e.clientX - o.left, Y = e.clientY - o.top;
        let near = 26;
        pick = null;
        S.tests.forEach((t, i) => { const [a, b] = spot(t), d = Math.hypot(a - X, b - Y) - (t.k > level ? 5 : 0); if (d < near) { near = d; pick = i; } });
        paint();
    });
    root.addEventListener('click', (e) => { const b = e.target.closest('[data-level]'); if (b && !b.disabled) { clearInterval(timer); pick = null; show(+b.dataset.level); } });

    const beat = setInterval(() => { if (!root.isConnected) { clearInterval(beat); return; } if (S.phase === 'run' && S.now?.length) { turn++; paint(); } }, still ? 4000 : 1100);
    new MutationObserver(() => {
        const was = S.phase, had = JSON.stringify([S.tests, S.versions]);
        S = read(root, 'search') || S;
        if (was !== S.phase) {
            if (S.phase === 'run') scrollTo({ top: 0, behavior: still ? 'auto' : 'smooth' }); // Start stands far down the page, the waiting screen at its top
            pick = null;
            level = S.phase === 'done' ? S.levels : 0;
            if (was === 'run' && S.phase === 'done' && !still) { // the owner watched it: the four checks one after the other
                level = 0;
                clearInterval(timer);
                timer = setInterval(() => { if (level >= S.levels || !root.isConnected) { clearInterval(timer); show(S.levels); } else show(level + 1); }, 1300);
            }
        }
        if (was !== S.phase || had !== JSON.stringify([S.tests, S.versions])) draw(); else paint();
        if (S.phase === 'done') mount();
    }).observe(root, { attributes: true, attributeFilter: ['data-search'] });
    new ResizeObserver(([e]) => { if (Math.abs(e.contentRect.width - (root.findWidth || 0)) > 1) { root.findWidth = e.contentRect.width; draw(); } }).observe(box);
    draw();
}

function mountLane(el) {
    if (el.findMounted) return;
    el.findMounted = true;
    const d = read(el, 'lane'), input = el.querySelector('input'), g = el.querySelector('.g'), line = el.querySelector('.rd');
    const draw = () => {
        const W = g.clientWidth, H = 104, n = d.labels.length, i = +input.value;
        if (!W) return;
        const known = d.nets.filter((v) => v !== null), hi = Math.max(0, ...known), lo = Math.min(0, ...known);
        const x = (j) => 7 + (j / Math.max(1, n - 1)) * (W - 14), y = (v) => 10 + ((hi - v) / Math.max(1, hi - lo)) * (H - 40), v = d.nets[i];
        const pts = d.nets.map((q, j) => (q === null ? null : [x(j), y(q)])).filter(Boolean);
        const mid = d.zone && Math.min(Math.max((x(d.zone[0]) + x(d.zone[1])) / 2, 84), W - 84);
        const old = g.querySelector('svg'), svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', `0 0 ${W} ${H}`); svg.setAttribute('height', H);
        svg.innerHTML = `${d.zone ? `<rect class="band" rx="4" x="${Math.max(0, x(d.zone[0]) - 7)}" width="${x(d.zone[1]) - x(d.zone[0]) + 14}" y="0" height="${H - 18}"/>` : ''}<line class="zero" x1="0" x2="${W}" y1="${y(0)}" y2="${y(0)}"/>
            <path class="crv" d="${pts.map((p, j) => (j ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join('')}"/>${v === null ? '' : `<circle class="${v > 0 ? 'up' : 'dn'}" cx="${x(i)}" cy="${y(v)}" r="6"/>`}
            <text x="0" y="${H - 2}">${esc(d.labels[0])}</text><text x="${W}" y="${H - 2}" text-anchor="end">${esc(d.labels[n - 1])}</text>${d.zone ? `<text class="safe" x="${mid}" y="${H - 2}" text-anchor="middle">safe zone</text>` : ''}`;
        old.replaceWith(svg);
        input.setAttribute('aria-valuetext', d.labels[i]);
        line.innerHTML = `<span>At ${esc(d.labels[i])}</span><span class="n ${v > 0 ? 'up' : 'dn'}">${v === null ? 'not tested' : inr(v)}</span>`;
    };
    input.addEventListener('input', draw);
    new ResizeObserver(draw).observe(el);
}

function mountExam(el) {
    if (el.findMounted) return;
    el.findMounted = true;
    const d = read(el, 'exam');
    const draw = () => {
        const W = el.clientWidth, H = W > 700 ? 260 : 190, rows = [...d.learn, ...d.exam], total = (k) => { let c = 0; return [0, ...rows.map((r) => (c += r[k]))]; };
        if (!W) return;
        const A = total(0), B = total(1), lo = Math.min(...A, ...B), hi = Math.max(...A, ...B), x = (i) => (i / rows.length) * W, y = (v) => 44 + ((hi - v) / Math.max(1, hi - lo)) * (H - 66);
        const path = (a) => a.map((v, i) => (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(v).toFixed(1)).join(''), cut = x(d.learn.length);
        const tail = Math.max(2, Math.ceil((66 / W) * rows.length)), top = (v) => Math.min(...v.slice(-tail).map(y)) - 6, low = (v) => Math.max(...v.slice(-tail).map(y)) + 15;
        const above = B.at(-1) >= A.at(-1), on = (v) => Math.min(H - 6, Math.max(28, v)); // each name on its own side of the two lines
        const b = on(above ? top(B) : low(B)), a = on(above ? low(A) : top(A));
        el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" height="${H}" role="img" aria-label="Running total of ${d.base ? d.base + ' and ' : ''}${d.win}">${d.exam.length ? `<rect class="hid" x="${cut}" y="0" width="${W - cut}" height="${H}"/><text x="${cut + 8}" y="14">${esc(d.names?.[1] ?? 'final exam')}</text>` : ''}
            <text x="0" y="14">${esc(d.names?.[0] ?? 'learning days')}</text><line class="zero" x1="0" x2="${W}" y1="${y(0)}" y2="${y(0)}"/>${d.base ? `<path class="a" d="${path(A)}"/>` : ''}<path class="b" d="${path(B)}"/>
            <text class="l" x="${W - 4}" y="${b}" text-anchor="end">${d.win}</text>${d.base ? `<text class="l o" x="${W - 4}" y="${a}" text-anchor="end">${d.base}</text>` : ''}</svg>
            <p class="ends"><span>${esc(d.from)}</span>${d.to ? `<span>${esc(d.to)}</span>` : ''}</p>`;
    };
    new ResizeObserver(draw).observe(el);
}

const mount = () => {
    document.querySelectorAll('[data-search]').forEach(mountMap);
    document.querySelectorAll('[data-lane]').forEach(mountLane);
    document.querySelectorAll('[data-exam]').forEach(mountExam);
};
mount();
document.addEventListener('livewire:navigated', mount);
document.addEventListener('livewire:init', () => window.Livewire.hook('morphed', () => queueMicrotask(mount)));
if (window.Livewire?.hook) window.Livewire.hook('morphed', () => queueMicrotask(mount));
