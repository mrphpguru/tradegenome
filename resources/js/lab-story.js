// The public trade page (doc 111, owner 11 Dec 2026: "replay must be like sentinel … I am enjoying story in sentinel,
// that must be on there for public to play with"). Sentinel's own Story view draws the trade: story.js, palette.js,
// chartnav.js and sessions.js are loaded as they are from bots/tradegenome_sentinel/viewer/static (one renderer, SC-1
// R1), with the Story styles from story.css. This file is only their host: the chart, the clock, Play and the
// candles, all from the published replay file (1M bars + the engine's story). It never works anything out about
// the market.
import { CandlestickSeries, createChart, createSeriesMarkers } from 'lightweight-charts';
import paletteSrc from '../../bots/tradegenome_sentinel/viewer/static/palette.js?raw';
import chartnavSrc from '../../bots/tradegenome_sentinel/viewer/static/chartnav.js?raw';
import sessionsSrc from '../../bots/tradegenome_sentinel/viewer/static/sessions.js?raw';
import storySrc from '../../bots/tradegenome_sentinel/viewer/static/story.js?raw';
import '../../bots/tradegenome_sentinel/viewer/static/story.css';
import catalog from '../../config/sessions.json';
import tokens from '../../design/tokens.json';
import { player } from './story-player.js';

const IST = 19800; // display shift only, as on the Sentinel chart
const TFS = [['1M', 60], ['3M', 180], ['5M', 300], ['15M', 900], ['30M', 1800], ['1H', 3600], ['4H', 14400], ['1D', 86400]];
const SPEED = { 1: 800, 4: 350, 16: 120 }; // ms a story candle, as Sentinel's Play
const LEAD = 2 * 3600; // seconds of candles the publisher puts before a story (publiclab LEAD_MS)
const el = (id) => document.getElementById(id);
const sec = (tf) => (TFS.find(([n]) => n === tf) || TFS[3])[1];

// Sentinel's colour names (--ink, --up …) are the same DS-1 tokens as the site's --tg-*: one name list, design/tokens.json
for (const name of Object.keys(tokens.color.dark)) document.documentElement.style.setProperty(`--${name}`, `var(--tg-${name})`);

const S = { tf: '15M', asOf: 0, mode: 'replay', view: 'replay', drawn: [], lines: [], hoverBoxes: [], timer: null, day: null };
let chart = null, candles = null, markers = null, m1 = [], wrap = null;

Object.assign(window, {
    S, IST, TFS, SESSION_CATALOG: catalog, $: el,
    TV: { view: (v) => v },
    enterLive() {},
    render,
    selectTfFromPanel: selectTf,
    loadDay,
});
for (const src of [paletteSrc, chartnavSrc, sessionsSrc, storySrc]) {
    const s = document.createElement('script');
    s.textContent = src;
    document.head.appendChild(s);
}
// story.js and friends declare top-level consts (global, not window properties): read them from the global scope
const Story = Function('return Story')();
const Sessions = Function('return Sessions')();
const PAL = window.PAL;

// the candles of a timeframe up to the clock, built from the 1M bars (the last one may still be forming, as on Sentinel)
// where the market's candles start, seconds after 00:00 UTC (NSE 09:15 IST; the story's grid_ms / day_ms)
const from = { grid: 0, day: 0 };

function bars(tf, upTo = Infinity) {
    const s = sec(tf), at = tf === '1D' ? from.day : from.grid, out = [];
    for (const b of m1) {
        if (b.ct > upTo) break;
        const t = Math.floor((b.t - at) / s) * s + at, last = out[out.length - 1];
        if (last && last.t === t) { last.h = Math.max(last.h, b.h); last.l = Math.min(last.l, b.l); last.c = b.c; last.ct = b.ct; }
        else out.push({ t, ct: b.ct, o: b.o, h: b.h, l: b.l, c: b.c });
    }
    return out;
}

