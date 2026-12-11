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

const IST = 19800; // display shift only, as on the Sentinel chart
const TFS = [['1M', 60], ['3M', 180], ['5M', 300], ['15M', 900], ['1H', 3600], ['4H', 14400]];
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
function bars(tf, upTo = Infinity) {
    const s = sec(tf), out = [];
    for (const b of m1) {
        if (b.ct > upTo) break;
        const t = Math.floor(b.t / s) * s, last = out[out.length - 1];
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
    document.querySelectorAll('[data-tf]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.tf === S.tf)));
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
}

function selectTf(tf) {
    S.tf = TFS.some(([n]) => n === tf) ? tf : '15M';
    render();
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
            if (S.asOf * 1000 >= r.to) { stop(); Story.ended(); return; }
        }
        S.timer = requestAnimationFrame(step);
    };
    S.timer = requestAnimationFrame(step);
}

function follow() {
    const ts = chart.timeScale(), v = ts.getVisibleLogicalRange(), n = S.drawn.length;
    if (v && n - 1 > v.to - 3) ts.setVisibleLogicalRange({ from: v.from + (n - 1 - (v.to - 3)), to: n + 2 });
}

// "Would you take it?" (doc 111 §3.1): the story plays to the setup, stops before the entry and asks; the story list
// and the result stay hidden until the answer
const game = {
    pending: false, pause: null,
    ask() {
        el('lab-ask').hidden = false;
        el('lab-ask').scrollIntoView({ block: 'nearest' });
    },
    async answer(choice) {
        this.pending = false;
        el('lab-ask').querySelectorAll('button').forEach((b) => { b.disabled = true; b.setAttribute('aria-pressed', String(b.dataset.choice === choice)); });
        let crowd = null;
        try {
            const root = document.querySelector('[data-lab-trade]').closest('[wire\\:id]');
            crowd = await window.Livewire.find(root.getAttribute('wire:id')).answer(choice);
        } catch (_) { /* shown without the crowd */ }
        el('lab-said').textContent = `You chose to ${choice === 'take' ? 'take it' : 'skip it'}.` +
            (crowd && crowd.total ? ` Players who took it: ${crowd.take_pct} % (n = ${crowd.total}).` : '') + ' Now see what happened.';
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

async function boot() {
    const page = document.querySelector('[data-lab-trade]');
    if (!page) return;
    wrap = el('chartwrap');
    const res = await fetch(page.dataset.replay, { headers: { Accept: 'application/json' } });
    const data = res.ok ? await res.json() : null;
    if (!data || !data.story || !(data.bars || []).length) { el('lab-cover').textContent = 'This replay is not available.'; return; }
    m1 = data.bars.map(([ms, o, h, l, c]) => ({ t: ms / 1000, ct: ms / 1000 + 60, o: +o, h: +h, l: +l, c: +c }));
    S.day = { bars: Object.fromEntries(TFS.map(([n]) => [n, bars(n)])), source: 'replay' };
    S.asOf = m1[0].t;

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

    el('play').onclick = play;
    document.querySelectorAll('[data-tf]').forEach((b) => { b.onclick = () => selectTf(b.dataset.tf); });
    document.querySelectorAll('[data-choice]').forEach((b) => { b.onclick = () => game.answer(b.dataset.choice); });
    el('speed').onclick = () => {
        const b = el('speed'), next = { 1: '4', 4: '16', 16: '1' }[b.value];
        b.value = next; b.textContent = { 1: '0.5×', 4: '1×', 16: '3×' }[next];
        if (S.timer) { stop(); play(); }
    };

    Story.setup({ public: true, load: async () => data.story });
    if (page.dataset.mode === 'ask') {
        game.pending = true;
        game.pause = data.pause_ms || null;
        if (!game.pause) game.pending = false;
    }
    await Story.open('lab');
    await Story.replay(page.dataset.mode === 'ask');
    if (!S.drawn.length) { S.asOf = m1[m1.length - 1].ct; render(); Story.frame(true); }
    el('lab-cover').hidden = true;
}

document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', boot) : boot();
