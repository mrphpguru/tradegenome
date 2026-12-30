// The builder's Story page played by hand (mockup 131, owner 27 Dec 2026: "how legs are moving, how profit and loss
// happening, how legs are getting closed and how re-entry … play candle by candle in different timeframes"). lab-story.js
// owns the chart, the candles and the clock's drawing; this file moves the clock (a candle, a step, Play) and, for an
// option trade, draws every leg and the money under the candles on the same clock. All of it comes from the story's
// `play` block (Sentinel strategies/legs_play.py): nothing about the market or the rule is worked out here.
const el = (id) => document.getElementById(id);
const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const IST = 19800000, LABELS = 58;
const inr = (v) => (Math.round(v) < 0 ? '−' : Math.round(v) > 0 ? '+' : '') + '₹' + Math.round(Math.abs(v)).toLocaleString('en-IN');
const px = (v) => '₹' + (+v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const col = (v) => `<span class="n ${v < -0.5 ? 'dn' : v > 0.5 ? 'up' : ''}">${inr(v)}</span>`;
const money = (text) => esc(text).replace(/([−+])₹[\d,]+/g, (m, s) => `<span class="n ${s === '−' ? 'dn' : 'up'}">${m}</span>`);
const num = (v) => (+v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
const cap = (s) => s[0].toUpperCase() + s.slice(1);
const clockWords = (ms, day) => { const d = new Date(ms + IST); return `${day ? `${d.getUTCDate()} ${d.toLocaleString('en-GB', { month: 'short', timeZone: 'UTC' })} ` : ''}${d.toISOString().slice(11, 16)}`; };
const last = (rows, ms) => { let v = null; for (const r of rows) { if (r[0] > ms) break; v = r; } return v; };

// Option prices are stored some seconds into a minute (09:50:18) and the clock moves in whole minutes: all of a minute
// belongs to its "09:50". Without this one candle on from 09:50 only reached the step of 09:50:18 and still read 09:50.
const MIN = 60000, whole = (ms) => (ms == null ? ms : ms - ms % MIN);
const minutes = (play) => {
    const rows = (rs) => rs.map(([ms, ...v]) => [whole(ms), ...v]);
    const after = (l, rs) => rows(rs).map((r, j) => (j ? [Math.max(r[0], whole(l.from_ms) + MIN), ...r.slice(1)] : r)); // the entry's own minute shows the entry
    return { ...play, from_ms: whole(play.from_ms), to_ms: whole(play.to_ms), last_ms: whole(play.last_ms), steps: play.steps.map((s) => ({ ...s, ms: whole(s.ms) })),
        legs: play.legs.map((l) => ({ ...l, from_ms: whole(l.from_ms), to_ms: whole(l.to_ms), parts: rows(l.parts), px: after(l, l.px), base: after(l, l.base || []), stop: after(l, l.stop), idle: rows(l.idle), wait: l.wait && { ...l.wait, to_ms: whole(l.wait.to_ms) } })) };
};

// The sheet under the chart on a narrow page (owner 30 Dec 2026: "why not below chart area we use pull out so that chart remain
// full screen"): Sentinel's three heights (viewer/static/sheet.js), one line, half, full, by a drag or a tap on the line. It
// pushes the chart, never covers it. On a wide page the same content is the side panel, folded away by the button in the head.
const keep = { get(k) { try { return localStorage.getItem(k); } catch { return null; } }, set(k, v) { try { localStorage.setItem(k, v); } catch { /* per viewer */ } } };
const sheet = {
    STATES: ['peek', 'half', 'full'], KEY: 'tg.story.sheet', PANEL: 'tg.story.panel', MIN_CHART: 150,
    height(s) {
        const all = el('play-sheet').parentElement.clientHeight, low = el('ps-pull').offsetHeight + 1;
        const most = all - document.querySelector('.tg-play-bar').offsetHeight - (document.querySelector('.tg-play-pick')?.offsetHeight || 0) - this.MIN_CHART;
        return s === 'peek' ? low : Math.max(low, s === 'half' ? Math.min(most, Math.round(all * 0.5)) : most);
    },
    set(s, save = true) {
        const box = el('play-sheet'), pull = el('ps-pull');
        box.dataset.state = s;
        box.style.setProperty('--h', `${this.height(s)}px`);
        pull.setAttribute('aria-expanded', String(s !== 'peek'));
        pull.lastElementChild.textContent = s === 'full' ? '▼' : '▲';
        if (save) keep.set(this.KEY, s);
    },
    half() { if (el('play-sheet').dataset.state === 'full') this.set('half'); }, // a tapped step is looked at on the chart
    panel(on, save = true) {
        document.querySelector('.tg-play').dataset.panel = on ? 'on' : 'off';
        el('ps-panel')?.setAttribute('aria-pressed', String(on));
        if (save) keep.set(this.PANEL, on ? 'on' : 'off');
    },
    wire() {
        const box = el('play-sheet'), pull = el('ps-pull'), was = keep.get(this.KEY);
        let from = null, dragged = false;
        pull.onpointerdown = (e) => { from = { y: e.clientY, h: box.offsetHeight }; dragged = false; pull.setPointerCapture(e.pointerId); };
        pull.onpointermove = (e) => {
            if (!from) return;
            const dy = from.y - e.clientY;
            if (Math.abs(dy) > 6) dragged = true;
            if (dragged) { box.dataset.state = 'half'; box.style.setProperty('--h', `${Math.max(this.height('peek'), Math.min(this.height('full'), from.h + dy))}px`); }
        };
        pull.onpointerup = pull.onpointercancel = () => {
            if (from && dragged) { const h = box.offsetHeight; this.set(this.STATES.reduce((a, b) => (Math.abs(this.height(b) - h) < Math.abs(this.height(a) - h) ? b : a))); }
            from = null;
        };
        pull.onclick = () => { if (dragged) { dragged = false; return; } this.set(this.STATES[(this.STATES.indexOf(box.dataset.state) + 1) % 3]); };
        this.set(this.STATES.includes(was) ? was : 'peek', false);
        this.panel(keep.get(this.PANEL) !== 'off', false);
        if (el('ps-panel')) el('ps-panel').onclick = () => this.panel(document.querySelector('.tg-play').dataset.panel === 'off');
        window.addEventListener('resize', () => this.set(box.dataset.state, false));
    },
};

export const player = {
    x: null, // the open story: { story, play, host, steps, i, a, z, days, rows }

    open(page, story, host) {
        this.stop();
        const { m1 } = host, play = story.play ? minutes(story.play) : null;
        const at = (ms) => { let lo = 1, hi = m1.length; while (lo < hi) { const k = (lo + hi) >> 1; m1[k - 1].ct * 1000 >= ms ? (hi = k) : (lo = k + 1); } return lo; };
        const steps = (play ? play.steps : (story.steps || []).filter((s) => s.n).map((s) => ({ n: s.n, ms: whole(s.ms || s.at), when: s.when, title: s.step, text: s.text || s.now, end: s.phase === 'ended', legs: [] })))
            .map((s) => ({ ...s, i: at(s.ms) }));
        const a = steps.length ? steps[0].i : 1, z = Math.max(a, play ? at(play.to_ms || play.last_ms) : m1.length); // a chart rule's trade: also the hour after it ended
        const days = new Set(m1.slice(a - 1, z).map((b) => Math.floor((b.t * 1000 + IST) / 86400000))).size > 1;
        const rows = play ? [...new Set(play.legs.map((l) => l.n))].sort((p, q) => p - q).map((n) => play.legs.filter((l) => l.n === n)) : [];
        this.x = { story, play, host, steps, a, z, i: a, days, rows, whole: false, speed: 1, trade: play ? null : this.levels(story, at), charges: page.dataset.charges || '' };
        page.dataset.legs = play ? '1' : '';
        if (play) el('play-key').textContent = (play.thin ? `A long trade: the legs are shown about every ${play.gap_min} minutes, and every price was checked. ${play.index} candles are every minute. ` : play.gap_min >= 2 ? `Option prices on this day were stored about every ${play.gap_min} minutes, so the legs move in jumps. ${play.index} candles are every minute. ` : '') + (play.net == null ? `This trade is still open. ${play.last_day ? `It closes at the latest on ${play.last_day}. ` : ''}Money is before charges.` : 'Money is before charges until the trade ends.');
        el('play-more').hidden = !play && ![story.charts, story.checks, story.facts].some((q) => q && q.length);
        host.chart.applyOptions({ handleScroll: { vertTouchDrag: false }, rightPriceScale: { minimumWidth: LABELS } });
        this.build();
        if (!page.dataset.on) { page.dataset.on = '1'; this.wire(page); }
        // a chart rule's trade that has ended opens on its end, the whole trade in sight and why it ended under it (owner 30 Dec
        // 2026: "I am seeing each trade why it fails"); Replay plays it from its start. A legs trade opens on its first step
        if (this.x.trade && this.x.trade.over) { this.fitTf(z); this.go(z); } else this.go(a);
    },

    // ---- a chart rule's trade (no option legs): its entry, SL, TP and end, from the story's own levels -------------------
    levels(story, at) {
        const lv = (...k) => (story.levels || []).find((l) => k.includes(l.kind)), en = lv('entry');
        if (!en) return null;
        const num = (l) => (l ? +l.price : null), dp = Math.min(5, Math.max(2, ((en.label || '').match(/\.(\d+)/) || [, ''])[1].length)), dir = story.side === 'short' ? -1 : 1;
        const end = (story.steps || []).find((s) => s.phase === 'ended');
        const first = (story.path || [])[0]; // a stop that moved: R is counted from the first one
        return { entry: num(en), sl: first ? +first.price : num(lv('sl')), tp: num(lv('tp', 'target')), dir, dp, in: at(whole(en.from_ms)), over: end ? at(whole(end.ms || end.at)) : null, why: story.why_end || null };
    },
    need(tf) { // candles from just before the trade to the end, on a candle size
        const { host, trade } = this.x, n = (i) => host.bars(tf, host.m1[i - 1].ct).length;
        return n(trade.over) - n(trade.in) + 8;
    },
    room() { return Math.floor(this.x.host.chart.timeScale().width() / 12); }, // candles stay at least 12 px wide
    // the smallest candle size, from the rule's own up, that shows the whole trade with big candles
    fitTf() {
        const { host } = this.x, tfs = [...document.querySelectorAll('#lab-tfs [data-tf]')].map((b) => b.dataset.tf);
        const own = Math.max(0, tfs.indexOf(host.S.tf)), pick = tfs.slice(own).find((tf) => this.need(tf) <= this.room()) || tfs[tfs.length - 1];
        this.x.own = host.S.tf;
        this.x.auto = host.S.tf = pick;
    },
    ownTf() { // playing from the start is on the rule's own candles, unless he chose another size himself
        const { x } = this;
        if (x.auto && x.host.S.tf === x.auto) x.host.S.tf = x.own;
        x.auto = null;
    },
    plain(ms, s) { // the card of a chart rule's trade: a step, the trade between two steps in points and R, or its end and why
        const { trade: t, host, i, days, charges } = this.x, head = (n, words) => `<h2>${n ? `<span class="num">${n}</span>` : ''}<span>${clockWords(ms, days)} ${words}</span></h2>`;
        if (t && t.over && i >= t.over) {
            const e = this.x.steps.find((q) => q.end), w = t.why, lines = [...(w ? w.lines : []), ...(charges ? [charges] : [])];
            return `<h2><span class="num">${e.n}</span><span>${esc(w ? w.title : 'The trade is over')}</span></h2>` + (lines.length ? `<ul>${lines.map((l) => `<li>${esc(l)}</li>`).join('')}</ul>` : `<p>${esc(cap(e.text))}.</p>`);
        }
        if (!t || i < t.in || (s && s.i === i)) {
            if (!s) return '';
            const same = this.x.steps.filter((q) => q.i === s.i), one = this.x.pick ?? same[0]; // the start, the checks and the order stand on one candle: what started it, then its prices
            const plan = this.x.pick == null && t && i >= t.in ? ` Entry ${t.entry.toFixed(t.dp)}${t.sl == null ? '' : `, SL ${t.sl.toFixed(t.dp)}`}${t.tp == null ? '' : `, TP ${t.tp.toFixed(t.dp)}`}.` : '';
            return head(one.n, esc(one.title)) + `<p>${esc(cap(one.text)).replace(/\.?$/, '.')}${plan}</p>`;
        }
        const p = host.m1[i - 1].c, f = (v) => Math.abs(v).toFixed(t.dp), got = (p - t.entry) * t.dir, risk = t.sl == null ? 0 : Math.abs(t.entry - t.sl), tone = got > 0 ? 'up' : got < 0 ? 'dn' : '';
        const now = risk ? `${got < 0 ? '−' : '+'}${Math.abs(got / risk).toFixed(2)}R` : `${got < 0 ? '−' : '+'}${f(got)} points`;
        const far = [t.sl == null ? '' : `${f(p - t.sl)} to the SL`, t.tp == null ? '' : `${f(p - t.tp)} to the TP`].filter(Boolean).join(', ');
        return head(0, `In the trade <span class="n ${tone}">${now}</span>`) + `<p>Price ${p.toFixed(t.dp)}, ${f(got)} points ${got < 0 ? 'against you' : 'your way'}.${far ? ` ${far}.` : ''}</p>`;
    },

    build() {
        const { play, rows, steps } = this.x, many = rows.length > 2;
        this.x.row = null; // a narrow page starts with the candles alone; a tap on a name puts its row under them
        // a narrow page shows one row at a time, picked here with every leg's money in sight (as the NIFTY chart does); a wide one all
        el('play-rows').innerHTML = !play ? '' : `<div class="tg-play-pick" role="group" aria-label="What stands under the candles">${['m', ...rows.keys()].map((k) => `<button type="button" data-pick="${k}"><span></span> <b class="n"></b></button>`).join('')}</div>` + rows.map((l, j) => `<div class="tg-play-row" data-at="${j}" data-row="${l[0].n}"><div class="tg-play-ph"><h3 id="pr${j}n"></h3><span class="v" id="pr${j}v"></span><small id="pr${j}s"></small></div><canvas id="pr${j}c" class="${many ? 'sm' : ''}" aria-hidden="true"></canvas></div>`).join('')
            + '<div class="tg-play-row" data-at="m"><div class="tg-play-ph"><h3>Your money</h3><span class="v" id="prmv"></span><small id="prms"></small></div><canvas id="prmc" aria-hidden="true"></canvas></div>';
        el('play-steps').innerHTML = steps.map((s, k) => `<li><button type="button" data-k="${k}"><span class="num">${s.n}</span><span class="n">${esc(s.when || clockWords(s.ms, this.x.days))}</span><b>${esc(s.title)}</b>${play ? '' : `<span class="what">${s.text.split('; ').map((q) => `<span>${esc(cap(q))}</span>`).join('')}</span>`}</button></li>`).join('');
        if (play && play.net != null) {
            el('play-sum').innerHTML = play.legs.map((l) => { const more = play.legs.some((o) => o.n === l.n && o !== l); return `<tr><td>${esc(this.deal(l))}${more ? `, ${['first', 'second', 'third'][l.again] || `${l.again + 1}th`} time` : ''}<small>Entry ${px(l.entry)}, exit ${px(l.exit)}${this.strikeLine(l, Infinity)}</small></td><td>${col(this.booked(l, Infinity))}</td></tr>`; }).join('')
                + `<tr><td>Charges</td><td>${col(-play.charges)}</td></tr><tr><td>Result</td><td>${col(play.net)}</td></tr>`;
        }
        this.byDay();
        this.track();
    },

    // a trade of several days (mockup 134 v3, owner 28 Dec 2026): what each day did to the whole trade, with each week's total
    byDay() {
        const { play, host, a, z, days } = this.x, box = el('play-days');
        box.hidden = !(play && days);
        if (box.hidden) { box.innerHTML = ''; return; }
        const date = (ms) => new Date(ms + IST).toISOString().slice(0, 10), ends = new Map(); // day → its last candle
        for (let i = a; i <= z; i++) ends.set(date(host.m1[i - 1].t * 1000), i);
        const list = [...ends], over = play.net != null, week = (d) => Math.floor((Date.parse(d) / 86400000 + 3) / 7), word = (d) => new Date(d + 'T12:00:00Z').toUTCString().slice(0, 11).replace(',', '');
        const worth = (d, i) => (over && d === list[list.length - 1][0] ? play.net : this.total(host.m1[i - 1].ct * 1000).t); // the last day with its charges: the result
        let html = '', before = 0, wk = null;
        for (const [d, i] of list) {
            if (week(d) !== wk) {
                wk = week(d);
                const w = list.filter((q) => week(q[0]) === wk).pop();
                html += `<h3><span>Week of ${word(d).slice(4)}</span><span>trade ${!over && w === list[list.length - 1] ? 'now' : 'at the end'} ${col(worth(...w))}</span></h3>`;
            }
            const ev = play.legs.flatMap((l) => [...(date(l.from_ms) === d ? [`${esc(this.deal(l))}${l.again ? ' again' : ''}`] : []), ...(l.to_ms != null && date(l.to_ms) === d ? [`${esc(cap(l.name))} closed ${col(this.booked(l, Infinity))}`] : [])]);
            const v = worth(d, i);
            html += `<button type="button" data-i="${i}"><span class="n">${word(d)}</span><span>${ev.length ? ev.join(', ') + (over && d === list[list.length - 1][0] ? '. <b>Trade over</b>' : '') : 'No leg changed'}</span>${col(v - before)}</button>`;
            before = v;
        }
        box.innerHTML = `<summary>Day by day, with each week's total</summary>${html}`;
    },

    // ---- the clock: i = how many 1 minute candles have closed -----------------------------------------------------------
    now() { return this.x.host.m1[this.x.i - 1].ct * 1000; },
    go(i, keep = false, pick = null) { // pick: the step tapped in the list, when several stand on one candle
        const { x } = this;
        x.pick = pick;
        x.i = Math.max(x.a, Math.min(x.z, i));
        x.host.S.asOf = x.host.m1[x.i - 1].ct;
        x.host.render();
        if (!keep) this.zoom();
        this.paint();
    },
    zoom() {
        const { x } = this;
        if (!x) return;
        const { host } = x, ts = host.chart.timeScale(), n = host.S.drawn.length;
        if (!n) return;
        if (x.whole) {
            const all = host.bars(host.S.tf, host.m1[x.z - 1].ct).length, i0 = host.bars(host.S.tf, host.m1[x.a - 1].ct).length;
            ts.setVisibleLogicalRange({ from: i0 - 2, to: Math.max(all + 0.5, i0 + 8) });
        } else {
            const t = x.trade, big = Math.max(10, ts.width() / (ts.width() < 500 ? 18 : 22)), to = Math.max(n + 1, big - 0.5); // big candles (rule 19 Nov 2026)
            if (t && t.over && x.i >= t.over && this.need(host.S.tf) <= this.room() * 1.12) { // the price axis settles after the size was picked // ended: the whole trade, then as much of the hour after it as fits
                const from = host.bars(host.S.tf, host.m1[t.in - 1].ct).length - 5, room = Math.max(big, this.need(host.S.tf), Math.min(this.room(), n + 1 - from));
                ts.setVisibleLogicalRange(from + room > n + 1 ? { from: n + 1 - room, to: n + 1 } : { from, to: from + room });
                return;
            }
            ts.setVisibleLogicalRange({ from: to - big, to });
        }
    },
    candle(d) {
        const { x } = this, { m1, bucket, S } = x.host, b = (k) => bucket(m1[k].t, S.tf);
        this.stop();
        let i = x.i;
        if (d > 0) {
            if (i >= x.z) return;
            const k = b(i);
            while (i < x.z && b(i) === k) i++;
            const s = x.steps.find((q) => q.i > x.i && q.i <= i); // a step inside the candle is never jumped over
            if (s) i = s.i;
        } else { i--; while (i > x.a && b(i - 1) === b(i)) i--; }
        this.go(i);
    },
    step(d) {
        const { x } = this;
        this.stop();
        const s = d > 0 ? x.steps.find((q) => q.i > x.i) : x.steps.filter((q) => q.i < x.i).pop();
        this.go(s ? s.i : d > 0 ? x.z : x.a);
    },
    stop() {
        const S = this.x && this.x.host.S;
        if (S && S.timer) { cancelAnimationFrame(S.timer); S.timer = null; }
    },
    play() {
        const { x } = this, { S, m1, sec, tick } = x.host;
        if (S.timer) { this.stop(); this.paint(); return; }
        if (x.i >= x.z) { this.ownTf(); this.go(x.a); }
        else this.zoom();
        let t0 = performance.now(), carry = 0;
        const run = (t) => {
            if (!S.timer || this.x !== x) return;
            carry += (t - t0) / 1000 * (sec(S.tf) / 60) * x.speed; // one candle of the chosen size a second
            t0 = t;
            let n = Math.floor(carry);
            carry -= n;
            const next = x.steps.find((s) => s.i > x.i), stop = Math.min(next ? next.i : x.z, x.z);
            n = Math.min(n, stop - x.i);
            if (n > 0) {
                x.i += n;
                S.asOf = m1[x.i - 1].ct;
                const done = x.i >= stop; // Play waits at every step of the rule until Go on
                if (done) this.stop();
                tick();
                this.paint();
                if (done) return;
            }
            S.timer = requestAnimationFrame(run);
        };
        S.timer = requestAnimationFrame(run);
        this.paint();
    },

    // ---- the legs at a moment -------------------------------------------------------------------------------------------
    gain: (l, price, qty) => (l.entry - price) * qty * (l.side === 'sell' ? 1 : -1),
    booked(l, ms) { return l.parts.filter((p) => p[0] <= ms).reduce((s, p) => s + this.gain(l, p[1], p[2]), 0); },
    openNow(l, ms) { return ms >= l.from_ms && (l.to_ms == null || ms < l.to_ms); },
    floating(l, ms) { return this.openNow(l, ms) ? this.gain(l, last(l.px, ms)[1], l.qty - l.parts.filter((p) => p[0] <= ms).reduce((s, p) => s + p[2], 0)) : 0; },
    total(ms) { const L = this.x.play.legs, b = L.reduce((s, l) => s + this.booked(l, ms), 0), o = L.reduce((s, l) => s + this.floating(l, ms), 0); return { b, o, t: b + o }; },
    deal: (l) => cap(l.name.replace(/^(sold|bought) /, '')).replace(/^/, l.side === 'sell' ? 'Sold ' : 'Bought '), // "Sold 330 call"
    away(l, price) { const d = (l.strike - price) * (l.name.endsWith('put') ? -1 : 1); return Math.abs(d) < 0.005 ? '0 away' : `${num(Math.abs(d) >= 100 ? Math.round(Math.abs(d)) : Math.abs(d))} ${d > 0 ? 'away' : 'past'}`; },
    strikeLine(l, ms) { // owner 28 Dec 2026: "how far from strike started, now how far"
        if (!l.strike || !l.base.length || ms < l.from_ms) return '';
        const z = last(l.base, l.to_ms != null ? Math.min(ms, l.to_ms) : ms)[1], over = !this.openNow(l, ms);
        return `<br><span>From strike: ${this.away(l, l.base[0][1])} at start, ${this.away(l, z)} ${over ? 'at close' : 'now'}</span>`;
    },
    stopOf(l, ms) { const s = last(l.stop, ms); return s ? s[1] : null; },
    waiting(l, ms) { return l.wait && l.to_ms != null && ms >= l.to_ms && ms < l.wait.to_ms; },

    words(ms) { // between two steps: what is happening now, and what would come next
        const { play, host, a, i } = this.x, m1 = host.m1, d = Math.round(m1[i - 1].c - m1[Math.max(0, this.x.steps.find((s) => s.ms === play.from_ms).i - 1)].c), open = play.legs.filter((l) => this.openNow(l, ms));
        const start = ms < play.from_ms;
        const title = start ? `${play.index}: the rule waits to open the trade` : Math.abs(d) < 3 ? `${play.index} is where it was when the trade opened` : `${play.index} is ${Math.abs(d).toLocaleString('en-IN')} points ${d > 0 ? 'higher' : 'lower'} than when the trade opened`;
        const f = open.map((l) => ({ l, v: this.floating(l, ms) })).sort((p, q) => Math.abs(q.v) - Math.abs(p.v));
        const parts = f.slice(0, 2).map(({ l, v }) => { const now = last(l.px, ms)[1], deal = l.side === 'sell' ? 'sold it for' : 'paid'; return Math.abs(now / l.entry - 1) < 0.005 ? `The ${esc(l.name)} is close to your price.` : `The ${esc(l.name)} costs ${now > l.entry ? 'more' : 'less'} than you ${deal}: ${col(v)}.`; });
        if (f.length > 2) parts.push(`The other ${f.length - 2 > 1 ? `${f.length - 2} legs` : 'leg'}: ${col(f.slice(2).reduce((s, q) => s + q.v, 0))}.`);
        const near = open.map((l) => ({ l, s: this.stopOf(l, ms), p: last(l.px, ms)[1] })).filter((q) => q.s != null).sort((p, q) => Math.abs(p.s - p.p) / p.l.entry - Math.abs(q.s - q.p) / q.l.entry)[0];
        const w = play.legs.find((l) => this.waiting(l, ms)), next = [];
        if (near) next.push(`the ${esc(near.l.name)} closes if it ${near.l.side === 'sell' ? 'rises' : 'falls'} ${px(Math.abs(near.s - near.p)).replace(/\.\d+$/, (m) => (Math.abs(near.s - near.p) < 10 ? m : ''))} more, to ${px(near.s)}.`);
        if (w) next.push(w.wait.price != null ? `${near ? 'The' : 'the'} ${esc(w.name)} is ${w.side === 'sell' ? 'sold' : 'bought'} again if it comes back to ${px(w.wait.price)}.` : `${near ? 'The' : 'the'} ${esc(w.name)} is opened again at a new strike soon.`);
        return `<h2><span>${clockWords(ms, this.x.days)} ${title}</span></h2><p>${parts.join(' ')}</p>${next.length ? `<p><b>Next:</b> ${next.join(' ')}</p>` : ''}`;
    },

    paint() {
        const { x } = this;
        if (!x) return;
        const { play, steps, rows } = x, S = x.host.S, ms = this.now(), k = steps.reduce((v, s, j) => (s.i <= x.i ? j : v), -1), s = steps[k], end = x.i >= x.z;
        const hit = s && x.i - s.i < (S.timer ? Math.max(1, x.host.sec(S.tf) / 60) : 1), card = el('play-now');
        let html;
        if (!play) html = this.plain(ms, s);
        else if (s && hit) html = `<h2><span class="num">${s.n}</span><span>${esc(s.when || clockWords(s.ms, x.days))} ${esc(s.title)}</span></h2><p>${money(s.text)}</p>${end && play && play.net != null ? `<p><b>The trade is over: ${col(play.net)} after charges.</b></p>` : ''}`;
        else html = play ? this.words(ms) : '';
        if (card.dataset.h !== html) { card.innerHTML = html; card.dataset.h = html; }
        const h2 = card.querySelector('h2'), line = h2 ? h2.innerHTML : esc(card.textContent), pull = el('ps-text'); // the sheet's one line
        if (pull.dataset.h !== line) { pull.innerHTML = line; pull.dataset.h = line; }
        card.classList.toggle('hit', !!hit);
        if (play) {
            rows.forEach((l, j) => {
                const c = l.filter((q) => ms >= q.from_ms).pop() || l[0], live = this.openNow(c, ms), stop = this.stopOf(c, ms);
                el(`pr${j}n`).textContent = this.deal(c) + (c.again ? (c.again === 1 ? ', a second time' : `, opened ${c.again + 1} times`) : '');
                el(`pr${j}v`).innerHTML = col(l.reduce((t, q) => t + this.booked(q, ms) + this.floating(q, ms), 0));
                el(`pr${j}s`).innerHTML = ms < c.from_ms ? 'Not open yet' : live ? `Entry ${px(c.entry)}, now ${px(last(c.px, ms)[1])}${stop != null ? `, stop ${px(stop)}` : ''}`
                    : `Entry ${px(c.entry)}, exit ${px(c.exit)} at ${clockWords(c.to_ms, x.days)}` + (this.waiting(c, ms) ? (c.wait.price != null ? `, again at ${px(c.wait.price)}` : ', a new one soon') : '');
                el(`pr${j}s`).innerHTML += this.strikeLine(c, ms);
                el(`pr${j}n`).closest('.tg-play-row').classList.toggle('flash', !!hit && s.legs.includes(l[0].n));
            });
            const q = this.total(ms), over = end && play.net != null;
            el('prmv').innerHTML = col(over ? play.net : q.t);
            el('prms').innerHTML = over ? `${col(q.t)} from the legs, ${col(-play.charges)} charges` : `Closed legs ${col(q.b)}, open legs ${col(q.o)}`;
            el('play-sumw').hidden = !over;
            this.picks(hit ? s.legs : []);
        }
        el('play-steps').querySelectorAll('button').forEach((b, j) => { b.classList.toggle('later', j > k); j === k ? b.setAttribute('aria-current', 'step') : b.removeAttribute('aria-current'); });
        el('play-days').querySelectorAll('button').forEach((b) => b.classList.toggle('later', x.host.m1[+b.dataset.i - 1].t * 1000 - 86400000 > ms));
        el('pb-play').textContent = S.timer ? '❚❚ Pause' : end ? (play ? '↻ Again' : '▶ Replay') : hit && k > 0 ? '▶ Go on' : '▶ Play';
        for (const [id, off] of [['pb-step', x.i <= x.a], ['pb-back', x.i <= x.a], ['pb-next', end]]) el(id).disabled = off;
        const f = x.z > x.a ? (x.i - x.a) / (x.z - x.a) * 100 : 100, tr = el('play-track');
        tr.querySelector('i').style.width = f + '%'; tr.querySelector('u').style.left = f + '%';
        tr.querySelectorAll('b').forEach((b) => b.classList.toggle('past', +b.dataset.i <= x.i));
        tr.setAttribute('aria-valuenow', Math.round(f)); tr.setAttribute('aria-valuetext', clockWords(ms, x.days));
    },

    picks(moved) { // the row shown on a narrow page; a leg that just opened or closed lights up
        const { rows, row } = this.x;
        el('play-rows').querySelectorAll('[data-pick]').forEach((b) => {
            const k = b.dataset.pick, m = k === 'm', v = el(m ? 'prmv' : `pr${k}v`);
            b.firstElementChild.textContent = m ? 'Your money' : cap(rows[k][0].name.replace(/^(sold|bought) /, ''));
            b.lastElementChild.innerHTML = v.innerHTML;
            b.setAttribute('aria-pressed', String(k === String(row)));
            b.classList.toggle('flash', !m && moved.includes(rows[k][0].n));
        });
        el('play-rows').querySelectorAll('.tg-play-row').forEach((r) => r.classList.toggle('on', r.dataset.at === String(row)));
    },

    track() {
        const { steps, a, z } = this.x, tr = el('play-track'), w = tr.clientWidth || 340, gap = Math.min(20, w / Math.max(1, steps.length));
        let prev = -99;
        const at = steps.map((s) => (prev = Math.max((s.i - a) / Math.max(1, z - a) * w, prev + gap)));
        for (let j = at.length - 1, max = w; j >= 0; j--, max -= gap) at[j] = Math.min(at[j], max);
        tr.innerHTML = '<i></i>' + steps.map((s, j) => `<b data-i="${s.i}" style="left:${at[j] / w * 100}%">${s.n}</b>`).join('') + '<u></u>';
    },

    // ---- drawing under the candles, on their time scale -----------------------------------------------------------------
    draw(X, paneW) {
        const { x } = this;
        if (!x || !x.play) return;
        const { PAL, S } = x.host, ms = this.now(), ink = PAL.k('ink'), ink2 = PAL.k('ink-2'), ink3 = PAL.k('ink-3'), up = PAL.k('up'), dn = PAL.k('dn');
        const at = (t) => X(Math.min(t, ms) / 1000), F = '500 11px ' + getComputedStyle(document.body).fontFamily;
        const pane = (cv) => { const W = cv.clientWidth, H = cv.clientHeight, r = devicePixelRatio || 1; if (cv.width !== Math.round(W * r) || cv.height !== Math.round(H * r)) { cv.width = Math.round(W * r); cv.height = Math.round(H * r); }
            const g = cv.getContext('2d'); g.setTransform(r, 0, 0, r, 0, 0); g.clearRect(0, 0, W, H); g.font = F; g.textBaseline = 'middle'; g.save(); g.beginPath(); g.rect(0, 0, paneW, H); g.clip(); marks(g, H); return [g, W, H]; };
        const marks = (g, H) => { g.strokeStyle = PAL.k('rule-2'); g.lineWidth = 1; for (const s of x.steps) if (s.i <= x.i) { const q = Math.round(at(s.ms)) + 0.5; g.beginPath(); g.moveTo(q, 0); g.lineTo(q, H); g.stroke(); } };
        const line = (g, pts, color, w, dash = []) => { g.strokeStyle = color; g.lineWidth = w; g.setLineDash(dash); g.beginPath(); pts.forEach(([a, b], k) => (k ? g.lineTo(a, b) : g.moveTo(a, b))); g.stroke(); g.setLineDash([]); };
        const dot = (g, a, b) => { g.fillStyle = ink; g.beginPath(); g.arc(a, b, 3.5, 0, 7); g.fill(); };
        const fill = (g, H, pts, y0, good, bad) => { for (const [c, a, h] of [[good, y0, H - y0], [bad, 0, y0]]) { g.save(); g.beginPath(); g.rect(0, a, paneW, h); g.clip(); g.globalAlpha = 0.28; g.fillStyle = c; g.beginPath(); g.moveTo(pts[0][0], y0); pts.forEach((p) => g.lineTo(p[0], p[1])); g.lineTo(pts[pts.length - 1][0], y0); g.fill(); g.restore(); } };
        const tags = (g, H, list) => { // the names at the right edge, never on one another; on a low row the least important goes first
            g.restore();
            list = list.sort((a, b) => a.o - b.o).slice(0, Math.floor(H / 14)).sort((a, b) => a.y - b.y);
            let p = -7;
            for (const t of list) { t.y = Math.max(8, p + 14, Math.min(H - 8, t.y)); p = t.y; }
            for (let k = list.length - 1, m = H - 8; k >= 0; k--, m -= 14) list[k].y = Math.min(list[k].y, m);
            for (const t of list) { if (t.fill) { g.fillStyle = t.c; g.beginPath(); g.roundRect(paneW + 2, t.y - 8, g.measureText(t.t).width + 8, 16, 3); g.fill(); } g.fillStyle = t.fill ? PAL.k('s1') : t.c; g.fillText(t.t, paneW + 6, t.y + 0.5); } };
        const jump = x.play.gap_min >= 2; // thin prices: a price stays until the next stored one
        const path = (rows, to, Y) => { const out = []; let v = null; for (const [t, p] of rows) { if (t > ms || t > to) break; if (jump && v !== null) out.push([at(t), Y(v)]); out.push([at(t), Y(p)]); v = p; } if (out.length) out.push([at(to), Y(v)]); return out; };

        // the candles' own marks: each step's number above its candle, the strikes as thin lines
        const top = el('storyfg').getContext('2d'); let px0 = -99;
        top.save(); top.beginPath(); top.rect(0, 0, paneW, 9999); top.clip(); top.font = '600 11px ' + getComputedStyle(document.body).fontFamily; top.textAlign = 'center'; top.textBaseline = 'middle';
        const hv = el('chart').clientHeight - x.host.chart.timeScale().height();
        marks(top, hv);
        for (const s of x.steps) { if (s.i > x.i) break; const q = Math.max(at(s.ms), px0 + 18); px0 = q; top.fillStyle = ink; top.beginPath(); top.arc(q, 10, 8, 0, 7); top.fill(); top.fillStyle = PAL.k('s1'); top.fillText(String(s.n), q, 10.5); }
        for (const k of new Set(x.play.legs.filter((l) => l.strike && ms >= l.from_ms).map((l) => l.strike))) { const y = x.host.candles.priceToCoordinate(k); if (y !== null && y > 20 && y < hv) { line(top, [[0, y], [paneW, y]], ink3, 1, [4, 4]); if (y > 34) { top.textAlign = 'right'; top.font = F; top.fillStyle = ink2; top.fillText(`strike ${k.toLocaleString('en-IN')}`, paneW - 4, y - 8); top.textAlign = 'center'; } } }
        top.restore();

        x.rows.forEach((l, j) => {
            const cv = el(`pr${j}c`);
            if (!cv) return;
            const [g, , H] = pane(cv), vals = l.flatMap((q) => [q.entry, ...q.px.map((p) => p[1]), ...q.stop.map((p) => p[1]).filter((v) => v != null), ...q.idle.map((p) => p[1])]);
            const lo = Math.min(...vals), hi = Math.max(...vals), pad = Math.max((hi - lo) * 0.08, 0.5), Y = (v) => 4 + (hi + pad - v) / (hi - lo + 2 * pad) * (H - 8), tg = [];
            for (const q of l) {
                if (ms < q.from_ms) continue;
                const to = Math.min(ms, q.to_ms ?? ms), y0 = Y(q.entry), sell = q.side === 'sell', pts = path(q.px, to, Y), now = last(q.px, to)[1];
                fill(g, H, pts, y0, sell ? up : dn, sell ? dn : up);
                line(g, [[at(q.from_ms), y0], [at(to), y0]], ink2, 1);
                const st = []; q.stop.forEach(([t, v], k) => { if (t > to || v == null) return; const e = Math.min(to, k + 1 < q.stop.length ? q.stop[k + 1][0] : to); st.push([at(t), Y(v)], [at(e), Y(v)]); });
                if (st.length) line(g, st, dn, 1.5, [5, 3]);
                line(g, pts, ink, 2);
                if (q.to_ms != null && ms >= q.to_ms) {
                    const a = at(q.to_ms), b = Y(now), c = this.booked(q, ms) < 0 ? dn : up;
                    line(g, [[a - 4, b - 4], [a + 4, b + 4]], c, 2.5); line(g, [[a + 4, b - 4], [a - 4, b + 4]], c, 2.5);
                    if (q.wait) {
                        const e = Math.min(ms, q.wait.to_ms), idle = path(q.idle, e, Y);
                        if (q.wait.price != null) line(g, [[a, Y(q.wait.price)], [at(e), Y(q.wait.price)]], ink3, 1.25, [2, 4]);
                        if (idle.length > 1) line(g, idle, ink3, 1.25);
                        if (this.waiting(q, ms) && q.wait.price != null) tg.push({ o: 0, y: Y(q.wait.price), t: sell ? 'sell again' : 'buy again', c: ink2 });
                    }
                } else {
                    dot(g, at(to), Y(now));
                    const s = this.stopOf(q, ms), good = (now - q.entry) * (sell ? -1 : 1);
                    tg.push({ o: 0, y: Y(now), t: now.toFixed(1), c: good > 0 ? up : good < 0 ? dn : ink, fill: 1 });
                    if (s != null) tg.push({ o: 1, y: Y(s), t: 'stop', c: dn });
                    if (s !== q.entry) tg.push({ o: 2, y: y0, t: sell ? 'sold' : 'bought', c: ink2 });
                }
            }
            tags(g, H, tg);
        });
        const [g, , H] = pane(el('prmc')), L = x.play.limits, t0 = x.play.from_ms, ser = [];
        for (const t of new Set([t0, ...x.play.legs.flatMap((l) => [...l.px.map((p) => p[0]), ...l.parts.map((p) => p[0])])].sort((p, q) => p - q))) ser.push([t, this.total(t).t]);
        const vals = ser.map((s) => s[1]), lo = Math.min(-(L.loss || 0), ...vals, 0), hi = Math.max(L.profit || 0, ...vals, 0), pad = Math.max((hi - lo) * 0.06, 20), Y = (v) => 3 + (hi + pad - v) / (hi - lo + 2 * pad) * (H - 6), tg = [];
        const flat = (v, c, dash, from = 0) => line(g, [[from, Y(v)], [paneW, Y(v)]], c, 1.25, dash);
        flat(0, ink3, []);
        if (L.profit) { flat(L.profit, up, [5, 3]); tg.push({ o: 1, y: Y(L.profit), t: inr(L.profit).replace('₹', ''), c: up }); }
        if (L.loss) { flat(-L.loss, dn, [5, 3]); tg.push({ o: 1, y: Y(-L.loss), t: inr(-L.loss).replace('₹', ''), c: dn }); }
        const on = L.lock && ser.find((s) => s[1] >= L.lock.at);
        if (on && ms >= on[0]) { flat(L.lock.keep, up, [2, 3], at(on[0])); tg.push({ o: 0, y: Y(L.lock.keep), t: `keep ${Math.round(L.lock.keep).toLocaleString('en-IN')}`, c: up }); } else tg.push({ o: 2, y: Y(0), t: '0', c: ink2 });
        const pts = path(ser, ms, Y);
        if (pts.length) { fill(g, H, pts, Y(0), dn, up); line(g, pts, ink, 2); dot(g, ...pts[pts.length - 1]); }
        tags(g, H, tg);
    },

    wire(page) {
        sheet.wire();
        const calm = () => el('chartwrap').dispatchEvent(new Event('keydown')); // story.js stops bringing its first step back once the trader acts
        const on = (id, f) => { el(id).onclick = () => { calm(); f(); }; };
        on('pb-play', () => this.play());
        on('pb-next', () => this.candle(1));
        on('pb-back', () => this.candle(-1));
        on('pb-step', () => this.step(-1));
        on('pb-speed', () => { const v = this.x.speed = { 1: 2, 2: 4, 4: 0.5, 0.5: 1 }[this.x.speed]; el('pb-speed').firstElementChild.textContent = (v === 0.5 ? '½' : v) + '×'; });
        on('pb-all', () => { this.x.whole = !this.x.whole; el('pb-all').setAttribute('aria-pressed', String(this.x.whole)); this.zoom(); });
        el('play-rows').onclick = (e) => { const b = e.target.closest('[data-pick]'); if (!b) return; this.x.row = this.x.row === b.dataset.pick ? null : b.dataset.pick; this.paint(); this.x.host.render(); };
        el('play-steps').onclick = (e) => { const b = e.target.closest('button'); if (!b) return; calm(); this.stop(); { const s = this.x.steps[+b.dataset.k]; this.go(s.i, false, s); } sheet.half(); };
        el('play-days').onclick = (e) => { const b = e.target.closest('button'); if (!b) return; calm(); this.stop(); this.go(+b.dataset.i); sheet.half(); };
        const tr = el('play-track');
        let held = false;
        const to = (e) => {
            const r = tr.getBoundingClientRect(), b = [...tr.querySelectorAll('b')].map((q) => [Math.abs(q.getBoundingClientRect().left + q.offsetWidth / 2 - e.clientX), +q.dataset.i]).sort((p, q) => p[0] - q[0])[0];
            calm(); this.stop();
            this.go(b && b[0] < 11 ? b[1] : Math.round(this.x.a + Math.max(0, Math.min(1, (e.clientX - r.left) / (r.width - 4))) * (this.x.z - this.x.a)));
        };
        tr.onpointerdown = (e) => { held = true; tr.setPointerCapture(e.pointerId); to(e); };
        tr.onpointermove = (e) => held && to(e);
        tr.onpointerup = tr.onpointercancel = () => { held = false; };
        document.addEventListener('keydown', (e) => {
            if (!this.x || e.target.closest('input, textarea, select, summary') || (e.key === ' ' && e.target.closest('button, a'))) return;
            const f = { ArrowRight: () => this.candle(1), ArrowLeft: () => this.candle(-1), ' ': () => this.play() }[e.key];
            if (f) { e.preventDefault(); calm(); f(); }
        });
        new ResizeObserver(() => { if (this.x) { this.track(); this.x.host.render(); this.zoom(); this.paint(); } }).observe(page);
    },
};