function render() {
    if (!S.day || !chart) return;
    const shown = bars(S.tf, S.asOf);
    candles.setData(shown.map(bar));
    S.drawn = shown.map((b) => ({ t: b.t }));
    storyMarks(shown);
    card.sync();
    document.querySelectorAll('[data-tf]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.tf === S.tf)));
    const tfs = el('lab-tfs'), on = tfs && tfs.querySelector('[aria-pressed=true]');
    if (on) { const a = tfs.getBoundingClientRect(), b = on.getBoundingClientRect(); if (b.left < a.left || b.right > a.right) tfs.scrollLeft += b.left - a.left; }
    requestAnimationFrame(draw);
}

const bar = (b) => ({ time: b.t + IST, open: b.o, high: b.h, low: b.l, close: b.c });

// the story's lines and numbered marks for the candles shown (Sentinel's own Story code)
function storyMarks(shown) {
    for (const l of S.lines) candles.removePriceLine(l);
    S.lines = [];
    Story.lines();
    const barAt = (at) => shown.find((b) => b.t <= at - 1 && at - 1 < b.t + sec(S.tf));
    markers.setMarkers(Story.marks(barAt).sort((a, b) => a.time - b.time).map(({ time, position, color, shape, text }) => ({ time, position, color, shape, text })));
}

// one step of Play (owner 11 Dec 2026: "chart playing is not smooth"): only the forming candle changes, a new candle is
// appended; the story's lines and marks are redrawn only when a candle is added, never the whole series
function tick() {
    const shown = bars(S.tf, S.asOf), n = S.drawn.length;
    if (shown.length < n || (n && shown[n - 1] && shown[n - 1].t !== S.drawn[n - 1].t)) { render(); return; }
    for (let i = Math.max(0, n - 1); i < shown.length; i++) candles.update(bar(shown[i]));
    if (shown.length !== n) {
        S.drawn = shown.map((b) => ({ t: b.t }));
        storyMarks(shown);
        follow();
        card.sync();
    }
    requestAnimationFrame(draw);
}

function draw() {
    const cv = el('storyfg'), box = el('chart');
    if (!cv || !chart) return;
    const W = box.clientWidth, H = box.clientHeight, r = window.devicePixelRatio || 1;
    if (cv.width !== Math.round(W * r) || cv.height !== Math.round(H * r)) { cv.width = Math.round(W * r); cv.height = Math.round(H * r); cv.style.width = W + 'px'; cv.style.height = H + 'px'; }
    const ctx = cv.getContext('2d');
    ctx.setTransform(r, 0, 0, r, 0, 0); ctx.clearRect(0, 0, W, H);
    S.hoverBoxes = [];
    if (!S.drawn.length) return;
    const ts = chart.timeScale(), paneW = ts.width(), paneH = H - ts.height();
    const X = (t) => Sessions.timeToX(t, S.drawn, sec(S.tf), (i) => ts.logicalToCoordinate(i));
    ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip();
    Story.draw(ctx, X, paneW, paneH);
    ctx.restore();
    player.draw(X, paneW);
}

function selectTf(tf) {
    S.tf = TFS.some(([n]) => n === tf) ? tf : '15M';
    render();
    player.zoom();
}

// Sentinel opens a day for Replay; here the whole published window is the day: the clock moves to `at` (or its end)
async function loadDay(_d, at = null, _needSession = false, wanted = null) {
    if (wanted && !wanted()) return false;
    // never open on an empty chart, and never past the story's start: the published replay carries LEAD (2 h) of
    // candles before the story, so the clock starts there at the earliest (24 candles pushed a short story to its end,
    // and Play had nothing left to play: owner 11 Dec 2026 "playing is not smooth")
    S.asOf = Math.min(m1[m1.length - 1].ct, Math.max(at ?? m1[m1.length - 1].ct, m1[0].t + LEAD));
    render();
    return true;
}

function stop() {
    if (S.timer) cancelAnimationFrame(S.timer);
    S.timer = null;
    el('play').innerHTML = '▶ Play';
    render();
}

// Play in a story, as on Sentinel: one story candle a tick from the first step to the last; the chart follows the clock
function play() {
    if (S.timer) { stop(); return; }
    const r = Story.range();
    if (!r) return;
    if (S.asOf * 1000 < r.from - r.tf_ms * 10 || S.asOf * 1000 >= r.to) { Story.replay(); return; }
    el('play').innerHTML = '❚❚ Pause';
    priceFollows();
    card.hideEnd();
    // the clock runs on animation frames: one story candle every SPEED ms, moved a whole minute at a time, so the
    // forming candle grows smoothly instead of jumping a candle a tick
    let last = performance.now(), carry = 0;
    const step = (now) => {
        if (!S.timer) return;
        const perMs = (r.tf_ms / 1000) / (SPEED[el('speed').value] || 350);  // market seconds per real millisecond
        carry += (now - last) * perMs;
        last = now;
        const minutes = Math.floor(carry / 60);
        if (minutes > 0) {
            carry -= minutes * 60;
            const t = Math.min(S.asOf + minutes * 60, r.to / 1000);
            if (game.pending && t * 1000 >= game.pause) { S.asOf = Math.max(S.asOf, game.pause / 1000 - 61); stop(); game.ask(); return; }
            S.asOf = t;
            tick();
            if (S.asOf * 1000 >= r.to) { stop(); Story.ended(); if (card.data) card.ended(); return; }
        }
        S.timer = requestAnimationFrame(step);
    };
    S.timer = requestAnimationFrame(step);
}

// a finger on the price axis (phone) turns its auto range off: Play and a new example give it back, or the candles can
// run off the chart (owner 16 Dec 2026, builder: "it runs candles but where I don't know")
function priceFollows() {
    if (chart) chart.priceScale('right').applyOptions({ autoScale: true });
}

function follow() {
    const ts = chart.timeScale(), v = ts.getVisibleLogicalRange(), n = S.drawn.length;
    if (v && n - 1 > v.to - 3) ts.setVisibleLogicalRange({ from: v.from + (n - 1 - (v.to - 3)), to: n + 2 });
}

// The trade card (owner 12 Dec 2026: "when story end people want to see the complete details of trade"): the whole
// trade in one sheet once the replay has passed the exit. Past facts only, points and R, no money and no advice. It
// reads replay.summary (contract v4, written by the publisher); before v4 it falls back to the trade row and the story.
const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const card = {
    data: null, info: null, crowd: null, choice: null,
    when(ms) { return ms ? new Date(ms + IST * 1000).toISOString().slice(0, 16).replace('T', ' ') + ' IST' : '—'; },
    held(ms) { if (!ms || ms < 0) return '—'; const m = Math.round(ms / 60000), d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60);
        return [d ? d + ' d' : '', h ? h + ' h' : '', (m % 60) + ' min'].filter(Boolean).join(' '); },
    r(v) { return v == null ? '—' : (v > 0 ? '+' : v < 0 ? '−' : '') + Math.abs(+v).toFixed(2) + ' R'; },
    pts(v) { return v == null ? null : (v > 0 ? '+' : v < 0 ? '−' : '') + Math.abs(+v).toFixed(2) + ' pts'; },
    // one shape whatever the publisher wrote (nested {ms, price} or flat entry_ms / entry)
    summary() {
        const s = this.data.summary || {}, t = this.info.trade, st = this.data.story || {};
        const pick = (o, k) => (o && typeof o === 'object' ? o[k] : undefined);
        const fact = (re) => { const f = (st.facts || []).find((x) => re.test(x.name)); return f ? f.value : null; };
        const exitLvl = (st.levels || []).find((l) => l.kind === 'exit'), slLvl = (st.levels || []).find((l) => l.kind === 'sl'), tgLvl = (st.levels || []).find((l) => l.kind === 'target');
        const reason = (pick(s.exit, 'reason') ?? s.exit_reason ?? null) === 'other' ? null : (pick(s.exit, 'reason') ?? s.exit_reason ?? null);
        return {
            side: s.side ?? t.side, result: s.result ?? t.result, r: s.r ?? t.r, net_pts: s.net_pts ?? null, fees_pts: s.fees_pts ?? null,
            entry_ms: pick(s.entry, 'ms') ?? s.entry_ms ?? t.entry_ms, entry: pick(s.entry, 'price') ?? (typeof s.entry === 'string' ? s.entry : null) ?? t.entry,
            stop: pick(s.stop, 'price') ?? (typeof s.stop === 'string' ? s.stop : null) ?? t.stop, stop_words: pick(s.stop, 'words') ?? (slLvl && slLvl.tip) ?? null,
            target: pick(s.target, 'price') ?? (typeof s.target === 'string' ? s.target : null) ?? t.target, target_words: pick(s.target, 'words') ?? (tgLvl && tgLvl.tip) ?? null,
            exit_ms: pick(s.exit, 'ms') ?? s.exit_ms ?? t.exit_ms, exit: pick(s.exit, 'price') ?? (typeof s.exit === 'string' ? s.exit : null) ?? t.exit,
            exit_words: pick(s.exit, 'words') ?? (exitLvl && exitLvl.tip) ?? null,
            reason: reason ? { stop: 'Stop loss hit', target: 'Target reached', time: 'Time exit', trail: 'Trailing stop hit' }[reason] || reason : null,
            held_ms: s.held_ms ?? ((t.exit_ms && t.entry_ms) ? t.exit_ms - t.entry_ms : null),
            best_r: s.best_r ?? s.mfe_r ?? null, worst_r: s.worst_r ?? s.mae_r ?? null, best_fact: fact(/furthest in favour/i),
            session: s.session ?? null, weekday: s.weekday ?? null, bias: s.bias ? ({ with: 'with the trade', against: 'against the trade', mixed: 'mixed' }[s.bias] || s.bias) : null,
            rank: s.rank ?? this.info.rank, strat: s.strategy ?? this.info.stats, what_if: s.what_if_1 ?? t.what_if_1 ?? null,
        };
    },
    ready() { return !this.info?.session && !!this.data && !game.pending && S.asOf * 1000 >= (this.summary().exit_ms || Infinity); },
    sync() { const b = el('lab-details'); if (b) b.disabled = !this.ready(); },
    html() {
        const x = this.summary(), st = this.data.story || {}, row = (k, v, sub, prose) => v == null || v === '' ? '' : `<div class="lab-kv"><span>${esc(k)}</span><b${prose ? ' class="prose"' : ''}>${esc(v)}</b>${sub ? `<small>${esc(sub)}</small>` : ''}</div>`;
        const tone = x.result === 'win' ? 'yes' : x.result === 'loss' ? 'no' : 'only', word = { win: 'WIN', loss: 'LOSS', flat: 'FLAT' }[x.result] || esc(x.result);
        const checks = (st.checks || []).map((c) => `<li class="${c.ok ? 'ok' : 'no'}">${c.ok ? '✓' : '✗'} ${esc(c.text)}</li>`).join('');
        const steps = (st.steps || []).filter((z) => z.n).map((z) => `<li><b class="mono">${esc(z.when || this.when(z.at || z.ms).slice(11))}</b> ${esc(z.step)}</li>`).join('');
        const best = x.best_r != null ? this.r(x.best_r) : x.best_fact;
        const avg = x.strat && x.strat.avg_r != null ? this.r(x.strat.avg_r) : null;
        const cmp = [x.rank ? `${ordinal(x.rank.n)} best of ${x.rank.of} trades in the test` : null, avg ? `average trade ${avg}` : null,
            x.strat && x.strat.win_pct != null ? `${(+x.strat.win_pct).toFixed(0)} % of trades won` : null].filter(Boolean);
        const said = this.choice ? `<p class="m2">You chose to ${this.choice === 'take' ? 'take it' : 'skip it'}${this.crowd && this.crowd.total ? ` · players who took it: ${this.crowd.take_pct} % (n = ${this.crowd.total})` : ''}.</p>` : '';
        const i = this.info;
        return `<div class="lab-card-head"><span class="lab-badge ${tone}">${word}</span><b class="mono">${esc(this.r(x.r))}</b>${this.pts(x.net_pts) ? `<span class="m3">${esc(this.pts(x.net_pts))} after fees</span>` : '<span class="m3">fees included</span>'}</div>
<p class="m2">${esc(i.title)} · ${x.side === 'long' ? '▲ long' : '▼ short'} · held ${esc(this.held(x.held_ms))}</p>${said}
<h3>The trade</h3><div class="lab-kvs">${row('Entry', x.entry, this.when(x.entry_ms))}${row('Stop loss', x.stop, x.stop_words)}${row('Target', x.target ?? 'none', x.target ? x.target_words : 'no fixed target')}
${row('Exit', x.exit, [this.when(x.exit_ms), x.reason].filter(Boolean).join(' · '))}${x.exit_words && !x.reason ? row('Why it ended', x.exit_words, null, true) : ''}${row('Fees', this.pts(x.fees_pts))}</div>
<h3>How it moved</h3><div class="lab-kvs">${row('Furthest in favour', best)}${row('Furthest against', x.worst_r != null ? this.r(x.worst_r) : null)}${row('Result', this.r(x.r))}</div>
${x.what_if ? `<h3>With ₹1 lakh, 1 % risk a trade</h3><div class="lab-kvs">${row('Balance before', rupees(x.what_if.before))}${row('This trade', rupees(x.what_if.change ?? x.what_if.pnl, true))}${row('Balance after', rupees(x.what_if.after))}</div><p class="m3">Past test, not a forecast. Hypothetical: no real money was traded.</p>` : ''}
${x.session || x.weekday || x.bias ? `<h3>The market then</h3><div class="lab-kvs">${row('Session', x.session)}${row('Day', x.weekday)}${row('Trend label', x.bias)}</div>` : ''}
${cmp.length ? `<h3>Compared with the whole test</h3><p class="m2">This trade ${esc(this.r(x.r))} · ${cmp.map(esc).join(' · ')}.</p>` : ''}
${steps ? `<h3>The rule's steps</h3><ol class="lab-steps">${steps}</ol>` : ''}${checks ? `<h3>What the rule saw</h3><ul class="lab-checks">${checks}</ul>` : ''}
<div class="lab-row lab-gap"><button type="button" class="lab-btn" data-card-replay>↻ Replay</button>${i.next ? `<a class="lab-btn pri" href="${esc(i.next)}">Next trade ›</a>` : ''}${i.prev ? `<a class="lab-btn" href="${esc(i.prev)}">‹ Previous</a>` : ''}
${i.challenge ? `<a class="lab-btn" href="${esc(i.challenge)}">🕹 Would you take it?</a>` : ''}<button type="button" class="lab-btn" data-open="talk">💬 Comments</button><button type="button" class="lab-btn" data-card-share>↗ Share</button><a class="lab-btn q" href="${esc(i.back)}">← All trades</a></div>
<p class="m3">${esc(i.tag)} · a past test of the rules as written, not advice.</p>`;
    },
    // the story has ended: the result shows on the chart for a moment's look at the last candle; the card opens on a tap
    ended() {
        // a replayed session (doc 111 §10.20): no trade card, the session's own sentence on the chart instead
        if (this.info.session) {
            el('lab-end-text').innerHTML = `<b>${esc(this.info.session.title)}</b><span>${esc(this.info.session.words)}</span>`;
            const strip = el('lab-end');
            strip.hidden = false; strip.classList.remove('in'); requestAnimationFrame(() => strip.classList.add('in'));
            return;
        }
        if (!this.ready()) return;
        const x = this.summary(), word = { win: 'WIN', loss: 'LOSS', flat: 'FLAT' }[x.result] || x.result;
        el('lab-end-text').innerHTML = `<b class="${x.result === 'win' ? 'up' : x.result === 'loss' ? 'dn' : ''}">${esc(word)} ${esc(this.r(x.r))}</b>` +
            `<span>${x.reason ? esc(x.reason) + ' · ' : ''}held ${esc(this.held(x.held_ms))}</span>`;
        const said = game.verdict();
        if (said) el('lab-said').textContent = said;
        if (game.result && el('lab-again')) el('lab-again').hidden = false;
        const strip = el('lab-end');
        strip.hidden = false;
        strip.classList.remove('in');
        requestAnimationFrame(() => strip.classList.add('in'));
        this.sync();
        // owner 12 Dec 2026: "at the end make details highlighted and point to it"
        el('lab-details').classList.add('lit');
        el('lab-point').hidden = false;
        // the pointer covers the chart's top-right label on a phone: it goes after a few seconds, the lit button stays
        clearTimeout(this.pointT); this.pointT = setTimeout(() => { el('lab-point').hidden = true; }, 5000);
    },
    hideEnd() {
        const s = el('lab-end'); if (s) s.hidden = true;
        el('lab-details')?.classList.remove('lit');
        const p = el('lab-point'); if (p) p.hidden = true;
    },
    open() {
        if (!this.ready()) return;
        el('lab-card').innerHTML = this.html();
        document.querySelectorAll('dialog[open]').forEach((d) => d.close());
        el('tradecard').showModal();
    },
};
const rupees = (v, sign) => v == null ? null : (sign ? (v > 0 ? '+' : v < 0 ? '−' : '') : (v < 0 ? '−' : '')) + '₹' + Math.abs(Math.round(v)).toLocaleString('en-IN');
const ordinal = (n) => n + (n % 100 >= 11 && n % 100 <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th');

// "Would you take it?" (doc 111 §3.1): the story plays to the setup, stops before the entry and asks; the story list
// and the result stay hidden until the answer
const game = {
    pending: false, pause: null,
    ask() {
        el('lab-ask').hidden = false;
        el('lab-ask').scrollIntoView({ block: 'nearest' });
    },
    result: null,
    // after the story: the call, the trade with the visitor's own stop, and the running score (doc 111 §10.12)
    verdict() {
        const x = this.result;
        if (!x || x.right == null) return '';
        const R = (v) => `${v > 0 ? '+' : v < 0 ? '−' : ''}${Math.abs(v).toFixed(2)} R`;
        const how = { stop: 'your stop was hit', rule_exit: "same exit as the rule", target: "it reached the rule's target", end: 'still open at the end of the chart' };
        const parts = [x.right ? '✅ Good call.' : '❌ Not this time.'];
        if (card.choice === 'take' && x.you) parts.push(`With your stop (${x.stop === 1 ? 'as written' : x.stop + ' ×'}): ${R(x.you.r)}${x.you.how === 'rule_exit' ? '' : ' before fees'}, ${how[x.you.how] || ''}. The rule's trade: ${R(x.rule_r)}.`);
        else if (card.choice === 'skip') parts.push(`The rule's trade: ${R(x.rule_r)}.`);
        if (card.choice === 'take' && x.you && x.stop !== 1) parts.push('(R = the rule\'s risk on this trade.)');
        if (x.again) parts.push('Played again: your first answer on this trade is the one in the score.');
        const s = x.score;
        if (s && s.calls) parts.push(`Your score: ${s.right} of ${s.calls} calls right · ${R(s.taken_r)} from the ${s.taken} ${s.taken === 1 ? 'trade' : 'trades'} you took.`);
        return parts.join(' ');
    },
    async answer(choice) {
        this.pending = false;
        el('lab-ask').querySelectorAll('button').forEach((b) => { b.disabled = true; b.setAttribute('aria-pressed', String(b.dataset.choice === choice)); });
        let crowd = null;
        try {
            const root = document.querySelector('[data-lab-trade]').closest('[wire\\:id]');
            const stop = Number(document.querySelector('input[name="own-stop"]:checked')?.value || 1);
            crowd = await window.Livewire.find(root.getAttribute('wire:id')).answer(choice, stop);
        } catch (_) { /* shown without the crowd */ }
        el('lab-said').textContent = `You chose to ${choice === 'take' ? 'take it' : 'skip it'}.` +
            (crowd && crowd.total ? ` Players who took it: ${crowd.take_pct} % (n = ${crowd.total}).` : '') + ' Now see what happened.';
        this.result = crowd;
        card.choice = choice; card.crowd = crowd; card.sync();
        document.querySelector('[data-lab-trade]').dataset.mode = 'told';
        Story.panel();
        play();
    },
};

function theme() {
    if (!chart) return;
    chart.applyOptions({ layout: { attributionLogo: false, background: { color: PAL.k('s1') }, textColor: PAL.k('ink-2'), fontFamily: getComputedStyle(document.body).fontFamily },
        grid: { vertLines: { color: PAL.k('rule') }, horzLines: { color: PAL.k('rule') } },
        rightPriceScale: { borderColor: PAL.k('rule-2') }, timeScale: { borderColor: PAL.k('rule-2'), timeVisible: true, secondsVisible: false } });
    candles.applyOptions({ upColor: PAL.k('up'), downColor: PAL.k('dn'), wickUpColor: PAL.k('up'), wickDownColor: PAL.k('dn'), borderVisible: false });
    render();
}

function tips(e) {
    const tip = el('lab-tip'), r = el('chart').getBoundingClientRect(), x = e.clientX - r.left, y = e.clientY - r.top;
    const b = [...S.hoverBoxes].reverse().find((h) => x >= h.x && x <= h.x + h.w && y >= h.y - 2 && y <= h.y + h.h + 2);
    tip.hidden = !b;
    if (b) { tip.textContent = b.tip; tip.style.left = Math.min(x + 12, r.width - 260) + 'px'; tip.style.top = (y + 14) + 'px'; }
}

// the replay's 1M bars become the day (every timeframe is built from them)
function setBars(rows) {
    m1 = rows.map(([ms, o, h, l, c]) => ({ t: ms / 1000, ct: ms / 1000 + 60, o: +o, h: +h, l: +l, c: +c }));
    S.day = { bars: Object.fromEntries(TFS.map(([n]) => [n, bars(n)])), source: 'replay' };
    S.asOf = m1[0].t;
}

function makeChart() {
    wrap = el('chartwrap');
    chart = createChart(el('chart'), { autoSize: true, crosshair: { mode: 0 } });
    candles = chart.addSeries(CandlestickSeries, { priceLineVisible: false, lastValueVisible: true });
    markers = createSeriesMarkers(candles, []);
    window.chart = chart; window.candles = candles;
    theme();
    chart.timeScale().subscribeVisibleLogicalRangeChange(() => requestAnimationFrame(draw));
    new ResizeObserver(() => requestAnimationFrame(draw)).observe(el('chart'));
    new MutationObserver(theme).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    wrap.addEventListener('mousemove', tips);
    wrap.addEventListener('mouseleave', () => { el('lab-tip').hidden = true; });
    if (el('play')) el('play').onclick = play;
    document.querySelectorAll('[data-tf]').forEach((b) => { b.onclick = () => selectTf(b.dataset.tf); });
    if (el('speed')) el('speed').onclick = () => {
        const b = el('speed'), next = { 1: '4', 4: '16', 16: '1' }[b.value];
        b.value = next; b.textContent = { 1: '0.5×', 4: '1×', 16: '3×' }[next];
        if (S.timer) { stop(); play(); }
    };
}

// the strategy's own timeframe first among the buttons, and the chart on it
function ownTf(tfMs, use = false) {
    const own = TFS.find(([, sec]) => sec * 1000 === tfMs);
    if (!own) return;
    const tfs = el('lab-tfs'), b = tfs && tfs.querySelector(`[data-tf="${own[0]}"]`);
    if (b) { tfs.prepend(b); b.title = "The strategy's own timeframe"; }
    if (use) S.tf = own[0];
}

// The strategy builder (SB-3 §4f, owner 16 Dec 2026: "visualise the strategy in the chart while building it"): the
// same host draws up to three examples of the rule on screen, sent by the page (Livewire event builder-preview); an
// example button shows another (builder-example), a step's "Show" frames that step (builder-step)
const builder = {
    examples: [], at: 0, run: 0, reason: '',
    async show(i) {
        const run = ++this.run, data = this.examples[i], cover = el('lab-cover');
        this.at = i;
        document.querySelectorAll('[data-example]').forEach((b) => b.setAttribute('aria-pressed', String(+b.dataset.example === i)));
        if (S.timer) stop();
        if (!data || !data.story || !(data.bars || []).length) {
            cover.hidden = false; cover.textContent = this.reason || 'No example to draw for this rule yet.';
            const now = el('play-now'); // the Story page's own card must not go on saying the story is being made
            if (now) now.textContent = cover.textContent;
            if (el('ps-text')) el('ps-text').textContent = cover.textContent;
            return;
        }
        from.grid = (data.story.grid_ms || 0) / 1000; from.day = (data.story.day_ms || 0) / 1000;
        setBars(data.bars);
        const page = document.querySelector('[data-story-player]');
        // a trade of one day is told on 5 minute candles (mockup 131); the buttons keep their order on that page
        const own = page && data.story.play && data.story.play.steps.every((s) => s.when.length === 5) ? '5M' : (TFS.find(([, s]) => s * 1000 === data.story.tf_ms) || ['15M'])[0];
        if (page) S.tf = own;
        else ownTf(data.story.tf_ms, true);
        priceFollows();
        // an option trade is played by its legs (story-player.js): its steps and levels are told there, once
        Story.setup({ public: true, quiet: !!page, load: async () => (page && data.story.play ? { ...data.story, steps: [], levels: [] } : data.story) });
        await Story.open(`builder-${run}`);
        if (run !== this.run) return;
        if (page) S.tf = own; // opening a story puts the chart on the rule's own candles
        S.asOf = m1[m1.length - 1].ct;
        render();
        Story.frame(true);
        cover.hidden = true;
        if (page) player.open(page, data.story, { S, chart, candles, Sessions, PAL, bars, render, tick, m1, sec, bucket: (t, tf) => Math.floor((t - (tf === '1D' ? from.day : from.grid)) / sec(tf)) });
    },
    step(i) {
        const b = document.querySelector(`#storypanel .ststep[data-i="${i}"]`);
        if (b) b.click();
    },
};

function bootBuilder() {
    if (chart && document.body.contains(el('chart'))) return;
    makeChart();
    if (builder.on) return;
    builder.on = true;
    window.addEventListener('builder-preview', (e) => { builder.examples = (e.detail && e.detail.examples) || []; builder.reason = (e.detail && e.detail.reason) || ''; builder.show(0); });
    window.addEventListener('builder-example', (e) => builder.show(+e.detail.i));
    window.addEventListener('builder-step', (e) => builder.step(+e.detail.i));
}

async function boot() {
    if (document.querySelector('[data-builder-chart]')) { bootBuilder(); return; }
    const page = document.querySelector('[data-lab-trade]');
    if (!page) return;
    const res = await fetch(page.dataset.replay, { headers: { Accept: 'application/json' } });
    const data = res.ok ? await res.json() : null;
    if (!data || !data.story || !(data.bars || []).length) { el('lab-cover').textContent = 'This replay is not available.'; return; }
    from.grid = (data.story.grid_ms || 0) / 1000; from.day = (data.story.day_ms || 0) / 1000;
    setBars(data.bars);
    makeChart();
    ownTf(data.tf_ms);
    document.querySelectorAll('[data-choice]').forEach((b) => { b.onclick = () => game.answer(b.dataset.choice); });

    card.data = data;
    card.info = JSON.parse(page.dataset.card || '{}');
    el('lab-details').onclick = () => { el('lab-point').hidden = true; el('lab-details').classList.remove('lit'); card.open(); };
    el('lab-end').onclick = () => { if (!card.info.session) el('lab-details').click(); };
    el('lab-card').addEventListener('click', (e) => {
        if (e.target.closest('[data-card-replay]')) { el('tradecard').close(); Story.replay(true); }
        const sh = e.target.closest('[data-card-share]');
        if (sh) {
            const u = location.href.split('?')[0];
            if (navigator.share) navigator.share({ title: document.title, url: u }).catch(() => {});
            else navigator.clipboard?.writeText(u).then(() => { sh.textContent = '✓ Link copied'; });
        }
    });
    Story.setup({ public: true, load: async () => data.story });
    if (page.dataset.mode === 'ask') {
        game.pending = true;
        game.pause = data.pause_ms || null;
        if (!game.pause) game.pending = false;
    }
    await Story.open('lab');
    await Story.replay(page.dataset.mode === 'ask');
    if (!S.drawn.length) { S.asOf = m1[m1.length - 1].ct; render(); Story.frame(true); }
    // ?at=<ms>: open at that moment with the story drawn up to it (a gallery picture links here; ?shot=1 is the picture)
    const at = +page.dataset.at;
    el('lab-cover').hidden = true;
    if (!at) { if (page.dataset.shot) document.body.dataset.shotReady = '1'; return; }
    // story.js frames the chart a moment after replay() (rAF + 120 ms): the moment is set after that
    await new Promise((r) => requestAnimationFrame(() => setTimeout(r, 300)));
    S.asOf = Math.min(m1[m1.length - 1].ct, Math.max(m1[0].t + 60, at / 1000));
    render(); card.sync();
    const n = S.drawn.length;
    chart.timeScale().setVisibleLogicalRange({ from: Math.max(0, n - 48), to: n + 6 });
    if (page.dataset.shot) requestAnimationFrame(() => requestAnimationFrame(() => { draw(); document.body.dataset.shotReady = '1'; }));
}

document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', boot) : boot();
document.addEventListener('livewire:navigated', () => { if (document.querySelector('[data-builder-chart]')) bootBuilder(); });
