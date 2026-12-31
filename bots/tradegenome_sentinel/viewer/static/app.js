// TradeGenome Sentinel replay viewer. Everything drawn is filtered to the replay time `asOf` (epoch seconds, UTC).
const IST = 19800; // display shift only
const LIVE_TIMEOUT_MS = 20000; // a request stuck on a dropped phone connection must not freeze the chart while it says LIVE
const NATIVE = [["1M", 60], ["3M", 180], ["5M", 300], ["15M", 900], ["1H", 3600], ["4H", 14400]];  // built by the server
const TFS = [...NATIVE];
const tfSeconds = (label) => { const m = /^(\d+)([MHD])$/.exec(label); return m ? +m[1] * { M: 60, H: 3600, D: 86400 }[m[2]] : 0; };
const tfLabel = (sec) => (sec % 86400 === 0 ? `${sec / 86400}D` : sec % 3600 === 0 ? `${sec / 3600}H` : `${sec / 60}M`);
function addTf(label) {
  const sec = tfSeconds(label);
  if (!sec || sec > 86400 || TFS.some(([n]) => n === label)) return;
  TFS.push([label, sec]); TFS.sort((a, b) => a[1] - b[1]);
}
const DEFAULT_DERIVED = ["30M"];
const S = { meta: null, day: null, tf: "15M", asOf: 0, lines: [], timer: null, sel: null,
  mode: "replay", liveTimer: null, pick: null, liveFit: false, loc: null };

const $ = (id) => document.getElementById(id);
// A viewer started before nearby.js existed does not serve it: the facts table then says so instead of breaking the page.
const NB = typeof Nearby !== "undefined";
const MT = typeof MTF !== "undefined";  // likewise mtf.js for the multi-timeframe regime panel
const ZO = typeof Z01 !== "undefined";  // likewise zones01.js for the zone-0.1 overlay
const CN = typeof ChartNav !== "undefined";  // likewise chartnav.js for the − / + / ⟳ / ≫ chart controls
const BI = typeof Bias !== "undefined";  // likewise bias.js for the bias panel
const LQ = typeof Liq !== "undefined";  // likewise liquidity.js for the Liquidity taken panel
const DR = typeof Draw !== "undefined";  // likewise drawings.js for the drawing tools
const TL = typeof TrendLines !== "undefined";  // likewise trendlines.js
const LV = typeof ChartLevels !== "undefined";  // likewise chartlevels.js
const IN = typeof Ind !== "undefined";  // likewise indicators.js for the chart type and indicators
const TVOK = typeof TV !== "undefined";  // likewise tradeview.js for the Trading / Analysis views (doc 32)
const JNOK = typeof JN !== "undefined";  // likewise journal.js for the trader's journal trades (doc 33)
const COOK = typeof COACH !== "undefined";  // likewise coach.js for the decision coach card (doc 82)
// Every page opens in Analysis view (owner 2026-10-27); ?view=trading opens Trading. The switch lasts for the page.
S.view = TVOK ? TV.view(new URLSearchParams(location.search).get("view")) : "analysis";
S.tick = { st: null, on: false, connected: false, seq: 0, busy: false, timer: null, poll: null, dirty: false, lastInfo: 0, wasLive: false };
// Phone layout (index.html max-width 760px): level labels show the price only, and only the levels nearest price
const PHONE = () => matchMedia("(max-width: 760px)").matches;
const PHONE_LABELS = 2;  // per side of price (owner 18 Dec 2026: 3 a side crowded the price axis on a phone)
// Price decimals of the market shown (instrument profile via /api/meta; gold 2). Set once at start-up, before any render.
let DP = 2;
const fmt = (sec) => new Date((sec + IST) * 1000).toISOString().slice(0, 16).replace("T", " ") + " IST";
const ts = (iso) => Math.floor(Date.parse(iso) / 1000);

// Theme (doc 83): the page follows the app's dark / light choice. TH.c(colour) gives a neutral colour drawn straight
// on the chart (a label, a border, a handle) its light-theme twin; colours with a hue (green, red, violet, amber) read
// on both and pass through unchanged.
const TH = {
  light() { return document.documentElement.dataset.theme === "light"; },
  c(col) {
    if (!TH.light() || typeof col !== "string") return col;
    let m = /^#([0-9a-f]{6})$/i.exec(col), a = null, rgb;
    if (m) rgb = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16));
    else if ((m = /^rgba?\(([^)]+)\)$/i.exec(col))) { const v = m[1].split(",").map(Number); rgb = v.slice(0, 3); a = v.length > 3 ? v[3] : null; }
    else return col;
    const [r, g, b] = rgb.map((v) => v / 255), mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2;
    if (mx - mn > 0.2) return col;  // a real hue (green, red, violet, amber) reads on both; only near-greys flip
    const k = 1 - l, out = rgb.map((v) => Math.round(Math.min(255, Math.max(0, (v / 255 - l + k) * 255))));
    return a == null ? `#${out.map((v) => v.toString(16).padStart(2, "0")).join("")}` : `rgba(${out.join(",")},${a})`;
  },
  chart() {  // the chart library's own colours, from the tokens of the theme in use (palette.js)
    return { layout: { textColor: PAL.k("ink-2") }, grid: { vertLines: { color: PAL.k("grid") }, horzLines: { color: PAL.k("grid") } },
      timeScale: { borderColor: PAL.k("rule") }, rightPriceScale: { borderColor: PAL.k("rule") } };
  },
};
const chart = LightweightCharts.createChart($("chart"), {
  layout: { background: { type: "solid", color: "transparent" }, textColor: PAL.k("ink-2"), fontFamily: "Geist Mono, ui-monospace, Consolas, monospace" },  // #chartwrap paints the panel colour under the session layer
  grid: { vertLines: { color: PAL.k("grid") }, horzLines: { color: PAL.k("grid") } },
  timeScale: { timeVisible: true, secondsVisible: false, borderColor: PAL.k("rule") },
  rightPriceScale: { borderColor: PAL.k("rule") },
  crosshair: { mode: 0 },
  localization: { dateFormat: "dd-MM-yyyy" },
});
chart.applyOptions(TH.chart());
// the theme switch (the rail's sun / moon, any page of the app on this device): recolour without a reload
window.addEventListener("tg-theme", () => {
  chart.applyOptions(TH.chart());
  candles.applyOptions({ upColor: PAL.k("up"), downColor: PAL.k("dn"), wickUpColor: PAL.k("up"), wickDownColor: PAL.k("dn") });
  lineSeries.applyOptions({ color: PAL.k("accent") });
  if (S.day) render();
});
const candles = chart.addCandlestickSeries({
  upColor: PAL.k("up"), downColor: PAL.k("dn"), borderVisible: false, wickUpColor: PAL.k("up"), wickDownColor: PAL.k("dn"),
});
// Volume as CoinDCX reports it (summed from 1M; a candle with any unknown minute volume has none), in its own strip
// under the candles and above the session labels. Display only.
const volume = chart.addHistogramSeries({ priceScaleId: "vol", priceFormat: { type: "volume" }, lastValueVisible: false,
  priceLineVisible: false });
// Line chart type: closes as a line, the candles kept (transparent) so markers and price lines stay on their series.
const lineSeries = chart.addLineSeries({ color: PAL.k("accent"), lineWidth: 2, priceLineVisible: false, lastValueVisible: true, visible: false });
const indSeries = [];  // one line series per indicator slot (indicators.js), reused across renders
// RSI(14) on 1H closes with the 52 / 32 lines (RSI 52/32 on NIFTY, owner 7 Dec 2026): its own strip under the candles
const rsiSeries = chart.addLineSeries({ priceScaleId: "rsi", color: PAL.k("chart-violet"), lineWidth: 1.5, priceLineVisible: false,
  lastValueVisible: false, visible: false, priceFormat: { type: "price", precision: 1, minMove: 0.1 },
  autoscaleInfoProvider: () => ({ priceRange: { minValue: 15, maxValue: 85 } }) });  // fixed: 52 and 32 always in view
// its values sit inside the strip (a tag at its left), never on the price axis beside NIFTY's prices
const rsiLines = [52, 32].map((v) => rsiSeries.createPriceLine({ price: v, color: PAL.a("ink-2", 0.6), lineWidth: 1, lineStyle: 2, axisLabelVisible: false, title: String(v) }));
const RSI_KEY = "sentinel.rsi5232";
const VOL_KEY = "sentinel.volume";
// "Clear all" (⚙ Chart): S.clear = this market's own copy of the drawing switches while its chart is cleared, all off to
// start with. The usual settings stay untouched under their own keys, so Undo is reading them again.
S.clear = null;
const clearKey = () => `sentinel.clear.${CMD.key}`;
const keepGet = (k) => (S.clear && k in S.clear ? S.clear[k] : localStorage.getItem(k));
function keepSet(k, v) {
  if (!S.clear) { localStorage.setItem(k, v); return; }
  S.clear[k] = v; localStorage.setItem(clearKey(), JSON.stringify(S.clear));
}
S.vol = (() => { try { return localStorage.getItem(VOL_KEY) !== "off"; } catch { return true; } })();
// owner 6 Dec 2026 ("vol bar is not proper"): a market that reports no volume (NIFTY is an index: no traded volume) gets
// no empty strip — the pane hides and the switch says why. Volume comes back by itself where the candles carry it.
function layoutVolume() {
  const acting = typeof Legs !== "undefined" && Legs.acting() ? Legs.shown() : null;  // a phone's Trading view: RSI only under the trade it ends
  const rsiOn = !!(S.paper && S.paper.rsi && S.paper.rsi.length && S.rsiOn) && (!acting || acting.startsWith("rsi5232|"));
  const on = S.vol && !S.noVol && !rsiOn && !acting;  // the strip under the candles holds RSI on NIFTY (an index's volume is not traded volume)
  rsiSeries.applyOptions({ visible: rsiOn }); rsiLines.forEach((l) => l.applyOptions({ lineVisible: !acting }));  // in a trade only the line that ends it, named (legs.js)
  chart.priceScale("rsi").applyOptions({ scaleMargins: { top: 0.78, bottom: 0.02 }, visible: false });
  const tag = $("rsitag");
  if (tag) { const r = rsiOn ? rsiNow() : null; tag.hidden = !r; if (r) tag.textContent = `RSI (1H) ${r[2].toFixed(1)}`; }
  volume.applyOptions({ visible: on });
  chart.priceScale("vol").applyOptions({ scaleMargins: { top: 0.8, bottom: S.sess && S.sess.on && S.sess.labels ? 0.075 : 0.01 } });
  candles.priceScale().applyOptions({ scaleMargins: { top: 0.06, bottom: on || rsiOn ? 0.24 : 0.08 } });
  $("vol-on").checked = on;
  $("vol-on").disabled = !!S.noVol;
  const lab = $("vol-on").closest("label");
  if (lab) lab.title = S.noVol ? "No volume on this market: an index (NIFTY) has no traded volume" : "Volume as reported by the market's feed (summed from 1M candles); display only";
}
new ResizeObserver(() => { chart.applyOptions({ width: $("chart").clientWidth, height: $("chart").clientHeight }); scheduleSessions(); }).observe($("chart"));
// The header's height for the right column's sticky offset (index.html section.side); it changes when the header wraps.
// ▤ Panel (every screen above a phone, mockup 90 v2): the side panel beside the chart, remembered on this device
(() => { const b = $("sidebtn"); if (!b) return; let on = innerWidth > 1200;  // first visit: open where there is room
  try { const v = localStorage.getItem("tg.sidepanel"); if (v !== null) on = v === "1"; } catch { /* per viewer */ }
  const set = (v) => { on = v; document.body.classList.toggle("side-open", v); b.setAttribute("aria-pressed", String(v)); b.classList.toggle("on", v); try { localStorage.setItem("tg.sidepanel", v ? "1" : "0"); } catch { /* per viewer */ } };
  set(on); b.addEventListener("click", () => set(!on));
  window.openSide = () => { if (!on) set(true); }; })();
// Something on the chart that points into the side panel (the bias strip): open the panel first — on a phone the
// sheet to Full — then scroll to it (owner 20 Nov: with the panel closed the tap did nothing)
function showInPanel(el) {
  if (!el) return;
  if (typeof Sheet !== "undefined" && document.getElementById("sheet")) Sheet.open("full");
  else if (window.openSide) window.openSide();
  requestAnimationFrame(() => setTimeout(() => el.scrollIntoView({ behavior: "smooth", block: "start" }), 260));
}
// One bar where it fits (owner 20 Nov, design by space): the chart's controls join the top bar; fitBar() tries one line
// and drops the timeframe group to a second row only when the line is too short (a phone, a narrow window, Replay).
(() => {
  const bar = document.querySelector("header.bar"), head = document.querySelector(".charthead"), btns = bar && bar.querySelector(".hdrbtns");
  if (!bar || !head || !btns) return;
  bar.insertBefore(head, btns);
  let busy = false;
  const fitBar = () => {
    if (busy) return; busy = true;
    const wrapWas = bar.style.flexWrap; bar.style.flexWrap = "nowrap";
    const over = () => bar.scrollWidth > bar.clientWidth + 1 || [...head.querySelectorAll(".tabs > button")].some((t) => t.getBoundingClientRect().right > head.querySelector(".tabs").getBoundingClientRect().right + 1);
    // one row with words → one row compact (icons) → two rows with words
    bar.classList.remove("tworows", "compact");
    if (over()) { bar.classList.add("compact"); if (over()) { bar.classList.remove("compact"); bar.classList.add("tworows"); } }
    bar.style.flexWrap = wrapWas;
    requestAnimationFrame(() => { busy = false; });
  };
  window.fitBar = fitBar;
  new ResizeObserver(fitBar).observe(bar);
  // parts appearing or hiding (Replay's day picker, a badge): its own one-row / two-row switch is not watched
  new MutationObserver(() => requestAnimationFrame(fitBar)).observe(bar, { childList: true, subtree: true, attributes: true, attributeFilter: ["hidden"] });
  new MutationObserver(() => requestAnimationFrame(fitBar)).observe(document.body, { attributes: true, attributeFilter: ["class"] });  // Live ⇄ Replay
})();
new ResizeObserver(() => document.documentElement.style.setProperty("--hdr", `${document.querySelector("header.bar").offsetHeight}px`))
  .observe(document.querySelector("header.bar"));
chart.timeScale().subscribeVisibleLogicalRangeChange(() => scheduleSessions());

// Same projection as facts/model.py Fact.state_at.
function stateAt(f, t) {
  if (ts(f.confirmed_at) > t) return "pending";
  let st = "active";
  for (const e of f.events) {
    if (ts(e.at) > t) break;
    if (st === "pooled") continue;
    st = { pooled: "pooled", taken: "taken", sweep: "swept", run: "run", expired: "expired", gap: "unknown",
           sweep_failed: "sweep_failed", sweep_unresolved: "swept", touch: "touched", invalid: "invalidated",
           mitigated: "mitigated" }[e.kind] || st;
  }
  return st;
}

function bars(tf) { return (S.day.bars[tf] || []).filter((b) => b.ct <= S.asOf); }
// The candle forming at the replay clock, from the day's 1M bars (Replay.formingAt), at every speed (owner 20 Nov: at
// "3M ×1" a 15M / 1H / 4H candle stayed empty, then appeared whole). Display only, never a fact input.
function replayForming(tf) {
  if (!S.day || !S.day.bars["1M"]) return [];
  const sec = (TFS.find(([n]) => n === tf) || [])[1];
  let anchor = 0;
  if (S.exch) {  // the session's first minute of the asOf's IST day
    const midnight = S.asOf - ((S.asOf + 19800) % 86400), open = S.day.bars["1M"].find((b) => b.t >= midnight);
    if (open && open.t <= S.asOf) anchor = open.t;
  }
  const f = sec ? Replay.formingAt(S.day.bars["1M"], S.asOf, sec, anchor) : null;
  return f ? [f] : [];
}
function replayClock() {
  if (!S.realClock) return fmt(S.asOf);
  const s = Math.floor(S.asOf) % 60;
  return fmt(Math.floor(S.asOf)).replace(" IST", `:${String(s).padStart(2, "0")} IST`);
}
// Live only: a closed minute still settling (CoinDCX revises it for ~10 s) and the forming minute, oldest first.
function unfinished(tf) {
  const out = [...((S.day.settling || {})[tf] || [])];
  if (S.day.forming && S.day.forming[tf]) out.push(S.day.forming[tf]);
  if (!tickFresh()) return out;
  const closed = (S.day.bars[tf] || []), sec = (TFS.find(([n]) => n === tf) || [])[1];
  return sec ? LiveTick.bars(out, S.tick.st, closed.length ? closed[closed.length - 1].ct : 0, sec) : out;
}

// Timeframes the server does not build are display-only: merged from the largest native timeframe that divides them
// (identical to merging 1M, with that timeframe's longer history), in epoch-aligned buckets like every timeframe. The
// engine never sees them. A bucket counts as closed only at its bucket end, so replay never shows it early.
function mergeBars(group, t, ct, forming) {
  const vols = group.map((b) => b.v);
  const out = { t, ct, o: group[0].o, h: String(Math.max(...group.map((b) => +b.h))), l: String(Math.min(...group.map((b) => +b.l))),
    c: group[group.length - 1].c, v: vols.some((x) => x == null) ? null : String(vols.reduce((a, x) => a + +x, 0)) };
  if (forming) out.forming = true;
  return out;
}

const sourceTf = (sec) => [...NATIVE].reverse().find(([, n]) => sec % n === 0)[0];

// 1D (doc 72): the CME trading day (18:00 → 17:00 New York) of data/daily.py, never a UTC-midnight bucket. Closed days
// are the server's 1D bars (mtf.bars_1d); today's candle is built here from 1H bars (a 4H bucket crosses the 18:00 open).
function deriveDay(day) {
  const served = (((day.mtf || {}).bars_1d) || []).map((b) => ({ t: b.t, ct: b.ct, o: b.o, h: b.h, l: b.l, c: b.c, v: b.v, day: b.day }));
  const after = served.length ? served[served.length - 1].ct : 0, groups = new Map();
  const add = (b, prov) => {
    if (b.t < after) return;
    const k = MTF.tradingDayOpen(b.t);
    if (!groups.has(k)) groups.set(k, { bars: [], prov: false });
    const g = groups.get(k); g.bars.push(b); g.prov = g.prov || prov;
  };
  const h1 = (day.bars || {})["1H"] || [];
  for (const b of h1) add(b, false);
  for (const b of [...((day.settling || {})["1H"] || []), ...(day.forming && day.forming["1H"] ? [day.forming["1H"]] : [])]) add(b, true);
  const end = h1.length ? h1[h1.length - 1].ct : 0, DAY = 82800;
  const keys = [...groups.keys()].sort((a, b) => a - b);
  for (const k of keys) groups.get(k).bars.sort((a, b) => a.t - b.t);
  const closed = (k) => !groups.get(k).prov && k + DAY <= end;
  day.bars["1D"] = [...served, ...keys.filter(closed).map((k) => mergeBars(groups.get(k).bars, k, k + DAY, false))];
  const open_ = keys.filter((k) => !closed(k)).map((k) => mergeBars(groups.get(k).bars, k, k + DAY, true));
  if (day.forming) day.forming["1D"] = open_.length ? open_[open_.length - 1] : null;
  if (day.settling) day.settling["1D"] = open_.slice(0, -1);
}

function deriveTf(day, label, step) {
  if (label === "1D" && MT) return deriveDay(day);
  const src = sourceTf(step), open = (t) => t - (t % step), groups = new Map();
  const add = (b, prov) => {
    const k = open(b.t);
    if (!groups.has(k)) groups.set(k, { bars: [], prov: false });
    const g = groups.get(k); g.bars.push(b); g.prov = g.prov || prov;
  };
  for (const b of (day.bars || {})[src] || []) add(b, false);
  for (const b of [...((day.settling || {})[src] || []), ...(day.forming && day.forming[src] ? [day.forming[src]] : [])]) add(b, true);
  const keys = [...groups.keys()].sort((a, b) => a - b);
  for (const k of keys) groups.get(k).bars.sort((a, b) => a.t - b.t);
  day.bars[label] = keys.filter((k) => !groups.get(k).prov).map((k) => mergeBars(groups.get(k).bars, k, k + step, false));
  const open_ = keys.filter((k) => groups.get(k).prov).map((k) => mergeBars(groups.get(k).bars, k, k + step, true));
  if (day.forming) day.forming[label] = open_.length ? open_[open_.length - 1] : null;
  if (day.settling) day.settling[label] = open_.slice(0, -1);
}

function deriveAll(day) {
  for (const [label, sec] of TFS) if (!NATIVE.some(([n]) => n === label)) deriveTf(day, label, sec);
  return day;
}

// An unfinished candle: green or red by its move, faded with a light border so it still reads as not final (grey off-session).
function formingPoint(fb) {
  const up = +fb.c >= +fb.o, off = (S.live && !S.live.open) || tickChosenOff();
  const rgb = off ? "148,163,184" : up ? "34,197,94" : "239,68,68";
  return { time: fb.t + IST, open: +fb.o, high: +fb.h, low: +fb.l, close: +fb.c,
    color: `rgba(${rgb},0.5)`, wickColor: `rgba(${rgb},0.85)`, borderColor: PAL.k("ink") };
}

function render() {
  if (!S.day) return;
  const degraded = S.mode === "live" && S.feedState && !["LIVE", "LIVE_OFF_SESSION"].includes(S.feedState);
  $("asof").innerHTML = `<span class="lbl">${S.mode === "live" ? (degraded ? `Live view · feed ${S.feedState.replaceAll("_", " ")} · last close ` : "Live · feed last close ")
    : "Replay time "}</span>${S.mode === "live" ? `<span class="lbl">${fmt(S.asOf).slice(0, 11)}</span>${fmt(S.asOf).slice(11)}` : replayClock()}`;
  $("asof").classList.toggle("degraded", degraded);
  sessionPill();
  const shown = bars(S.tf);
  const data = shown.map((b) => ({ time: b.t + IST, open: +b.o, high: +b.h, low: +b.l, close: +b.c }));
  const vols = shown.map((b) => b.v == null ? { time: b.t + IST }
    : { time: b.t + IST, value: +b.v, color: +b.c >= +b.o ? PAL.a("up", 0.45) : PAL.a("dn", 0.45) });
  for (const fb of S.mode === "live" ? unfinished(S.tf) : replayForming(S.tf)) {  // unfinished candles: drawn faded, never a fact input
    if (shown.length && fb.t <= shown[shown.length - 1].t) continue;
    data.push(formingPoint(fb));
    vols.push(fb.v == null ? { time: fb.t + IST } : { time: fb.t + IST, value: +fb.v, color: PAL.a("ink-2", 0.35) });
  }
  const loc = locTarget();
  const locBar = loc && loc.tf === S.tf ? shown.find((b) => b.t === loc.t) : null;
  if (locBar) Object.assign(data.find((d) => d.time === locBar.t + IST), { color: PAL.k("accent"), wickColor: PAL.k("accent"), borderColor: PAL.k("ink") });
  const alBar = S.al.mark && !S.al.mark.pending ? alertBarAt(S.al.mark.at) : null;  // "show": the alert's candle in yellow
  const alD = alBar && data.find((d) => d.time === alBar.t + IST);
  if (alD) Object.assign(alD, { color: PAL.k("chart-yellow"), wickColor: PAL.k("hold"), borderColor: PAL.k("ink") });
  // the candle shown in the trade deck (doc 73 step 3): violet with a white outline, on its own timeframe only
  const pkD = S.pick && (S.pickTf || S.tf) === S.tf ? data.find((d) => d.time === S.pick.t + IST) : null;
  if (pkD) Object.assign(pkD, { color: PAL.k("chart-violet"), wickColor: PAL.k("chart-violet"), borderColor: PAL.k("ink") });
  const asLine = IN && S.style && S.style.type === "line", clear = "transparent";
  S.lastPx = data.length ? data[data.length - 1].close : null;  // the countdown tag sits under it
  candles.setData(asLine ? data.map((d) => ({ time: d.time, open: d.open, high: d.high, low: d.low, close: d.close,
    color: clear, wickColor: clear, borderColor: clear })) : data);
  volume.setData(vols);
  drawRsi(data);
  const noVol = shown.length > 0 && shown.every((b) => b.v == null || +b.v === 0);
  if (noVol !== !!S.noVol) { S.noVol = noVol; layoutVolume(); }
  S.drawn = data.map((d) => ({ t: d.time - IST, c: d.close }));
  renderStyle(data, shown);
  for (const l of S.lines) candles.removePriceLine(l);
  S.lines = [];
  S.lineTips = []; S.factBoxes = [];
  // Trading view (tradeview.js): only what a decision needs; Analysis view: every fact, named.
  const trading = TVOK && S.view === "trading";
  const storyOn = typeof Story !== "undefined" && Story.on();  // Story view (story.js): one trade, nothing else drawn
  document.body.classList.toggle("trading", trading);
  applySideTab();
  // Facts near price (nearby.js): eligible facts sorted by distance from the latest completed 1M close at asOf.
  const ref = NB ? Nearby.refPrice(S.day, S.asOf) : null;
  const nb = NB ? Nearby.list(S.day.facts, ref, S.asOf, stateAt, S.nf) : { rows: [], eligible: 0, matching: 0 };
  const near = nb.rows;
  S.ref = ref ? +ref.price : null;
  S.atr15 = TVOK ? TV.atr(bars("15M")) : null;
  // The selected fact is drawn too, but only once it is confirmed at the replay time.
  const selF = S.sel && S.day.facts.find((f) => f.id === S.sel);
  const selSt = selF ? stateAt(selF, S.asOf) : null;
  const drawn = selF && selSt !== "pending" && !near.some(({ f }) => f.id === S.sel) ? [...near, { f: selF, st: selSt }] : near;
  // Trading view: the nearest active liquidity above and below, active levels near price and the levels taken / swept
  // inside the Liquidity taken window (tradeview.js liquidity); no zones are drawn there.
  const shownFacts = storyOn || (typeof Legs !== "undefined" && Legs.acting()) ? [] : S.clear ? drawn.filter(({ f }) => f.id === S.sel) : trading ? TV.liquidity(S.day.facts.filter((f) => !isZone(f) && ts(f.confirmed_at) <= S.asOf).map((f) => {
    const tk = f.events.filter((e) => ["taken", "sweep"].includes(e.kind) && ts(e.at) <= S.asOf);
    return { f, st: stateAt(f, S.asOf), price: +f.price, taken_at: tk.length ? ts(tk[tk.length - 1].at) : null };
  }), S.ref, S.atr15, S.asOf, (S.liq ? S.liq.window_min : 240) * 60) : drawn;
  const labelled = phoneLabels(shownFacts.filter(({ f }) => !isZone(f)).map(({ f }) => +f.price), S.ref);
  for (const { f, st } of shownFacts) {
    if (isZone(f)) { S.factBoxes.push({ f, st }); continue; }  // Analysis view: drawn as a named box (drawZones)
    const pd = f.kind === "liq.pdh" || f.kind === "liq.pdl";
    const color = pd ? PAL.k("chart-purple") : f.side === "buy_side" ? PAL.k("chart-orange") : PAL.k("chart-teal");
    const label = (MT ? MTF.factTag(f) : pd ? (f.kind === "liq.pdh" ? "PDH" : "PDL") : f.tf + (f.kind === "liq.pool" ? " EQ" : "")) +
      (st === "active" ? "" : " " + st.replaceAll("_", " "));
    S.lines.push(candles.createPriceLine({ price: +f.price, color, lineWidth: f.id === S.sel ? 4 : f.kind === "liq.pool" ? 3 : 1,
      lineStyle: st === "active" ? 0 : 2, axisLabelVisible: !labelled || f.id === S.sel || labelled.delete(+f.price),  // one label per price
      title: labelled ? "" : label }));
    S.lineTips.push({ price: +f.price, tip: liqTip(f, st, label) });
  }
  zoneSetupLines();
  ezLines();
  jnLines();
  acctLines();
  alertMarkLines();
  storyLines();
  S.coachSegs = null; if (trading) coachLines();
  if (storyOn) {
    for (const l of S.lines) candles.removePriceLine(l);
    S.lines = []; S.lineTips = [];
    Story.lines();
  }
  // Event markers on the bar of the current timeframe that contains the event.
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const marks = [];
  const barAt = (at) => shown.find((b) => b.t <= at - 1 && at - 1 < b.ct);
  const liqWindow = (S.liq ? S.liq.window_min : 240) * 60;
  for (const { f } of shownFacts) {
    const sel = f.id === S.sel;
    const name = MT ? MTF.factTag(f) : f.kind;
    if (sel) {
      const cb = barAt(ts(f.confirmed_at));
      if (cb) marks.push({ time: cb.t + IST, position: "inBar", color: PAL.k("accent"), shape: "circle", text: TVOK ? "Confirmed" : "C",
        tip: `${name}: the selected fact was confirmed on this candle` });
    }
    for (const e of f.events) {
      const at = ts(e.at);
      if (at > S.asOf || !(["taken", "sweep", "run", "sweep_failed", "sweep_unresolved", "touch", "invalid", "mitigated"].includes(e.kind) || sel)) continue;
      // Trading view: only liquidity taken / swept inside the Liquidity taken window
      if (trading && (!["taken", "sweep"].includes(e.kind) || at < S.asOf - liqWindow)) continue;
      const bar = barAt(at);
      if (!bar) continue;
      const up = f.side === "buy_side" || f.side === "bear";
      marks.push({ time: bar.t + IST, position: up ? "aboveBar" : "belowBar", color: { taken: PAL.k("hold"), sweep: PAL.k("up"),
        run: PAL.k("dn"), sweep_failed: PAL.k("ink-3"), sweep_unresolved: PAL.k("ink"), touch: PAL.k("up"), invalid: PAL.k("dn"), mitigated: PAL.k("ink-2") }[e.kind] || PAL.k("accent"),
        shape: up ? "arrowDown" : "arrowUp",
        text: TVOK ? TV.EVENT_WORD[e.kind] || e.kind : { taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U", pooled: "P", expired: "X", gap: "G",
                touch: "Z", ce: "CE", fill: "FL", invalid: "I", mitigated: "M" }[e.kind] || e.kind,
        tip: `${name} ${f.kind.startsWith("liq") ? (+f.price).toFixed(DP) : ""}: ${TVOK ? TV.EVENT_TIP[e.kind] || e.kind : e.kind} · ${fmt(at).slice(11, 16)} IST` });
    }
  }
  if (S.pick && (S.pickTf || S.tf) === S.tf && (S.drawn || []).some((d) => d.t === S.pick.t)) {
    marks.push({ time: S.pick.t + IST, position: "aboveBar", color: PAL.k("chart-violet"), shape: "arrowDown", text: "selected" });
  }
  if (locBar) marks.push({ time: locBar.t + IST, position: "aboveBar", color: PAL.k("accent"), shape: "square",
    text: { source: "SOURCE", containing: "CONTAINS 1M SOURCE", event: "EVENT", inferred: "INFERRED" }[loc.kind] });
  if (!trading) marks.push(...execMarkers(barAt));
  marks.push(...ezMarkers(barAt, trading));
  if (!trading) marks.push(...zoneMarkers(barAt));
  marks.push(...jnMarkers(barAt));
  marks.push(...acctMarkers(barAt));
  marks.push(...alertMarks());
  marks.push(...e5Marks(barAt), ...watchMarks((S.e5p.data && S.e5p.data.watch) || [], "EMA5", barAt));
  marks.push(...ebMarks(barAt), ...watchMarks((S.ebp.data && S.ebp.data.watch) || [], "EMA buy", barAt));
  if (storyOn) { marks.length = 0; marks.push(...Story.marks(barAt)); }
  marks.sort((a, b) => a.time - b.time);
  // Markers on one candle and side merge into one chip (tradeview.js); each keeps a plain-language tip for the hover.
  const merged = TVOK ? TV.mergeMarkers(marks) : marks;
  if (trading && innerWidth <= 760 && typeof Legs !== "undefined" && Legs.shown()) for (const m of merged) { m.tips = m.tips || [m.tip || m.text]; m.text = ""; }  // a phone with a trade's legs: the arrow stays, its words on a tap
  S.markTips = new Map(merged.map((m) => [`tv:${m.time}|${m.position}`, m.tips || [m.tip || m.text]]));
  candles.setMarkers(merged.map((m, i) => [{ time: m.time, position: m.position, color: m.color, shape: m.shape,
    text: m.text, id: `tv:${m.time}|${m.position}` }, i]).sort((a, b) => a[0].time - b[0].time || a[1] - b[1]).map(([m]) => m));
  renderRegime();
  renderZones();
  // Facts table
  $("nearref").innerHTML = ref ? `Reference: last completed 1M close <b>${(+ref.price).toFixed(DP)}</b> (candle closing ` +
    `${fmt(ref.ct).slice(5, 16)}) · ${nb.matching} of ${nb.eligible} eligible facts match the filters` +
    `${nb.matching > near.length ? ` · nearest ${near.length} shown` : ""}. Distance is a price difference only, not a likelihood of being reached.`
    : NB ? "No completed 1M candle in the loaded data at or before this time: distances are unavailable."
    : "Facts near price unavailable: restart the viewer to serve nearby.js.";
  $("facts").innerHTML = near.length ? `<table><tr><th>Fact</th><th>Price</th><th>Δ</th><th>|Δ|</th><th>State</th><th>Confirmed</th></tr>${near.map((r) => {
    const { f, st } = r;
    const cls = isZone(f) ? f.side : f.kind.startsWith("liq.pd") ? "pd" : f.side === "buy_side" ? "buy" : "sell";
    const name = MT ? MTF.factTag(f) : isZone(f) ? `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}` : f.kind === "liq.pdh" ? "PDH"
      : f.kind === "liq.pdl" ? "PDL" : `${f.tf} ${f.kind === "liq.pool" ? "pool" : "level"}`;
    const px = isZone(f) ? `${(+f.attributes.bottom).toFixed(DP)}–${(+f.attributes.top).toFixed(DP)}` : (+f.price).toFixed(DP);
    const d = r.inside ? "inside" : r.signed > 0 ? `▲ +${Nearby.price(r.signed, DP)}` : r.signed < 0 ? `▼ −${Nearby.price(-r.signed, DP)}` : "at";
    return `<tr data-id="${f.id}" class="pick${f.id === S.sel ? " sel" : ""}"><td class="${cls}">${name}</td><td>${px}</td>` +
      `<td class="dist ${r.where}">${d}</td><td>${Nearby.price(r.abs, DP)}</td><td>${st}</td><td>${fmt(ts(f.confirmed_at)).slice(5, 16)}</td></tr>`;
  }).join("")}</table>` : `<div class="note">${ref && nb.eligible ? "No eligible fact matches the filters." : "No confirmed facts near price yet."}</div>`;
  $("detail").innerHTML = detail(selF, selSt);
  renderTrade();
  renderCoach();
  renderOthers();
  renderDeck();
  renderJournal();
  scheduleSessions();
}

// ---- Position card (doc 73 step 2): while this market has an open position it replaces the deck — P&L in points, R
// and money, time in trade, an SL → TP bar with the price on it, the active trail, and 🛡 / 🎯 / ✖ that open the same
// Telegram flows as /trades (the PIN is asked there; this page never places or changes an order).
S.deckInfo = { bot: null, trails: [] };
function loadDeckInfo() {
  fetch("/api/deck").then((r) => r.json()).then((d) => { S.deckInfo = d || S.deckInfo; renderDeck(); }).catch(() => {});
}

function positionCard(p) {
  const n = (v) => (+v).toFixed(DP), sign = p.side === "long" ? 1 : -1, px = p.px;
  const stop = p.stop != null ? +p.stop : null, tgt = p.target != null ? +p.target : null;
  const risk = stop != null ? Math.abs(p.entry - stop) : null;
  const pts = px == null ? null : sign * (px - p.entry), rr = pts != null && risk ? pts / risk : null;
  const age = p.opened && S.asOf ? Sessions.dur(S.asOf - p.opened / 1000) : "";
  const money = p.pnl == null ? "" : `${usd(p.pnl)}${p.pnlInr != null ? ` · ${inr(p.pnlInr)}` : ""}${p.roe != null ? ` · ${roe(p.roe)}` : ""}`;
  const cls = pts == null ? "" : pts >= 0 ? "up" : "down";
  let bar = "";
  if (stop != null && tgt != null && px != null && tgt !== stop) {
    const pos = Math.max(0, Math.min(1, (px - stop) / (tgt - stop))), ent = Math.max(0, Math.min(1, (p.entry - stop) / (tgt - stop)));
    bar = `<div class="pbar"><span class="pent" style="left:${(ent * 100).toFixed(1)}%"></span><span class="ppx" style="left:${(pos * 100).toFixed(1)}%"></span></div>`;
  }
  const dist = (lvl, lab) => lvl == null ? `<span class="warn">no ${lab}</span>`
    : `<span>${lab} ${n(lvl)}${px != null ? ` <small>${Math.abs(px - lvl).toFixed(DP)} away${risk ? ` · ${(Math.abs(lvl - p.entry) / risk).toFixed(1)}R` : ""}</small>` : ""}</span>`;
  const tr = (S.deckInfo.trails || []).find((t) => !t.wallet || t.wallet === p.wallet);
  const trail = tr ? `<div class="ptrail">📈 ${esc(tr.name)} · SL ${tr.sl != null ? n(tr.sl) : "—"} · ${tr.moves} move${tr.moves === 1 ? "" : "s"}${tr.mode && tr.mode !== "live" ? ` · ${esc(tr.mode)}` : ""}</div>` : "";
  const live = S.mode === "live" && p.acct, bot = S.deckInfo.bot, w = p.wallet || "INR";
  const link = (kind, label) => bot ? `<a class="pbtn ${kind}" href="https://t.me/${encodeURIComponent(bot)}?start=${kind}_${CMD.key}_${w}" target="_blank" rel="noopener">${label}</a>`
    : `<span class="pbtn off" title="Telegram bot not known on this machine: send /trades">${label}</span>`;
  const acts = live ? `<div class="pacts">${link("sl", "🛡 Move SL")}${link("tp", "🎯 Target")}${link("close", "✖ Close")}</div>` +
    '<small class="mute">Opens Telegram: tap START, then your PIN. Nothing is placed from this page.</small>' : "";
  return `<div class="pcard ${p.side}"><div class="p1"><b>${p.acct ? esc(wtag(p.wallet)) : ""}${p.side === "long" ? "▲ LONG" : "▼ SHORT"} ${p.qty} @ ${n(p.entry)}</b>` +
    `${age ? `<small>${age}</small>` : ""}<span class="${cls}">${pts == null ? "no price" : `${pts >= 0 ? "+" : "−"}${Math.abs(pts).toFixed(DP)} pts${rr != null ? ` · ${rr >= 0 ? "+" : "−"}${Math.abs(rr).toFixed(1)}R` : ""}`}</span></div>` +
    (money ? `<div class="p2 ${p.pnl >= 0 ? "up" : "down"}">${money}</div>` : "") + bar +
    `<div class="p3">${dist(stop, "SL")}${dist(tgt, "TP")}</div>${trail}${p === (S.posAll || [])[0] || !p.acct ? coachSteps() : ""}${acts}</div>`;
}

// "↔" when one wallet is long and the other short on this market, as /trades says it (65_TWO_WALLETS.md)
function hedgeNote() {
  const ps = S.posAll || [];
  if (ps.length < 2 || ps[0].side === ps[1].side) return "";
  const by = (s) => ps.filter((q) => q.side === s).map((q) => q.wallet).join(" + ");
  return `<div class="ptrail">↔ ${esc(by("short"))} is short and ${esc(by("long"))} is long on ${esc(CMD.NAMES[CMD.key] || "this market")}: two separate positions, they do not net.</div>`;
}

// the open setup's plan steps in the position card (Trading view, Live; doc 82 §7)
function coachSteps() {
  const o = coachOn() && S.coach ? COACH.openSteps(S.coach) : null;
  return o ? `<div class="ptrail">🧭 ${esc(o.name)} · ${esc(o.plan)}<ol class="psteps">${o.steps.map((x) => `<li>${esc(x)}</li>`).join("")}</ol></div>` : "";
}

// ---- Quick tools (doc 73 step 4): "+ Alert here" presets and the position-size calculator. The alert presets post the
// same /api/alerts/add as the alert drawer; the calculator only computes (nothing is ordered from this page).
const SZ_KEY = "sentinel.sizer";
S.sz = (() => { try { return { risk: 500, cur: "INR", ...JSON.parse(localStorage.getItem(SZ_KEY)) }; } catch { return { risk: 500, cur: "INR" }; } })();
S.rules = null;

function deckNear() {
  const ref = S.ref, lv = S.day ? deckLevels() : [];
  return { ref, up: lv.filter((l) => l.price > ref).sort((a, b) => a.price - b.price)[0], dn: lv.filter((l) => l.price < ref).sort((a, b) => b.price - a.price)[0] };
}

function openAlertSheet() {
  if (S.al.arm) { alertArm(false); return; }
  const { ref, up, dn } = deckNear(), atr = S.atr15 ? +S.atr15 : null, n = (v) => (+v).toFixed(DP);
  const pick = (lvl, label, sub) => lvl == null ? "" : `<button type="button" class="alpick" data-alv="${n(lvl)}"><span>${label} <b>${n(lvl)}</b></span><small>${sub}</small></button>`;
  $("alertpicks").innerHTML = ref == null ? '<small class="mute">no price yet</small>' :
    pick(atr ? ref + atr / 2 : null, "▲ Price +½ ATR", `${n(atr / 2)} above ${n(ref)}`) + pick(atr ? ref - atr / 2 : null, "▼ Price −½ ATR", `${n(atr / 2)} below`) +
    (up ? pick(up.price, `▲ ${esc(up.name)}`, `+${n(up.price - ref)}`) : "") + (dn ? pick(dn.price, `▼ ${esc(dn.name)}`, `−${n(ref - dn.price)}`) : "") +
    (S.pick ? pick(+S.pick.h, "Selected candle high", S.tf) + pick(+S.pick.l, "Selected candle low", S.tf) : "") +
    '<button type="button" class="alpick" data-alarm="1"><span>✎ Tap a price or zone on the chart…</span><small>as before</small></button>';
  sheet("alertsheet", true);
}

async function loadRules() {
  if (S.rules) return S.rules;
  try { S.rules = await (await fetch("/api/instrument")).json(); } catch { S.rules = null; }
  return S.rules;
}

function openSize() {
  const { ref } = deckNear();
  const pos = S.posNow;
  $("sz-entry").value = ref != null ? (+ref).toFixed(DP) : "";
  $("sz-stop").value = pos && pos.stop != null ? (+pos.stop).toFixed(DP) : "";
  $("sz-risk").value = S.sz.risk;
  sheet("sizesheet", true);
  loadRules().then(renderSize);
  renderSize();
}

function renderSize() {
  if ($("sizesheet").hidden) return;
  const n = (v) => (+v).toFixed(DP), { up, dn } = deckNear();
  document.querySelectorAll("#sz-cur [data-cur]").forEach((b) => b.classList.toggle("on", b.dataset.cur === S.sz.cur));
  const fills = [dn && ["▼ " + dn.name, dn.price], up && ["▲ " + up.name, up.price],
    S.pick && ["candle low", +S.pick.l], S.pick && ["candle high", +S.pick.h]].filter(Boolean);
  $("sz-fill").innerHTML = fills.map(([l, v]) => `<button type="button" data-szstop="${n(v)}">${esc(l)} ${n(v)}</button>`).join("");
  const wallet = (S.posNow && S.posNow.wallet) || S.sz.wallet || "INR";
  const r = S.rules && S.rules.wallets ? S.rules.wallets[wallet] || {} : {};
  const rate = S.pf && S.pf.rate ? +S.pf.rate : null, atr = S.atr15 ? +S.atr15 : null;
  if (!S.rules || r.error || !r.quantity_increment) { $("sz-out").innerHTML = `<div class="szout"><span class="warn">${S.rules ? "CoinDCX's lot rules could not be read" : "reading CoinDCX's lot rules…"}</span></div>`; return; }
  const z = TV.size({ entry: +$("sz-entry").value, stop: +$("sz-stop").value, risk: +$("sz-risk").value, riskCur: S.sz.cur, rate,
    step: +r.quantity_increment, minQty: +r.min_quantity, minNotional: +r.min_notional, minInr: S.rules.min_order_inr });
  if (!z.dist) { $("sz-out").innerHTML = `<div class="szout"><span class="warn">${esc(z.warn.join(" · "))}</span></div>`; return; }
  const inrS = (v) => (v == null ? "" : ` · ₹${Math.round(v).toLocaleString("en-IN")}`);
  $("sz-out").innerHTML = `<div class="szout"><div class="q"><span class="${z.side}">${z.side === "long" ? "▲ LONG" : "▼ SHORT"}</span> ${z.qty.toFixed(z.dp)} <small>${esc(wallet)} wallet</small></div>` +
    (z.warn.length ? `<span class="warn">${esc(z.warn.join(" · "))}${z.minRiskInr != null ? ` (risks ₹${Math.round(z.minRiskInr).toLocaleString("en-IN")})` : ` (risks ${z.minRiskUsdt.toFixed(2)} USDT)`}</span>` : "") +
    `<table><tr><td>Risk at this size</td><td class="r">${z.riskUsdt.toFixed(2)} USDT${inrS(z.riskInr)}</td></tr>` +
    `<tr><td>Stop distance</td><td class="r">${n(z.dist)}${atr ? ` · ${(z.dist / atr).toFixed(1)} ATR` : ""}</td></tr>` +
    `<tr><td>Order value</td><td class="r">${z.notional.toFixed(2)} USDT${inrS(z.notionalInr)}</td></tr>` +
    `<tr><td>1R · 2R · 3R</td><td class="r">${z.targets.map(n).join(" · ")}</td></tr></table>` +
    `<small class="mute">Step ${r.quantity_increment} · min ${z.minQty.toFixed(z.dp)} (CoinDCX: min qty, ${r.min_notional} USDT, ₹${S.rules.min_order_inr}). ` +
    `${rate ? `₹${rate} / USDT. ` : ""}Before fees and funding. Nothing is ordered from here.</small></div>`;
}

function initTools() {
  $("armbar").onclick = (e) => { if (e.target.closest("button")) alertArm(false); };
  $("alertpicks").onclick = (e) => {
    const b = e.target.closest("[data-alv], [data-alarm]");
    if (!b) return;
    sheet(null, false);
    if (b.dataset.alarm) { alertArm(true); return; }
    alertPost("/api/alerts/add", { kind: "price", level: b.dataset.alv, repeat: false, last: tkLastPrice() });
  };
  $("sizeBtn").onclick = openSize;
  ["sz-entry", "sz-stop", "sz-risk"].forEach((id) => ($(id).oninput = () => {
    if (id === "sz-risk") { S.sz.risk = +$(id).value; try { localStorage.setItem(SZ_KEY, JSON.stringify(S.sz)); } catch { /* per-viewer */ } }
    renderSize();
  }));
  $("sz-fill").onclick = (e) => { const b = e.target.closest("[data-szstop]"); if (b) { $("sz-stop").value = b.dataset.szstop; renderSize(); } };
  $("sz-cur").onclick = (e) => {
    const b = e.target.closest("[data-cur]");
    if (!b) return;
    S.sz.cur = b.dataset.cur;
    try { localStorage.setItem(SZ_KEY, JSON.stringify(S.sz)); } catch { /* per-viewer */ }
    renderSize();
  };
}

// ---- Trade deck (doc 73 steps 0–1): under the chart, only what the header and the ribbon do not already show — the
// nearest level above and below price with the distance in points and ATR(15M), and a news countdown inside two hours.
// Display only; tapping a level selects it.
function deckLevels() {
  const out = [];
  for (const f of S.day.facts) {
    if (isZone(f) || f.price == null || stateAt(f, S.asOf) !== "active") continue;
    out.push({ price: +f.price, name: MT ? MTF.factTag(f) : f.kind, id: f.id });
  }
  const r = S.exch ? null : Sessions.asianRanges(S.day.bars["15M"] || [], S.asOf - 86400, S.asOf).filter((x) => x.high !== null).pop();
  if (r) {
    const tag = r.state === "forming" ? "Asia H (forming)" : "Asia H";
    out.push({ price: +r.high, name: tag, id: null }, { price: +r.low, name: tag.replace("H", "L"), id: null });
  }
  // an exchange market's own levels, as gold's Asian range (owner 7 Dec 2026: the NIFTY footer was empty): the day's
  // opening range and the previous day's high / low / close
  if (S.exch) {
    const words = innerWidth <= 760 ? plainLevel : (n) => n, lv = exchLevels(S.asOf), today = lv.map((x) => istDay(x.from)).sort().pop();
    for (const x of lv.filter((y) => istDay(y.from) === today)) {
      if (x.kind === "pd") out.push({ price: x.h, name: words("PDH"), id: null }, { price: x.l, name: words("PDL"), id: null }, { price: x.c, name: words("PDC"), id: null });
      else out.push({ price: x.h, name: words(`${x.name} H`), id: null }, { price: x.l, name: words(`${x.name} L`), id: null });
    }
  }
  return out;
}

// The phone sheet's one line at Peek (sheet.js, mockup 91): your trade, or the two nearest levels; a ready setup or a
// closed trade lights it (it never moves the sheet by itself)
function peekLine() {
  if (!S.day) return "";
  const n = (v) => (+v).toFixed(DP), p = S.posNow;
  if (p && (S.posAll || []).length > 1) {
    const money = (q) => q.pnlInr != null ? inr(q.pnlInr) : q.pnl != null ? usd(q.pnl) : "";
    return S.posAll.map((q) => `<b class="${q.side === "long" ? "up" : "down"}">${WSYM[q.wallet] || ""} ${q.side === "long" ? "BUY" : "SELL"}</b> <span class="n">${esc(q.qty)}</span> ` +
      `<b class="${(q.pnl || 0) >= 0 ? "up" : "down"}">${money(q)}</b>`).join(" · ");
  }
  if (p) {
    const sign = p.side === "long" ? 1 : -1, stop = p.stop != null ? +p.stop : null, risk = stop != null ? Math.abs(p.entry - stop) : null;
    const pts = p.px == null ? null : sign * (p.px - p.entry), rr = pts != null && risk ? pts / risk : null;
    return `<b class="${p.side === "long" ? "up" : "down"}">${p.side === "long" ? "▲ LONG" : "▼ SHORT"}</b> <span class="n">${esc(p.qty)} @ ${n(p.entry)}</span>` +
      (rr != null ? ` <b class="${rr >= 0 ? "up" : "down"}">${rr >= 0 ? "+" : "−"}${Math.abs(rr).toFixed(1)}R</b>` : pts != null ? ` <b class="${pts >= 0 ? "up" : "down"}">${pts >= 0 ? "+" : "−"}${Math.abs(pts).toFixed(DP)} pts</b>` : "") +
      (stop != null ? ` <span class="mute">SL ${n(stop)}</span>` : "");
  }
  const pp = paperLine();
  if (pp) return pp;
  // doc 102 stage 2 (phone): a live setup's phase and next action take the peek line; a tap opens the sheet with its chip
  const top = coachOn() && S.coach && !S.coach.error ? COACH.top(S.coach) : null, su = top && top.setup;
  if (su && su.phase) {
    const now = (su.now || "").length > 70 ? su.now.slice(0, 69) + "…" : su.now || "";
    return `<b class="cph ${esc(su.phase)}">${COACH.PHASE[su.phase] || esc(su.phase)}</b> ${esc(su.name)} ${su.side === "long" ? "▲" : "▼"} <span class="mute">${esc(now)}</span>`;
  }
  const ref = S.ref;
  if (ref == null) return '<span class="mute">No open position</span>';
  const lv = deckLevels(), up = lv.filter((l) => l.price > ref).sort((a, b) => a.price - b.price)[0], dn = lv.filter((l) => l.price < ref).sort((a, b) => b.price - a.price)[0];
  const one = (l, d) => (l ? `<span class="ar ${d}">${d === "up" ? "▲" : "▼"}</span> <span class="n">${n(l.price)}</span> ${esc(l.name)}` : "");
  return [one(up, "up"), one(dn, "dn")].filter(Boolean).join(" · ") || '<span class="mute">No open position · no level near the price</span>';
}
let sheetWas = { pos: null, ready: null };
function sheetPeek() {
  if (typeof Sheet === "undefined") return;
  Sheet.peek(peekLine());
  const top = coachOn() && S.coach ? COACH.top(S.coach) : null, ready = top && top.stage === "ready" ? JSON.stringify([top.setup && top.setup.name, top.stage]) : null;
  if (ready && ready !== sheetWas.ready) Sheet.ring("hold");
  if (sheetWas.pos && !S.posNow && S.mode === "live") Sheet.ring(sheetWas.pos.pnl != null && sheetWas.pos.pnl < 0 ? "stop" : "go");
  sheetWas = { pos: S.posNow || null, ready };
}

function renderDeck() { renderDeckOnly(); sheetPeek(); }
function renderDeckOnly() {
  const el = $("deck");
  if (!el) return;
  const pick = S.day && S.pick ? candleCard(S.pick, S.pickTf || S.tf) : "";
  if (S.day && S.posNow) { el.hidden = false; el.innerHTML = pick + (S.posAll || [S.posNow]).map(positionCard).join("") + hedgeNote(); return; }  // in a trade: the card replaces the deck
  const ref = S.ref, atr = S.atr15 ? +S.atr15 : null;
  if (!S.day || ref == null) { el.hidden = true; return; }
  el.hidden = false;
  const lv = deckLevels();
  const up = lv.filter((l) => l.price > ref).sort((a, b) => a.price - b.price)[0];
  const dn = lv.filter((l) => l.price < ref).sort((a, b) => b.price - a.price)[0];
  const row = (l, dir) => {
    if (!l) return `<div class="lv"><span class="ar ${dir}">${dir === "up" ? "▲" : "▼"}</span><span class="nm">no active level ${dir === "up" ? "above" : "below"}</span></div>`;
    const d = l.price - ref;
    return `<div class="lv${l.id && l.id === S.sel ? " sel" : ""}"${l.id ? ` data-fid="${esc(l.id)}"` : ""} title="${esc(`${l.name} ${l.price.toFixed(DP)} · ${d >= 0 ? "+" : "−"}${Math.abs(d).toFixed(DP)} from ${ref.toFixed(DP)}`)}">` +
      `<span class="ar ${dir}">${dir === "up" ? "▲" : "▼"}</span><b>${l.price.toFixed(DP)}</b><span class="nm">${esc(l.name)}</span>` +
      `<span class="ds">${d >= 0 ? "+" : "−"}${Math.abs(d).toFixed(DP)}${atr ? ` · ${(Math.abs(d) / atr).toFixed(1)} ATR` : ""}</span></div>`;
  };
  const n = CLK.news, left = n && n.scheduled_ms ? n.scheduled_ms / 1000 - S.asOf : null;
  const news = left != null && left > 0 && left <= 7200 ? `<span class="nw" title="${esc(n.name)}">📅 ${esc(n.name.length > 18 ? n.name.slice(0, 17) + "…" : n.name)} ${Sessions.dur(left)}</span>` : "";
  // Trading view in Live: the coach's verdict replaces the level rows (they live in its FOCUS beat now, doc 82 §7)
  const cd = coachOn() && S.coach && !S.coach.error ? COACH.compact(S.coach, DP) : "";
  const ot = othersOn() ? COACH.others(S.coachOthers, AppLinks.at) : "";
  const own = coachOn() ? COACH.trades(S.trades.filter((t) => t.state !== "waiting" && !t.id.startsWith("rsi5232|")), CMD.key, AppLinks.rehost) : "";  // RSI 52/32 has its paper card here
  const away = othersOn() ? COACH.tradesElsewhere(S.trades, CMD.key, AppLinks.rehost) : "";
  el.innerHTML = pick || `${paperCards()}${own}${ot}${away}${news ? `<div class="dk1">${news}</div>` : ""}${cd || `${row(up, "up")}${row(dn, "dn")}`}`;
}

// ---- the RSI 52/32 paper trade, as it runs (owner 7 Dec 2026: "I can't see what the paper trade is doing, how the
// option premium is behaving, how RSI is doing"). The server's /api/rsi5232/now: each version's position at the
// latest real option prices (the story's own), charges to open and close it now, days held, the roll — and RSI(14) 1H.
async function loadPaper() {
  if (!S.exch || S.mode !== "live") { if (S.paper) { S.paper = null; layoutVolume(); renderDeck(); } return; }
  try {
    const d = await (await fetch("/api/rsi5232/now")).json();
    S.paper = d && !d.error ? d : null;
  } catch { /* keep the last answer */ }
  $("rsi-row").hidden = !S.paper;
  layoutVolume(); render();
}
const pnlCls = (v) => (v > 0 ? "up" : v < 0 ? "dn" : "");
const inrS = (v) => `${v < 0 ? "−" : "+"}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`;
function paperOpen() { return S.paper ? S.paper.versions.filter((v) => v.status === "open") : []; }
function rsiNow() { const r = S.paper && S.paper.rsi; return r && r.length ? r[r.length - 1] : null; }
function paperLine() {
  if (innerWidth <= 760 && S.view === "analysis") return "";  // Analysis is the market only: a trade stands in Trading and in Story
  if (innerWidth <= 760 && typeof Story !== "undefined" && Story.on() && Legs.on()) return '<span class="mute">Pull up for every step, each option and the money day by day.</span>';
  const id = typeof Legs !== "undefined" ? Legs.shown() : null, mine = id && Legs.on() && Legs.mineOf(id);
  if (mine && mine.ends) return `${innerWidth <= 760 ? "<b>Nothing for you to do.</b> " : ""}<span class="mute">${esc(innerWidth <= 760 ? mine.ends.replace(/, ([^,]+) or when every leg has closed by its own rule\.$/, " or $1.") : mine.ends)}</span>`;  // two lines on a phone: each option's own row says its stop. Its name and money stand under the candles: here what ends it
  if (innerWidth <= 760 && typeof Legs !== "undefined" && Legs.idle()) return '<b>Nothing for you to do.</b> <span class="mute">No trade is open.</span>';
  if (innerWidth <= 760 && mine && mine.state === "over") return `<b>Finished for today.</b> <span class="mute">${esc(mine.say)}</span>`;
  const v = id ? paperOpen().find((x) => x.story === id) : paperOpen()[0];  // the trade picked under the candles (doc 116-3)
  if (!v) {  // no RSI 52/32 trade: this market's first open builder or paper trade
    const t = S.mode === "live" && ((id && Legs.mineOf(id)) || S.trades.find((x) => x.market === CMD.key && x.state === "open"));
    return t ? `<b>📄 ${esc(t.name)}</b>${t.inr == null ? "" : ` · <b class="${COACH.cls(t.inr)}">${COACH.inr(t.inr)}</b>`}` : "";
  }
  const s = v.legs.find((l) => l.role === "sold");
  const r = rsiNow();
  const nm = `${Number(s.strike).toLocaleString("en-IN")} ${s.typ === "PE" ? "put" : "call"}`;  // short: the line fits a 360 px phone
  return `<b>📄 ${esc(nm)}</b> <span class="n">${s.open_px.toFixed(2)}→${s.price != null ? s.price.toFixed(2) : "—"}</span>` +
    (v.net_inr != null ? ` · <b class="${v.net_inr >= 0 ? "up" : "down"}">${inrS(v.net_inr)}</b>` : "") + (r ? ` <span class="mute">RSI ${r[2].toFixed(1)}</span>` : "");
}
function paperCards() {
  if (!S.paper) return "";
  const r = rsiNow(), up = S.paper.upper, lo = S.paper.lower;
  const hm2 = (ms) => new Date(ms + 19800000).toISOString().slice(11, 16);
  const d2 = (ms) => new Date(ms + 19800000).toUTCString().slice(5, 11);
  return S.paper.versions.map((v) => {
    const head = `<div class="ph"><b>RSI 52/32 v${esc(v.version)} · paper</b>`;
    if (v.status !== "open") {
      const why = v.status === "sat_out" ? `Flat. It sat out the last signal: it came only ${v.gap_days} day${v.gap_days === 1 ? "" : "s"} after the one before (v0.2 skips quick flips). It waits for the next signal.`
        : "Flat — waiting for the next signal.";
      return `<div class="pcard paper">${head}</div><div class="flatv">${esc(why)}</div></div>`;
    }
    const put = v.side === "PE";
    const legs = v.legs.map((l) => {
      const shut = S.live && S.live.open === false;  // after the close the latest quote is the last price, said so
      const src = l.src ? (shut ? "last price" : String(l.src).startsWith("kotak") ? "live Kotak" : l.src) + (l.at_ms ? ` ${hm2(l.at_ms)}` : "") : "no live price";
      const mv = l.price != null ? l.price - l.open_px : null;
      return `<div class="pl"><span class="tag ${l.role === "sold" ? "sell" : "buy"}">${l.role === "sold" ? "SOLD" : "BOUGHT"}</span>` +
        `<span><b>${esc(l.name)}</b><br><small>in ${l.open_px.toFixed(2)} → now ${l.price != null ? `<b>${l.price.toFixed(2)}</b>` : "—"} ${mv != null ? `(${mv >= 0 ? "+" : "−"}${Math.abs(mv).toFixed(2)})` : ""} · ${esc(src)}</small></span>` +
        `<b class="${pnlCls(l.pnl_pts)}">${l.pnl_pts != null ? `${l.pnl_pts >= 0 ? "+" : "−"}${Math.abs(l.pnl_pts).toFixed(2)}` : "—"}</b></div>`;
    }).join("");
    const k = v.legs.find((l) => l.role === "sold");
    const next = S.asOf ? candleClose("1H", Date.now() / 1000) : null;
    const plain = `${put ? "You sold a put" : "You sold a call"} and bought a cheaper one as insurance. The trade makes money while NIFTY stays ` +
      `${put ? "above" : "below"} ${Number(k.strike).toLocaleString("en-IN")} and the sold option gets cheaper.`;
    const rsiTxt = r ? `RSI (1H) now <b>${r[2].toFixed(1)}</b>. The trade ends when a 1H candle closes with RSI ${put ? `below ${lo}` : `above ${up}`}` +
      `${next ? ` — next 1H close in ${cdFmt(next - Date.now() / 1000)}` : ""}.` : "RSI: no data yet.";
    return `<div class="pcard paper">${head}<span class="mute"> · ${put ? "PUT" : "CALL"} side since ${d2(v.since_ms)} ${hm2(v.since_ms)} · day ${v.days_held + 1}</span></div>${legs}` +
      `<div class="tot"><span>Before charges <b class="${pnlCls(v.gross_pts)}">${v.gross_pts != null ? `${v.gross_pts >= 0 ? "+" : "−"}${Math.abs(v.gross_pts).toFixed(2)} pts` : "—"}</b> · charges ${v.costs_pts.toFixed(2)} pts</span>` +
      `<span>After charges <b class="${pnlCls(v.net_inr)}">${v.net_inr != null ? inrS(v.net_inr) : "—"}</b></span></div>` +
      `<div class="why">${esc(plain)}</div><div class="why">${rsiTxt}</div>` +
      `<div class="why">The insurance moves to next month on ${esc(new Date(v.roll_day + "T12:00:00Z").toUTCString().slice(0, 11))} at 15:15. ` +
      `<a href="./?mode=live&story=${encodeURIComponent(v.story)}">Its story ↗</a></div></div>`;
  }).join("");
}
function drawRsi(data) {
  const R = S.paper && S.paper.rsi, sec = (TFS.find(([n]) => n === S.tf) || [])[1] || 0;
  if (!R || !R.length || !S.rsiOn || sec > 3600) { rsiSeries.setData([]); return; }
  let i = 0;
  const out = [];
  for (const d of data) {  // each candle: RSI of the last 1H candle closed by this candle's end
    const end = (d.time - IST + sec) * 1000;
    while (i + 1 < R.length && R[i + 1][1] <= end) i++;
    if (R[i][1] <= end) out.push({ time: d.time, value: R[i][2] });
  }
  rsiSeries.setData(out);
}

// ---- Other markets' setups (owner 18 Nov): in Live, in both views, a ready / forming / open setup on another market
// shows as one line at the top of the deck and of the side panel, linked to that market's Trading view.
S.coachOthers = null;
S.trades = [];  // every strategy trade the coach on Today knows (coach/trades.py): builder rules, RSI 52/32, paper engines
function loadTrades() {
  if (!othersOn() || document.hidden) return;
  fetch("/api/coach/trades").then((r) => r.json()).then((d) => {
    const was = JSON.stringify(S.trades);
    if (d.trades && !(d.error && S.trades.length)) S.trades = d.trades;
    if (JSON.stringify(S.trades) !== was) { renderOthers(); renderCoach(); renderDeck(); scheduleSessions(); }
  }).catch(() => {});
}
function othersOn() { return COOK && S.mode === "live"; }
function loadOthers() {
  if (!othersOn() || document.hidden) return;
  fetch("/api/coach/others").then((r) => r.json()).then((d) => {
    const was = JSON.stringify(S.coachOthers);
    S.coachOthers = d;
    if (JSON.stringify(d) !== was) { renderOthers(); renderDeck(); }
  }).catch(() => {});
}
function renderOthers() {
  const el = $("coachothers");
  if (!el) return;
  el.hidden = !othersOn();
  el.innerHTML = othersOn() ? COACH.others(S.coachOthers, AppLinks.at, !S.trades.some((t) => t.state === "open" && t.market !== CMD.key)) + COACH.tradesElsewhere(S.trades, CMD.key, AppLinks.rehost) : "";
}

// ---- Decision coach (82_DECISION_COACH_C1_PLAN.md §7, coach.js): Trading view in Live only. /api/coach is computed once
// a minute on the server; the page asks every 20 s. The full card sits in the side panel's top, its verdict in the deck,
// the top setup's entry / SL / target on the chart, and an open trade's plan steps in the position card.
S.coach = null;
function coachOn() { return COOK && TVOK && S.view === "trading" && S.mode === "live"; }

function loadCoach() {
  if (!coachOn() || document.hidden) return;
  fetch("/api/coach").then((r) => r.json()).then((d) => {
    const was = JSON.stringify(COACH.lines(S.coach));
    S.coach = d;
    renderCoach();
    renderDeck();
    if (JSON.stringify(COACH.lines(d)) !== was) render();  // the chart lines changed
  }).catch(() => {});
}

function renderCoach() {
  const el = $("coach"), note = $("tvnote");
  if (!el) return;
  const on = coachOn();
  el.hidden = !on;
  if (note) note.hidden = on;
  if (!on) return;
  const own = COACH.trades(S.trades, CMD.key, AppLinks.rehost), busy = S.trades.some((t) => t.market === CMD.key && t.state === "open");
  const more = el.querySelector("details.cmore"), paper = document.body.classList.contains("haslegs") ? paperCards() : "";  // with the leg rows the deck's paper card stands here, so the candles keep their height
  el.innerHTML = own + (paper ? `<details class="cmore"${more && more.open ? " open" : ""}><summary>The rule's own numbers: RSI, charges, insurance date</summary>${paper}</details>` : "") + COACH.render(busy && S.coach ? { ...S.coach, none: null } : S.coach, DP);
}

function coachLines() {
  S.coachSegs = null;
  if (!coachOn() || !S.coach) return;
  const coach = S.clear ? { cards: (S.coach.cards || []).filter((c) => c.setup.stage === "open") } : S.coach;  // cleared: a running trade only
  const shown = S.al.mark && !S.al.mark.pending ? (S.al.mark.levels || []).map(Number) : [];  // an alert's own named line wins
  // owner 1 Dec (doc 102): the coach's levels start at the setup's candle (its entry candle once in the trade) and are named
  // on the line with the strategy; only the axis label stays on the price scale. No candle known: the old full-width line.
  const top = COACH.top(coach), su = top && top.setup, from = su && su.at_ms ? Math.floor(su.at_ms / 1000) : null;
  const lines = COACH.lines(coach).filter((x) => !shown.includes(x.price));
  if (from != null && lines.length) S.coachSegs = { from, lines, name: su.name, side: su.side, open: su.stage === "open" };
  for (const l of lines) {
    S.lines.push(candles.createPriceLine({ price: l.price, color: l.color, lineWidth: 1, lineStyle: l.style, axisLabelVisible: true,
      lineVisible: from == null, title: from == null ? l.title : "" }));
    S.lineTips.push({ price: l.price, tip: `${l.title} ${l.price.toFixed(DP)} (decision coach, ${su.name})` });
  }
}

// ---- Multi-timeframe regime panel (mtf.js): the regime rows known at the replay time, grouped by role. Timeframes
// the regime definition does not cover say so; nothing is inferred. Live and Replay read the same row shape (Live's are
// built by the server from closed candles only). A row click switches the chart timeframe like a tab.
const REG_LABEL = { trending_up: "▲ trending up", trending_down: "▼ trending down", transition_up: "↗ transition up",
  transition_down: "↘ transition down", ranging: "↔ ranging", unknown: "? unknown" };
const ALIGN_ICON = { aligned_bullish: "▲▲▲", aligned_bearish: "▼▼▼", context_up_intraday_pausing: "▲▲↔",
  context_down_intraday_pausing: "▼▼↔", context_ranging: "↔", mixed: "≠", insufficient: "?" };

const DATA_STATE = { chart_unavailable: "chart data unavailable", not_implemented: "regime not implemented",
  pending: "computing…", invalid_source: "insufficient / invalid source", validated: "validated" };
const BREAK_TXT = (e) => `${e.label}${e.direction === "up" ? "↑" : "↓"}`;

// regime-0.2 rows (4H / 1H / 15M, frozen) win over regime-0.3 rows of the same timeframe (identical by construction);
// regime-0.3 adds 5M / 30M. Covered timeframes without served rows are `pending`, never inferred.
function regimeDay() {
  const m = S.day.mtf, ready = m && m.status === "ready";
  const regime = { ...(ready ? { ...m.regime, ...(m.regime_x || {}) } : {}), ...S.day.regime };
  const pendingTfs = MTF.COVERED.filter((tf) => !(tf in regime) && !(m && m.status === "error"));
  // R4: stale detection needs the timeframe's closed bars; a covered timeframe without a chart tab (30M removed by
  // the viewer) gets them derived here for the panel only — closed buckets, as for a tab, and no tab is added.
  const bars = { ...S.day.bars };
  if (ready && m.bars_1d && !bars["1D"]) {  // the CME trading day (doc 72): served closed days + today's from 1H
    const tmp = { bars: { ...S.day.bars }, mtf: m };
    deriveDay(tmp);
    bars["1D"] = tmp.bars["1D"];
  }
  for (const tf of MTF.COVERED) {
    if (bars[tf] || !(tf in MTF.TF_SEC)) continue;
    const tmp = { bars: { ...S.day.bars }, mtf: S.day.mtf };
    deriveTf(tmp, tf, MTF.TF_SEC[tf]);
    bars[tf] = tmp.bars[tf];
  }
  return { day: { ...S.day, regime, bars }, pendingTfs, ready, error: m && m.status === "error" ? m.error : null };
}

// regime-0.3 rows (5M / 30M): a latest row newer than its part's last check is resumable output not yet verified
function rowUnverified(r) {
  if (r.status !== "closed" && r.status !== "stale") return false;
  const fromMtf = EX && !(r.tf in S.day.regime) && S.day.mtf && S.day.mtf.status === "ready";
  return !!(fromMtf && !ExecSel.verified(S.day.mtf, "regime:" + r.tf, { at_ms: r.at * 1000 }));
}

function renderRegime() {
  const el = $("regime");
  if (!MT) { el.innerHTML = '<div class="note">Multi-timeframe panel unavailable: restart the viewer to serve mtf.js.</div>'; return; }
  const live = S.mode === "live";
  const rd = regimeDay();
  const rows = MTF.rows(rd.day, S.asOf, { mode: S.mode, feedState: S.feedState, pendingTfs: rd.pendingTfs });
  const al = MTF.alignment(rows);  // legacy context rule: Execution refinement context tags and zsu-0.1 still use it
  const bias = renderBias(rows);  // bias-0.1: the panel's one direction result
  const flips = MTF.flips(rd.day.regime, S.asOf, MTF.COVERED).slice(0, 4);
  const selSec = (TFS.find(([n]) => n === S.tf) || [])[1];
  const hm = (t) => fmt(t).slice(11, 16);
  const dur = (s) => (s >= 3600 ? `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m` : `${Math.max(0, Math.ceil(s / 60))}m`);
  const words = (l) => l.replace("_", " ");
  // one line per timeframe (doc 37): the label and the bias vote; the details (run, volatility, ATR, bar times,
  // structure) are in the row's tooltip
  const strip = (h) => h.replace(/<[^>]*>/g, "").replace(/\s+/g, " ").trim();
  const row = (r) => {
    let body, det;
    const ds = MTF.dataState(r, rd.day);
    if (r.status === "unavailable") {
      const lb = EX ? ExecSel.latestBreak(S.day.mtf, r.tf, S.asOf, S.exec) : null;
      const sv = EX ? ExecSel.versionLabel(S.exec) : "";
      const struct = EX && S.meta.mtf && S.meta.mtf.struct_tfs.includes(r.tf)
        ? (lb ? `<small>structure ${sv}: <span class="evt ${lb.direction}">${BREAK_TXT(lb)}</span> ${hm(lb.at_ms / 1000)}${lb.qualifier ? " · " + words(lb.qualifier) : ""}${ExecSel.verified(S.day.mtf, "struct:" + r.tf, lb) ? "" : " · unverified"}</small>`
          : `<small>structure ${sv}: ${S.day.mtf && S.day.mtf.status === "ready" ? "no break yet" : DATA_STATE.pending}</small>`) : "";
      body = `<span class="badge unknown">${DATA_STATE[ds]}</span>`;
      det = `no regime for ${r.tf} (regime covers ${MTF.COVERED.join(" · ")})${struct ? " · " + strip(struct) : ""}`;
    } else if (r.status === "pending") {
      body = `<span class="badge unknown">${DATA_STATE.pending}</span>`;
      det = "regime-0.3 rows not served yet";
    } else if (r.status === "missing") {
      body = '<span class="badge unknown">no closed bar yet</span>';
      det = "";
    } else {
      const stale = r.status === "stale" ? ` <span class="badge stale">stale</span>` : "";
      const flip = r.flipped ? ` <span class="badge flip">changed</span>` : "";
      const unv = rowUnverified(r)
        ? ` <span class="badge unv" title="resumable output newer than the last check of regime:${r.tf}">unverified</span>` : "";
      const why = r.status !== "stale" ? "" : r.staleReason === "feed" ? " · Live feed not current" : " · a newer bar closed without a label";
      const age = MTF.age ? MTF.age(r, S.asOf) : "";
      body = `<span class="badge ${r.label}" title="${MTF.LABEL_HELP[r.label] || ""}">${REG_LABEL[r.label] || words(r.label)}</span>` +
        `${age ? ` <small class="age" title="this label has held for ${age}${r.prev ? `; before it: ${words(r.prev)}` : ""}">${age}</small>` : ""}${stale}${flip}${unv}`;
      det = `${r.runTruncated ? "≥" : ""}${r.runBars} bar${r.runBars === 1 ? "" : "s"}${r.prev ? ` · was ${words(r.prev)}` : ""} · vol ${r.volatility} · ATR ${r.atr ? (+r.atr).toFixed(DP) : "n/a"}` +
        `\nclosed bar ${hm(r.at)}${why}${r.nextClose ? ` · next close ${hm(r.nextClose)} (in ${dur(r.nextClose - S.asOf)})` : ""}`;
    }
    const v = bias && bias.votes.find((x) => x.tf === r.tf);
    const voteTxt = !v ? "" : `Bias: ${v.vote === "bull" ? "bullish vote"
      : v.vote === "bear" ? "bearish vote" : `no vote · ${Bias.why(v.tf, v).slice(v.tf.length + 1)}`}`;
    const vote = !v ? "" : `<small class="vote ${v.vote || "none"}" data-vote-tf="${r.tf}">${v.vote === "bull" ? "▲ vote" : v.vote === "bear" ? "▼ vote" : "no vote"}</small>`;
    return `<div class="mtfrow ${r.status}${r.sec === selSec ? " sel" : ""}" data-tf="${r.tf}" data-state="${ds}" ` +
      `title="${esc([`${r.tf} · ${DATA_STATE[ds]}`, det, voteTxt, `Click: show ${r.tf} on the chart`].filter(Boolean).join("\n"))}"><b>${r.tf}</b><div>${body}${vote}</div></div>`;
  };
  const degraded = live && MTF.STALE_FEED.includes(S.feedState);
  const offSession = live && S.live && !S.live.open;
  const mode = live ? (degraded ? `Live · feed ${S.feedState.toLowerCase()} · labels may lag the market`
    : offSession ? `Live · spot session closed · labels as of the last session bar ${S.live.lastSessionClose ? fmt(S.live.lastSessionClose).slice(5) : "—"}; off-session prices are not in them`
    : "Live · labels from closed candles only (ungated)") : `Replay · as of ${fmt(S.asOf).slice(5)}`;
  const legacyTxt = `${al.title}${al.state === "insufficient" ? ` (${al.detail})` : ""}`;
  // which regime build each voting label comes from (regimeDay: the facts build's timeframes override the regime-0.3 rows)
  const src = bias && S.meta && S.meta.mtf ? (() => {
    const own = bias.config.tfs.filter((tf) => tf in (S.day.regime || {})), rest = bias.config.tfs.filter((tf) => !own.includes(tf));
    return [own.length ? `${own.join("·")} ${S.meta.regime_version}` : "", rest.length ? `${rest.join("·")} ${S.meta.mtf.regime_version}` : ""]
      .filter(Boolean).join(", ") + (own.length && rest.length ? ` (${S.meta.mtf.regime_version} uses the ${S.meta.regime_version} rules)` : "");
  })() : "";
  // the headline is the answer; how it was reached (rule, sources, mode, the legacy rule) is behind its ⓘ (doc 37)
  const votes = bias ? bias.votes.filter((x) => x.vote === (bias.direction === "long" ? "bull" : "bear")).length : 0;
  const hint = (html) => `<span class="hint" tabindex="0" aria-label="How this is reached">ⓘ<span class="hintpop">${html}</span></span>`;
  el.innerHTML = traderView(rows, rd) + (bias
    ? `<div class="mtfsum bias ${bias.direction}"><div class="t"><span>${bias.direction === "long" ? "▲ BULLISH bias" : bias.direction === "short" ? "▼ BEARISH bias" : "WAIT"}` +
      `${bias.direction === "long" || bias.direction === "short" ? ` <small class="cnt">${votes}/${bias.config.tfs.length}</small>` : ""}</span>` +
      hint(`<small>${esc(bias.reason)}</small>` +
      `<small>Bias ${Bias.VERSION} · ${bias.config.mode === "ALL" ? "All agree" : "Majority"} of ${bias.config.tfs.join(" · ")} · labels below: ${src}</small>` +
      `<small class="mtfmode">${mode}</small>` +
      `<small class="legacy" title="The earlier fixed rule (4H / 1H / 15M pattern). The Execution refinement context tags and zsu-0.1 setups still use it.">` +
      `Legacy context rule (fixed ${al.used.join("·")}; used by Execution refinement context tags and zsu-0.1) — a different rule, not the trade direction: <b>${esc(legacyTxt)}</b></small>`) + `</div></div>`
    : `<div class="mtfsum ${al.state}"><div class="t"><span><span class="ic">${ALIGN_ICON[al.state]}</span> ${al.title}</span>` +
      hint(`<small>${al.detail}</small><small>Summary uses ${al.used.join(" · ")} · not covered: ${al.notCovered.join(", ")}</small>` +
      `<small class="mtfmode">${mode}</small>`) + `</div></div>`) +
    MTF.GROUPS.map((g) => `<div class="mtfgroup">${g.name}</div>` +
      g.tfs.map((tf) => row(rows.find((r) => r.tf === tf))).join("")).join("") +
    `<details class="why mtfflips"><summary>Label changes, last 4 h (${flips.length})</summary>${flips.length
      ? flips.map((f) => {
        const ok = !EX || ExecSel.regimeVerified(S.day.mtf, f.tf, f.at, Object.keys(S.day.regime));
        return `<div class="${ok ? "" : "unverified"}"><small>${hm(f.at)}</small> <b>${f.tf}</b> ${words(f.from)} → ` +
          `<span class="badge ${f.to}" title="${MTF.LABEL_HELP[f.to] || ""}">${words(f.to)}</span>` +
          `${ok ? "" : ` <span class="badge unv" title="resumable output newer than the last check of regime:${f.tf}">unverified</span>`}</div>`;
      }).join("")
      : '<small class="mute">none</small>'}</details>` +
    `<small class="mtfnote"><b>Engine:</b> ${S.day.mtf && S.day.mtf.regime_engine === "naming-0.1"
      ? "trader-structure-0.2 (new engine) · labels regime-n0.1 · every row and the bias votes"
      : "struct-0.1 (old engine) · labels regime-0.2 (4H / 1H / 15M) and regime-0.3 (30M / 5M)"}</small>` +
    `<small class="mtfnote">Labels classify structure on closed bars; they are not forecasts of the next candle. Hover a label for its rule, a row for its details.</small>` +
    (rd.error ? `<div class="note">regime-0.3 / struct-0.1 unavailable: ${esc(rd.error)}</div>` : "");
  el.onclick = (e) => { const r = e.target.closest("[data-tf]"); if (r) selectTfFromPanel(r.dataset.tf); };
  renderExec(rd);
}

// ---- Trader view (doc 72 §3–§5): the panel in one sentence, the agreement meter and where the price sits in yesterday's
// and the last five trading days' range. Display only, from the panel's own rows and closed bars at the replay time.
function traderToday(asOf) {
  const open = MTF.tradingDayOpen(asOf);
  const m1 = ((S.day.bars || {})["1M"] || []).filter((b) => b.t >= open && b.ct <= asOf);
  const f = S.mode === "live" && S.day.forming && S.day.forming["1M"] && S.day.forming["1M"].t >= open ? S.day.forming["1M"] : null;
  const all = f ? [...m1, f] : m1;
  if (!all.length) return { today: null, price: null };
  return { today: { open: +all[0].o, high: Math.max(...all.map((b) => +b.h)), low: Math.min(...all.map((b) => +b.l)) },
    price: +all[all.length - 1].c };
}

function locBar(p, label, extra) {
  const pct = (p.pos * 100).toFixed(0), side = p.zone === "above" ? "▶" : p.zone === "below" ? "◀" : "";
  return `<div class="tloc"><small>${label}</small><div class="lbar" title="${esc(`${label}: low ${p.lo.toFixed(DP)} · high ${p.hi.toFixed(DP)}`)}">` +
    `<span class="lz"></span><span class="lmark ${p.zone}" style="left:${pct}%">${side}</span></div>` +
    `<small class="lw ${p.zone}">${MTF.ZONE_WORD[p.zone]}${p.zone === "above" || p.zone === "below" ? "" : ` · ${pct}%`}${extra || ""}</small></div>`;
}

function traderView(rows, rd) {
  if (!MT || !MTF.summary) return "";
  const sm = MTF.summary(rows), mt = MTF.meter(rows);
  const { today, price } = traderToday(S.asOf);
  const loc = MTF.location(((rd.day.mtf || {}).bars_1d) || (S.day.mtf || {}).bars_1d || [], price, S.asOf, today);
  const meter = mt.score == null ? '<small class="mute">Agreement: no labels yet</small>'
    : `<div class="tmeter" title="${esc(`Weighted: ${Object.entries(MTF.METER_WEIGHTS).map(([t, w]) => `${t}×${w}`).join(" ")} · trending 1, transition ½, ranging 0` +
      (mt.missing.length ? ` · no label: ${mt.missing.join(", ")}` : ""))}"><div class="mbar"><span class="mmark" style="left:${(mt.score + 100) / 2}%"></span></div>` +
      `<small><b class="${mt.score > 0 ? "up" : mt.score < 0 ? "down" : ""}">${mt.word}</b> · ${mt.down} down · ${mt.up} up of ${mt.used.length} (score ${mt.score > 0 ? "+" : ""}${mt.score})</small></div>`;
  const vsOpen = loc && loc.todayOpen != null ? ` · ${price >= loc.todayOpen ? "above" : "below"} today's open ${loc.todayOpen.toFixed(DP)}` : "";
  const locs = loc ? locBar(loc.yesterday, `Yesterday${loc.yesterday.day ? ` (${loc.yesterday.day.slice(5)})` : ""}`, vsOpen) +
    locBar(loc.week, `Last ${loc.week.days} days`) : '<small class="mute">Range: no closed 1D bar yet</small>';
  biasRibbon(rows, mt);
  return `<div class="tview"><div class="tsum ${sm.big}">${esc(sm.text)}</div>${meter}${locs}${recordBlock()}</div>`;
}

// ---- Command bar (doc 73): GOLD ▾ market sheet, the ● LIVE ⚡ chip (one tap Live ⇄ Replay), ☰ menu sheet and the
// bias ribbon above the chart. They drive the existing controls (mode buttons, tick toggle, drawers, side tab); nothing
// here owns state of its own except which sheet is open.
const CMD = { key: "xau", NAMES: { xau: "GOLD", xag: "SILVER", natgas: "NATGAS", cl: "CRUDE", btc: "BTC", eth: "ETH", nifty: "NIFTY" } };
const ARW = { up: "▲", turning_up: "↗", neutral: "↔", turning_down: "↘", down: "▼", na: "·" };
const CLK_KEY = "sentinel.clockzone";
// an exchange market keeps its own clock zone (IST unless changed there): gold's NY choice must not follow it to NSE
const clkKey = () => (S.exch ? `${CLK_KEY}.${CMD.key}` : CLK_KEY);
const CLK = { zone: (() => { try { const v = +localStorage.getItem(CLK_KEY); return Number.isInteger(v) && v >= 0 ? v : 0; } catch { return 0; } })(),
  news: null, newsAt: 0, openedAt: 0 };

// Sessions & key times (doc 73 §4): every zone's clock, each session open / closed with its countdown, and today's key
// times in IST and New York time, at the chart clock (Live: now; Replay: the replay time). Display only.
function clockSheet() {
  const t = S.asOf, H = Sessions.hhmm, NY = "America/New_York", IST_TZ = "Asia/Kolkata";
  const now = Sessions.ZONES.map((z) => `<span>${z.short} <b>${H(t, z.tz)}</b></span>`).join("") + '<span>Tokyo <b>' + H(t, "Asia/Tokyo") + "</b></span>";
  const rows = Sessions.board(t).filter((w) => w.start !== null).map((w) =>
    `<tr><td class="${w.on ? "on" : "off"}">${w.on ? "●" : "○"} ${esc(w.short)}</td><td>${H(w.start, IST_TZ)}–${H(w.end, IST_TZ)} <small class="mute">IST</small></td>` +
    `<td class="r">${w.on ? "ends in" : "opens in"} ${Sessions.dur(w.left)}</td></tr>`).join("");
  const c = Sessions.cme(t);
  const key = (label, s, note = "") => s ? `<tr><td>${label}${note ? ` <small class="mute">${note}</small>` : ""}</td><td>${H(s, IST_TZ)}</td><td class="r">${H(s, NY)} NY</td></tr>` : "";
  const day = Sessions.board(t).filter((w) => w.start !== null);
  const at = (id) => (day.find((w) => w.id === id) || {}).start;
  const n = CLK.news;
  const news = n && n.scheduled_ms ? `<tr><td>📅 ${esc(n.name)}</td><td>${H(n.scheduled_ms / 1000, IST_TZ)}</td><td class="r">in ${Sessions.dur(n.scheduled_ms / 1000 - t)}</td></tr>` : "";
  if (!t) { $("clocklist").innerHTML = '<small class="mute">no chart time yet</small>'; return; }
  $("clocklist").innerHTML = `<div class="cknow">${now}</div><table class="ckt"><tr><th>Session</th><th>Hours</th><th></th></tr>${rows}</table>` +
    `<table class="ckt"><tr><th>Key times</th><th>IST</th><th class="r">New York</th></tr>` +
    key("London open", at("london")) + key("NY open", at("newyork")) + key("NY kill zone", at("ny_kz")) +
    key("CME daily close", c.close, "1D candle closes") + key("CME reopen", c.reopen) + news + "</table>" +
    '<div class="msinfo">Analytical session windows, not exchange hours; the CME close is the 1D candle boundary. Holidays are not applied here.</div>';
}

function openClock() {
  CLK.openedAt = performance.now();
  sheet("clocksheet", true);
  clockSheet();
  if (!CLK.newsAt || performance.now() - CLK.newsAt > 300000) {  // cache age only
    CLK.newsAt = performance.now();
    fetch("/api/news/next").then((r) => r.json()).then((d) => { CLK.news = d && d.event; clockSheet(); }).catch(() => {});
  }
}

function biasRibbon(rows, mt) {
  const el = $("biasribbon");
  if (!el) return;
  // the same strip on every market (owner 7 Dec 2026: NIFTY lost it while its labels were still unknown): no score yet
  // says so, and the session part stays
  el.hidden = false;
  if (mt.score == null) {
    el.className = "biasribbon";
    el.innerHTML = `<b>↔ bias: no labels yet</b><span class="tfs"></span>` +
      (() => { const h = S.exch ? exchHeadline() : Sessions.headline(S.asOf); return h.text ? `<span class="sess${h.on ? " on" : ""}">${esc(h.text)}</span>` : ""; })();
    return;
  }
  const cls = mt.score >= 25 ? "up" : mt.score <= -25 ? "down" : "";
  const tfs = ["1D", "4H", "1H", "30M", "15M"].map((tf) => { const r = rows.find((x) => x.tf === tf); return `${tf}${ARW[r ? r.dir : "na"]}`; }).join(" ");
  el.className = `biasribbon ${cls}`;
  el.innerHTML = `<b class="${cls}">${cls === "up" ? "▲" : cls === "down" ? "▼" : "↔"} ${mt.word} ${mt.score > 0 ? "+" : ""}${mt.score}</b>` +
    `<span class="tfs">${tfs}</span><span class="mbar"><span class="mmark" style="left:${(mt.score + 100) / 2}%"></span></span>` +
    (() => { const h = S.exch ? exchHeadline() : Sessions.headline(S.asOf); return h.text ? `<span class="sess${h.on ? " on" : ""}">${esc(h.text)}</span>` : ""; })();
}

// An exchange market's ribbon line from its own calendar (the server's session_start / session_end): the time left in the
// session, or when it opens next. Live only; Replay shows the replay day itself.
function exchHeadline() {
  const L = S.live || {}, now = Date.now() / 1000, tz = "Asia/Kolkata";
  if (S.mode !== "live" || !L.sessStart) return { on: false, text: "" };
  if (L.open && now < L.sessEnd) return { on: true, text: `${S.exchName} open · ${Sessions.dur(L.sessEnd - now)} left` };
  // owner 7 Dec 2026: at 07:14 on a Monday "opens Mon 09:15" → "opens today 09:15" (tomorrow when it is), else the weekday
  const ymd = (t) => new Date(t * 1000).toLocaleDateString("en-CA", { timeZone: tz });
  const day = ymd(L.sessStart) === ymd(now) ? "today" : ymd(L.sessStart) === ymd(now + 86400) ? "tomorrow"
    : new Date(L.sessStart * 1000).toLocaleDateString("en-GB", { weekday: "short", timeZone: tz });
  return { on: false, text: `${S.exchName} closed · opens ${day} ${Sessions.hhmm(L.sessStart, tz)}` };
}

function sheet(id, open) {
  document.querySelectorAll(".msheet").forEach((s) => (s.hidden = s.id !== id || !open));
}

function syncChip() {
  const c = $("livechip");
  if (!c) return;
  const live = S.mode === "live", feed = $("feed"), tp = $("tickpill");
  const fstate = live ? (feed.className || "").replace(/\bfeed\b/, "").trim() : "";
  const shut = live && S.exch && S.live && S.live.open === false;  // an exchange market outside its session (NSE weekend, night)
  c.className = `m-only livechip${live ? " live " + fstate : ""}${shut ? " shut" : ""}`;
  const d = S.day && S.day.date;
  // the clock lives in the chip (the time pill is hidden on a phone in Live): the last closed minute, IST
  // the clock lives in the chip (the time pill is hidden on a phone in Live), in the zone picked by tapping it
  const z = Sessions.ZONES[CLK.zone] || Sessions.ZONES[0];
  c.querySelector(".txt").textContent = live ? (shut ? "CLOSED" : "LIVE") : `⏪ ${d ? d.slice(8, 10) + "-" + d.slice(5, 7) : "REPLAY"}`;
  // IST is the default zone: the label shows only for the others (keeps row 1 on a phone screen)
  $("chipclk").textContent = live && S.asOf ? `${Sessions.hhmm(S.asOf, z.tz)}${z.id === "ist" ? "" : " " + z.short}` : "";
  if (!$("clocksheet").hidden) clockSheet();
  $("chipzap").classList.toggle("off", !tp || tp.hidden || !tp.classList.contains("PRICE_LIVE"));
  c.title = live ? `Live · ${feed.textContent}${tp && !tp.hidden ? " · " + tp.textContent : ""} · tap for Replay` : "Replay · tap for Live";
  const pf = ($("hdr-pf-txt") || {}).textContent || "";
  $("menudot").hidden = !pf || /flat/i.test(pf);
}

async function openMarkets() {
  sheet("mktsheet", true);
  let d;
  try { d = await (await fetch("/api/markets")).json(); } catch (e) { d = { markets: [], error: String(e) }; }
  const rows = (d.markets || []).map((m) => {
    const sc = m.score, cls = sc == null ? "flat" : sc >= 25 ? "up" : sc <= -25 ? "down" : "flat";
    const px = m.price == null ? "—" : (+m.price).toLocaleString("en-IN", { maximumFractionDigits: m.dp });
    const chg = m.chg == null ? "" : `<small class="${m.chg >= 0 ? "up" : "down"}">${m.chg >= 0 ? "+" : "−"}${Math.abs(m.chg).toFixed(m.dp)} (${m.chg >= 0 ? "+" : "−"}${Math.abs(m.chg_pct).toFixed(2)}%)</small>`;
    const ps = m.position;
    const pos = ps ? `<small class="mpos ${+ps.pnl_usdt >= 0 ? "up" : "down"}" title="your open CoinDCX position">● ${ps.side === "long" ? "LONG" : "SHORT"} ${esc(ps.qty)} · ${usd(ps.pnl_usdt)}</small>` : "";
    return `<a class="msrow mkrow${m.key === CMD.key ? " cur" : ""}" href="${AppLinks.at(m.port, "/")}"><span class="mkname"><b>${esc(m.label)}</b>${pos}${COACH.tradeLines(S.trades, m.key)}</span>` +
      `<span class="mkpx">${px} ${chg}</span><span class="mkb ${cls}" title="bias meter (1D ×3 · 4H ×3 · 1H ×2 · 30M · 15M)">${sc == null ? (m.error ? "off" : "—") : `${sc >= 25 ? "▲" : sc <= -25 ? "▼" : "↔"} ${sc > 0 ? "+" : ""}${sc}`}</span></a>`;
  }).join("");
  const charted = new Set((d.markets || []).map((m) => m.key));  // MCX rule markets have no chart: a row that opens the trade's story
  const extra = [...new Set(S.trades.filter((t) => !charted.has(t.market)).map((t) => t.market))].map((k) => {
    const ts = S.trades.filter((t) => t.market === k), url = (ts.find((t) => t.url) || {}).url, tag = url ? "a" : "div";
    return `<${tag} class="msrow mkrow"${url ? ` href="${esc(AppLinks.rehost(url))}"` : ""}><span class="mkname"><b>${esc(ts[0].label)}</b>${COACH.tradeLines(ts, k)}</span><span class="mkpx"></span><span class="mkb flat"></span></${tag}>`;
  }).join("");
  $("mktlist").innerHTML = '<div class="mkhead"><span>Market</span><span>Price · since today\'s open</span><span>Bias</span></div>' +
    (rows + extra || `<small class="mute">markets not available${d.error ? ": " + esc(d.error) : ""}</small>`) +
    `<a class="msrow" href="${AppLinks.home()}"><span>⌂ Home</span><small>every market, strategy and doc</small></a>`;
}

function openMenu() {
  const pf = ($("hdr-pf-txt") || {}).textContent || "";
  const fi = ($("feedfull") || {}).innerText || "", line = ($("feedinfo") || {}).textContent || "";
  $("menulist").innerHTML =
    `<button type="button" class="msrow" data-act="pf"><span>◉ Positions · all markets</span><small>${esc(pf || "—")}</small></button>` +
    `<button type="button" class="msrow" data-act="live"><span>${S.mode === "live" ? "⏪ Replay a day" : "● Back to Live"}</span><small>${S.mode === "live" ? "calendar" : ""}</small></button>` +
    `<a class="msrow" href="${AppLinks.home()}"><span>⌂ Home</span><small>every market, strategy and doc</small></a>` +
    // the phone has no rail, so its sun / moon lives here (owner 16 Dec 2026: "how can I switch to dark mode")
    (typeof TG !== "undefined" ? `<button type="button" class="msrow" data-act="theme"><span>${TG.theme() === "dark" ? "☀ Light mode" : "☾ Dark mode"}</span><small>every page on this device</small></button>` : "") +
    `<div class="msinfo"><b>Feed</b> · ${esc($("feed").textContent)}${$("tickpill").hidden ? "" : " · " + esc($("tickpill").textContent)}` +
    `${line ? "\n" + esc(line) : ""}${fi && fi !== "—" ? "\n" + esc(fi.slice(0, 600)) : ""}</div>`;
  sheet("menusheet", true);
}

function initCommandBar() {
  if (!$("livechip")) return;
  // the chip's clock: tap = next zone, hold = the sessions sheet (desktop: the time pill opens the sheet)
  let hold = null, held = false;
  $("chipclk").addEventListener("pointerdown", () => { held = false; hold = setTimeout(() => { held = true; openClock(); }, 500); });
  ["pointerup", "pointerleave", "pointercancel"].forEach((t) => $("chipclk").addEventListener(t, () => clearTimeout(hold)));
  $("chipclk").addEventListener("contextmenu", (e) => e.preventDefault());
  $("asof").onclick = openClock;
  $("livechip").onclick = (e) => {
    if (e.target.id === "chipclk") {
      if (!held) { CLK.zone = (CLK.zone + 1) % Sessions.ZONES.length; try { localStorage.setItem(clkKey(), String(CLK.zone)); } catch { /* per-viewer */ } syncChip(); }
      return;
    }
    if (e.target.id === "chipzap" && S.mode === "live") { tickToggle(); syncChip(); return; }
    if (e.target.id === "chipcd") { cdPopToggle($("chipcd")); return; }  // the candle closes, not Live ⇄ Replay
    (S.mode === "live" ? $("modeReplay") : $("modeLive")).click();
    setTimeout(syncChip, 50);
  };
  $("mktbtn").onclick = openMarkets;
  $("menubtn").onclick = openMenu;
  $("menulist").onclick = (e) => {
    const b = e.target.closest("[data-act]");
    if (!b) return;
    sheet(null, false);
    if (b.dataset.act === "pf") openDrawer("drawer-pf");
    if (b.dataset.act === "theme") { TG.setTheme(TG.theme() === "dark" ? "light" : "dark"); }
    if (b.dataset.act === "live") (S.mode === "live" ? $("modeReplay") : $("modeLive")).click();
  };
  // a sheet opened by a press-and-hold must not close on that same finger's release (its click lands on the backdrop)
  document.querySelectorAll(".msheet").forEach((s) => (s.onclick = (e) => {
    if (e.target.closest("[data-close]") && !(e.target.classList.contains("msbg") && performance.now() - CLK.openedAt < 600)) sheet(null, false);
  }));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") sheet(null, false); });
  $("biasribbon").onclick = (e) => {
    if (e.target.closest(".sess")) { openClock(); return; }
    S.stab = "now";
    try { localStorage.setItem(STAB_KEY, S.stab); } catch { /* per-viewer only */ }
    applySideTab();
    showInPanel($("regime"));
  };
  syncChip();
  setInterval(syncChip, 1000);
}

// Your closed journal trades of this market (last 90 days) read against the labels known at each entry
// (/api/live/record, context/trader_view.py::record). Cohort counts and sums, fetched only while open, Live only.
const TREC = { open: false, at: 0, data: null, busy: false, days: 90 };
function recordLine(c) {
  if (!c || !c.n) return "0 trades";
  const pnl = Object.entries(c.pnl).map(([cur, v]) => `${v >= 0 ? "+" : ""}${(+v).toFixed(2)} ${cur}`).join(" ");
  return `${c.n} trade${c.n === 1 ? "" : "s"} · ${c.won} won · ${pnl}${c.n_r ? ` · ${c.r >= 0 ? "+" : ""}${(+c.r).toFixed(1)}R (${c.n_r})` : ""}`;
}
function recordBlock() {
  if (S.mode !== "live") return "";
  const d = TREC.data, cohort = (book, k, label) => `<div class="trow ${k}"><span>${label}</span><small>${recordLine(book[k])}</small></div>`;
  const body = !d ? `<small class="mute">${TREC.busy ? "reading your journal…" : "open to read your journal"}</small>`
    : d.status !== "ready" ? `<small class="mute">not available: ${esc(d.error || d.status)}</small>`
    : !d.trades ? '<small class="mute">no closed trades of this market in the window</small>'
    : `<small>By the 4H label at entry (${d.trades} trades):</small>` +
      cohort(d.by_4h, "with", "with 4H") + cohort(d.by_4h, "against", "against 4H") + cohort(d.by_4h, "sideways", "4H sideways") +
      (d.by_4h["no label"].n ? cohort(d.by_4h, "no label", "no 4H label") : "") +
      `<small>By the agreement meter at entry (|score| ≥ 25):</small>` +
      cohort(d.by_meter, "with", "with the meter") + cohort(d.by_meter, "against", "against the meter") +
      cohort(d.by_meter, "sideways", "meter mixed") +
      '<small class="mute">Labels known at each entry minute only. Counts and sums, not a forecast; small samples say little.</small>';
  return `<details class="trec"${TREC.open ? " open" : ""} ontoggle="recordToggle(this.open)"><summary>Your record vs the bias · last ${TREC.days} days</summary>${body}</details>`;
}
function recordToggle(open) {
  TREC.open = open;
  if (!open || TREC.busy || (TREC.data && performance.now() - TREC.at < 300000)) return;  // cache age only, never panel data
  TREC.busy = true;
  fetch(`/api/live/record?days=${TREC.days}`).then((r) => r.json()).catch((e) => ({ status: "error", error: String(e) }))
    .then((d) => { TREC.data = d; TREC.at = performance.now(); TREC.busy = false; renderRegime(); });
}

// ---- Bias (bias.js), shown in the Market context panel: the selected timeframes' labels from that panel's own
// rows at the replay instant, voted ALL or MAJORITY; the panel's headline and each row's vote mark. Display only. The
// selection is a per-viewer convenience (localStorage); an invalid change (fewer than Bias.MIN_TFS timeframes) is
// refused with a message and the previous selection stays.
const BIAS_KEY = "sentinel.biasConfig";
function loadBiasCfg() {
  try { const v = Bias.validate(JSON.parse(localStorage.getItem(BIAS_KEY))); if (v.ok) return v.config; } catch { /* default */ }
  return { tfs: Bias.DEFAULT.tfs.slice(), mode: Bias.DEFAULT.mode };
}

function syncBiasCtl() {
  document.querySelectorAll("#biasctl [data-btf]").forEach((b) => {
    const covered = !MT || MTF.COVERED.includes(b.dataset.btf);
    b.checked = S.bias.tfs.includes(b.dataset.btf);
    b.disabled = !covered && !b.checked;  // a saved uncovered timeframe stays selected (and votes nothing) until unticked
    b.parentElement.classList.toggle("nocov", !covered);
    b.parentElement.title = covered ? `${b.dataset.btf} regime-0.3 label` : `no regime-0.3 rows for ${b.dataset.btf} on this viewer`;
  });
  $("biasmode").value = S.bias.mode;
}

function initBias() {
  if (!BI) { $("biasctl").innerHTML = '<small class="mute">Bias unavailable: restart the viewer to serve bias.js (the legacy context rule is shown instead).</small>'; return; }
  S.bias = loadBiasCfg();
  $("biasctl").innerHTML = Bias.TFS.map((tf) => `<label><input type="checkbox" data-btf="${tf}"> ${tf}</label>`).join("") +
    '<select id="biasmode" title="ALL: every selected timeframe agrees · MAJORITY: strictly more than half of the selected timeframes">' +
    Bias.MODES.map((m) => `<option value="${m}">${m === "ALL" ? "All agree" : "Majority"}</option>`).join("") + "</select>" +
    '<span class="biasmsg" id="biasmsg"></span>';
  syncBiasCtl();
  $("biasctl").onchange = () => {
    const next = { tfs: [...document.querySelectorAll("#biasctl [data-btf]:checked")].map((b) => b.dataset.btf), mode: $("biasmode").value };
    const v = Bias.validate(next);
    if (!v.ok) { $("biasmsg").textContent = `Not applied: ${v.error}. The previous selection is kept.`; syncBiasCtl(); return; }
    S.bias = v.config;
    $("biasmsg").textContent = "";
    try { localStorage.setItem(BIAS_KEY, JSON.stringify(S.bias)); } catch { /* per-viewer only */ }
    syncBiasCtl();
    render();
  };
}

function renderBias(rows) {
  if (!BI || !S.bias) return null;
  syncBiasCtl();
  const states = Object.fromEntries(rows.map((r) => [r.tf, { status: r.status, label: r.label === undefined ? null : r.label,
    unverified: rowUnverified(r) }]));
  S.biasResult = Bias.decide(S.bias, states);
  renderLiq();
  return S.biasResult;
}

// ---- Liquidity taken (liquidity.js): opposite-side lq-0.5 liquidity taken / swept within the window, read
// from the page's own facts at the replay instant, checked for the bias direction. Display only. The selection
// is a per-viewer convenience (localStorage); an invalid change is refused with a message and the previous one stays.
const LIQ_KEY = "sentinel.liqConfig";
function loadLiqCfg() {
  try { const v = Liq.validate(JSON.parse(localStorage.getItem(LIQ_KEY))); if (v.ok) return v.config; } catch { /* default */ }
  return { tfs: Liq.DEFAULT.tfs.slice(), events: Liq.DEFAULT.events, window_min: Liq.DEFAULT.window_min };
}

function syncLiqCtl() {
  document.querySelectorAll("#liqctl [data-ltf]").forEach((b) => (b.checked = S.liq.tfs.includes(b.dataset.ltf)));
  $("liqevents").value = S.liq.events;
  $("liqwindow").value = String(S.liq.window_min);
}

function initLiq() {
  if (!LQ) { $("liqout").innerHTML = '<div class="note">Liquidity taken unavailable: restart the viewer to serve liquidity.js.</div>'; return; }
  S.liq = loadLiqCfg();
  $("liqctl").innerHTML = Liq.TFS.map((tf) => `<label title="${tf} liq.level / liq.pool facts"><input type="checkbox" data-ltf="${tf}"> ${tf}</label>`).join("") +
    '<select id="liqevents" title="Which lifecycle events count"><option value="SWEEP_OR_TAKEN">Sweep or taken</option><option value="SWEEP_ONLY">Sweep only</option></select>' +
    '<select id="liqwindow" title="How recent the event must be">' +
    Liq.WINDOWS_MIN.map((m) => `<option value="${m}">within ${Liq.windowTxt(m)}</option>`).join("") + "</select>" +
    '<span class="biasmsg" id="liqmsg"></span>';
  syncLiqCtl();
  $("liqctl").onchange = () => {
    const next = { tfs: [...document.querySelectorAll("#liqctl [data-ltf]:checked")].map((b) => b.dataset.ltf),
      events: $("liqevents").value, window_min: +$("liqwindow").value };
    const v = Liq.validate(next);
    if (!v.ok) { $("liqmsg").textContent = `Not applied: ${v.error}. The previous selection is kept.`; syncLiqCtl(); return; }
    S.liq = v.config;
    $("liqmsg").textContent = "";
    try { localStorage.setItem(LIQ_KEY, JSON.stringify(S.liq)); } catch { /* per-viewer only */ }
    renderLiq();
  };
}

function renderLiq() {
  if (!LQ || !S.liq || !S.day) return;
  syncLiqCtl();
  const r = S.liqResult = Liq.evaluate(S.liq, S.day.facts, S.asOf * 1000);
  const dir = S.biasResult ? S.biasResult.direction : "WAIT";
  const g = S.liqGate = Liq.gate(r, dir);
  const head = g.pass ? `✓ Liquidity step passes for ${dir}` : "WAIT";
  // compact (doc 37): the headline, then one line per side; the reason and the rule are behind the ⓘ, each side's
  // full reason in its tooltip
  const side = (d) => `<div class="liqside" data-liq-dir="${d}" title="${esc(r[d].reason)}"><b>${d === "long" ? "▲ long" : "▼ short"}</b>` +
    `<span class="${r[d].ok ? "ok" : "no"}">${r[d].ok ? "✓" : "✗"} ${esc(r[d].reason)}</span></div>`;
  $("liqout").innerHTML =
    `<div class="mtfsum liq ${g.pass ? "pass" : "wait"}"><div class="t"><span>${head}</span>` +
    `<span class="hint" tabindex="0" aria-label="How this is reached">ⓘ<span class="hintpop"><small>${esc(g.reason)}</small>` +
    `<small>Bias: ${dir === "WAIT" ? "WAIT" : dir} · ${S.liq.tfs.join("/")} liq.level / liq.pool · ` +
    `${S.liq.events === "SWEEP_ONLY" ? "sweep only" : "sweep or taken"} · within ${Liq.windowTxt(S.liq.window_min)} of ${fmt(S.asOf).slice(5)}</small>` +
    '<small>Events are lq-0.5 lifecycle events stamped when they became knowable; only those at or before the replay time count. Every sweep starts with a take. A description of recorded events, not a forecast.</small>' +
    `</span></span></div></div>` +
    side("long") + side("short");
}

// ---- Execution refinement (execsel.js): the entry / exit timeframe selector and the struct-0.1 events it lists.
// Display only — a selection filters what is listed and marked; it changes no calculation and places no orders.
const EX = typeof ExecSel !== "undefined";

function initExec() {
  if (!EX || !S.meta.mtf) return;
  ExecSel.init(S.meta.mtf.selector);
  S.exec = ExecSel.load(localStorage);
  const c = S.meta.mtf.selector;
  const opt = (vals, cur) => vals.map((v) => `<option value="${v}"${v === cur ? " selected" : ""}>${v}</option>`).join("");
  const draw = () => {
    $("execsel").innerHTML =
      `<label>Style <select id="ex-style">${opt(c.styles, S.exec.style)}</select></label>` +
      `<label>Entry <select id="ex-entry">${opt(c.entry_tfs, S.exec.entry)}</select></label>` +
      `<label>Exit <select id="ex-exit">${opt(c.exit_tfs, S.exec.exit)}</select></label>` +
      `<label title="which structure-event version the chart markers and evidence lists show; struct-0.2 is proposed and not accepted, ${c.default_struct || ExecSel.V1} stays the default. Regime and structure-state rows always use ${S.meta.mtf.struct_version}">` +
      `Structure <select id="ex-struct">${(c.struct_versions || [ExecSel.V1]).map((v) => `<option value="${v}"${v === S.exec.struct ? " selected" : ""}>` +
        `${v}${v === (c.default_struct || ExecSel.V1) ? " (default)" : " (proposed)"}</option>`).join("")}</select></label>` +
      `<span class="exconf">${c.confirmations.map((x) => `<label><input type="checkbox" data-conf="${x}"${S.exec.confirmations.includes(x) ? " checked" : ""}> ${x}</label>`).join("")}` +
      `<label title="wick attempts, exact-level closes and failed breaks (not qualifying breaks)"><input type="checkbox" id="ex-ctx"${S.exec.context ? " checked" : ""}> attempts / failed</label>` +
      ExecSel.ZONE_KINDS.map((k) => `<label title="ez-0.1 ${k === "FVG" ? "fair value gaps" : "order blocks"} of the entry / exit timeframe, with closed-candle rejections and trade levels">` +
        `<input type="checkbox" data-zk="${k}"${(S.exec.zones || []).includes(k) ? " checked" : ""}> ${k}</label>`).join("") + `</span>`;
    const set = (patch) => { S.exec = ExecSel.validate({ ...S.exec, ...patch }); ExecSel.save(localStorage, S.exec); draw(); regverText(); if (S.day) render(); };
    $("ex-style").onchange = (e) => set({ ...ExecSel.defaults(e.target.value), struct: S.exec.struct });
    $("ex-struct").onchange = (e) => set({ struct: e.target.value });
    $("ex-entry").onchange = (e) => set({ entry: e.target.value });
    $("ex-exit").onchange = (e) => set({ exit: e.target.value });
    $("ex-ctx").onchange = (e) => set({ context: e.target.checked });
    document.querySelectorAll("#execsel [data-zk]").forEach((b) => (b.onchange = () =>
      set({ zones: [...document.querySelectorAll("#execsel [data-zk]")].filter((x) => x.checked).map((x) => x.dataset.zk) })));
    document.querySelectorAll("#execsel [data-conf]").forEach((b) => (b.onchange = () => {
      const conf = [...document.querySelectorAll("#execsel [data-conf]")].filter((x) => x.checked).map((x) => x.dataset.conf);
      set({ confirmations: conf.length ? conf : S.exec.confirmations });
    }));
  };
  draw();
  $("execlist").onclick = (e) => {
    const r = e.target.closest("[data-at]");
    if (!r) return;
    if (r.dataset.ez) S.ezSel = S.ezSel === r.dataset.ez ? null : r.dataset.ez;
    selectTfFromPanel(r.dataset.tf);
    const t = +r.dataset.at + IST, span = 40 * MTF.TF_SEC[r.dataset.tf];
    try { chart.timeScale().setVisibleRange({ from: t - span, to: t + span / 4 }); } catch { /* outside the drawn data */ }
  };
}

function renderExec(rd) {
  const el = $("execlist");
  if (!el) return;
  if (!EX || !S.exec) { el.innerHTML = '<div class="note">Execution panel unavailable: restart the viewer to serve execsel.js.</div>'; return; }
  const m = S.day.mtf;
  if (!m || m.status !== "ready") {
    el.innerHTML = `<div class="note">Structure events ${m && m.status === "error" ? "unavailable: " + esc(m.error) : "computing…"}</div>`;
    return;
  }
  const hm = (t) => fmt(t).slice(11, 16);
  const v2 = ExecSel.isV2(S.exec);
  // struct-0.2 internal break: its leg in ATR units, the display significance (39_… §2.9) and the transition range it
  // happened in (origin and confirming level); never a state change
  const range = (e) => !e.transition ? "" : ` <small>inside origin ${(+e.transition.origin).toFixed(DP)} · confirm ` +
    `${e.transition.confirm == null ? "not set yet" : (+e.transition.confirm).toFixed(DP)}</small>`;
  const intl = (e) => e.label !== ExecSel.INTERNAL ? "" : (e.leg == null
    ? ` <small>${e.significance} (no leg / ATR)</small>`
    : e.atr == null ? ` <small>leg ${(+e.leg).toFixed(DP)} · ATR warming up · ${e.significance}</small>`
    : ` <small>leg ${(+e.leg).toFixed(DP)} = ${(+e.leg / +e.atr).toFixed(2)} × ATR · ${e.significance} (m ${e.atr_m})</small>`) + range(e);
  const list = (tf, role) => {
    const evs = ExecSel.events(m, tf, S.asOf, S.exec).slice(0, 10);
    const zi = ezItems(tf).slice(0, 16);
    const merged = [...evs.map((e) => ({ at: e.at_ms, e })), ...zi.map((it) => ({ at: it.at_ms, it }))]
      .sort((a, b) => b.at - a.at).slice(0, 16);
    return `<div class="mtfgroup">${role} evidence · ${tf} · ${ExecSel.versionLabel(S.exec)}</div>` + (merged.length ? merged.map(({ e, it }) => {
      if (it) return ezLine(it, tf);
      // D-1: the context known at this event's own close, not at the viewing instant
      const rel = ExecSel.relation(e, MTF.alignmentAt(rd.day, e.at_ms / 1000, { pendingTfs: rd.pendingTfs }).state);
      const name = ExecSel.BREAKS.includes(e.label) ? BREAK_TXT(e) : e.label.replace(/_/g, " ") + (e.direction ? (e.direction === "up" ? " ↑" : " ↓") : "");
      const ok = ExecSel.verified(m, "struct:" + tf, e);
      return `<div class="exev pick${ok ? "" : " unverified"}" data-tf="${tf}" data-at="${e.at_ms / 1000}"><small>${hm(e.at_ms / 1000)}</small> ` +
        `<span class="evt ${ExecSel.BREAKS.includes(e.label) ? e.direction : "ctx"}">${name}</span>` +
        `${e.qualifier ? ` <small>${e.qualifier.replace(/_/g, " ")}</small>` : ""}` +
        `${e.ref_price ? ` <small>@ ${(+e.ref_price).toFixed(DP)}</small>` : ""}` + intl(e) +
        `${rel ? ` <span class="rel ${rel}" title="relation to the ${S.meta.mtf.selector.primary_alignment.join(" + ")} summary known at this event's close">${ExecSel.RELATION_TEXT[rel]}</span>` : ""}` +
        `${ok ? "" : ` <span class="badge unv" title="resumable output newer than the last check of ${ExecSel.structPart(tf, S.exec)}">unverified</span>`}</div>`;
    }).join("") : '<small class="mute">no matching confirmed event yet</small>') + partLine(tf) + ezNote(tf);
  };
  const partLine = (tf) => {
    const part = ExecSel.structPart(tf, S.exec);
    const st = ExecSel.partStatus(m, part);
    return `<small class="verif${st.full || st.current ? "" : " stale"}">${part} · ${st.text}` +
      `${st.asof ? " · rows to " + hm(st.asof / 1000) + " verified" : ""}</small>`;
  };
  const warn = ExecSel.warnings(S.exec);
  const missing = v2 && !m.events_v2 ? `<div class="note">${ExecSel.V2} rows are not served by this viewer process: restart the viewer.</div>` : "";
  el.innerHTML = missing + list(S.exec.entry, "Entry") + (S.exec.exit !== S.exec.entry ? list(S.exec.exit, "Exit") : "") +
    ezDetail() +
    (warn.length ? `<div class="note">${warn.join(" · ")}</div>` : "") +
    `<div class="note">Context = ${S.meta.mtf.selector.primary_alignment.join(" + ")} summary (unchanged), as known at each event's own close. ${S.meta.mtf.selector.note} ` +
    `Structure events: ${ExecSel.versionLabel(S.exec)}${v2 ? `; regime and structure-state rows stay on ${S.meta.mtf.struct_version}` : ""}, ${m.source}.</div>` +
    `<div class="exlegend"><div class="mtfgroup">Chart markers (entry / exit timeframe chart) · ${ExecSel.versionLabel(S.exec)}</div>` +
    ExecSel.MARKER_LEGEND.map(([k, txt]) => `<div><b>${k}</b> <small>${txt}</small></div>`).join("") +
    (v2 ? ExecSel.MARKER_LEGEND_V2.map(([k, txt]) => `<div><b>${k}</b> <small>${txt.replace("m × ATR", `${m.struct_v2_atr_m || S.meta.mtf.struct_v2_atr_m} × ATR`)}</small></div>`).join("") : "") +
    `</div>`;
}

// The regime panel's version line: the state rows' versions, plus the marker version when it is not the default.
function regverText() {
  const m = S.meta;
  if (!m || !m.mtf || !MT) return;
  $("regver").textContent = `${m.regime_version} · ${m.mtf.regime_version} · ${m.mtf.struct_version}` +
    (EX && ExecSel.isV2(S.exec) ? ` · markers ${ExecSel.versionLabel(S.exec)}` : "");
}

// Chart markers for the selected entry / exit timeframes' breaks and failed breaks (only on that timeframe's chart).
function execMarkers(barAt) {
  if (S.clear || !EX || !S.exec || !S.day.mtf || S.day.mtf.status !== "ready" || ![S.exec.entry, S.exec.exit].includes(S.tf)) return [];
  const sel = { ...S.exec, context: false };
  const out = [];
  for (const e of ExecSel.events(S.day.mtf, S.tf, S.asOf, sel).concat(
    S.exec.context ? ExecSel.events(S.day.mtf, S.tf, S.asOf, { ...S.exec, confirmations: [] }).filter((x) => x.label === "break_failed") : [])) {
    const b = barAt(e.at_ms / 1000);
    if (!b) continue;
    const up = e.direction === "up", failed = e.label === "break_failed";
    const ok = ExecSel.verified(S.day.mtf, "struct:" + S.tf, e);  // unverified resumable events: grey, with "?"
    if (e.label === ExecSel.INTERNAL) {  // struct-0.2: a square "i" only when ATR-qualified; minor ones: no marker
      const text = ExecSel.markerText(e, ok);
      if (text && e.direction) out.push({ time: b.t + IST, position: up ? "belowBar" : "aboveBar", shape: ExecSel.INTERNAL_MARK.shape,
        color: ok ? ExecSel.INTERNAL_MARK.color : PAL.k("ink-3"), text });
      continue;
    }
    out.push({ time: b.t + IST, position: up !== failed ? "belowBar" : "aboveBar", shape: failed ? "circle" : up ? "arrowUp" : "arrowDown",
      color: !ok ? PAL.k("ink-3") : failed ? PAL.k("ink-2") : e.label === "MSS" ? PAL.k("chart-pink") : e.label === "CHoCH" ? PAL.k("hold") : up ? PAL.k("up") : PAL.k("dn"),
      text: ExecSel.markerText(e, ok) });
  }
  return out;
}

// ---- Chart type and indicators (indicators.js): Candles or Line, and EMA overlays of the closed candles of the shown
// timeframe. Display only; the choice is a per-viewer convenience (localStorage).
const STYLE_KEY = "sentinel.chartStyle";
function loadStyle() {
  try {
    const raw = JSON.parse(keepGet(STYLE_KEY));
    if (raw && (raw.type === "candles" || raw.type === "line")) return { type: raw.type, inds: Ind.load(raw.inds), fema: Ind.femaLoad(raw.fema), tl: TL ? TrendLines.load(raw.tl) : null, lv: LV ? ChartLevels.load(raw.lv) : null };
  } catch { /* default */ }
  return { type: "candles", inds: Ind.load(null), fema: [], tl: TL ? TrendLines.load(null) : null, lv: LV ? ChartLevels.load(null) : null };
}

// Fixed-timeframe EMA (indicators.js FEMA, /api/fema): values over the full history from the server, cached per
// (timeframe, length, source); fetched again when the shown span grows or, live, once a minute at most.
const femaSeries = [], femaCache = new Map();
function femaPoints(c, from, to) {
  const hrs = S.mode === "live" ? S.hours : "market";  // replay days draw market-hours candles only
  const key = `${c.tf}|${c.period}|${c.src}|${hrs}`, e = femaCache.get(key), now = Date.now();
  const covered = e && e.from <= from && e.to >= to;
  // the 15 s guard only spares live's minute-by-minute top-ups; a jump to another day (page load: the first replay day,
  // then Live) fetches at once — never a stale day's last value drawn flat across this one (owner, 13-11-2026)
  const topUp = e && e.from <= from && to - e.to <= 3600;
  if (!covered && !(e && e.busy) && !(topUp && now - e.at < 15000)) {
    const next = { from: Math.min(from, e ? e.from : from), to, at: now, busy: true, pts: e ? e.pts : [], err: null,
      gotFrom: e ? e.gotFrom : null, gotTo: e ? e.gotTo : null };  // the span the points really cover
    femaCache.set(key, next);
    fetch(`/api/fema?tf=${c.tf}&n=${c.period}&src=${c.src}&from=${next.from}&to=${to}&hours=${hrs}`)
      .then((r) => r.json())
      .then((d) => { if (d.error) throw new Error(d.error); next.pts = d.points; next.gotFrom = next.from; next.gotTo = next.to; })
      .catch((err) => { next.err = String(err.message || err); next.to = -1; })
      .finally(() => { next.busy = false; render(); });
  }
  return e && e.gotTo != null && e.gotTo >= from && e.gotFrom <= to ? e.pts : [];  // nothing until the shown span is fetched
}

function renderFema(data) {
  const list = (S.style && S.style.fema) || [], chartSec = TFS.find(([n]) => n === S.tf)[1];
  const from = data.length ? data[0].time - IST : S.asOf, to = Math.max(S.asOf, S.day.end || 0);
  list.forEach((c, i) => {
    if (!femaSeries[i]) femaSeries[i] = chart.addLineSeries({ priceLineVisible: false, lastValueVisible: false,
      crosshairMarkerVisible: false, priceFormat: candles.options().priceFormat });
    const fsec = tfSeconds(c.tf);
    femaSeries[i].applyOptions({ color: c.color, lineWidth: c.width, visible: c.on && !(typeof Legs !== "undefined" && Legs.acting()), lineType: fsec > chartSec ? 1 : 0, title: "" });
    femaSeries[i].setData(c.on ? Ind.femaLine(femaPoints(c, from - fsec, to), data, chartSec, S.asOf, IST) : []);
  });
  for (let i = list.length; i < femaSeries.length; i++) { femaSeries[i].applyOptions({ visible: false }); femaSeries[i].setData([]); }
}
function saveStyle() { try { keepSet(STYLE_KEY, JSON.stringify(S.style)); } catch { /* per-viewer only */ } }

// `data`: the drawn candles (closed + any forming Live candle); `shown`: the closed ones only (the indicators' input)
function renderStyle(data, shown) {
  if (!IN || !S.style) return;
  const line = S.style.type === "line";
  lineSeries.applyOptions({ visible: line });
  lineSeries.setData(line ? data.map((d) => ({ time: d.time, value: d.close })) : []);
  const closed = shown.map((b) => ({ time: b.t + IST, close: +b.c }));
  S.style.inds.forEach((cfg, i) => {
    if (!indSeries[i]) indSeries[i] = chart.addLineSeries({ lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false,
      crosshairMarkerVisible: false, priceFormat: candles.options().priceFormat });
    indSeries[i].applyOptions({ color: Ind.PALETTE[i], visible: cfg.on && !(typeof Legs !== "undefined" && Legs.acting()), title: "" });  // no name on the chart (owner, 2026-10-27); the ⚙ Chart menu names it
    indSeries[i].setData(cfg.on ? Ind.series(cfg, closed) : []);
  });
  for (let i = S.style.inds.length; i < indSeries.length; i++) { indSeries[i].applyOptions({ visible: false }); indSeries[i].setData([]); }
  renderFema(data);
}

// Trend lines (trendlines.js, /api/trendlines): lines the chart-lines job stored at each candle close, fetched per
// timeframe when the shown span grows or, live, once a minute at most.
const tlCache = new Map();
function tlTfs() { return (S.meta && S.meta.trendline_tfs) || []; }  // the timeframes this market's lines are stored for (config/marks.json)

function trendLines(tf, from, to) {
  const e = tlCache.get(tf), now = Date.now(), live = S.mode === "live";
  const covered = e && e.from <= from && (live ? now - e.at < 60000 : e.to >= to);
  if (!covered && !(e && (e.busy || now - e.at < 5000))) {
    const next = { from: Math.min(from, e ? e.from : from), to: Math.max(to, e ? e.to : to), at: now, busy: true, lines: e ? e.lines : [], err: null };
    tlCache.set(tf, next);
    fetch(`/api/trendlines?tf=${tf}&from=${Math.floor(next.from)}&to=${Math.ceil(next.to)}`)
      .then((r) => r.json())
      .then((d) => { if (d.error) throw new Error(d.error); next.lines = d.lines; })
      .catch((err) => { next.err = String(err.message || err); })
      .finally(() => { next.busy = false; if (next.err) indMenu(); scheduleDraw(); });
  }
  return e ? e.lines : [];
}

function drawTrendLines() {
  const cv = $("tlfg"), el = $("chart");
  if (!TL || !cv) return;
  const ctx = sizeCanvas(cv, el.clientWidth, el.clientHeight), cfg = S.style && S.style.tl;
  if (LV) drawLevels(ctx);
  const M = cfg && cfg.on && !(typeof Story !== "undefined" && Story.on()) ? drawMap() : null;
  if (!M) return;
  ctx.save(); ctx.beginPath(); ctx.rect(0, 0, M.W, M.H); ctx.clip();
  ctx.font = "600 11px Inter, Segoe UI, sans-serif"; ctx.textBaseline = "middle"; ctx.lineCap = "round";
  const from = M.bars[0].t, to = Math.max(S.asOf, S.day.end || 0), taken = [];
  const shown = [];
  for (const tf of tlTfs().filter((t) => cfg.tfs.includes(t))) for (const raw of trendLines(tf, from, to)) {
    const ln = TrendLines.at(raw, S.asOf * 1000, cfg.broken);
    if (!ln) continue;
    const pts = ln.path.map(([ms, p]) => [M.X(ms / 1000 + M.tfSec / 2), M.Y(p)]).filter(([x, y]) => x !== null && y !== null);
    if (pts.length > 1 && pts[pts.length - 1][0] >= 0) shown.push({ ...ln, tf, pts });
  }
  const tokens = TrendLines.colors(shown);
  for (const [n, ln] of shown.entries()) {
    const { tf, pts } = ln, col = PAL.k(tokens[n]), [ax, ay] = pts[pts.length - 2], [bx, by] = pts[pts.length - 1];
    ctx.strokeStyle = ctx.fillStyle = col; ctx.globalAlpha = ln.on ? 1 : 0.6; ctx.lineWidth = 2; ctx.setLineDash([]);
    ctx.beginPath(); pts.forEach(([x, y], i) => (i ? ctx.lineTo(x, y) : ctx.moveTo(x, y))); ctx.stroke();
    if (ln.on && bx > ax) {  // where the line goes from here
      ctx.setLineDash([5, 5]); ctx.lineWidth = 1.5; ctx.beginPath(); ctx.moveTo(bx, by); ctx.lineTo(M.W, by + (by - ay) / (bx - ax) * (M.W - bx)); ctx.stroke(); ctx.setLineDash([]);
    }
    for (const [ms, p] of ln.touches) {
      const x = M.X(ms / 1000 + M.tfSec / 2), y = M.Y(p);
      if (x !== null && y !== null) { ctx.beginPath(); ctx.arc(x, y, 3.5, 0, 2 * Math.PI); ctx.fill(); }
    }
    const seen = [Math.max(0, pts[0][0]), Math.min(bx, M.W)].map((q) => TrendLines.yAt(pts, q));  // its height where it enters and leaves the chart
    if (!ln.on || Math.max(...seen) < 0 || Math.min(...seen) > M.H) { ctx.globalAlpha = 1; continue; }  // no words for a line out of sight; a broken line stays faded and without words, so the candles stay clear
    const s = TrendLines.label(tf, ln), w = ctx.measureText(s).width, x = Math.max(4, Math.min(bx, M.W > 600 ? M.W - 90 : M.W) - w - 12);  // a wide chart names its levels at the right edge
    const near = [Math.max(x - 4, pts[0][0]), x + w + 4].map((q) => TrendLines.yAt(pts, q));  // on the open side of the line, clear of it over its whole width
    let y = Math.max(12, Math.min(M.H - 12, ln.side === 1 ? Math.min(...near) - 13 : Math.max(...near) + 13));
    while (taken.some((t) => Math.abs(t[1] - y) < 17 && x < t[0] + t[2] && t[0] < x + w + 8)) y += ln.side === 1 ? -17 : 17;
    taken.push([x, y, w + 8]);
    ctx.fillStyle = PAL.k("s1"); ctx.fillRect(x - 4, y - 8, w + 8, 16); ctx.fillStyle = col; ctx.fillText(s, x, y);
    ctx.globalAlpha = 1;
  }
  ctx.restore();
}

// Levels (chartlevels.js, /api/chartlevels): the previous week, the opens and round numbers, stored once a trading day by the
// same job. Their price lines are made again only when a level changes; round numbers are faint lines on the trend line canvas.
const lvData = { at: 0, busy: false, days: [], rounds: [], err: null };
let lvLines = [], lvKey = "";
function levelData() {
  const wait = lvData.err ? 5000 : S.mode === "live" ? 60000 : 600000;
  if (!lvData.busy && Date.now() - lvData.at > wait) {
    lvData.busy = true;
    fetch("/api/chartlevels").then((r) => r.json())
      .then((d) => { if (d.error) throw new Error(d.error); Object.assign(lvData, { days: d.days, rounds: d.rounds, err: null }); })
      .catch((e) => { lvData.err = String(e.message || e); })
      .finally(() => { const first = !lvData.at; lvData.at = Date.now(); lvData.busy = false; if (first || lvData.err) indMenu(); scheduleDraw(); });
  }
  return lvData;
}

function drawLevels(ctx) {
  const c = LV && S.style && S.style.lv, on = ChartLevels.any(c) && !(typeof Story !== "undefined" && Story.on());
  const d = on ? levelData() : null, now = on ? ChartLevels.at(d.days, S.asOf * 1000, c) : [];
  const key = now.map((x) => `${x.name}${x.price}${PAL.k(x.token)}`).join("|");
  if (key !== lvKey) {
    lvLines.forEach((l) => candles.removePriceLine(l));
    lvLines = now.map((x) => candles.createPriceLine({ price: x.price, color: PAL.k(x.token), lineWidth: 1, lineStyle: x.style, axisLabelVisible: true, title: x.name }));
    lvKey = key;
  }
  const M = on && c.round ? drawMap() : null;
  if (!M) return;
  ctx.save(); ctx.strokeStyle = PAL.a("ink-2", 0.6); ctx.lineWidth = 1; ctx.setLineDash([1, 3]); ctx.beginPath();
  for (const p of ChartLevels.rounds(ChartLevels.step(c, d.rounds), M.P(M.H), M.P(0))) { const y = Math.round(M.Y(p)) + 0.5; ctx.moveTo(0, y); ctx.lineTo(M.W, y); }
  ctx.stroke(); ctx.restore();
}

function lvMenu() {
  if (!LV || !S.style.lv) return "";
  const c = S.style.lv, step = ChartLevels.step(c, lvData.rounds);
  return '<div class="mtfgroup">Levels</div>' +
    Object.entries(ChartLevels.KINDS).map(([k, K]) => `<label><input type="checkbox" data-lv="${k}" ${c[k] ? "checked" : ""}> ${K.menu}</label>`).join("") +
    `<label><input type="checkbox" data-lv="round" ${c.round ? "checked" : ""}> Round numbers</label>` +
    (c.round && lvData.rounds.length ? `<span class="seg" role="group" aria-label="Round numbers, every">${lvData.rounds.map((s) => `<button type="button" data-lv-step="${s}" class="${s === step ? "on" : ""}" aria-pressed="${s === step}">${s}</button>`).join("")}</span>` : "") +
    (ChartLevels.any(c) && lvData.err ? `<small class="mute">${esc(lvData.err)}</small>` : "") +
    '<div class="note">The same levels the strategy builder uses, each in its own colour. Previous day and session highs / lows are under Sessions. Display only.</div>';
}

function tlMenu() {
  if (!TL || !S.style.tl) return "";
  const c = S.style.tl, err = c.on ? tlTfs().filter((t) => c.tfs.includes(t)).map((t) => (tlCache.get(t) || {}).err).find(Boolean) : null;
  return `<div class="mtfgroup">Trend lines</div><label><input type="checkbox" data-tl="on" ${c.on ? "checked" : ""}> Show trend lines</label>` +
    `<span class="seg" role="group" aria-label="Trend line timeframes">${tlTfs().map((t) => `<button type="button" data-tl-tf="${t}" class="${c.tfs.includes(t) ? "on" : ""}" aria-pressed="${c.tfs.includes(t)}">${t.toUpperCase()}</button>`).join("")}</span>` +
    `<label><input type="checkbox" data-tl="broken" ${c.broken ? "checked" : ""}> Also lines broken in the last ${TrendLines.BROKEN_DAYS} days</label>` +
    (err ? `<small class="mute">${esc(err)}</small>` : "") +
    '<div class="note">Lines over the swing highs and under the swing lows, each in its own colour: the same lines the strategy builder tests. A line shows once its ' +
    'second touch is confirmed and is never redrawn. Dashed = where it goes from here. Display only.</div>';
}

function femaMenu() {
  const F = Ind.FEMA, opt = (xs, v, f = (x) => x) => xs.map((x) => `<option value="${x}"${x === v ? " selected" : ""}>${f(x)}</option>`).join("");
  const rows = S.style.fema.map((c, i) => {
    const e = femaCache.get(`${c.tf}|${c.period}|${c.src}|${S.mode === "live" ? S.hours : "market"}`);
    return `<div class="indrow femarow" data-fema="${i}"><input type="checkbox" data-f="on" ${c.on ? "checked" : ""} title="Show">` +
      `<input type="color" data-f="color" value="${c.color}" title="Colour">` +
      `<select data-f="tf" title="Timeframe (always this one)">${opt(F.TFS, c.tf)}</select>` +
      `<input type="number" data-f="period" min="${F.MIN}" max="${F.MAX}" value="${c.period}" title="Length (candles)">` +
      `<select data-f="src" title="Source">${opt(F.SOURCES, c.src)}</select>` +
      `<select data-f="width" title="Thickness">${opt(F.WIDTHS, c.width, (w) => `${w}px`)}</select>` +
      `<button type="button" data-fema-del title="Remove">✕</button>` +
      (e && e.err ? `<small class="mute"> ${esc(e.err)}</small>` : "") + "</div>";
  }).join("");
  return `<div class="mtfgroup">Fixed timeframe EMA · fema-0.1</div>${rows || '<small class="mute">none</small>'}` +
    '<div class="indrow"><button type="button" id="femaadd">+ Add fixed timeframe EMA</button></div>' +
    '<div class="note">Always calculated on the timeframe you pick, over the full history, from closed candles only: on a lower ' +
    'timeframe it steps when that candle closes; it never shows a value early. Display only.</div>';
}

function indMenu() {
  const rows = S.style.inds.map((c, i) => `<div class="indrow" data-ind="${i}"><input type="checkbox" data-ind-on ${c.on ? "checked" : ""}>` +
    `<span class="sw" style="background:${Ind.PALETTE[i]}"></span> ${Ind.KINDS[c.kind].label} <input type="number" data-ind-period min="${Ind.KINDS[c.kind].min}" max="${Ind.KINDS[c.kind].max}" value="${c.period}">` +
    `<button type="button" data-ind-del title="Remove">✕</button></div>`).join("");
  $("indpop").innerHTML = `<div class="mtfgroup">Indicators · ${Ind.VERSION}</div>${rows || '<small class="mute">none</small>'}` +
    (S.style.inds.length < Ind.PALETTE.length ? '<div class="indrow"><button type="button" id="indadd">+ Add EMA</button></div>' : "") +
    '<div class="note">EMA of the closed candles of the shown timeframe (first value = mean of the first n closes). Display only.</div>' +
    femaMenu() + lvMenu() + tlMenu();
}

function initStyle() {
  if (!IN) return;  // a viewer started before indicators.js existed does not serve it: the controls stay hidden
  S.style = loadStyle();
  $("ctype").hidden = false; $("indpop").hidden = false;
  const sync = () => document.querySelectorAll("#ctype [data-ctype]").forEach((b) => b.classList.toggle("on", b.dataset.ctype === S.style.type));
  sync(); indMenu();
  $("ctype").onclick = (e) => { const b = e.target.closest("[data-ctype]"); if (!b) return; S.style.type = b.dataset.ctype; saveStyle(); sync(); render(); };
  $("indpop").onclick = (e) => {
    e.stopPropagation();
    if (e.target.id === "indadd") { S.style.inds.push({ kind: "ema", period: [9, 20, 50, 100, 200][S.style.inds.length % 5], on: true }); }
    else if (e.target.closest("[data-ind-del]")) { S.style.inds.splice(+e.target.closest("[data-ind]").dataset.ind, 1); }
    else if (e.target.id === "femaadd") { S.style.fema.push({ ...Ind.FEMA.DEFAULT }); }
    else if (e.target.closest("[data-tl-tf]")) {
      const t = e.target.closest("[data-tl-tf]").dataset.tlTf, c = S.style.tl, has = c.tfs.includes(t);
      if (has && c.tfs.length === 1) return;  // at least one stays
      c.tfs = TrendLines.TFS.filter((x) => (x === t ? !has : c.tfs.includes(x))); c.on = true;
    }
    else if (e.target.closest("[data-lv-step]")) { S.style.lv.step = +e.target.closest("[data-lv-step]").dataset.lvStep; }
    else if (e.target.closest("[data-fema-del]")) { S.style.fema.splice(+e.target.closest("[data-fema]").dataset.fema, 1); }
    else return;
    saveStyle(); indMenu(); render();
  };
  $("indpop").oninput = (e) => {  // colour: the line follows the picker as it moves
    const fr = e.target.closest("[data-fema]");
    if (!fr || e.target.dataset.f !== "color") return;
    S.style.fema[+fr.dataset.fema].color = e.target.value; saveStyle(); render();
  };
  $("indpop").onchange = (e) => {
    if (e.target.dataset.lv) { S.style.lv[e.target.dataset.lv] = e.target.checked; saveStyle(); indMenu(); scheduleDraw(); return; }
    if (e.target.dataset.tl) { S.style.tl[e.target.dataset.tl] = e.target.checked; saveStyle(); indMenu(); scheduleDraw(); return; }
    const fr = e.target.closest("[data-fema]");
    if (fr) {
      const c = S.style.fema[+fr.dataset.fema], f = e.target.dataset.f, F = Ind.FEMA;
      if (f === "on") c.on = e.target.checked;
      if (f === "color" && /^#[0-9a-fA-F]{6}$/.test(e.target.value)) c.color = e.target.value;
      if (f === "tf" && F.TFS.includes(e.target.value)) c.tf = e.target.value;
      if (f === "src" && F.SOURCES.includes(e.target.value)) c.src = e.target.value;
      if (f === "width") c.width = +e.target.value;
      if (f === "period") {
        const n = Math.round(+e.target.value);
        if (Number.isInteger(n) && n >= F.MIN && n <= F.MAX) c.period = n; else e.target.value = c.period;
      }
      saveStyle(); if (f !== "color") indMenu(); render();
      return;
    }
    const row = e.target.closest("[data-ind]"); if (!row) return;
    const c = S.style.inds[+row.dataset.ind];
    if (e.target.matches("[data-ind-on]")) c.on = e.target.checked;
    if (e.target.matches("[data-ind-period]")) {
      const n = Math.round(+e.target.value), k = Ind.KINDS[c.kind];
      if (Number.isInteger(n) && n >= k.min && n <= k.max) c.period = n; else e.target.value = c.period;
    }
    saveStyle(); indMenu(); render();
  };
}

// ---- Drawing tools (drawings.js): the trader's own markup on its own canvas over the chart. Anchors are (time, price),
// so a drawing stays at its instant on every timeframe and day. Display only; kept per viewer (localStorage). The chart
// keeps its own pan / zoom / click unless a tool is active or the pointer grabs a drawing.
const DRAW_KEY = "sentinel.drawings";
let drawRaf = 0;
function scheduleDraw() { if (!drawRaf) drawRaf = requestAnimationFrame(() => { drawRaf = 0; drawTrendLines(); drawDrawings(); }); }

function drawMap() {
  if (!S.drawn || !S.drawn.length) return null;
  const tsc = chart.timeScale(), el = $("chart"), tfSec = TFS.find(([n]) => n === S.tf)[1];
  const c0 = tsc.logicalToCoordinate(0), c1 = tsc.logicalToCoordinate(1);
  if (c0 === null || c1 === null) return null;
  const sp = c1 - c0, bars = S.drawn;
  return { bars, tfSec, W: tsc.width(), H: el.clientHeight - tsc.height(),
    X: (t) => { const l = Draw.timeToLogical(t, bars, tfSec); return l === null ? null : c0 + l * sp; },
    T: (x) => Draw.logicalToTime((x - c0) / sp, bars, tfSec),
    Y: (p) => candles.priceToCoordinate(p), P: (y) => candles.coordinateToPrice(y), px: (p) => (+p).toFixed(DP), dp: DP };
}

function saveDrawings() { try { localStorage.setItem(DRAW_KEY, JSON.stringify({ version: Draw.VERSION, items: S.draw.items })); } catch { /* per-viewer only */ } }
function snapshot() { S.draw.undo.push(JSON.stringify(S.draw.items)); if (S.draw.undo.length > 50) S.draw.undo.shift(); }

function drawDrawings() {
  const el = $("chart"), cv = $("drawfg");
  if (!DR || !cv) return;
  const ctx = sizeCanvas(cv, el.clientWidth, el.clientHeight);
  const M = S.draw && !S.draw.hidden ? drawMap() : null;
  if (!M) { $("drawsel").hidden = true; return; }
  ctx.save(); ctx.beginPath(); ctx.rect(0, 0, M.W, M.H); ctx.clip();
  ctx.font = "600 11px Inter, Segoe UI, sans-serif"; ctx.textBaseline = "middle";
  const items = S.draw.placing ? [...S.draw.items, S.draw.placing.d] : S.draw.items;
  for (const d of items) {
    const g = Draw.geometry(d, M), sel = d.id === S.draw.sel || (S.draw.placing && d === S.draw.placing.d);
    for (const r of g.rects) { ctx.fillStyle = r.fill; ctx.fillRect(r.x, r.y, r.w, r.h); ctx.strokeStyle = r.stroke; ctx.lineWidth = 1; ctx.strokeRect(r.x + 0.5, r.y + 0.5, r.w, r.h); }
    for (const l of g.lines) {
      ctx.strokeStyle = l.color; ctx.lineWidth = sel ? l.width + 1 : l.width; ctx.setLineDash(l.dash || []);
      ctx.beginPath(); ctx.moveTo(l.x1, l.y1); ctx.lineTo(l.x2, l.y2); ctx.stroke(); ctx.setLineDash([]);
    }
    for (const t of g.texts) {
      const w = ctx.measureText(t.s).width, x = t.align === "center" ? t.x - w / 2 : t.align === "right" ? t.x - w : t.x;
      ctx.fillStyle = t.bg; ctx.fillRect(x - 3, t.y - 8, w + 6, 16); ctx.fillStyle = t.color; ctx.fillText(t.s, x, t.y);
    }
    if (sel) for (const h of g.handles) { ctx.fillStyle = PAL.k("s1"); ctx.strokeStyle = PAL.k("ink"); ctx.lineWidth = 1.5; ctx.beginPath(); ctx.arc(h.x, h.y, 4.5, 0, 2 * Math.PI); ctx.fill(); ctx.stroke(); }
  }
  ctx.restore();
  placeSelBar(M);
}

function placeSelBar(M) {
  const bar = $("drawsel"), d = S.draw && !S.draw.placing && S.draw.items.find((x) => x.id === S.draw.sel);
  const hs = d && M ? Draw.geometry(d, M).handles.filter((h) => Number.isFinite(h.x) && Number.isFinite(h.y)) : [];
  if (!hs.length) { bar.hidden = true; return; }
  const x = Math.min(M.W - 80, Math.max(40, Math.max(...hs.map((h) => h.x)) + 10));
  const y = Math.min(M.H - 28, Math.max(4, Math.min(...hs.map((h) => h.y)) - 30));
  bar.style.left = `${x}px`; bar.style.top = `${y}px`; bar.hidden = false;
}

// On a phone: null keeps every label; else the prices of the PHONE_LABELS nearest distinct levels above and below ref.
function phoneLabels(prices, ref) {
  if (!PHONE()) return null;
  if (ref === null || ref === undefined) return new Set(prices);
  const u = [...new Set(prices)];
  const side = (xs) => xs.sort((a, b) => Math.abs(a - ref) - Math.abs(b - ref)).slice(0, PHONE_LABELS);
  return new Set([...side(u.filter((p) => p >= ref)), ...side(u.filter((p) => p < ref))]);
}

const DRAW_LOCK_KEY = "sentinel.drawLock";
// Existing drawings can be selected / moved only when unlocked — and on a phone only while ✎ is open — so a finger
// scrolling the chart never grabs a line. New drawings can always be placed with a tool.
function drawEditable() { return S.draw && !S.draw.locked && (!PHONE() || S.draw.open); }

function drawBar() {
  const b = (id, icon, title, on = false) => `<button type="button" data-dtool="${id}" class="${on ? "on" : ""}" title="${title}" aria-label="${title}">${icon}</button>`;
  $("drawbar").classList.toggle("open", !!S.draw.open);
  $("chartwrap").classList.toggle("drawing", !!(S.draw.open && S.draw.tool));
  if ($("penbtn")) { $("penbtn").classList.toggle("on", !!S.draw.open); $("penbtn").textContent = S.draw.locked ? "✎🔒" : "✎"; }
  $("drawbar").innerHTML = `<button type="button" data-dtool="@pen" class="dpen${S.draw.open ? " on" : ""}" title="Drawing tools" aria-label="Drawing tools">✎</button>` +
    b("", "↖", "Cursor: select, move and resize drawings (Esc)", !S.draw.tool) +
    Draw.TOOLS.map((t) => b(t.id, t.icon, `${t.label}${t.points === 2 ? " — click and drag, or click twice" : " — click once"}`, S.draw.tool === t.id)).join("") +
    '<div class="dsep"></div>' + b("@undo", "↶", "Undo (Ctrl+Z)") +
    b("@del", "🗑", S.draw.sel ? "Delete the selected drawing (Delete key)" : "Delete a drawing: click it first (or right-click it), then this").replace("<button", S.draw.sel ? "<button" : "<button disabled") +
    b("@lock", S.draw.locked ? "🔒" : "🔓", S.draw.locked ? "Drawings locked: they cannot be moved. Tap to unlock and move / resize them" : "Drawings unlocked: drag to move / resize. Tap to lock", !S.draw.locked) +
    b("@hide", S.draw.hidden ? "◌" : "◉", S.draw.hidden ? "Show drawings" : "Hide drawings", S.draw.hidden) + b("@clear", "⊠", "Remove ALL drawings (asks first)");
}

function select(id) {
  if (S.draw.sel === id) return;
  S.draw.sel = id;
  drawBar(); scheduleDraw();
}

function drawAction(id) {
  if (id === "@undo") { if (S.draw.undo.length) { S.draw.items = JSON.parse(S.draw.undo.pop()); S.draw.sel = null; saveDrawings(); } }
  else if (id === "@del") { if (S.draw.sel) { snapshot(); S.draw.items = S.draw.items.filter((d) => d.id !== S.draw.sel); S.draw.sel = null; saveDrawings(); } }
  else if (id === "@hide") { S.draw.hidden = !S.draw.hidden; }
  else if (id === "@lock") {
    S.draw.locked = !S.draw.locked; S.draw.sel = null; S.draw.drag = null;
    try { localStorage.setItem(DRAW_LOCK_KEY, S.draw.locked ? "1" : "0"); } catch { /* per-viewer only */ }
  }
  else if (id === "@pen") { S.draw.open = !S.draw.open; if (!S.draw.open) { S.draw.tool = null; S.draw.placing = null; } }
  else if (id === "@clear") { if (S.draw.items.length && confirm(`Remove all ${S.draw.items.length} drawings?`)) { snapshot(); S.draw.items = []; S.draw.sel = null; saveDrawings(); } }
  else { S.draw.tool = id || null; S.draw.placing = null; S.draw.sel = null; }
  drawBar(); scheduleDraw();
}

function initDrawings() {
  if (!DR) return;  // a viewer started before drawings.js existed does not serve it: the toolbar stays hidden
  let items = [];
  try { items = Draw.load(JSON.parse(localStorage.getItem(DRAW_KEY))); } catch { /* none */ }
  let locked = true;  // 🔒 (owner 13-11-2026): drawings stay put unless unlocked; remembered per device
  try { locked = localStorage.getItem(DRAW_LOCK_KEY) !== "0"; } catch { /* default locked */ }
  S.draw = { items, tool: null, sel: null, placing: null, drag: null, undo: [], hidden: false, open: false, locked };
  $("drawbar").hidden = false; drawBar();
  if ($("penbtn")) { $("penbtn").hidden = false; $("penbtn").onclick = () => drawAction("@pen"); }
  $("drawbar").onclick = (e) => { const b = e.target.closest("[data-dtool]"); if (b) { e.stopPropagation(); drawAction(b.dataset.dtool); } };
  chart.subscribeCrosshairMove(() => scheduleDraw());
  const wrap = $("chartwrap");
  const at = (e) => { const r = $("chart").getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; };
  const own = (e) => e.target.closest("#drawbar, #drawsel, #chartnav, #navlatest");
  $("drawsel").onclick = (e) => { if (e.target.closest("[data-dsel=del]")) { e.stopPropagation(); drawAction("@del"); } };
  const point = (M, q) => ({ x: q.x, t: M.T(q.x), p: M.P(q.y) });
  const finishPlacing = () => {
    const d = S.draw.placing.d;
    S.draw.placing = null;
    snapshot(); S.draw.items.push(d); S.draw.sel = d.id; S.draw.tool = null; saveDrawings(); drawBar(); scheduleDraw();
  };
  // pointer events (doc 73): one path for mouse, finger and pen. A finger gets a wider hit area, and while a tool is
  // active or a drawing is being placed / dragged the chart does not pan or zoom under it (touch blocker below).
  const drawing = () => S.draw && !S.draw.hidden && !!(S.draw.tool || S.draw.placing || S.draw.drag);
  const block = (e) => { if (drawing() && !own(e)) { e.preventDefault(); e.stopPropagation(); } };
  wrap.addEventListener("touchstart", block, { capture: true, passive: false });
  wrap.addEventListener("touchmove", block, { capture: true, passive: false });
  wrap.addEventListener("pointerdown", (e) => {
    if (e.button !== 0 || own(e) || S.draw.hidden) return;
    const HIT0 = Draw.HIT;
    if (e.pointerType === "touch") Draw.HIT = Math.max(HIT0, 16);
    try { downAt(e); } finally { Draw.HIT = HIT0; }
  }, true);
  const downAt = (e) => {
    const M = drawMap(), q = at(e);
    if (!M || q.x < 0 || q.y < 0 || q.x > M.W || q.y > M.H) return;
    const pt = point(M, q);
    if (pt.t === null || pt.p === null) return;
    if (S.draw.placing) { e.stopPropagation(); e.preventDefault(); S.draw.placing.d.pts[1] = { t: pt.t, p: pt.p }; finishPlacing(); return; }
    if (S.draw.tool) {
      e.stopPropagation(); e.preventDefault();
      const tool = Draw.tool(S.draw.tool), d = Draw.create(tool.id, pt, pt);
      if (tool.points === 1) {
        if (tool.id === "text") { const s = prompt("Note text"); if (!s) return; d.text = s; }
        S.draw.placing = { d }; finishPlacing(); return;
      }
      S.draw.placing = { d, start: q, moved: false };
      scheduleDraw(); return;
    }
    if (!drawEditable()) { if (S.draw.sel) select(null); return; }  // locked: the touch goes to the chart
    const sel = S.draw.items.find((d) => d.id === S.draw.sel);
    let hit = sel ? Draw.hit(sel, M, q.x, q.y, true) : null, target = hit ? sel : null;
    if (!hit) for (const d of [...S.draw.items].reverse()) { const h = Draw.hit(d, M, q.x, q.y); if (h) { hit = h; target = d; break; } }
    if (hit) {
      e.stopPropagation(); e.preventDefault();
      if (document.activeElement && document.activeElement !== document.body) document.activeElement.blur();  // Delete must reach the page
      select(target.id);
      S.draw.drag = { id: target.id, orig: JSON.parse(JSON.stringify(target)), part: hit, start: { x: q.x, p: pt.p }, before: JSON.stringify(S.draw.items), moved: false };
      scheduleDraw();
    } else if (S.draw.sel) select(null);
  };
  // right-click on a drawing: select it and show its Delete button instead of the browser menu
  wrap.addEventListener("contextmenu", (e) => {
    if (own(e) || S.draw.hidden || S.draw.tool || !drawEditable()) return;
    const M = drawMap(), q = at(e);
    const d = M && [...S.draw.items].reverse().find((x) => Draw.hit(x, M, q.x, q.y, x.id === S.draw.sel));
    if (!d) return;
    e.preventDefault(); e.stopPropagation();
    if (document.activeElement && document.activeElement !== document.body) document.activeElement.blur();
    select(d.id);
  }, true);
  window.addEventListener("pointermove", (e) => {
    if (!S.draw || (!S.draw.placing && !S.draw.drag)) return;
    const M = drawMap(); if (!M) return;
    const q = at(e), pt = point(M, q);
    if (pt.t === null || pt.p === null) return;
    if (S.draw.placing) {
      S.draw.placing.d.pts[1] = { t: pt.t, p: pt.p };
      const d = S.draw.placing.d;
      if (d.tool === "long" || d.tool === "short") d.stop = Draw.defaultStop(d.tool, d.pts[0].p, d.pts[1].p);
      if (S.draw.placing.start && Math.hypot(q.x - S.draw.placing.start.x, q.y - S.draw.placing.start.y) > 4) S.draw.placing.moved = true;
    } else if (S.draw.drag) {
      const g = S.draw.drag, i = S.draw.items.findIndex((d) => d.id === g.id);
      if (i < 0) return;
      S.draw.items[i] = Draw.moved(g.orig, g.part, g.start, pt, M);
      g.moved = true;
    }
    scheduleDraw();
  });
  const up = () => {
    if (!S.draw) return;
    if (S.draw.placing && S.draw.placing.start && S.draw.placing.moved) finishPlacing();
    else if (S.draw.placing && S.draw.placing.start) S.draw.placing.start = null;  // a click: the next click sets the second point
    if (S.draw.drag) { if (S.draw.drag.moved) { S.draw.undo.push(S.draw.drag.before); saveDrawings(); } S.draw.drag = null; }
  };
  window.addEventListener("pointerup", up);
  window.addEventListener("pointercancel", up);
  wrap.addEventListener("dblclick", (e) => {
    if (!drawEditable()) return;
    const M = drawMap(), q = at(e), d = M && S.draw.items.find((x) => x.tool === "text" && Draw.hit(x, M, q.x, q.y));
    if (!d) return;
    e.stopPropagation();
    const s = prompt("Note text", d.text);
    if (s !== null) { snapshot(); d.text = s; saveDrawings(); scheduleDraw(); }
  }, true);
  document.addEventListener("keydown", (e) => {
    if (!S.draw || e.target.closest("input, textarea, select")) return;
    if (e.key === "Escape") { S.draw.placing = null; S.draw.tool = null; select(null); drawBar(); scheduleDraw(); }
    else if ((e.key === "Delete" || e.key === "Backspace") && S.draw.sel) { e.preventDefault(); drawAction("@del"); }
    else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "z") { e.preventDefault(); drawAction("@undo"); }
  });
  wrap.addEventListener("mousemove", (e) => {
    if (S.draw.tool || S.draw.drag || S.draw.placing || own(e) || !drawEditable()) { wrap.style.cursor = S.draw.tool ? "crosshair" : ""; return; }
    const M = drawMap(), q = at(e);
    wrap.style.cursor = M && S.draw.items.some((d) => Draw.hit(d, M, q.x, q.y, d.id === S.draw.sel)) ? "move" : "";
  });
}

// ---- chart navigation (chartnav.js): − / + / ≫ move the visible window only and ⟳ restores the default viewport
// (fitContent, as when a day opens or Live starts) after redrawing the current state. None fetches, moves the replay
// clock or changes a selection. Clicks within one frame build on the pending window, so rapid clicks never act on a
// stale one.
function initChartNav() {
  if (!CN) return;  // a viewer started before chartnav.js existed does not serve it: the controls stay hidden
  $("chartnav").hidden = false; $("navlatest").hidden = false;
  const tsc = chart.timeScale();
  let pending = null;
  const apply = (fn) => {
    const r = fn(pending || tsc.getVisibleLogicalRange(), S.drawn ? S.drawn.length : 0);
    if (!r) return;
    pending = r;
    tsc.setVisibleLogicalRange(r);
    requestAnimationFrame(() => (pending = null));
  };
  $("navout").onclick = () => apply((r, n) => ChartNav.zoom(r, n, -1));
  $("navin").onclick = () => apply((r, n) => ChartNav.zoom(r, n, 1));
  $("navlatest").onclick = () => { autoPrice(); apply(ChartNav.latest); };
  $("navreset").onclick = () => {
    pending = null;
    if (!S.day) return;
    autoPrice();
    render();
    recentView();
  };
}

// ⟳ and ≫ put the price axis back on automatic: a drag or pinch on the price axis (easy on a phone) switches it to a
// fixed range, which then squashes the candles into a flat line (owner, 16 Nov 2026). Since 16 Dec 2026 also Play, a
// new day, a new timeframe and a story (owner: "it runs candles but where I don't know": they ran above the chart).
function autoPrice() {
  candles.priceScale().applyOptions({ autoScale: true });
  chart.priceScale("vol").applyOptions({ autoScale: true });
}

// ⟳ and the first Live tick: the recent bars at a readable density (ChartNav.recent), not the whole day.
function recentView(tries = 10) {
  const tsc = chart.timeScale();
  if (CN && !tsc.width() && tries > 0) { requestAnimationFrame(() => recentView(tries - 1)); return; }  // pane not laid out yet
  const r = CN ? ChartNav.recent(S.drawn ? S.drawn.length : 0, tsc.width()) : null;
  if (r) tsc.setVisibleLogicalRange(r); else tsc.fitContent();
}

// ---- ez-0.1 entry / exit zones (entryzones.js): FVG / OB of the entry and exit timeframes, listed with the structure
// events, each with its closed-candle rejections (close outside the zone) and their trade levels in price points. A row
// shows only once its market instant and known_ms are at or before the clock. Display only — no orders.
const EZOK = typeof EZ !== "undefined";

function ezPayload() {
  if (!S.day) return null;
  return S.day.entryzones || null;
}

function ezClock() {
  const p = ezPayload();
  return S.mode === "live" && p && p.as_of_ms ? Math.max(S.asOf, Math.floor(p.as_of_ms / 1000)) : S.asOf;
}

function ezItems(tf) {
  if (!EZOK || !S.exec || !(S.exec.zones || []).length) return [];
  return EZ.items(ezPayload(), tf, ezClock(), S.exec.zones);
}

async function loadEntryZones(d) {
  if (!EZOK) return;
  let x;
  try { x = await (await fetch(`/api/entryzones?date=${d}`)).json(); } catch { x = { status: "error", error: "the viewer server did not answer" }; }
  if (!S.day || S.day.date !== d || S.mode === "live") return;
  S.day.entryzones = x.error && !x.status ? { status: "error", error: x.error } : x;
  render();
}

function ezLine(it, tf) {
  const z = it.z, hm = (ms) => fmt(ms / 1000).slice(11, 16), n = (v) => (+v).toFixed(DP);
  const ended = EZ.ENDED.includes(it.state), sel = z.key === S.ezSel;
  const move = it.move ? ` <span class="ezmove" title="created by the move that confirmed this ${esc(it.move)}">${esc(it.move)} move</span>` : "";
  const st = ` <span class="ezst">${esc(it.state.replaceAll("_", " ").toLowerCase())}</span>`;
  const attrs = `data-tf="${tf}" data-at="${it.at_ms / 1000}" data-ez="${esc(z.key)}"`;
  const name = `<span class="ezv ${z.side}">${EZ.tag(z)}</span>`;
  if (it.type === "rejected") {
    const [, , side, entry, stop, risk] = it.entry;
    return `<div class="exev pick ezrej${sel ? " ezsel" : ""}" ${attrs} title="closed ${tf} candle traded into the zone and closed outside it on the ${side} side">` +
      `<small>${hm(it.at_ms)}</small> ✓ rejected ${name} <small>close ${n(entry)} · stop ${n(stop)} · risk ${n(risk)} pts · ${side === "long" ? "▲ long" : "▼ short"}</small>${move}</div>`;
  }
  if (it.type === "touch") return `<div class="exev pick${ended ? " ezended" : ""}${sel ? " ezsel" : ""}" ${attrs}><small>${hm(it.at_ms)}</small> touched ${name} <small>${n(z.bottom)}–${n(z.top)}</small>${move}</div>`;
  return `<div class="exev pick${ended ? " ezended" : ""}${sel ? " ezsel" : ""}" ${attrs}><small>${hm(it.at_ms)}</small> ${name} <small>${n(z.bottom)}–${n(z.top)}</small>${move}${st}</div>`;
}

function ezNote(tf) {
  if (!EZOK || !S.exec || !(S.exec.zones || []).length) return "";
  const p = ezPayload();
  if (!p) return `<small class="verif stale">${EZ.VERSION}: loading…</small>`;
  if (p.status === "ready") return `<small class="verif">${EZ.VERSION} ${tf} zones · ${esc(p.source)}${p.seconds !== null && p.seconds !== undefined ? ` · ${p.seconds} s` : ""}</small>`;
  if (p.status === "sealed") return `<small class="verif stale">${esc(p.reason)}</small>`;
  if (p.status === "pending") return `<small class="verif stale">${EZ.VERSION}: computing…</small>`;
  return `<small class="verif stale">${EZ.VERSION} unavailable: ${esc(p.error || p.reason || p.status)}</small>`;
}

// The selected zone: bounds, state, every visible rejection with entry / stop / risk, and how the levels are made.
function ezDetail() {
  if (!EZOK || !S.ezSel) return "";
  const p = ezPayload();
  if (!p || p.status !== "ready") return "";
  const t = ezClock(), z = Object.values(p.zones).flat().find((r) => r.key === S.ezSel);
  if (!z || !EZ.visible(z, t) || !(S.exec.zones || []).includes(z.kind.toUpperCase())) return "";
  const rows = p.zones[z.tf], move = EZ.moveLabel(z, rows, t), n = (v) => (+v).toFixed(DP);
  const tt = (ms) => fmt(ms / 1000).slice(5, 16), ents = EZ.entries(z, t);
  return `<div class="mtfgroup">Selected ${z.tf} ${EZ.tag(z)} · ${EZ.VERSION}</div><table>` +
    `<tr><td>bounds</td><td>${n(z.bottom)} – ${n(z.top)} (height ${(+z.top - +z.bottom).toFixed(DP)})</td></tr>` +
    `<tr><td>state</td><td>${esc(EZ.state(z, t).replaceAll("_", " ").toLowerCase())}</td></tr>` +
    `<tr><td>confirmed</td><td>${tt(z.confirmed_ms)} IST${z.known_ms !== z.confirmed_ms ? ` · known ${tt(z.known_ms).slice(6)}` : ""}</td></tr>` +
    `<tr><td>structure move</td><td>${move ? `${esc(move)} (the zone was created by the move that confirmed it)` : "not linked to a confirmed break"}</td></tr>` +
    `<tr><td>rejections</td><td>${ents.length ? ents.map((x) => `${tt(x[0])} · ${x[2] === "long" ? "▲ long" : "▼ short"} · entry ${n(x[3])} · stop ${n(x[4])} · risk ${n(x[5])} pts`).join("<br>")
      : "none yet"}</td></tr></table>` +
    `<div class="note">Rejection: ${esc(p.rule)}. Entry reference = that close; stop = zone far edge ${z.side === "bull" ? "−" : "+"} ${esc(p.stop_buffer)} points. ` +
    `Price points from this feed (CoinDCX); a broker's prices may differ, so use the risk distance from your own fill. Display only — no orders.</div>`;
}

function ezLines() {
  if (!EZOK || !S.ezSel) return;
  const p = ezPayload();
  if (!p || p.status !== "ready") return;
  const t = ezClock(), z = Object.values(p.zones).flat().find((r) => r.key === S.ezSel);
  if (!z || !EZ.visible(z, t) || !(S.exec.zones || []).includes(z.kind.toUpperCase())) return;
  const color = z.side === "bull" ? PAL.k("chart-sky") : PAL.k("chart-pink"), style = z.kind === "fvg" ? 2 : 0;
  const line = (price, c, title, st = 0, w = 1) => S.lines.push(candles.createPriceLine({ price: +price, color: c, lineWidth: w,
    lineStyle: st, axisLabelVisible: true, title }));
  line(z.top, color, `EZ ${z.tf} ${EZ.tag(z)}`, style);
  line(z.bottom, color, "", style);
  const ents = EZ.entries(z, t), x = ents[ents.length - 1];
  if (x) { line(x[3], PAL.k("chart-yellow"), `EZ entry ${x[2]}`, 0, 2); line(x[4], PAL.k("dn"), `EZ stop (${p.stop_buffer} beyond)`, 2, 2); }
}

// On the entry / exit timeframe's chart, Analysis view only: per zone created by a structure move, its ez-0.2 valid
// rejections ("✓ Rejection") and its first ez-0.1 rejection ("R1"); later ones are collapsed into the hover (all are
// shown for the selected zone).
function ezMarkers(barAt, trading = false) {
  if (trading || !EZOK || !S.exec || ![S.exec.entry, S.exec.exit].includes(S.tf)) return [];
  const out = [], n2 = (v) => (+v).toFixed(DP);
  for (const it of ezItems(S.tf)) {
    const sel = it.z.key === S.ezSel, up = it.z.side === "bull";
    if (it.type === "touch" || !(sel || it.move && !S.clear)) continue;
    const b = barAt(it.at_ms / 1000);
    if (!b) continue;
    if (it.type === "zone") {
      if (sel) out.push({ time: b.t + IST, position: "inBar", color: PAL.k("chart-yellow"), shape: "circle", text: "Valid from here",
        tip: `${EZ.tag(it.z)} ${it.z.tf}: the zone became valid (confirmed) on this candle` });
      continue;
    }
    const q = it.entry[7], valid = !!q && q[0] === "VALID", n = it.entry[6];
    if (!sel && !valid && n !== 1) continue;
    const all = EZ.entries(it.z, ezClock()).length;
    out.push({ time: b.t + IST, position: up ? "belowBar" : "aboveBar", color: valid ? PAL.k("chart-yellow") : PAL.k("ink-2"), shape: "square",
      text: valid ? "✓ Rejection" : `R${n}`,
      tip: `${it.z.tf} ${EZ.tag(it.z)} ${n2(it.z.bottom)}–${n2(it.z.top)}: ${valid ? "valid rejection (ez-0.2)" : `close-outside ${n} of ${all} (ez-0.1, not a valid rejection)`}` +
        ` — ${EZ.qualityReason(q)}` });
  }
  return out;
}

// ---- Trading / Analysis view (tradeview.js; 32_TRADER_DECISION_VIEW.md). Trading view: liquidity near price, your
// position and the live strategies' own setups. Analysis view: every fact, zones as named boxes, merged markers. Hover any box, line or marker for what it is.
// Display only — nothing here detects, decides for the trader or places an order.
function liqTip(f, st, label) {
  const what = f.kind === "liq.pdh" ? "previous-day high: buy-side liquidity" : f.kind === "liq.pdl" ? "previous-day low: sell-side liquidity"
    : f.kind === "liq.pool" ? `equal ${f.side === "buy_side" ? "highs" : "lows"} pool: ${f.side === "buy_side" ? "buy" : "sell"}-side liquidity`
    : `${f.side === "buy_side" ? "buy-side liquidity above (stops of shorts)" : "sell-side liquidity below (stops of longs)"}`;
  return `${label} ${(+f.price).toFixed(DP)}: ${what} · ${st} · confirmed ${fmt(ts(f.confirmed_at)).slice(11, 16)} IST`;
}


function tvBox(ctx, X, right, paneW, o) {
  let a = X(o.start / 1000);
  const b = o.end !== null ? X(o.end / 1000) : right;
  const yTop = candles.priceToCoordinate(+o.top), yBot = candles.priceToCoordinate(+o.bottom);
  if (yTop === null || yBot === null || a === null || b === null || b < 0 || a > paneW) return;
  const x = a, w = Math.max(b - a, 2), y = Math.min(yTop, yBot), h = Math.max(Math.abs(yBot - yTop), 2);
  ctx.fillStyle = `rgba(${o.rgb},${o.alpha})`; ctx.fillRect(x, y, w, h);
  ctx.strokeStyle = `rgba(${o.rgb},${o.hl ? 1 : 0.8})`; ctx.lineWidth = o.hl ? 2 : 1;
  ctx.setLineDash(o.dash ? [4, 3] : []);
  ctx.strokeRect(Math.round(x) + 0.5, Math.round(y) + 0.5, Math.round(w), Math.round(h));
  ctx.setLineDash([]);
  if (o.valid_ms !== null) {  // ▾ where the zone became valid (no look-ahead: the box is drawn back to its origin)
    const vx = X(o.valid_ms / 1000);
    if (vx !== null) { ctx.fillStyle = `rgba(${o.rgb},1)`; ctx.beginPath(); ctx.moveTo(vx - 4, y - 6); ctx.lineTo(vx + 4, y - 6); ctx.lineTo(vx, y - 1); ctx.fill(); }
  }
  if (o.origin) {  // the candle that made it (FVG middle candle / OB candle), when its timeframe is on the chart
    const bar = (S.day.bars[S.tf] || []).find((k) => k.t * 1000 === o.origin);
    const bx = bar ? X(bar.t) : null, bw = bar ? X(bar.t + tfSeconds(S.tf)) : null;
    const yh = bar ? candles.priceToCoordinate(+bar.h) : null, yl = bar ? candles.priceToCoordinate(+bar.l) : null;
    if (bx !== null && bw !== null && yh !== null && yl !== null) {
      ctx.strokeStyle = `rgba(${o.rgb},0.9)`; ctx.setLineDash([2, 2]); ctx.strokeRect(bx + 0.5, yh - 2.5, Math.max(bw - bx, 3), yl - yh + 5); ctx.setLineDash([]);
    }
  }
  ctx.fillStyle = `rgba(${o.rgb},1)`;
  // the name starts where the box is on screen (owner 18 Dec: a box that began off the left edge had its name cut)
  const lx = Math.max(x, 0), vw = Math.min(x + w, paneW) - lx;
  if (vw > ctx.measureText(o.label).width + 6) ctx.fillText(o.label, lx + 3, h >= 11 ? y + 2 : y - 11);
  S.hoverBoxes.push({ x, y, w, h, tip: o.tip, zone: o.zone || null });
}

function drawTvBoxes(ctx, X, right, paneW) {
  const hm = (ms) => fmt(ms / 1000).slice(11, 16), trading = S.view === "trading";
  if (trading) return;
  for (const { f, st } of S.factBoxes || []) {  // lq-0.5 FVG / OB facts, named
    const end = f.events.find((e) => ["invalid", "mitigated", "expired", "gap"].includes(e.kind) && ts(e.at) <= S.asOf);
    const tfs = tfSeconds(f.tf), formed = ts(f.formed_at) * 1000;
    const label = `${MT ? MTF.factTag(f) : f.kind} ${(+f.attributes.bottom).toFixed(DP)}–${(+f.attributes.top).toFixed(DP)} · ${st}`;
    tvBox(ctx, X, right, paneW, { start: f.kind === "fvg" ? formed - tfs * 1000 : formed, end: end ? ts(end.at) * 1000 : null,
      top: f.attributes.top, bottom: f.attributes.bottom, rgb: st === "active" || st === "touched" ? TV.RGB[f.side] : TV.RGB.spent,
      alpha: st === "active" ? 0.12 : 0.06, dash: f.kind === "fvg", hl: f.id === S.sel, valid_ms: ts(f.confirmed_at) * 1000,
      origin: f.tf === S.tf ? formed : null, label,
      tip: `${label} · lq-0.5 ${f.kind === "fvg" ? "fair value gap" : "order block"} (formed ${hm(formed)}, confirmed ${hm(ts(f.confirmed_at) * 1000)} IST)` });
  }
  const p = ezPayload();
  if (!EZOK || !S.exec || !p || p.status !== "ready" || ![S.exec.entry, S.exec.exit].includes(S.tf)) return;
  const t = ezClock();
  for (const z of (p.zones[S.tf] || []).filter((r) => EZ.visible(r, t) && (S.exec.zones || []).includes(r.kind.toUpperCase()))) {
    const st = EZ.state(z, t);
    if ((S.clear || EZ.ENDED.includes(st) || st === "FULLY_MITIGATED") && z.key !== S.ezSel) continue;
    if (!TV.near(+z.bottom, +z.top, S.ref, S.atr15) && z.key !== S.ezSel) continue;
    const lf = TV.life(z, EZ.events(z, t), tfSeconds(z.tf)), n = EZ.entries(z, t).length;
    tvBox(ctx, X, right, paneW, { start: lf.start, end: lf.end, top: z.top, bottom: z.bottom, rgb: TV.RGB[z.side], alpha: 0.07,
      dash: z.kind === "fvg", hl: z.key === S.ezSel, valid_ms: lf.valid_ms, origin: lf.origin, zone: z,
      label: `${TV.zoneLabel(z, DP, hm)} · ${st.replaceAll("_", " ").toLowerCase()}`,
      tip: `ez-0.1 ${TV.zoneLabel(z, DP, hm)} · ${st.replaceAll("_", " ").toLowerCase()}${n ? ` · closed outside ${n}×` : ""}` });
  }
}

// The view switch and the "On this chart" legend (side panel, both views).
function renderTrade() {
  if (!TVOK) return;
  const sw = $("viewsw");
  sw.querySelectorAll("[data-view]").forEach((b) => b.classList.toggle("on", b.dataset.view === S.view));
  const lines = (S.lineTips || []).length, marks = S.markTips ? S.markTips.size : 0;
  // the legend is reference: it sits behind the ⓘ in the panel's title (doc 37)
  $("tvlegend").innerHTML = `<div class="mtfgroup">On this chart</div><div class="tvlegend">` +
    `<div><i class="sw" style="background:rgba(${TV.RGB.bull},.5)"></i> bullish zone <i class="sw" style="background:rgba(${TV.RGB.bear},.5)"></i> bearish zone ` +
    `<small>(dashed = FVG, solid = OB; ▾ = became valid; dotted outline = the candle that made it)</small></div>` +
    `<div><i class="sw" style="background:var(--chart-orange)"></i> buy-side <i class="sw" style="background:var(--chart-teal)"></i> sell-side <i class="sw" style="background:var(--chart-purple)"></i> previous day ` +
    `<small>liquidity · ${lines} line${lines === 1 ? "" : "s"}</small></div>` +
    `<div><small>${S.view === "trading" ? `${marks} marker${marks === 1 ? "" : "s"} · objects beyond 3 × ATR(15M) of price hidden` : `${marks} marker${marks === 1 ? "" : "s"} (same candle merged)`}. Hover anything on the chart for what it is.</small></div></div>`;
}

function initTradeView() {
  const sw = $("viewsw");
  if (!TVOK || !sw) return;
  sw.hidden = false;
  // the three views (owner 10 Dec 2026, mockup 108): 🔬 Analysis · 📖 Story · 🎯 Trading, always in the header
  sw.onclick = (e) => {
    const b = e.target.closest("[data-view]");
    if (!b || b.dataset.view === S.view) return;
    const story = typeof Story !== "undefined";
    if (b.dataset.view === "story") {  // the last story again, else this market's stories to pick from (Analysis → Stories)
      const mine = story && typeof Legs !== "undefined" && Legs.chosen();
      if (mine) { Story.open(mine); return; }  // the open trade picked in Trading
      if (story && S.lastStory) { Story.openReplay(S.lastStory); return; }
      if (story && S.mode === "live") {  // an open trade of this market: its own story, as it stands now (owner 28 Dec 2026)
        const v = paperOpen()[0], t = S.trades.find((x) => x.market === CMD.key && x.state === "open" && x.url);
        const own = typeof Legs !== "undefined" && !v && t && (t.legs || []).length && Legs.idOf(t);
        if (own) { Story.open(own); return; }  // a builder trade of several legs is told on this chart (doc 116-1)
        if (v && v.story) { Story.open(v.story); return; }
        if (t) { location.href = AppLinks.rehost(t.url); return; }
      }
      S.view = "analysis"; S.stab = "stories"; applySideTab(); render(); loadCoach();
      showInPanel($("storiesout"));
      return;
    }
    if (story && Story.on()) Story.close();
    S.view = TV.view(b.dataset.view);
    render();
    loadCoach();
  };
  chart.subscribeCrosshairMove((param) => {
    const tip = $("tvtip");
    if (!tip) return;
    if (!param.point) { tip.hidden = true; return; }
    const lines = (S.lineTips || []).map((l) => ({ y: candles.priceToCoordinate(l.price), tip: l.tip })).filter((l) => l.y !== null);
    let tips = TV.hit(S.hoverBoxes || [], lines, param.point.x, param.point.y);
    if (param.hoveredObjectId && S.markTips && S.markTips.has(param.hoveredObjectId)) tips = [...S.markTips.get(param.hoveredObjectId), ...tips];
    if (!tips.length) { tip.hidden = true; return; }
    tip.innerHTML = tips.slice(0, 6).map((t) => `<div>${esc(t)}</div>`).join("");
    tip.hidden = false;
    const W = $("chart").clientWidth;
    tip.style.left = `${Math.max(4, Math.min(param.point.x + 14, W - tip.offsetWidth - 4))}px`;
    tip.style.top = `${param.point.y + 16}px`;
  });
}

// ---- The trader's journal trades (journal.js; viewer/journal.py, read-only; 33_JOURNAL_TRADE_REVIEW.md). Each fill is
// drawn once it has happened at the clock; the selected trade gets its position box, levels, a replay card with jumps,
// the result at the clock and what the system showed at the entry. Nothing is written from here: the review is written
// in the journal (links), the chart image is saved locally.
S.jn = { meta: null, date: null, trades: [], sel: null };

async function initJournal() {
  if (!JNOK) return;
  try { S.jn.meta = await (await fetch("/api/journal/meta")).json(); } catch { S.jn.meta = null; }
  const log = $("logHere");
  if (log) log.onclick = () => {
    if (!S.pick || !S.jn.meta || S.jn.meta.error) return;
    // a popup beside the chart (one reused window), so the chart stays in view while logging
    const w = Math.min(820, screen.availWidth - 40), h = Math.min(980, screen.availHeight - 40);
    window.open(JN.logUrl(S.jn.meta.log_url, S.jn.meta.symbol, S.pick, "long", null), "tg_journal_log",
      `popup,width=${w},height=${h},left=${Math.max(0, screen.availWidth - w - 20)},top=20`);
  };
  renderJournal();
}

async function loadJournal(d) {
  if (!JNOK || S.jn.date === d) return;
  S.jn.date = d;
  let r;
  try { r = await (await fetch(`/api/journal?date=${d}`)).json(); } catch { r = { error: "the viewer server did not answer" }; }
  if (S.jn.date !== d) return;
  S.jn.trades = r.trades || [];
  S.jn.error = r.error || null;
  if (S.mode === "live") loadTicket();
  if (!S.jn.sel) S.jn.sel = S.jn.trades.find((t) => t.status === "open") || null;  // an open position is shown by default
  if (S.jn.sel &&!S.jn.trades.some((t) => t.id === S.jn.sel.id)) S.jn.trades.push(S.jn.sel);
  render();
}

async function openTrade(id) {
  let r;
  try { r = await (await fetch(`/api/journal/trade?id=${id}`)).json(); } catch { r = { error: "the viewer server did not answer" }; }
  if (!r.trade) { $("pickmsg").textContent = `Journal trade ${id}: ${r.error || "not found"}`; return; }
  const t = r.trade, end = t.closed_ms || Date.now();
  S.jn.sel = t;
  if (S.exec && !S.meta.mtf.selector.entry_tfs.includes(S.tf)) selectTf(S.exec.entry);
  await loadDay(new Date(t.opened_ms).toISOString().slice(0, 10), Math.floor(Math.min(end, Date.now()) / 1000) + 60);
  S.jn.date = null;
  await loadJournal(S.day.date);
  try {
    const sec = tfSeconds(S.tf), from = Math.floor(t.opened_ms / 1000) - 40 * sec + IST, to = Math.floor(end / 1000) + 20 * sec + IST;
    chart.timeScale().setVisibleRange({ from, to });
  } catch { /* outside the drawn data */ }
}

function jnTrades() { return JNOK && S.day ? S.jn.trades.filter((t) => t.opened_ms <= S.asOf * 1000) : []; }

// Which of your trades get buy / sell markers and closed-trade boxes (⚙ Chart → Your trades; per viewer). The open
// position's line, chip and TP / SL are risk, not history: they are drawn in every mode. A trade picked in the journal
// list is always drawn.
const TMODE_KEY = "sentinel.trademarks", TMODES = ["off", "open", "today", "all"];
S.tmode = (() => { try { const v = localStorage.getItem(TMODE_KEY); return TMODES.includes(v) ? v : "today"; } catch { return "today"; } })();
function clockDayStartMs() { return (Math.floor((S.asOf + IST) / 86400) * 86400 - IST) * 1000; }
function tradeShown(t) {
  if (S.jn.sel && S.jn.sel.id === t.id) return true;
  if (S.tmode === "all") return true;
  if (S.tmode === "off") return false;
  if (JN.position(t, S.asOf * 1000).open) return true;
  return S.tmode === "today" && (t.closed_ms || t.opened_ms) >= clockDayStartMs();
}
function fillShown(atMs) {
  if (S.tmode === "all") return true;
  if (S.tmode === "off") return false;
  if (S.tmode === "open") { const since = activeSinceMs(); return since != null && atMs >= since; }
  return atMs >= clockDayStartMs();
}
// When the open CoinDCX position began: its oldest open lot, else the last fill that left the account flat. null = no
// open position (or it cannot be told), so "Active only" draws no fills of closed trades.
function activeSinceMs() {
  const p = S.acct && S.acct.position;
  if (!p) return null;
  const pr = S.pf && (S.pf.positions || []).find((x) => x.pair === S.acct.pair);
  const ts = ((pr && pr.lots) || []).map((l) => +l.opened_ms).filter((v) => v > 0);
  if (ts.length) return Math.min(...ts);
  let net = (p.side === "long" ? 1 : -1) * +p.qty;
  for (const f of [...(S.acct.fills || [])].sort((a, b) => b.at_ms - a.at_ms)) {
    net -= (f.side === "buy" ? 1 : -1) * +f.qty;
    if (Math.abs(net) < 1e-9) return f.at_ms;
  }
  return null;
}
function initTradeMarks() {
  const groups = ["tmode", "tmodeq"].map($).filter(Boolean);
  const sync = () => groups.forEach((g) => g.querySelectorAll("[data-tmode]").forEach((b) => b.classList.toggle("on", b.dataset.tmode === S.tmode)));
  sync();
  for (const el of groups) el.onclick = (e) => {
    const b = e.target.closest("[data-tmode]"); if (!b) return;
    S.tmode = b.dataset.tmode; sync();
    try { keepSet(TMODE_KEY, S.tmode); } catch { /* per-viewer convenience only */ }
    if (S.day) render();
  };
}

function jnMarkers(barAt) {
  const out = [];
  for (const t of jnTrades()) if (tradeShown(t)) for (const l of t.legs) {
    if (l.at_ms > S.asOf * 1000) continue;
    const b = barAt(l.at_ms / 1000);
    if (b) out.push({ time: b.t + IST, ...JN.marker(t, l, DP) });
  }
  return out;
}

// The price a position is valued at: in Live, CoinDCX's last traded price while this market has an open position (the
// same number as the header's positions and the CoinDCX app's LTP); else the live forming 1M close, else the last
// closed 1M close at the clock.
function jnPrice() {
  const pr = S.mode === "live" && S.acct && S.acct.position && S.pf && (S.pf.positions || []).find((x) => x.pair === S.acct.pair);
  if (tickFresh()) return S.tick.st.price;
  const mk = (pr && pr.last) || (S.mode === "live" && S.acct && S.acct.position && S.acct.position.last);  // the 2 s price first
  if (mk) return +mk;
  if (tickFresh()) return S.tick.st.price;
  if (!S.day) return null;  // the account can arrive before the first live candles (race seen 1 Dec on a story link)
  const f = S.mode === "live" && S.day.forming && S.day.forming["1M"];
  const b = f || ((S.day.bars || {})["1M"] || []).filter((x) => x.ct <= S.asOf).pop();
  return b ? +b.c : null;
}

// Broker-style position lines (owner's reference, CoinDCX app): every position open at the clock gets a solid blue
// line at its average entry with TP / SL lines when recorded; a selected closed trade gets its entry / stop / target.
function jnLines() {
  if (!JNOK || !S.day) return;
  const n = (v) => (+v).toFixed(DP), now = S.asOf * 1000;
  const line = (price, color, title, style, width = 1) => S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: width,
    lineStyle: style, axisLabelVisible: true, title }));
  for (const t of jnTrades()) {
    const pos = JN.position(t, now);
    if (!pos.open || pos.avg == null) continue;
    line(pos.avg, PAL.k("accent"), "", 0, 2);
    S.lineTips.push({ price: pos.avg, tip: `Your open ${t.direction} #${t.id}: ${pos.open} @ ${n(pos.avg)} (average entry) · ${esc(t.strategy)}` });
    if (t.target != null) { line(t.target, PAL.k("up"), "TP", 2); S.lineTips.push({ price: +t.target, tip: `Take profit ${n(t.target)} (journal #${t.id})` }); }
    if (t.stop != null) { line(t.stop, PAL.k("dn"), "SL", 2); S.lineTips.push({ price: +t.stop, tip: `Stop loss ${n(t.stop)} (journal #${t.id}; the time it was set is not recorded)` }); }
  }
  const t = S.jn.sel;
  if (!t || t.opened_ms > now || JN.position(t, now).open) return;
  const e = t.legs.find((l) => l.kind === "entry");
  if (e) { line(e.price, PAL.k("chart-sky"), `Your entry ${n(e.price)}`, 2); S.lineTips.push({ price: +e.price, tip: `Your entry fill ${n(e.price)} (journal #${t.id})` }); }
  if (t.stop != null) { line(t.stop, PAL.k("dn"), "Your stop", 2); S.lineTips.push({ price: +t.stop, tip: `Your stop ${n(t.stop)} — the time it was set is not recorded` }); }
  if (t.target != null) { line(t.target, PAL.k("up"), "Your target", 2); S.lineTips.push({ price: +t.target, tip: `Your target ${n(t.target)}` }); }
}

function drawJnBoxes(ctx, X, right, paneW) {
  const n = (v) => (+v).toFixed(DP), now = S.asOf * 1000, px = jnPrice();
  const top = $("sessfg").getContext("2d");  // the position chip sits above the candles, like the broker app's
  for (const t of jnTrades()) {
    const e = t.legs.find((l) => l.kind === "entry");
    if (!e) continue;
    const pos = JN.position(t, now);
    if (pos.open && pos.avg != null) {
      const y = candles.priceToCoordinate(pos.avg);
      if (y === null) continue;
      const sign = t.direction === "long" ? 1 : -1, pnl = px == null ? null : sign * (px - pos.avg) * pos.open;
      const qty = `${sign < 0 ? "−" : ""}${pos.open}`, money = pnl == null ? "—" : `${JN.money(pnl)} ${t.currency}`;
      top.save();
      top.font = "600 12px Inter, Segoe UI, sans-serif"; top.textBaseline = "middle";
      const x0 = Math.max(8, Math.round(paneW * 0.08)), h = 22, wq = top.measureText(qty).width + 16, wm = top.measureText(money).width + 16;
      top.fillStyle = PAL.k("accent"); top.fillRect(x0, y - h / 2, wq, h);
      top.fillStyle = PAL.k("ink"); top.fillRect(x0 + wq, y - h / 2, wm, h);
      top.strokeStyle = PAL.k("accent"); top.lineWidth = 1; top.strokeRect(x0 + 0.5, y - h / 2 + 0.5, wq + wm, h);
      top.fillStyle = PAL.k("on-accent"); top.fillText(qty, x0 + 8, y + 0.5);
      top.fillStyle = pnl == null ? PAL.k("ink-3") : pnl >= 0 ? PAL.k("up") : PAL.k("dn"); top.fillText(money, x0 + wq + 8, y + 0.5);
      top.restore();
      S.hoverBoxes.push({ x: x0, y: y - h / 2, w: wq + wm, h, tip: `Your open ${t.direction} #${t.id}: ${pos.open} @ ${n(pos.avg)} · open P&L ${money}` +
        `${px == null ? "" : ` at ${n(px)}`} · realized ${JN.money(pos.realized)} ${t.currency}${t.legs.some((l) => l.fees_pending) ? " · fees pending" : ""}` });
      continue;
    }
    if (!tradeShown(t)) continue;
    const endMs = t.closed_ms && t.closed_ms <= now ? t.closed_ms : null;
    const a = X(e.at_ms / 1000), b = endMs ? X(endMs / 1000) : right, ye = candles.priceToCoordinate(+e.price);
    if (a === null || b === null || ye === null || b < 0 || a > paneW) continue;
    const w = Math.max(b - a, 2), sel = S.jn.sel && S.jn.sel.id === t.id;
    const band = (price, rgb) => { const yy = candles.priceToCoordinate(+price); if (yy === null) return;
      ctx.fillStyle = `rgba(${rgb},${sel ? 0.16 : 0.08})`; ctx.fillRect(a, Math.min(ye, yy), w, Math.abs(yy - ye)); };
    if (t.target != null) band(t.target, "34,197,94");
    if (t.stop != null) band(t.stop, "244,63,94");
    ctx.strokeStyle = PAL.a("chart-sky", sel ? 1 : 0.7); ctx.lineWidth = sel ? 2 : 1;
    ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
    const label = `#${t.id} ${t.direction.toUpperCase()} ${+t.planned_quantity || ""} · ${JN.money(pos.realized)} ${t.currency}${t.legs.some((l) => l.fees_pending) ? " before fees" : ""}`;
    ctx.fillStyle = PAL.a("chart-sky", 1); ctx.fillText(label, a + 3, ye + 3);
    S.hoverBoxes.push({ x: a, y: ye - 6, w, h: 12, tip: `Journal trade #${t.id} (${t.strategy}): ${t.direction} from ${n(e.price)} · ${label}` });
  }
}

function renderJournal() {
  const el = $("jnout");
  if (!el) return;
  renderTicket();
  if (!JNOK) { el.innerHTML = '<div class="note">Journal trades unavailable: restart the viewer to serve journal.js.</div>'; return; }
  if (S.day) loadJournal(S.day.date);
  const m = S.jn.meta, hm = (ms) => fmt(ms / 1000).slice(11, 16), n = (v) => (+v).toFixed(DP);
  if (!m || m.error) { el.innerHTML = `<small class="mute">Journal not reachable${m && m.error ? `: ${esc(m.error)}` : ""}.</small>`; return; }
  const list = S.jn.trades;
  let html = list.length ? list.map((t) => `<div class="tvzone pick${S.jn.sel && S.jn.sel.id === t.id ? " sel" : ""}" data-jn="${t.id}">` +
      `#${t.id} ${t.direction === "long" ? "▲" : "▼"} ${esc(t.symbol)} <small>${hm(t.opened_ms)}${t.closed_ms ? `–${hm(t.closed_ms)}` : " · open"} · ` +
      `${t.realized_pnl != null ? `${JN.money(t.realized_pnl)} ${t.currency}` : "—"}${t.realized_r != null ? ` · ${t.realized_r} R` : ""}</small></div>`).join("")
    : `<small class="mute">${S.jn.error ? esc(S.jn.error) : "No journal trades on this day."}</small>`;
  const t = S.jn.sel;
  if (t) {
    const now = S.asOf * 1000, pos = JN.position(t, now), last = (S.day.bars["1M"] || []).filter((b) => b.ct * 1000 <= now).pop();
    const ex = JN.excursion(t, S.day.bars["1M"] || [], now), risk = JN.risk(t), sign = t.direction === "long" ? 1 : -1;
    const mark = jnPrice(), unreal = pos.open && mark != null && pos.avg != null ? sign * (mark - pos.avg) * pos.open : 0;  // same price as the chip
    const e = t.legs.find((l) => l.kind === "entry");
    html += `<div class="mtfgroup">Trade #${t.id} · ${esc(t.strategy)} · ${t.environment}</div><table class="tvlev">` +
      t.legs.map((l) => `<tr${l.at_ms > now ? ' style="opacity:.4"' : ""}><td>${hm(l.at_ms)}</td><td>${JN.KIND[l.kind] || l.kind} ${l.side} ${+l.quantity} @ ${n(l.price)}` +
        ` <small>fee ${l.fees_pending ? "pending" : l.fees == null ? "—" : +l.fees}</small></td></tr>`).join("") +
      `<tr><td>Stop</td><td>${t.stop != null ? `${n(t.stop)} <small>(time set: unknown)</small>` : "<small>none recorded — no R</small>"}</td></tr>` +
      `<tr><td>Result</td><td>${t.realized_pnl != null ? `${JN.money(t.realized_pnl)} ${t.currency}` : "—"}${t.realized_r != null ? ` · ${t.realized_r} R` : ""} <small>(journal)</small></td></tr>` +
      `<tr><td>At ${hm(now)}</td><td>${pos.legs.length ? `open ${pos.open} · realized ${JN.money(pos.realized)} · open P&amp;L ${JN.money(unreal)} ${t.currency}` : "before the entry"}</td></tr>` +
      (ex ? `<tr><td>Best / worst</td><td>${ex.best >= 0 ? "+" : ""}${n(ex.best)} / ${n(ex.worst)} pts${risk ? ` · ${ex.best_r.toFixed(2)} / ${ex.worst_r.toFixed(2)} R` : ""} <small>(closed 1M candles to the clock)</small></td></tr>` : "") +
      `</table><div class="jnjumps">${JN.jumps(t).map((j) => `<button type="button" data-jnat="${Math.floor(j.at_ms / 1000) + 60}">${esc(j.label)} ${hm(j.at_ms)}</button>`).join("")}</div>`;
    html += `<div class="jnlinks"><a href="${t.review_url}" target="_blank" rel="noopener">Write review in Journal ↗</a>` +
      `<a href="${t.journal_url}" target="_blank" rel="noopener">Open in Journal ↗</a>` +
      `<button type="button" id="jnshot">Save chart image</button></div>`;
  }
  html += `<small class="mtfnote">Your journal trades (account #${m.user_id}, read-only; only trades with verified UTC times). ` +
    `Select a candle and use "Log a trade here" to open the journal form prefilled.</small>`;
  el.innerHTML = html;
  renderHdr();
  el.onclick = (ev) => {
    const r = ev.target.closest("[data-jn]");
    if (r) { const t2 = S.jn.trades.find((x) => x.id === +r.dataset.jn); S.jn.sel = S.jn.sel && S.jn.sel.id === t2.id ? null : t2; render(); return; }
    const j = ev.target.closest("[data-jnat]");
    if (j) { setAsOfSec(+j.dataset.jnat); return; }
    if (ev.target.id === "jnshot") saveChartImage();
  };
}

// ---- Trade ticket (Live mode): capture fills without leaving the chart. The page posts to this viewer's server, which
// forwards to the journal with the shared key (viewer/journal.py ticket; the key never reaches the browser); the journal
// stores them through its own service. A fill sent without a fee is "fee pending" until the actual fee is entered in
// the journal. The form is rebuilt only when its shape changes, so typing survives the live refresh.
S.tk = { strategies: null, open: [], sig: null, busy: false, msg: "" };

async function loadTicket() {
  if (!S.jn.meta || !S.jn.meta.ticket) return;
  try {
    if (!S.tk.strategies) S.tk.strategies = (await (await fetch("/api/journal/strategies")).json()).strategies || [];
    S.tk.open = (await (await fetch("/api/journal/open")).json()).trades || [];
  } catch { S.tk.msg = "journal not reachable"; }
  renderTicket();
}

function tkLastPrice() {
  const f = S.day && S.day.forming && (S.day.forming["1M"] || S.day.forming[S.tf]);
  const b = f || (S.day ? (S.day.bars["1M"] || []).filter((x) => x.ct <= S.asOf).pop() : null);
  return b ? (+b.c).toFixed(DP) : "";
}

function tkDefaultStrategy() {
  const want = { XAU: "gold", NAT: "natural gas", XAG: "silver", CLU: "crude", BTC: "bitcoin", ETH: "ether" }[(S.jn.meta.symbol || "").slice(0, 3)] || "";
  const s = S.tk.strategies.find((x) => x.name.toLowerCase().includes(want) && x.name.toLowerCase().includes("coindcx")) ||
    S.tk.strategies.find((x) => x.name.toLowerCase().includes(want)) || S.tk.strategies[0];
  return s ? s.version_id : null;
}

function renderTicket() {
  const el = $("jnticket");
  if (!el) return;
  const live = S.mode === "live", m = S.jn.meta;
  if (!JNOK || !m || m.error || !m.ticket) { el.innerHTML = m && !m.ticket ? '<small class="mute">Trade ticket off (no key configured).</small>' : ""; S.tk.sig = null; return; }
  if (!live) { el.innerHTML = '<small class="mute">Trade ticket: switch to LIVE to capture fills from the chart.</small>'; S.tk.sig = null; return; }
  if (!S.tk.loading && (S.tk.strategies === null || Date.now() - (S.tk.at || 0) > 30000)) {  // first use, then open trades every 30 s
    S.tk.loading = true; S.tk.at = Date.now();
    loadTicket().finally(() => { S.tk.loading = false; });
  }
  const o = S.tk.open[0] || null;
  const sig = JSON.stringify([o && o.id, o && o.open_quantity, (S.tk.strategies || []).length]);
  if (sig !== S.tk.sig) {
    S.tk.sig = sig;
    const strat = (S.tk.strategies || []).map((s) => `<option value="${s.version_id}"${s.version_id === tkDefaultStrategy() ? " selected" : ""}>${esc(s.name)} · v${s.version}</option>`).join("");
    el.innerHTML = o
      ? `<div class="mtfgroup">Ticket · open #${o.id} ${o.direction === "long" ? "▲ LONG" : "▼ SHORT"} · ${+o.open_quantity} open</div>` +
        `<div class="tkrow"><label>Qty <input id="tk-qty" inputmode="decimal" placeholder="${+o.open_quantity}"></label>` +
        `<label>Price <input id="tk-px" inputmode="decimal"></label><label>Fee <input id="tk-fee" inputmode="decimal" placeholder="pending"></label>` +
        `<label>As <select id="tk-kind"><option value="exit">exit</option><option value="target">target</option><option value="stop">stop</option></select></label></div>` +
        `<div class="tkrow"><button type="button" data-tk="half">Exit ½</button><button type="button" data-tk="all">Exit all</button><button type="button" data-tk="qty">Exit qty</button></div>`
      : `<div class="mtfgroup">Ticket · new trade (${esc(m.symbol || "")})</div>` +
        `<div class="tkrow"><label class="wide">Strategy <select id="tk-strat">${strat}</select></label>` +
        `<label>Account <select id="tk-env"><option value="live">Live</option><option value="paper">Paper</option></select></label></div>` +
        `<div class="tkrow"><label>Qty <input id="tk-qty" inputmode="decimal"></label><label>Price <input id="tk-px" inputmode="decimal"></label>` +
        `<label>Stop <input id="tk-stop" inputmode="decimal"></label><label>Target <input id="tk-tgt" inputmode="decimal"></label>` +
        `<label>Fee <input id="tk-fee" inputmode="decimal" placeholder="pending"></label></div>` +
        `<div class="tkrow"><button type="button" class="buy" data-tk="buy">▲ Buy</button><button type="button" class="sell" data-tk="sell">▼ Sell</button></div>`;
    el.insertAdjacentHTML("beforeend", '<small class="mute" id="tk-msg"></small>');
    $("tk-px").oninput = (e) => (e.target.dataset.dirty = "1");
    el.onclick = (e) => { const b = e.target.closest("[data-tk]"); if (b) submitTicket(b.dataset.tk); };
  }
  const px = $("tk-px");
  if (px && !px.dataset.dirty) px.value = tkLastPrice();
  if ($("tk-msg")) $("tk-msg").textContent = S.tk.msg;
}

async function submitTicket(action) {
  if (S.tk.busy) return;
  const v = (id) => ($(id) ? $(id).value.trim() : "");
  const o = S.tk.open[0] || null, now = new Date().toISOString();
  let url, body;
  if (o) {
    const qty = action === "half" ? String(+o.open_quantity / 2) : action === "all" ? String(+o.open_quantity) : v("tk-qty");
    url = "/api/journal/ticket/fill";
    body = { trade_id: o.id, quantity: qty, price: v("tk-px"), executed_at: now, fee: v("tk-fee") || null, kind: v("tk-kind") || "exit" };
  } else {
    url = "/api/journal/ticket/open";
    body = { strategy_version_id: +v("tk-strat"), side: action === "buy" ? "long" : "short", quantity: v("tk-qty"), price: v("tk-px"),
      executed_at: now, stop: v("tk-stop") || null, target: v("tk-tgt") || null, fee: v("tk-fee") || null, environment: v("tk-env") || "live" };
  }
  S.tk.busy = true; S.tk.msg = "Saving…"; renderTicket();
  let r, out;
  try { r = await fetch(url, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) }); out = await r.json(); }
  catch { r = { ok: false }; out = { message: "the viewer server did not answer" }; }
  S.tk.busy = false;
  if (!r.ok) { S.tk.msg = `Not saved: ${out.message || "error"}${out.errors ? " — " + Object.values(out.errors).flat().join(" ") : ""}`; renderTicket(); return; }
  S.tk.msg = `Saved #${out.trade.id} (${out.trade.status})${body.fee ? "" : " · fee pending: enter it in the journal"}`;
  S.tk.sig = null;
  S.jn.date = null;
  await loadJournal(S.day.date);
  const t = S.jn.trades.find((x) => x.id === out.trade.id);
  if (t) S.jn.sel = t;
  await loadTicket();
  render();
}

// ---- Alerts (34_ALERTS.md): the page side. The alert loop (alerts/__main__.py) checks strategy signals, price levels and
// zones every 10 s, also when no page is open, and sends the Windows notification and Telegram; this page lists them,
// adds / deletes the trader's alerts (the viewer writes alerts.json), and plays one chime + shows a banner for each new
// one. "🔔 Alert" arms the chart: the next click sets a price alert there, or a zone alert when it lands on a zone box.
S.al = { data: null, arm: false, last: undefined, err: "", audio: null };

function alertChime() {
  try {
    S.al.audio = S.al.audio || new (window.AudioContext || window.webkitAudioContext)();
    const ctx = S.al.audio, t = ctx.currentTime;
    for (const [f, at] of [[880, 0], [1320, 0.16]]) {
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.type = "sine"; o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, t + at); g.gain.exponentialRampToValueAtTime(0.25, t + at + 0.02);
      g.gain.exponentialRampToValueAtTime(0.0001, t + at + 0.5);
      o.connect(g).connect(ctx.destination); o.start(t + at); o.stop(t + at + 0.55);
    }
  } catch { /* no audio on this browser */ }
}

function alertBanner(rows) {
  const b = $("alertbanner");
  if (!b || !rows.length) return;
  S.al.bannerRows = rows;
  const body = rows.slice(0, 3).map((r, i) => `<div>🔔 ${esc(r.text).replaceAll("\n", "<br>")}${r.kind === "health" || r.kind === "test" ? ""
    : ` <button type="button" data-albanner="${i}">show</button>`}</div>`).join("");
  const first = String(rows[0].text || "").split("\n").filter(Boolean).join(" · ");
  chartNote(body, `🔔 ${rows.length > 1 ? `${rows.length} new · ` : ""}${first}`, 30000);
}

// The chart's note (a new alert, a marked alert's words, Replay notes). Owner 16 Dec 2026: it showed as a big see-through
// card over the middle of every chart. Now one solid line at the top left that never covers the price scale: ▾ (or a tap
// on the line) opens the whole message, ✕ closes, and it goes by itself after `ms` unless it is open. One template for
// every market (all the charts serve this file).
function chartNote(html, summary, ms) {
  const b = $("alertbanner");
  if (!b) return;
  if (summary == null) {  // the message's own words on one line: its title, then its lines
    const d = document.createElement("div");
    d.innerHTML = html.replace(/<br\s*\/?>/gi, " · ").replace(/<\/div>/gi, " · </div>");
    d.querySelectorAll("small, button").forEach((x) => x.remove());
    summary = d.textContent.replace(/(\s*·\s*)+/g, " · ").replace(/^ · | · $/g, "").replace(/^(🔔\s*)+/u, "🔔 ").trim();
  }
  b.innerHTML = `<div class="abhead"><span class="absum">${esc(summary)}</span>` +
    `<button type="button" class="abmore" title="Show the whole message" aria-expanded="false">▾</button>` +
    `<button type="button" class="abx" title="Close" aria-label="Close">✕</button></div><div class="abbody">${html}</div>`;
  b.classList.remove("open");
  b.hidden = false;
  clearTimeout(S.al.bannerTimer);
  S.al.bannerTimer = setTimeout(() => chartNoteClose(), ms);
  chartNoteRepaint();
}

function chartNoteClose() {
  const b = $("alertbanner");
  if (!b || b.hidden) return;
  clearTimeout(S.al.bannerTimer);
  b.hidden = true; b.classList.remove("open");
  chartNoteRepaint();
}

function chartNoteRepaint() {  // the 🔔 time tag on the chart steps below the note (drawAlertMark)
  if (typeof drawSessions === "function" && S.day) { try { drawSessions(); } catch { /* chart not ready */ } }
}

async function loadAlerts() {
  let d;
  try { d = await (await fetch("/api/alerts")).json(); S.al.err = ""; } catch { S.al.err = "alerts not reachable"; renderAlerts(); return; }
  const fired = d.fired || [];
  if (S.al.last !== undefined) {  // new since the last poll (the first load only remembers where it is)
    const fresh = [];
    for (const r of fired) { if (r.id === S.al.last) break; fresh.push(r); }
    if (fresh.length) { if (d.settings.sound) alertChime(); alertBanner(fresh); }
    if (fresh.some((r) => r.kind === "ema5")) S.e5p.at = 0;  // a new message: its marks now, not within the minute
    if (fresh.some((r) => r.kind === "emabuy")) S.ebp.at = 0;
  }
  S.al.last = fired.length ? fired[0].id : null;
  S.al.data = d;
  renderAlerts();
  // opened from a Telegram link before the alert history arrived: now its words, names and drawing
  // once: a link whose alert is not in the history re-opened its note every 10 s, also after ✕ (owner 16 Dec, "every chart")
  if (S.al.mark && S.al.mark.fromLink && !S.al.mark.id && !S.al.mark.pending) { S.al.mark.fromLink = false; alertFocus(); }
  if (d.ema5) e5pTick(d);
  if (d.emabuy) ebpTick(d);
}

async function alertPost(path, body) {
  let r, out;
  try {
    r = await fetch(path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    out = await r.json();
  } catch { r = { ok: false }; out = { error: "the viewer server did not answer" }; }
  if (!r.ok) { S.al.err = out.error || "not saved"; renderAlerts(); if (path.endsWith("/add")) chartToast(`Alert not saved: ${S.al.err}`, true); return false; }
  S.al.err = ""; S.al.data = { ...out, telegram: S.al.data && S.al.data.telegram }; renderAlerts();
  if (path.endsWith("/add")) {  // say where it went: on a phone the alert list is out of sight (doc 73)
    const a = (out.alerts || [])[out.alerts ? out.alerts.length - 1 : 0];
    chartToast(a ? `🔔 Alert set · ${a.kind === "price" ? `${(+a.level).toFixed(DP)} (${a.direction})` : esc(a.label || a.kind)}` : "🔔 Alert set");
  }
  return true;
}

// A short message over the chart (alert set / not saved), gone after 3 s.
function chartToast(text, bad = false) {
  const el = $("chtoast");
  if (!el) return;
  el.textContent = text; el.className = bad ? "bad" : ""; el.hidden = false;
  clearTimeout(chartToast.t); chartToast.t = setTimeout(() => (el.hidden = true), 3000);
}

function alertArm(on) {
  S.al.arm = on;
  const b = $("alertArm");
  if (b) { b.classList.toggle("armed", on); b.textContent = on ? "＋ Tap the chart… (Esc)" : "＋ Alert here"; }
  if ($("armbar")) $("armbar").hidden = !on;  // on the chart itself, where the finger is (doc 73)
}

// What an alert at a chart point would be: the zone box under it, else the price at that height (null: off the scale).
function alertTarget(x, y) {
  const box = [...(S.hoverBoxes || [])].reverse().find((b) => b.zone && x >= b.x && x <= b.x + b.w && y >= b.y - 2 && y <= b.y + b.h + 2);
  if (box) {
    const z = box.zone;
    return { kind: "zone", zone: { key: z.key, tf: z.tf, kind: z.kind, side: z.side, top: z.top, bottom: z.bottom } };
  }
  const p = candles.coordinateToPrice(y);
  return p === null ? null : { kind: "price", level: (+p).toFixed(DP) };
}

function alertAddAt(t) {
  if (t) alertPost("/api/alerts/add", { ...t, last: tkLastPrice() });
}

// The chart click while armed: a zone box under the pointer → zone alert, else a price alert at that height.
function alertClick(param) {
  if (!S.al.arm || !param || !param.point) return false;
  alertArm(false);
  alertAddAt(alertTarget(param.point.x, param.point.y));
  return true;
}

// Right-click on the chart (not on a drawing, which has its own menu): a one-line menu to set an alert right there.
function alertMenu(e) {
  if (e.defaultPrevented || (S.draw && S.draw.tool)) return;
  const host = $("chart"), r = host.getBoundingClientRect();
  const t = alertTarget(e.clientX - r.left, e.clientY - r.top);
  if (!t) return;
  e.preventDefault();
  let m = $("almenu");
  if (!m) { m = document.createElement("div"); m.id = "almenu"; document.body.appendChild(m); }
  const n = (v) => (+v).toFixed(DP);
  m.innerHTML = `<button type="button">🔔 Alert ${t.kind === "zone" ? `on ${esc(t.zone.tf)} ${esc(String(t.zone.kind).toUpperCase())} ${n(t.zone.bottom)}–${n(t.zone.top)}` : `at ${esc(t.level)}`}</button>`;
  m.style.left = `${e.clientX + window.scrollX}px`; m.style.top = `${e.clientY + window.scrollY}px`; m.hidden = false;
  m.firstChild.onclick = () => { m.hidden = true; alertAddAt(t); };
  setTimeout(() => document.addEventListener("pointerdown", (ev) => { if (!m.contains(ev.target)) m.hidden = true; }, { once: true }), 0);
}

// ---- CoinDCX account (36_COINDCX_ACCOUNT_SYNC.md P1): your live position, open orders and fills, read-only from the
// viewer's /api/account (cached server-side; CoinDCX is read at most every 8 s). Display only: nothing is written to the
// journal. The position, its TP / SL / liquidation and open orders are drawn in Live mode (they are "now"); fills are
// drawn as markers on their candles in both modes, up to the clock.
S.acct = null;

async function loadAccount() {
  try { S.acct = await (await fetch("/api/account")).json(); } catch { S.acct = { enabled: true, error: "the viewer server did not answer", position: null, orders: [], fills: [] }; }
  renderAccount();
  if (S.day) render();
}

function acctLive() { return S.mode === "live" && S.acct && S.acct.enabled; }

// Two wallets (65_TWO_WALLETS.md, mockup 93): a market can hold an INR and a USDT position at once; they never net. Each
// gets its own lines, chip and card, labelled ₹ INR / $ USDT. With one wallet open everything looks as before.
const WSYM = { INR: "₹", USDT: "$" };
function acctPositions() { return S.acct ? S.acct.positions || (S.acct.position ? [S.acct.position] : []) : []; }
function acctTwo() { return acctPositions().length > 1; }
function wtag(w) { return acctTwo() ? `${WSYM[w || "INR"] || ""} ${w || "INR"} ` : ""; }
function pfRowOf(w) { return S.pf && S.acct && (S.pf.positions || []).find((x) => x.pair === S.acct.pair && (x.margin || "INR") === (w || "INR")); }

// Since P2 every CoinDCX trade is also a journal trade: its fills are drawn once (as journal fills) and its open
// position by the journal (line, chip, TP / SL); this layer then adds only what the journal lacks.
function acctJournalOrders() {
  const ids = new Set();
  for (const t of (S.jn && S.jn.trades) || []) for (const l of t.legs) if (l.order_id) ids.add(l.order_id);
  return ids;
}

function acctPositionInJournal() {
  const now = S.asOf * 1000;
  return JNOK && ((S.jn && S.jn.trades) || []).some((t) => t.imported_from === "coindcx_futures" && JN.position(t, now).open);
}

function acctPnl(p, px) {
  if (!p || px == null) return null;
  return (p.side === "long" ? 1 : -1) * (px - +p.entry) * +p.qty;
}

function acctLines() {
  if (!acctLive()) return;
  const n = (v) => (+v).toFixed(DP), all = acctPositions();
  const line = (price, color, title, style, width = 1) => S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: width,
    lineStyle: style, axisLabelVisible: true, title }));
  const inJournal = acctPositionInJournal(), tpsl = new Set(), lotOf = new Map();
  for (const p of all.length ? all : [null]) acctPositionLines(p, inJournal, line, n, tpsl, lotOf);
  for (const o of S.acct.orders) {  // a position's own TP / SL are already drawn above
    if (!o.level || (o.whole_position && tpsl.has((+o.level).toFixed(DP)))) continue;
    const ln = lotOf.get(o.id);
    line(o.level, PAL.k("chart-violet"), `${ln ? `Lot ${ln} ` : ""}${o.name} ${o.side.toUpperCase()}${o.qty ? " " + o.qty : ""}`, 2);
    S.lineTips.push({ price: +o.level, tip: `CoinDCX open order: ${o.name} ${o.side} ${o.whole_position ? "whole position" : o.qty} at ${n(o.level)} (${o.status})` });
  }
}

// One wallet's position: entry, TP / SL / liquidation and its lots (the journal draws its own entry and chip).
function acctPositionLines(p, inJournal, line, n, tpsl, lotOf) {
  const w = p && (p.margin || "INR"), tg = p ? wtag(w) : "";
  if (p && inJournal) {
    // the journal draws its own stop / target; CoinDCX's real triggers are drawn too unless the journal shows the same
    // level (a synced trade often has none: then these were missing from the chart — owner 13-11-2026)
    const jt = JNOK && ((S.jn && S.jn.trades) || []).find((t) => t.imported_from === "coindcx_futures" && JN.position(t, S.asOf * 1000).open
      && (!acctTwo() || t.direction === p.side));
    const same = (a, b) => a != null && b != null && (+a).toFixed(DP) === (+b).toFixed(DP);
    if (p.take_profit && !same(jt && jt.target, p.take_profit)) { line(p.take_profit, PAL.k("up"), `${tg}TP`, 2); S.lineTips.push({ price: +p.take_profit, tip: `CoinDCX take profit ${n(p.take_profit)} (whole position${acctTwo() ? `, ${w} wallet` : ""})` }); }
    if (p.stop_loss && !same(jt && jt.stop, p.stop_loss)) { line(p.stop_loss, PAL.k("dn"), `${tg}SL`, 2); S.lineTips.push({ price: +p.stop_loss, tip: `CoinDCX stop loss ${n(p.stop_loss)} (whole position${acctTwo() ? `, ${w} wallet` : ""})` }); }
    if (p.liquidation) { line(p.liquidation, PAL.k("chart-orange"), `${tg}Liq`, 1); S.lineTips.push({ price: +p.liquidation, tip: `CoinDCX liquidation price ${n(p.liquidation)}` }); }
  } else if (p) {
    line(p.entry, PAL.k("accent"), tg.trim(), 0, 2);
    S.lineTips.push({ price: +p.entry, tip: `CoinDCX: your open ${p.side} ${p.qty} @ ${n(p.entry)} (average entry) · ${p.leverage}× · ${p.margin}-margined` });
    if (p.take_profit) { line(p.take_profit, PAL.k("up"), `${tg}TP`, 2); S.lineTips.push({ price: +p.take_profit, tip: `CoinDCX take profit ${n(p.take_profit)} (whole position${acctTwo() ? `, ${w} wallet` : ""})` }); }
    if (p.stop_loss) { line(p.stop_loss, PAL.k("dn"), `${tg}SL`, 2); S.lineTips.push({ price: +p.stop_loss, tip: `CoinDCX stop loss ${n(p.stop_loss)} (whole position${acctTwo() ? `, ${w} wallet` : ""})` }); }
    if (p.liquidation) { line(p.liquidation, PAL.k("chart-orange"), `${tg}Liq`, 1); S.lineTips.push({ price: +p.liquidation, tip: `CoinDCX liquidation price ${n(p.liquidation)}` }); }
  }
  for (const v of [p && p.take_profit, p && p.stop_loss].filter(Boolean)) tpsl.add((+v).toFixed(DP));
  // lots (38): each lot's entry, and its name on its own SL / TP orders; typed levels dotted
  const pr = p ? pfRowOf(w) : null;
  const lots = pr && (pr.lots || []).length && (pr.lots.length > 1 || pr.lots.some((l) => l.split)) ? pr.lots : [];
  for (const l of lots) {
    line(l.entry, PAL.k("accent"), `${tg}Lot ${l.name} ${l.qty}`, 1, 1);
    S.lineTips.push({ price: +l.entry, tip: `Lot ${l.name}: ${l.side} ${l.qty} @ ${n(l.entry)} · open ${usd(l.pnl_usdt)}` });
    for (const o of [l.sl, l.tp, ...(l.extra || [])]) if (o && o.id) lotOf.set(o.id, l.name);
    if (l.sl_source === "manual") { line(l.stop_loss, PAL.k("dn"), `Lot ${l.name} SL (typed)`, 1); S.lineTips.push({ price: +l.stop_loss, tip: `Lot ${l.name} stop typed in Sentinel: there is NO stop order on CoinDCX` }); }
    if (l.tp_source === "manual") { line(l.take_profit, PAL.k("up"), `Lot ${l.name} TP (typed)`, 1); S.lineTips.push({ price: +l.take_profit, tip: `Lot ${l.name} target typed in Sentinel: no order on CoinDCX` }); }
  }
}

function acctMarkers(barAt) {
  if (!S.acct || !S.acct.enabled) return [];
  const n = (v) => (+v).toFixed(DP), out = [], journaled = acctJournalOrders();
  for (const f of S.acct.fills || []) {
    if (journaled.has(f.order_id) || !fillShown(f.at_ms)) continue;  // journal fills are drawn as journal fills
    if (f.at_ms > S.asOf * 1000 + (S.mode === "live" ? 120000 : 0)) continue;
    const b = barAt(f.at_ms / 1000 + 1);
    if (!b) continue;
    const buy = f.side === "buy";
    out.push({ time: b.t + IST, position: buy ? "belowBar" : "aboveBar", color: buy ? PAL.k("accent") : PAL.k("chart-orange"),
      shape: buy ? "arrowUp" : "arrowDown", text: `${buy ? "B" : "S"} ${f.qty}`,
      tip: `CoinDCX fill: ${f.side.toUpperCase()} ${f.qty} @ ${n(f.price)} · fee ${f.fee} · ${fmt(f.at_ms / 1000).slice(5, 19)} IST` +
        `${f.pieces > 1 ? ` (${f.pieces} pieces of one order)` : ""}${f.maker ? " · maker" : ""}` });
  }
  return out;
}

// The position chip (quantity | open P&L), like the journal's and the CoinDCX app's, on the entry line.
function drawAccountChip(fg) {
  if (!acctLive() || !S.acct.position || acctPositionInJournal()) return;  // the journal draws its own chip
  for (const p of acctPositions()) drawWalletChip(fg, p);
}
function drawWalletChip(fg, p) {
  const y = candles.priceToCoordinate(+p.entry), px = jnPrice();
  if (y === null) return;
  const pnl = acctPnl(p, px), qty = `${acctTwo() ? (WSYM[p.margin || "INR"] || "") + " " : ""}${p.side === "short" ? "−" : ""}${p.qty}`;
  const money = pnl == null ? "—" : `${pnl >= 0 ? "+" : "−"}${Math.abs(pnl).toFixed(2)} USDT`;
  const paneW = chart.timeScale().width();
  fg.save();
  fg.font = "600 12px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
  const x0 = Math.max(8, Math.round(paneW * 0.08)), h = 22, wq = fg.measureText(qty).width + 16, wm = fg.measureText(money).width + 16;
  fg.fillStyle = PAL.k("accent"); fg.fillRect(x0, y - h / 2, wq, h);
  fg.fillStyle = PAL.k("ink"); fg.fillRect(x0 + wq, y - h / 2, wm, h);
  fg.strokeStyle = PAL.k("accent"); fg.lineWidth = 1; fg.strokeRect(x0 + 0.5, y - h / 2 + 0.5, wq + wm, h);
  fg.fillStyle = PAL.k("on-accent"); fg.fillText(qty, x0 + 8, y + 0.5);
  fg.fillStyle = pnl == null ? PAL.k("ink-3") : pnl >= 0 ? PAL.k("up") : PAL.k("dn"); fg.fillText(money, x0 + wq + 8, y + 0.5);
  fg.restore();
  S.hoverBoxes.push({ x: x0, y: y - h / 2, w: wq + wm, h, tip: `CoinDCX ${p.margin || "INR"} wallet: your open ${p.side} ${p.qty} @ ${(+p.entry).toFixed(DP)}` +
    ` · open P&L ${money}${px == null ? "" : ` at ${(+px).toFixed(DP)}`} (quantity × move, before fees and funding)` });
}

function renderAccount() {
  const el = $("acctout"), a = S.acct;
  if (!el) return;
  renderPos();
  if (!a) { el.innerHTML = '<small class="mute">loading…</small>'; return; }
  if (!a.enabled) { el.innerHTML = `<small class="mute">off: ${esc(a.reason || "")}</small>`; return; }
  const n = (v) => (+v).toFixed(DP), p = a.position, px = jnPrice(), pnl = acctPnl(p, px);
  const today = (a.fills || []).filter((f) => f.at_ms >= Date.now() - 24 * 3600 * 1000).reverse();
  el.innerHTML =
    (a.error ? `<div class="alerr">${esc(a.error)} · showing the last good read</div>` : "") +
    (p ? `<div class="acctpos ${p.side}"><b>${p.side === "long" ? "▲ LONG" : "▼ SHORT"} ${esc(p.qty)} @ ${n(p.entry)}</b>` +
      `${pnl == null ? "" : ` · open <b class="${pnl >= 0 ? "up" : "down"}">${pnl >= 0 ? "+" : "−"}${Math.abs(pnl).toFixed(2)} USDT</b> at ${n(px)}`}` +
      `<br><small>SL ${p.stop_loss ? n(p.stop_loss) : "—"} · TP ${p.take_profit ? n(p.take_profit) : "—"} · liq ${p.liquidation ? n(p.liquidation) : "—"} · ${esc(String(p.leverage))}× · ${esc(p.margin || "")}</small></div>`
      : '<small class="mute">no open position</small>') +
    ((a.orders || []).length ? `<div class="mtfgroup">Open orders (${a.orders.length})</div>` + a.orders.map((o) =>
      `<div class="alitem">${esc(o.name)} ${esc(o.side.toUpperCase())} ${o.whole_position ? "whole position" : esc(o.qty || "")} at ${o.level ? n(o.level) : "market"} <small>${esc(o.status)}</small></div>`).join("") : "") +
    `<div class="mtfgroup">Fills · last 24 h (${today.length})</div>` +
    (today.length ? today.slice(0, 8).map((f) => `<div class="alitem fired"><small>${fmt(f.at_ms / 1000).slice(11, 19)}</small> ${f.side === "buy" ? "BUY" : "SELL"} ${esc(f.qty)} @ ${n(f.price)} <small>fee ${esc(f.fee)}${f.pieces > 1 ? ` · ${f.pieces} pieces` : ""}</small></div>`).join("")
      : '<small class="mute">none</small>') +
    `<div><small class="mute">CoinDCX, read-only · updated ${a.checked_ms ? fmt(a.checked_ms / 1000).slice(11, 19) : "—"} IST · trades go to the journal automatically (account sync)</small></div>`;
}

// ---- Layout (37_PAGE_LAYOUT.md): your trades and alerts live in header drawers; the right column is analysis only,
// with one short position line on top while a position is open; the chart footer says how today went.
const STAB_KEY = "sentinel.sidetab";
S.stab = (() => {
  const t = new URLSearchParams(location.search).get("tab");  // ?tab=stories: a link that opens a side tab (doc 102 links)
  if (t) return t;
  try { return localStorage.getItem(STAB_KEY) || "now"; } catch { return "now"; }
})();

// doc 102: the Analysis "Stories" tab — each strategy on this market: its funnel and its stories, each opening its Story view
async function loadStories() {
  const el = $("storiesout");
  if (!el) return;
  let d;
  try { d = await (await fetch("/api/stories")).json(); } catch { el.innerHTML = '<div class="note">Stories are not available right now.</div>'; return; }
  const secs = d.sections || [];
  if (!secs.length) { el.innerHTML = '<div class="note">No strategy runs on this market yet.</div>'; return; }
  const hm = (ms) => new Date(ms + 19800000).toISOString().slice(5, 16).replace("T", " ");
  const one = (x) => {
    if (x.error) return `<h3 class="sthd">${esc(x.engine)}</h3><div class="note">Not available: ${esc(x.error)}</div>`;
    const f = x.funnel, top = Math.max(f.signals || (f.setups || 0) + (f.not_confirmed || 0), 1);
    const bar = (lab, n, cls = "") => `<div class="fbar"><span>${lab}</span><i class="${cls}" style="width:${Math.round(100 * n / top)}%"></i><b class="mono">${n}</b></div>`;
    const head = x.kind === "limit"
      ? `<div class="note">last 21 days · every signal its own trade · result <b>${f.net_r >= 0 ? "+" : ""}${f.net_r}R</b></div>` +
        `<div class="fun">${bar("Setup (CHoCH)", f.signals)}${bar("Order (gap)", f.order)}${bar("Filled", f.filled)}${bar("Won", f.won, "won")}</div>` +
        `<div class="note">Not filled: ${f.void} void (target first) · ${f.cancelled} cancelled · ${f.no_gap} no gap · lost ${f.lost}.</div>`
      : `<div class="note">last ${f.days} days (what its story reads) · one trade at a time · result <b>${f.net >= 0 ? "+" : ""}${f.net} ${esc(f.unit)}</b></div>` +
        `<div class="fun">${f.not_confirmed ? bar("Formed", f.setups + f.not_confirmed) : ""}${bar("Setups (ready)", f.setups)}${bar("Taken", f.taken)}${bar("Won", f.won, "won")}</div>` +
        (f.not_confirmed ? `<div class="note">${f.not_confirmed} formed but not confirmed (no trade).</div>` : "");
    const list = x.stories.length ? x.stories.map((s) => `<button type="button" class="srow" data-story="${esc(s.id)}"><span>${hm(s.at_ms)} · ${s.side === "buy" ? "▲ BUY" : "▼ SELL"}</span>` +
      `<span class="o${s.r != null ? (s.r > 0 ? " up" : " dn") : ""}">${esc(s.outcome)}</span></button>`).join("") : '<div class="note">No setup in this window.</div>';
    return `<h3 class="sthd">${esc(x.name)}</h3>${head}${list}`;
  };
  el.innerHTML = secs.map(one).join("") + '<div class="note">Forming is counted once the forming steps are recorded (they show in each story now).</div>';
  el.onclick = (e) => { const b = e.target.closest("[data-story]"); if (b && typeof Story !== "undefined") Story.open(b.dataset.story); };
}

function applySideTab() {
  const tab = TVOK && S.view === "trading" ? "now" : S.stab;
  if (tab === "stories") loadStories();
  document.querySelectorAll(".side > .panel[data-tab]").forEach((p) => p.classList.toggle("tabhide", p.dataset.tab !== tab));
  document.querySelectorAll("#sidetabs [data-stab]").forEach((b) => b.classList.toggle("on", b.dataset.stab === tab));
}

function openDrawer(id) {
  document.querySelectorAll(".drawer").forEach((d) => (d.hidden = d.id !== id || !d.hidden));
  document.querySelectorAll(".hdrbtn[data-drawer]").forEach((b) => b.classList.toggle("on", !$(b.dataset.drawer).hidden));
  document.body.classList.toggle("drawer-open", [...document.querySelectorAll(".drawer")].some((d) => !d.hidden));
}

function initLayout() {
  document.querySelectorAll(".hdrbtn[data-drawer]").forEach((b) => (b.onclick = () => openDrawer(b.dataset.drawer)));
  document.querySelectorAll(".drawclose").forEach((b) => (b.onclick = () => openDrawer(null)));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") openDrawer(null); });
  $("sidetabs").onclick = (e) => {
    const b = e.target.closest("[data-stab]");
    if (!b) return;
    S.stab = b.dataset.stab;
    try { localStorage.setItem(STAB_KEY, S.stab); } catch { /* per-viewer only */ }
    applySideTab();
  };
  $("todaystrip").onclick = (e) => {
    const b = e.target.closest("[data-open]");
    if (b) openDrawer(b.dataset.open);
    const s = e.target.closest("[data-alshow]");
    if (s && S.al.data) alertShow(S.al.data.fired.find((r) => r.id === s.dataset.alshow));
  };
  applySideTab();
  loadPortfolio();  // positions are not tied to the chart: shown while the day still loads
  setInterval(loadPortfolio, 2000);
  setTimeout(loadCoach, 1500);  // after the first Live view
  setInterval(loadCoach, 20000);
  setTimeout(loadTrades, 2000);
  setInterval(loadTrades, 20000);
  setTimeout(loadOthers, 2500);
  setInterval(loadOthers, 20000);
}

// The open position in one or two lines: CoinDCX's in Live mode, else the journal's at the clock.
function renderPos() {
  const el = $("poscard");
  if (!el || !S.day) return;
  const n = (v) => (+v).toFixed(DP), px = jnPrice();
  let p = null, ps = [];
  if (acctLive() && S.acct.position) {
    const jt = JNOK && S.jn && (S.jn.trades || []).find((t) => t.imported_from === "coindcx_futures" && JN.position(t, S.asOf * 1000).open);
    ps = acctPositions().map((a) => ({ side: a.side, qty: +a.qty, entry: +a.entry, stop: a.stop_loss, target: a.take_profit, liq: a.liquidation,
      cur: "USDT", wallet: a.margin || "INR", acct: true, ...(jt && !acctTwo() ? { opened: jt.opened_ms } : {}) }));
    p = ps[0];
  } else if (JNOK && S.jn && S.jn.trades) {
    const now = S.asOf * 1000;
    for (const t of S.jn.trades) {
      const pos = JN.position(t, now);
      if (pos.open) { p = { side: t.direction, qty: pos.open, entry: pos.avg, stop: t.stop, target: t.target, liq: null, cur: t.currency, id: t.id, opened: t.opened_ms }; break; }
    }
  }
  S.posNow = null; S.posAll = [];
  el.hidden = true;  // the trade deck under the chart shows the open position now (doc 73 step 2)
  if (!p) { renderDeck(); return; }
  // CoinDCX's own position: the header's numbers (LTP, ₹ at its rate, ROE on margin), so card, drawer and app agree
  const val = (q) => {
    const row = q.acct ? pfRowOf(q.wallet) : null;
    const sign = q.side === "long" ? 1 : -1, pnl = row && row.pnl_usdt != null ? +row.pnl_usdt : px == null ? null : sign * (px - q.entry) * q.qty;
    const pnlInr = row && row.pnl_inr != null ? +row.pnl_inr : pnl != null && S.pf && S.pf.rate ? pnl * +S.pf.rate : null;
    return { ...q, px, pnl, pnlInr, roe: row && row.roe_pct != null ? +row.roe_pct : null };
  };
  S.posAll = (ps.length ? ps : [p]).map(val);
  S.posNow = S.posAll[0];
  renderDeck();
}

// Header badges and the footer's "today" line.
function renderHdr() {
  const jb = $("hdr-jn-badge"), ab = $("hdr-al-badge"), strip = $("todaystrip");
  if (!jb) return;
  const trades = (JNOK && S.jn && S.jn.trades) || [];
  const closed = trades.filter((t) => t.realized_pnl != null), sum = closed.reduce((s, t) => s + +t.realized_pnl, 0);
  const cur = (trades[0] && trades[0].currency) || "USDT";
  jb.innerHTML = !trades.length ? "" : !closed.length ? String(trades.length)
    : `<span class="jcnt">${trades.length} · </span>${sum >= 0 ? "+" : "−"}${Math.abs(sum).toFixed(2)}`;  // the count drops on a phone
  jb.title = trades.length ? `${trades.length} trade${trades.length === 1 ? "" : "s"} today${closed.length ? ` · closed P&L ${sum >= 0 ? "+" : "−"}${Math.abs(sum).toFixed(2)} ${cur}` : ""}` : "";
  jb.className = `badge${closed.length ? (sum >= 0 ? " up" : " down") : ""}`;
  const fired = (S.al.data && S.al.data.fired) || [], today = fmt(Date.now() / 1000).slice(0, 10);
  const firedToday = fired.filter((r) => fmt(Date.parse(r.at_utc) / 1000).slice(0, 10) === today);
  const last = fired[0], fresh = last && Date.now() - Date.parse(last.at_utc) < 5 * 60 * 1000;
  ab.textContent = firedToday.length ? String(firedToday.length) : "";
  ab.className = `badge${fresh ? " hot" : ""}`;
  const day = S.day ? S.day.date : "";
  strip.innerHTML = `<button type="button" data-open="drawer-journal">${day ? esc(day.slice(5)) : "Day"}</button>: ` +
    (trades.length ? `${trades.length} trade${trades.length === 1 ? "" : "s"}${closed.length ? ` · <b class="${sum >= 0 ? "up" : "down"}">${sum >= 0 ? "+" : "−"}${Math.abs(sum).toFixed(2)} ${esc(cur)}</b> closed` : ""}` : "no trades") +
    (last ? ` · last alert ${fmt(Date.parse(last.at_utc) / 1000).slice(11, 16)} ${esc(last.text)} <button type="button" data-alshow="${esc(last.id)}">show</button>` : "");
}

function initAccount() {
  loadAccount();
  setInterval(loadAccount, 10000);
}

// ---- Open positions, every instrument (header ◉ + drawer): CoinDCX's open positions with open P&L at the last price
// in USD (USDT) and ₹ at CoinDCX's USDT → INR rate, and the combined total. Read-only, from /api/portfolio.
S.pf = null;

async function loadPortfolio() {
  if (S.pfBusy) return;  // polled every 2 s: never stack requests behind a slow one
  S.pfBusy = true;
  try { S.pfRaw = await (await fetch("/api/portfolio", { signal: AbortSignal.timeout(LIVE_TIMEOUT_MS) })).json(); } catch { S.pfRaw = S.pfRaw ? { ...S.pfRaw, error: "the viewer server did not answer" } : { enabled: true, positions: [], error: "the viewer server did not answer" }; }
  S.pfBusy = false;
  S.pf = tickFresh() ? LiveTick.revalue(S.pfRaw, S.meta && S.meta.instrument.feed_pair, S.tick.st.price) : S.pfRaw;
  renderPortfolio();
  renderPos();
}

const usd = (v) => (v == null ? "—" : `${+v >= 0 ? "+" : "−"}${Math.abs(+v).toFixed(2)} USD`);
const inr = (v) => (v == null ? "" : `${+v >= 0 ? "+" : "−"}₹${Math.abs(+v).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`);
const roe = (v) => (v == null ? "" : `${+v >= 0 ? "+" : "−"}${Math.abs(+v).toFixed(2)}%`);
const sgn = (v) => (v == null ? "" : +v >= 0 ? "up" : "down");

// One "if this level is hit" line under a position: the amount in USD and ₹ (blank when the level is not set).
function ifRow(label, u, r, none, extra = "") {
  return `<tr class="if"><td colspan="4">${label}: ${u == null ? `<small class="mute">${none || "—"}</small>`
    : `<b class="${sgn(u)}">${usd(u)}</b>${r != null ? ` · <b class="${sgn(r)}">${inr(r)}</b>` : ""}`}${extra}</td></tr>`;
}

// ---- Lots (38_COINDCX_LOTS.md): each entry order its own trade inside CoinDCX's one netted position. Its SL / TP are
// its own CoinDCX orders (matched by quantity), else levels typed here (recorded only: Sentinel places no orders).
const LOT_WARN = { danger: "⛔", warn: "⚠", info: "ⓘ" }, LOT_RANK = { danger: 0, warn: 1, info: 2 };
const lotsShown = (p) => (p.lots || []).length > 1 || (p.lots || []).some((l) => l.split);

function lotRows(p, n) {
  const lots = p.lots || [], warns = [...(p.warnings || [])].sort((a, b) => (LOT_RANK[a.level] ?? 3) - (LOT_RANK[b.level] ?? 3));
  const show = lotsShown(p);
  let h = warns.map((w) => `<tr class="if lotwarn ${esc(w.level)}"><td colspan="4">${LOT_WARN[w.level] || ""} ${esc(w.text)}</td></tr>`).join("");
  if (!show) return h;
  const src = (s) => (s === "manual" ? ' <small class="mute" title="typed here; there is no such order on CoinDCX">(typed, no order)</small>'
    : s === "position" ? ' <small class="mute" title="CoinDCX\'s position-level trigger: it closes the whole position">(position SL / TP)</small>' : "");
  for (const l of lots) {
    h += `<tr class="if lot"><td colspan="4"><b title="opened ${fmt(l.opened_ms / 1000).slice(5, 16)} IST · ${esc(l.key)}">Lot ${esc(l.name)}</b> <button type="button" class="lotedit" data-lot="${esc(l.key)}" data-stop="${esc(l.manual && l.manual.stop || "")}" ` +
      `data-target="${esc(l.manual && l.manual.target || "")}" data-name="${esc(l.name)}" title="Type this lot's SL / TP (used when it has no order on CoinDCX)">✎</button> · <span class="side ${l.side}">${l.side === "long" ? "▲" : "▼"}</span> ` +
      `${esc(l.qty)}${l.qty !== l.qty_in ? ` <small class="mute">of ${esc(l.qty_in)}</small>` : ""} @ ${n(l.entry, p.dp)} · ` +
      `open ` +
      `<b class="${sgn(l.pnl_usdt)}">${usd(l.pnl_usdt)}</b>${l.pnl_inr != null ? ` · <span class="${sgn(l.pnl_inr)}">${inr(l.pnl_inr)}</span>` : ""}</td></tr>` +
      ifRow(`&nbsp;&nbsp;SL ${l.stop_loss ? n(l.stop_loss, p.dp) + src(l.sl_source) : ""}`, l.at_sl_usdt, l.at_sl_inr, "no stop-loss order") +
      ifRow(`&nbsp;&nbsp;TP ${l.take_profit ? n(l.take_profit, p.dp) + src(l.tp_source) : ""}`, l.at_tp_usdt, l.at_tp_inr, "no target order", rr(l.at_tp_usdt, l.at_sl_usdt));
  }
  return h;
}

async function lotEdit(b) {
  const stop = prompt(`Lot ${b.dataset.name}: stop-loss level (blank = none).
Recorded in Sentinel only; place the order on CoinDCX yourself.`, b.dataset.stop);
  if (stop === null) return;
  const target = prompt(`Lot ${b.dataset.name}: target level (blank = none).`, b.dataset.target);
  if (target === null) return;
  try {
    const r = await fetch("/api/lots/levels", { method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ key: b.dataset.lot, stop: stop.trim(), target: target.trim() }) });
    const out = await r.json();
    if (!r.ok) alert(out.error || "not saved");
  } catch { alert("the viewer server did not answer"); }
  loadPortfolio();
}

// Reward : risk of a position from its TP and SL amounts ("R:R 1 : 0.74" = TP makes 0.74 × what SL loses).
const rr = (tp, sl) => (tp == null || sl == null || +sl >= 0 ? "" : ` <small class="mute" title="what the TP makes per 1 the SL loses">· reward : risk ${(+tp / -+sl).toFixed(2)} : 1</small>`);

// the server links a market's viewer as http://127.0.0.1:<port>; opened from another address (a phone over
// `tailscale serve`, which keeps the port numbers) the link keeps this page's scheme and host
const sameHost = (url) => AppLinks.rehost(url);  // the app path inside the app (config/app_map.json), else this host on that port
function renderPortfolio() {
  const btn = $("hdr-pf"), txt = $("hdr-pf-txt"), el = $("pfout"), pf = S.pf;
  if (!btn) return;
  if (!pf || !pf.enabled) {
    txt.innerHTML = '<span class="lbl">Positions</span>'; btn.classList.add("flat");
    el.innerHTML = `<small class="mute">${pf ? `off: ${esc(pf.reason || "")}` : "loading…"}</small>`;
    return;
  }
  const ps = pf.positions || [];
  btn.classList.toggle("flat", !ps.length);
  txt.innerHTML = ps.length
    ? `${ps.length} open · <b class="${sgn(pf.total_usdt)}">${usd(pf.total_usdt)}</b>${pf.total_inr != null ? `<span class="lbl"> · <span class="${sgn(pf.total_inr)}">${inr(pf.total_inr)}</span></span>` : ""}`
    : "Flat";
  const n = (v, dp) => (v == null ? "—" : dp == null ? String(+v) : (+v).toFixed(dp));
  el.innerHTML = (pf.error ? `<div class="alerr">${esc(pf.error)} · showing the last good read</div>` : "") +
    (ps.length ? `<table><tr><th>Instrument</th><th>Position</th><th class="r">LTP</th><th class="r">Open P&amp;L</th></tr>` +
      ps.map((p) => `<tr class="pos"><td><b>${p.url ? `<a href="${esc(sameHost(p.url))}" title="Open the ${esc(p.label)} chart">${esc(p.label)}</a>` : esc(p.label)}</b>` +
        `<br><small class="mute">${esc(p.margin || "")}</small></td>` +
        `<td><span class="side ${p.side}">${p.side === "long" ? "▲ LONG" : "▼ SHORT"}</span> ${esc(p.qty)} @ ${n(p.entry, p.dp)}` +
        `<br><small class="mute">SL ${n(p.stop_loss, p.dp)} · TP ${n(p.take_profit, p.dp)} · Liq ${n(p.liquidation, p.dp)}</small></td>` +
        `<td class="r" title="${p.mark != null ? `mark ${esc(p.mark)}` : ""}">${n(p.last, p.dp)}</td>` +
        `<td class="r"><b class="${sgn(p.pnl_usdt)}">${usd(p.pnl_usdt)}</b><br><span class="${sgn(p.pnl_inr)}">${inr(p.pnl_inr)}</span>` +
        `${p.roe_pct != null ? `<br><small class="${sgn(p.roe_pct)}" title="ROE = P&amp;L / margin${p.margin_usdt ? ` (${(+p.margin_usdt).toFixed(2)} USD${pf.rate ? ` = ₹${(+p.margin_usdt * +pf.rate).toFixed(2)}` : ""})` : ""}">ROE ${roe(p.roe_pct)}</small>` : ""}</td></tr>` +
        (lotsShown(p) && !p.stop_loss ? "" : ifRow(`If SL ${n(p.stop_loss, p.dp)} hits`, p.at_sl_usdt, p.at_sl_inr, "no stop-loss set")) +
        (lotsShown(p) && !p.take_profit ? "" : ifRow(`If TP ${n(p.take_profit, p.dp)} hits`, p.at_tp_usdt, p.at_tp_inr, "no take-profit set", rr(p.at_tp_usdt, p.at_sl_usdt))) +
        lotRows(p, n)).join("") +
      `<tr class="total pos"><td colspan="3">Combined (${ps.length})${pf.complete === false ? " <small>· some without a price</small>" : ""}</td>` +
      `<td class="r"><span class="${sgn(pf.total_usdt)}">${usd(pf.total_usdt)}</span><br><span class="${sgn(pf.total_inr)}">${inr(pf.total_inr)}</span></td></tr>` +
      (ps.length > 1 ? ifRow(`If every SL hits${pf.all_have_sl ? "" : " <small>(of those set)</small>"}`, pf.total_at_sl_usdt, pf.total_at_sl_inr, "") +
        ifRow(`If every TP hits${pf.all_have_tp ? "" : " <small>(of those set)</small>"}`, pf.total_at_tp_usdt, pf.total_at_tp_inr, "") : "") + `</table>`
      : '<small class="mute">No open positions.</small>') +
    `<div class="note">Open P&amp;L = quantity × (LTP − entry), at CoinDCX's last traded price as its app shows it, before fees and funding. ` +
    `If SL / TP hits = quantity × (level − entry): the whole position closed at that trigger, before fees and funding; a triggered stop fills at market, so it can slip. ` +
    `₹ at CoinDCX's USDT → INR rate ${pf.rate ? `<b>${esc(pf.rate)}</b>` : "(not read yet)"}. ` +
    `Updated ${pf.checked_ms ? fmt(pf.checked_ms / 1000).slice(11) : "—"} · read-only.` +
    `${ps.some((p) => (p.lots || []).some((l) => l.split)) ? " Lots: each entry order is its own trade; a close goes to the lot whose own order it was, else the oldest lot first." : ""}` +
    `${pf.lots_error ? ` <span class="down">${esc(pf.lots_error)}</span>` : ""}</div>`;
  el.querySelectorAll(".lotedit").forEach((b) => (b.onclick = () => lotEdit(b)));
}

// "show" on a fired alert, in place: a 🔔 above the candle it happened on, a dashed line at its price(s), the chart
// scrolled there. Live mode holds the recent days; an older moment opens its day in Replay in this tab. The chart draws
// session candles only (off-session minutes are one faded forming candle), so an off-session moment gets the line and
// a note instead of a candle.
function alertMarkOf(r) {
  let at = r.at_ms ? Math.floor(r.at_ms / 1000) : NaN, tf = r.tf || null, levels = r.levels || null;
  if (!Number.isFinite(at) && r.url) {  // alerts recorded before the mark fields: read the old link
    try {
      const u = new URL(r.url, location.href), a = u.searchParams.get("show") || u.searchParams.get("at");
      at = a ? Math.floor(Date.parse(a) / 1000) : NaN; tf = tf || u.searchParams.get("tf");
    } catch { /* not a link */ }
  }
  if (!levels) {
    const a = r.alert_id && S.al.data && S.al.data.alerts.find((x) => x.id === r.alert_id);
    const m = /reached (\d+(?:\.\d+)?)/.exec(r.text || "");
    levels = a ? (a.kind === "price" ? [a.level] : [a.zone.bottom, a.zone.top]) : m ? [m[1]] : [];
  }
  let from = r.levels_from_ms ? Math.floor(r.levels_from_ms / 1000) : null;
  if (from == null && r.url) { try { const f = new URL(r.url, location.href).searchParams.get("from"); if (f) from = Math.floor(Date.parse(f) / 1000); } catch { /* none */ } }
  let to = r.levels_to_ms ? Math.floor(r.levels_to_ms / 1000) : null;
  if (to == null && r.url) { try { const f = new URL(r.url, location.href).searchParams.get("to"); if (f) to = Math.floor(Date.parse(f) / 1000); } catch { /* none */ } }
  return Number.isFinite(at) ? { id: r.id, at, tf, levels, names: r.level_names || [], text: r.text || "", title: r.title || "",
    story: r.story || null, pending: true, from, to } : null;
}

function alertBarAt(at) {
  const sec = TFS.find(([n]) => n === S.tf)[1];
  return [...bars(S.tf), ...(S.mode === "live" ? unfinished(S.tf) : [])].find((b) => b.t <= at && at < (b.ct || b.t + sec)) || null;
}

function alertMarks() {
  const m = S.al.mark, b = m && !m.pending ? alertBarAt(m.at) : null;
  const out = b ? [{ time: b.t + IST, position: "aboveBar", color: PAL.k("chart-yellow"), shape: "arrowDown", text: "🔔", tip: m.text }] : [];
  return m && !m.pending && m.story ? out.concat(storyMarks(m.story)) : out;
}

// An EMA5 near miss shown from its alert (owner 18 Nov): every gap candle of the chain (G = passed the filter, g = under
// it, with its size), the return candle, the confirm candle when there is one. Lines: ready-if and the cancel level.
function storyMarks(st) {
  const out = [], sh = st.side === "short", side = sh ? "aboveBar" : "belowBar", far = sh ? "belowBar" : "aboveBar";
  const add = (ms, position, color, shape, text, tip) => {
    const b = ms != null ? alertBarAt(ms / 1000 + 1) : null;
    if (b) out.push({ time: b.t + IST, position, color, shape, text, tip });
  };
  for (const g of st.gaps || []) add(g.ms, side, g.under ? PAL.k("ink-2") : PAL.k("hold"), "circle", `${g.under ? "g" : "G"} ${g.size}`,
    `gap candle ${g.size} ${sh ? "above" : "below"} EMA5 · ${g.under ? `under the ${st.min_gap} filter (the real rule does not count it)` : `passes the ${st.min_gap} filter`}`);
  if (st.ret_ms) add(st.ret_ms, far, PAL.k("chart-violet"), "circle", `R ${st.share}%`, `return candle: ${st.share}% of its body ${sh ? "below" : "above"} EMA5 · ready if the next close is ${sh ? "≤" : "≥"} ${st.need}`);
  if (st.conf_ms) add(st.conf_ms, far, PAL.k("chart-sky"), "circle", "C", `confirm candle closed ${st.conf_close}: a setup only with a smaller filter`);
  for (const k of st.marks || []) {  // a strategy's own steps (FVG after CHoCH: the swing broken, the swing low / high, the CHoCH close, the FVG)
    const pos = k.pos === "above" ? "aboveBar" : k.pos === "below" ? "belowBar" : far;
    add(k.ms, pos, /^CHoCH/.test(k.text) ? PAL.k("chart-pink") : PAL.k("chart-purple"), /^CHoCH/.test(k.text) ? (pos === "aboveBar" ? "arrowDown" : "arrowUp") : "circle", k.text, k.tip || k.text);
  }
  return out;
}

// a strategy's boxes from its alert (FVG after CHoCH: the 3M FVG from its first candle to the setup)
function drawStoryBoxes(ctx, X, right, paneW) {
  const m = S.al.mark, st = m && !m.pending && m.story;
  if (!st) return;
  for (const g of st.segments || []) {  // a level from the swing it belongs to, to the candle that broke it
    const a = X(g.from_ms / 1000), e = X(g.to_ms / 1000), y = candles.priceToCoordinate(+g.price);
    if (a === null || y === null) continue;
    const x2 = e === null ? right : e;
    ctx.strokeStyle = PAL.a("chart-pink", 0.95); ctx.lineWidth = 1.5; ctx.setLineDash([6, 4]);
    ctx.beginPath(); ctx.moveTo(a, y); ctx.lineTo(x2, y); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = PAL.k("chart-pink"); ctx.fillText(g.name, a + 3, y - 12);
  }
  for (const b of st.boxes || []) {
    const a = X(b.from_ms / 1000), e = b.to_ms ? X(b.to_ms / 1000 + 180) : right;
    const yt = candles.priceToCoordinate(+b.high), yb = candles.priceToCoordinate(+b.low);
    if (a === null || yt === null || yb === null) continue;
    const x2 = e === null ? paneW : e, h = Math.max(Math.abs(yb - yt), 3), y = Math.min(yt, yb);
    ctx.fillStyle = PAL.a("chart-purple", 0.22); ctx.fillRect(a, y, Math.max(x2 - a, 6), h);
    ctx.strokeStyle = PAL.a("chart-purple", 0.9); ctx.lineWidth = 1; ctx.strokeRect(Math.round(a) + 0.5, Math.round(y) + 0.5, Math.max(x2 - a, 6), h);
    ctx.fillStyle = PAL.k("chart-purple"); ctx.fillText(b.name, a + 3, y - 11);
  }
}

function storyLines() {
  const st = S.al.mark && !S.al.mark.pending && S.al.mark.story;
  if (!st) return;
  const line = (p, color, title) => p != null && S.lines.push(candles.createPriceLine({ price: +p, color, lineWidth: 1, lineStyle: 2, axisLabelVisible: true, title }));
  if (st.need != null) line(st.need, PAL.k("chart-violet"), `ready if ${st.side === "short" ? "≤" : "≥"}`);
  if (st.cancel != null) line(st.cancel, PAL.k("hold"), "cancel");
  for (const l of st.lines || []) line(l.price, PAL.k("chart-purple"), l.name);
}

function alertMarkLines() {
  const m = S.al.mark;
  if (!m) return;
  const own = m.story && !m.pending ? [m.story.need, m.story.cancel].filter((x) => x != null).map(Number) : [];
  m.levels.forEach((p, i) => {
    if (own.includes(+p)) return;
    const name = (m.names || [])[i] || "";
    // owner 1 Dec: a level that belongs to a setup starts at that setup's candle (drawMarkSegments); only its axis label here
    S.lines.push(candles.createPriceLine({ price: +p, color: MARK_COLOR[name] || PAL.k("chart-yellow"), lineWidth: 2, lineStyle: name === "Entry" ? 0 : 2,
      axisLabelVisible: true, lineVisible: m.from == null, title: m.from == null ? (name || "🔔 alert") : "" }));
  });
}

// The coach's levels as segments from the setup's candle to now, each named on its line (owner 1 Dec: "entry must show
// from which candle"; one entry on the chart, the strategy's own).
function drawCoachSegments(ctx, X, right) {
  const c = S.coachSegs;
  if (!c) return;
  const a0 = X(c.from), a = a0 === null ? 0 : a0, z = right === null ? a + 2000 : right;
  if (z <= a) return;
  const word = { "coach entry": c.open ? "ENTERED" : "ENTRY", "coach SL": "SL", "coach target": "TARGET", "coach +1R": "+1R" };
  for (const l of c.lines) {
    const y = candles.priceToCoordinate(l.price);
    if (y === null) continue;
    ctx.strokeStyle = l.color; ctx.lineWidth = l.title === "coach entry" ? 2 : 1.5; ctx.setLineDash(l.title === "coach entry" ? [] : [5, 4]);
    ctx.beginPath(); ctx.moveTo(a, y); ctx.lineTo(z, y); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = l.color;
    const off = a0 === null || a0 < 0, lx = Math.max(a, 0) + 3;  // its candle is off the left edge: say where it starts
    ctx.fillText(`${l.title === "coach entry" ? `${c.name} ${c.side === "short" ? "SELL" : "BUY"} · ` : ""}${word[l.title] || l.title} ${l.price.toFixed(DP)}` +
      (off && l.title === "coach entry" ? ` · ← from ${fmt(c.from).slice(11, 16)}` : ""), lx, y - 12);
  }
  if (a0 !== null) { ctx.strokeStyle = c.lines[0].color; ctx.lineWidth = 1; ctx.setLineDash([2, 3]);  // the candle it starts from
    const ys = c.lines.map((l) => candles.priceToCoordinate(l.price)).filter((y) => y !== null);
    if (ys.length > 1) { ctx.beginPath(); ctx.moveTo(a, Math.min(...ys)); ctx.lineTo(a, Math.max(...ys)); ctx.stroke(); }
    ctx.setLineDash([]); }
}

// The shown alert's levels from the setup's candle to the right edge, each named on the line (owner 1 Dec 2026: "entry line
// must start from the candle the entry triggers from"; a limit not yet filled is dashed and says PENDING).
function drawMarkSegments(ctx, X, right) {
  const m = S.al.mark;
  if (!m || m.pending || m.from == null) return;
  const a0 = X(m.from), z0 = m.to != null ? X(m.to) : null;  // a finished setup (void, cancelled, result) ends at that moment
  m.levels.forEach((p, i) => {
    const name = (m.names || [])[i] || "", y = candles.priceToCoordinate(+p);
    if (y === null) return;
    const a = a0 === null ? 0 : a0, pend = name === "Pending limit";
    ctx.strokeStyle = MARK_COLOR[name] || PAL.k("chart-yellow"); ctx.lineWidth = 2; ctx.setLineDash(name === "Entry" ? [] : pend ? [8, 5] : [5, 4]);
    ctx.beginPath(); ctx.moveTo(a, y); ctx.lineTo(z0 !== null ? z0 : right === null ? a + 2000 : right, y); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = MARK_COLOR[name] || PAL.k("chart-yellow");
    ctx.fillText(pend ? `PENDING LIMIT ${p}` : name === "Entry" ? `ENTERED ${p}` : `${name} ${p}`, a + 3, y - 12);
  });
}

// a line's colour by what it is (owner 18 Nov: Entry / SL / Target must be told apart at a glance)
const MARK_COLOR = PAL.live({ Entry: "@ink", "Pending limit": "@ink-2", SL: "@dn", "SL now": "@dn", Target: "@up", "1R": "@up", Exit: "@chart-sky",
  "Ready if close": "@chart-violet", "Confirm close": "@chart-sky", Line: "@hold" });

// keep every level of the shown alert on screen (the target is often outside the candles' own range)
function fitMark() {
  if (S.fitOn) return;
  S.fitOn = true;  // installed once; it reads the mark shown at each autoscale, so a cleared mark needs nothing
  candles.applyOptions({ autoscaleInfoProvider: (orig) => {
    const r = orig(), m = S.al.mark;
    const ps = m && !m.pending ? [...(m.levels || []), ...((m.story && m.story.lines) || []).map((l) => l.price)].map(Number).filter(Number.isFinite) : [];
    if (typeof Story !== "undefined" && Story.on()) ps.push(...Story.prices());  // the Story view: its entry, SL and target stay on screen
    if (!r || !r.priceRange) return r;
    const above = typeof Story !== "undefined" && Story.headroom ? Story.headroom() : 0;  // the story's own lines at the top stand clear of the candles
    if (!ps.length && !above) return r;
    return { ...r, margins: { above: ((r.margins || {}).above || 0) + above, below: (r.margins || {}).below || 0 },
      priceRange: { minValue: Math.min(r.priceRange.minValue, ...ps), maxValue: Math.max(r.priceRange.maxValue, ...ps) } };
  } });
}

function alertNote(html) {
  const b = $("alertbanner");
  if (!b) return;
  chartNote(html, null, 20000);
}

// a story that could not be told: the card's latest alert, marked on its own candle with its own levels (no story)
function alertShowCard(id) {
  const go = (n) => {
    const r = ((S.al.data && S.al.data.fired) || []).filter((x) => x.card === id).pop();
    if (r) alertShow(r, true);
    else if (n > 0) setTimeout(() => go(n - 1), 1500);
    else alertNote("<div>This alert is no longer in the alert history.</div>");
  };
  go(6);
}

async function alertShow(r, noStory = false) {
  // doc 102 (owner 1 Dec 2026): a strategy step opens its setup's Story view, the whole journey; other alerts keep the mark
  if (!noStory && r && r.card && /^(trend200|ema5|ema5_near|emabuy|ngfvg|rsi5232|asiabo|newsbr|asiafvg)\|/.test(r.card) && typeof Story !== "undefined" && S.mode === "live" && (await Story.open(r.card))) return;
  const m = alertMarkOf(r);
  if (!m) { alertNote("<div>This alert has no time to show.</div>"); return; }
  S.al.mark = m; S.al.sig = null;
  if (m.tf && m.tf !== S.tf && MT) selectTfFromPanel(m.tf);  // a 15M setup is marked on 15M
  if (S.mode === "live" || (S.day && m.at >= S.day.start && m.at < S.day.end)) alertFocus();
  else if (S.meta.live.enabled) enterLive();  // alertFocus runs when the live data arrives (liveTick)
  else { await loadDay(new Date(m.at * 1000).toISOString().slice(0, 10), m.at + 60); alertFocus(); }
  renderAlerts();
}

function alertFocus() {
  const m = S.al.mark;
  if (!m) return;
  m.pending = false;
  if (!m.id && S.al.data) {  // opened from a notification link: the alert's own words from the history
    const r = S.al.data.fired.find((x) => x.at_ms === m.at * 1000);
    if (r) {
      m.id = r.id; m.text = r.text; m.title = r.title || ""; m.story = r.story || null;
      if (!(m.names || []).some(Boolean)) m.names = r.level_names || [];
      S.al.sig = null; renderAlerts(); render();
    }
  }
  render();
  fitMark();
  const b = alertBarAt(m.at), when = fmt(m.at).slice(5, 16);
  if (b) {
    // by candle count, not by time: a time window across a weekend holds almost no candles and stretches them
    const i = (S.drawn || []).findIndex((d) => d.t === b.t);
    if (i >= 0) { try { chart.timeScale().setVisibleLogicalRange({ from: i - 80, to: i + 20 }); } catch { /* none */ } }
    const off = S.mode === "live" && S.live && !S.live.open && unfinished(S.tf).some((x) => x.t === b.t);
    // the message as it was sent, line by line (owner 18 Nov), so the drawing reads with its words
    const words = m.text === "alert" ? "🔔 alert (its message is in the Alerts list)" : esc(m.text).replaceAll("\n", "<br>");
    alertNote(`<div class="almsg">${m.title ? `<b>${esc(m.title.replace(/^TradeGenome · /, ""))}</b><br>` : "🔔 "}${words}</div><div><small>marked on the ${esc(S.tf)} candle of ${fmt(b.t).slice(5, 16)} IST` +
      `${off ? " (the faded off-session candle: the market is closed, so it holds the newest prices)" : ""}</small></div>`);
    return;
  }
  const first = (bars(S.tf)[0] || {}).t;
  if (first !== undefined && m.at < first) {
    const d = new Date(m.at * 1000).toISOString().slice(0, 10);
    alertNote(`<div>🔔 ${esc(m.text)}</div><div><small>${when} IST is before the candles this view holds.</small> ` +
      `<button type="button" id="al-openday">Open ${d} in Replay</button></div>`);
    $("al-openday").onclick = async (e) => { e.stopPropagation(); if (await loadDay(d, m.at + 60)) alertFocus(); };
    return;
  }
  try { chart.timeScale().scrollToRealTime(); } catch { /* none */ }
  alertNote(`<div>🔔 ${esc(m.text)}</div><div><small>${when} IST was off-session: the chart draws session candles only, ` +
    `so the dashed 🔔 line marks the price.</small></div>`);
}

// The marked moment as a dashed yellow vertical line with its time: through the alert's candle, or, when the market was
// closed then (no candle exists for that minute), just right of the last candle with "market closed, no candle".
function drawAlertMark(fg, H) {
  const m = S.al.mark;
  if (!m || m.pending || !S.drawn || !S.drawn.length) return;
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = H - tsc.height(), hm = fmt(m.at).slice(11, 16);
  const b = alertBarAt(m.at);
  let x, label;
  if (b) {
    const i = S.drawn.findIndex((d) => d.t === b.t);
    x = i >= 0 ? tsc.logicalToCoordinate(i) : null;
    label = `🔔 ${hm} IST`;
  } else {
    if (m.at < S.drawn[0].t) return;
    const n = S.drawn.length, a = tsc.logicalToCoordinate(n - 1), c = tsc.logicalToCoordinate(n);
    x = a === null ? null : a + (c === null ? 8 : (c - a) * 0.6);
    label = `🔔 ${hm} IST · market closed, no candle`;
  }
  if (x === null || x < 0 || x > paneW) return;
  x = Math.round(x) + 0.5;
  fg.save();
  fg.strokeStyle = PAL.a("chart-yellow", 0.95); fg.lineWidth = 1.5; fg.setLineDash([5, 4]);
  fg.beginPath(); fg.moveTo(x, 0); fg.lineTo(x, paneH); fg.stroke(); fg.setLineDash([]);
  fg.font = "600 11px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
  const w = fg.measureText(label).width + 10, left = x + w + 4 > paneW ? x - w - 4 : x + 4, ban = $("alertbanner");
  let y = 40;  // under the chart's note when they would meet (owner 16 Dec: the tag showed through the note's words)
  if (ban && !ban.hidden && left < ban.offsetLeft + ban.offsetWidth && left + w > ban.offsetLeft) y = Math.min(paneH - 12, ban.offsetTop + ban.offsetHeight + 14);
  fg.fillStyle = PAL.a("chart-yellow", 0.95); fg.fillRect(left, y - 9, w, 18);
  fg.fillStyle = PAL.k("s1"); fg.textAlign = "left"; fg.fillText(label, left + 5, y);
  fg.restore();
}

function alertUnmark() {
  S.al.mark = null; S.al.sig = null;
  render(); renderAlerts();
}

function renderAlerts() {
  const el = $("alout"), d = S.al.data;
  if (!el) return;
  renderHdr();
  if (!d) { el.innerHTML = `<small class="mute">${esc(S.al.err || "loading…")}</small>`; return; }
  const s = d.settings, n = (v) => (+v).toFixed(DP);
  const hm = (iso) => fmt(Date.parse(iso) / 1000).slice(11, 16);
  const desc = (a) => a.kind === "price" ? `Price ${n(a.level)} ${a.direction === "above" ? "↑" : "↓"}`
    : `Zone ${esc(a.zone.tf)} ${esc(String(a.zone.kind).toUpperCase())} ${n(a.zone.bottom)}–${n(a.zone.top)}`;
  renderAlertTrades();
  const active = d.alerts.filter((a) => a.active);
  const sig = JSON.stringify([s, d.alerts.map((a) => [a.id, a.active, a.paused, a.repeat, a.note, a.level]), (d.fired[0] || {}).id,
    S.al.err, d.telegram, S.al.edit, d.trades_error, !!d.trades.length, S.al.mark && S.al.mark.id, d.levels_error, d.ema5 || null, d.emabuy || null]);
  if (sig === S.al.sig) return;  // keeps half-typed values while the list refreshes
  S.al.sig = sig;
  const keep = {};
  el.querySelectorAll("input[id]:not([type=checkbox])").forEach((i) => (keep[i.id] = i.value));
  const val = (id, dflt) => esc(id in keep ? keep[id] : dflt);
  const chk = (on) => (on ? " checked" : "");
  const pausedTill = s.snooze_until ? hm(s.snooze_until) : null;
  const skipped = { late: "late: not pushed", paused: "paused: not pushed", "channels off": "channels off: not pushed" };
  const row = (a) => {
    if (S.al.edit === a.id) {
      return `<div class="alitem aledit">${a.kind === "price" ? `Price <input id="al-e-level" inputmode="decimal" value="${val("al-e-level", n(a.level))}">` : desc(a)}` +
        ` <input id="al-e-note" placeholder="note (optional)" maxlength="120" value="${val("al-e-note", a.note || "")}">` +
        ` <label><input type="checkbox" id="al-e-repeat"${chk(a.repeat)}> every time</label>` +
        ` <button type="button" id="al-e-save">Save</button> <button type="button" id="al-e-cancel">Cancel</button></div>`;
    }
    return `<div class="alitem${a.paused ? " paused" : ""}">${a.paused ? "⏸" : "●"} ${desc(a)}${a.note ? ` <i>${esc(a.note)}</i>` : ""}` +
      ` <small>${a.repeat ? "every time" : "once"} · set ${hm(a.created_utc)}${a.paused ? " · paused" : ""}</small>` +
      ` <button type="button" class="alx" data-aledit="${esc(a.id)}" title="Change this alert">✎</button>` +
      `<button type="button" class="alx" data-alpause="${esc(a.id)}" data-on="${a.paused ? 0 : 1}" title="${a.paused ? "Resume" : "Pause"} this alert">${a.paused ? "▶" : "⏸"}</button>` +
      `<button type="button" class="alx" data-aldel="${esc(a.id)}" title="Delete this alert">✕</button></div>`;
  };
  el.innerHTML =
    `<div class="alrow">${pausedTill
      ? `<b>⏸ Paused until ${pausedTill}</b> <small class="mute">alerts are recorded and listed, not pushed</small> <button type="button" id="al-resume">Resume</button>`
      : `<span>Pause pushes</span><button type="button" data-alsnooze="30">30 min</button><button type="button" data-alsnooze="120">2 h</button>`}` +
    ` <button type="button" id="al-test" title="Send one test alert through the switched-on channels">Send test</button></div>` +
    `<div class="alrow"><span>Send to</span><label title="Pop-ups on every device that switched them on (PC browser, phone): Alerts page"><input type="checkbox" id="al-push"${chk(s.push !== false)}> Pop-up (PC + phone)</label>` +
    `<label${d.telegram ? "" : ' title="Not set up: see 34_ALERTS.md (telegram-setup)"'}><input type="checkbox" id="al-telegram"${chk(s.telegram && d.telegram)}${d.telegram ? "" : " disabled"}> Telegram${d.telegram ? "" : " (not set up)"}</label>` +
    `<label><input type="checkbox" id="al-sound"${chk(s.sound)}> chime</label></div>` +
    `<div class="alrow"><label title="One alert per level when price comes near an untouched PDH / PDL, EQ highs / lows or 4H level, before it is taken. Market hours only.">` +
    `<input type="checkbox" id="al-levels"${chk(s.levels)}> Key levels</label><span>near</span>` +
    `<input id="al-lnear" class="alnum" inputmode="decimal" value="${val("al-lnear", s.level_near)}"><small class="mute">pts · PDH/PDL, EQ, 4H</small>` +
    `<button type="button" id="al-lsave">Save</button></div>` +
    (d.levels_error && s.levels ? `<div class="alerr">${esc(d.levels_error)}</div>` : "") +
    (d.ema5 ? ema5Html(s.ema5, d.ema5, val, chk) : "") +
    (d.emabuy ? emaBuyHtml(s.emabuy, d.emabuy, val, chk) : "") +
    `<div class="mtfgroup">Your open trades</div>` +
    `<div class="alrow"><label title="Near / at your recorded stop and target, and open P&L at the amounts below. Checked around the clock."><input type="checkbox" id="al-trades"${chk(s.trades)}> alert on my open trades</label></div>` +
    `<div class="alrow"><span>near =</span><input id="al-near" class="alnum" inputmode="decimal" value="${val("al-near", s.near)}"><small class="mute">points from stop / target</small></div>` +
    `<div class="alrow"><span>open P&L at</span>−<input id="al-loss" class="alnum" inputmode="decimal" placeholder="off" value="${val("al-loss", s.pnl_loss)}">` +
    ` +<input id="al-gain" class="alnum" inputmode="decimal" placeholder="off" value="${val("al-gain", s.pnl_gain)}"><small class="mute">USDT, before fees</small>` +
    ` <button type="button" id="al-tsave">Save</button></div>` +
    `<div id="al-tlist"></div>` +
    `<div class="mtfgroup">Price / zone alerts</div>` +
    `<div class="alrow"><input id="al-price" inputmode="decimal" placeholder="price" value="${val("al-price", "")}">` +
    `<label><input type="checkbox" id="al-repeat"> every time</label><button type="button" id="al-add">Add price alert</button></div>` +
    `<div class="alrow"><label title="Price and zone alerts are checked only while the market is open"><input type="checkbox" id="al-session"${chk(s.session_only)}> market hours only</label>` +
    `<small class="mute">or 🔔 Alert under the chart · or right-click the chart</small></div>` +
    (S.al.err ? `<div class="alerr">${esc(S.al.err)}</div>` : "") +
    `<div class="mtfgroup">Active (${active.length})</div>` +
    (active.length ? active.map(row).join("") : '<small class="mute">none</small>') +
    `<div class="mtfgroup">Fired</div>` +
    (d.fired.length ? d.fired.slice(0, 12).map((r) => `<div class="alitem fired"><small>${hm(r.at_utc)}</small> ${esc(r.text)}` +
      `${(r.notified || {}).telegram === "sent" ? " <small>📱</small>" : ""}${(r.notified || {}).skipped ? ` <small>(${esc(skipped[r.notified.skipped] || r.notified.skipped)})</small>` : ""}` +
      (S.al.mark && S.al.mark.id === r.id ? ` <button type="button" class="allink" data-alhide="1" title="Remove the 🔔 mark from the chart">hide</button>`
        : r.kind === "health" || r.kind === "test" ? "" : ` <button type="button" class="allink" data-alshow="${esc(r.id)}" title="Mark this moment on the chart">show</button>`) +
      `</div>`).join("") : '<small class="mute">nothing yet</small>');
  renderAlertTrades(true);
  const set = (patch) => alertPost("/api/alerts/settings", patch);
  el.querySelectorAll("[data-alsnooze]").forEach((b) => (b.onclick = () => set({ snooze_minutes: +b.dataset.alsnooze })));
  if ($("al-resume")) $("al-resume").onclick = () => set({ snooze_minutes: 0 });
  $("al-test").onclick = () => alertPost("/api/alerts/test", {}).then(() => setTimeout(loadAlerts, 3000));
  $("al-sound").onchange = (e) => { if (e.target.checked) alertChime(); set({ sound: e.target.checked }); };
  $("al-lsave").onclick = () => set({ level_near: $("al-lnear").value.trim() });
  for (const k of ["push", "telegram", "trades", "session", "levels"]) {
    $(`al-${k}`).onchange = (e) => set({ [k === "session" ? "session_only" : k]: e.target.checked });
  }
  $("al-tsave").onclick = () => set({ near: $("al-near").value.trim(), pnl_loss: $("al-loss").value.trim(), pnl_gain: $("al-gain").value.trim() });
  if (d.ema5) {
    for (const k of ["on", "sells", "buys", "heads_up", "near_miss", "near_gaps"]) $(`al-e5-${k}`).onchange = (e) => set({ ema5: { [k]: e.target.checked } });
    $("al-e5-save").onclick = () => set({ ema5: Object.fromEntries(["near_min", "min_gap", "body_pct", "cancel", "confirm", "stop", "target", "stop_buffer", "target_r"]
      .filter((k) => $(`al-e5-${k}`)).map((k) => [k, $(`al-e5-${k}`).value.trim()])) });
    for (const k of ["stop_mode", "target_mode"]) $(`al-e5-${k}`).onchange = (e) => set({ ema5: { [k]: e.target.value } });
    if ($("al-e5-r06")) $("al-e5-r06").onclick = () => set({ ema5: d.ema5.rule06 });  // rule 0.6 in this market's values (alerts/ema5.py UNITS)
    $("al-e5-past").onchange = (e) => {
      S.e5p.on = e.target.checked; e5pSave();
      if (!S.e5p.on) { S.e5p.sel = S.e5p.open = null; renderE5Past(); }
      S.e5p.data = null; S.e5p.key = null; e5pTick(d); render();
      renderE5Past();
    };
    $("al-e5-days").onchange = (e) => { S.e5p.days = +e.target.value; S.e5p.data = null; e5pSave(); renderE5Past(); e5pTick(d); };
    renderE5Past();
  }
  if (d.emabuy) emaBuyBind(d, set);
  $("al-add").onclick = () => alertPost("/api/alerts/add", { kind: "price", level: $("al-price").value.trim(), repeat: $("al-repeat").checked, last: tkLastPrice() })
    .then(() => { if (!S.al.err && $("al-price")) $("al-price").value = ""; });
  el.querySelectorAll("[data-aldel]").forEach((b) => (b.onclick = () => alertPost("/api/alerts/delete", { id: b.dataset.aldel })));
  el.querySelectorAll("[data-alshow]").forEach((b) => (b.onclick = () => alertShow(d.fired.find((r) => r.id === b.dataset.alshow))));
  el.querySelectorAll("[data-alhide]").forEach((b) => (b.onclick = alertUnmark));
  el.querySelectorAll("[data-alpause]").forEach((b) => (b.onclick = () => alertPost("/api/alerts/edit", { id: b.dataset.alpause, paused: b.dataset.on === "1" })));
  el.querySelectorAll("[data-aledit]").forEach((b) => (b.onclick = () => { S.al.edit = b.dataset.aledit; renderAlerts(); }));
  if ($("al-e-save")) {
    const a = d.alerts.find((x) => x.id === S.al.edit);
    $("al-e-save").onclick = () => alertPost("/api/alerts/edit", { id: S.al.edit, note: $("al-e-note").value, repeat: $("al-e-repeat").checked, last: tkLastPrice(),
      ...(a && a.kind === "price" ? { level: $("al-e-level").value.trim() } : {}) }).then(() => { if (!S.al.err) { S.al.edit = null; renderAlerts(); } });
    $("al-e-cancel").onclick = () => { S.al.edit = null; S.al.err = ""; renderAlerts(); };
  }
}

// EMA5 live signals (alerts/ema5.py, 47_EMA5_SNAPBACK_SPEC.md §11): settings, the watch status at the newest 3M
// candle, and the live test (each ready setup followed to its stop / target; score counts one trade at a time).
function ema5Html(s, v, val, chk) {
  const hm = (ms) => fmt(ms / 1000).slice(11, 16), w = (side) => (side === "short" ? "▼ SELL" : "▲ BUY");
  const st = v.status || {};
  const status = v.error ? `<span class="alerr">${esc(v.error)}</span>`
    : st.state === "off" ? "off"
    : st.state === "armed" ? `<b>${w(st.side)}</b> armed since ${hm(st.since_ms)} · last gap ${hm(st.last_gap_ms)} (${st.side === "short" ? "high" : "low"} ${esc(st.gap_level)}) · ${st.gaps} gap, ${st.waits} waiting · waiting for the return candle`
    : st.state === "confirm" ? `<b>${w(st.side)}</b> return candle closed · waiting for the confirm candle`
    : st.state === "watching" ? "watching: no setup armed" : esc(st.state || "starting");
  const num = (k, label, unit) => `<span>${label}</span><input id="al-e5-${k}" class="alnum" inputmode="decimal" value="${val(`al-e5-${k}`, s[k])}">${unit ? `<small class="mute">${unit}</small>` : ""}`;
  const sc = v.score || {};
  const tr = (t) => `<div class="alitem">${w(t.side)} ${hm(t.entry_ms)}` +
    (t.status === "waiting" ? " · waiting for the entry candle"
      : ` @ ${esc(t.entry)} · ${t.status === "void" ? '<span class="mute">void · setup stop not beyond the entry</span>' : t.status === "open" ? `open · stop ${esc(t.stop)} · target ${esc(t.target)}`
        : `<b class="${t.status === "win" ? "pos" : "neg"}">${t.status}</b> ${esc(t.net_pts)} pts`}`) +
    `${t.overlap ? ' <small class="mute">(overlap, not counted)</small>' : ""}</div>`;
  const rule = v.rule06 || {}, r06 = Object.keys(rule).every((k) => String(s[k]) === String(rule[k]));
  const r06Title = `sells only · gap ${rule.min_gap} · body ${rule.body_pct} % · cancel ${rule.cancel} · confirm ${rule.confirm} · stop setup high + ${rule.stop_buffer} · target 1 × risk`;
  const sel = (k, opts) => `<select id="al-e5-${k}">${opts.map(([v, l]) => `<option value="${v}"${s[k] === v ? " selected" : ""}>${l}</option>`).join("")}</select>`;
  return `<div class="mtfgroup">EMA5 strategy signals <small class="mute">${r06 ? "rule 0.6" : "rule 0.5 · custom settings"} · ${esc((v.label || "gold").toLowerCase())} 3M · research: never an order · <a href="strategies?id=ema5-snapback&market=${esc(v.market || "xau")}">tracking page</a></small></div>` +
    `<div class="alrow"><label><input type="checkbox" id="al-e5-on"${chk(s.on)}> on</label>` +
    `<label><input type="checkbox" id="al-e5-sells"${chk(s.sells)}> sells</label><label><input type="checkbox" id="al-e5-buys"${chk(s.buys)}> buys</label>` +
    `<label title="A message when the return candle closes, 3 minutes before the setup can be ready"><input type="checkbox" id="al-e5-heads_up"${chk(s.heads_up)}> heads-up</label></div>` +
    `<div class="alrow">${num("min_gap", "gap >", "pts")}${num("body_pct", "body ≥", "%")}${num("cancel", "cancel", "")}${num("confirm", "confirm", "pts")}</div>` +
    `<div class="alrow"><span>stop</span>${sel("stop_mode", [["fixed", "fixed pts"], ["setup", "setup high/low ±"]])}` +
    (s.stop_mode === "setup" ? num("stop_buffer", "", "pts") : num("stop", "", "pts")) + `</div>` +
    `<div class="alrow"><span>target</span>${sel("target_mode", [["points", "fixed pts"], ["risk", "× risk"]])}` +
    (s.target_mode === "risk" ? num("target_r", "", "R") : num("target", "", "pts")) +
    `<button type="button" id="al-e5-save">Save</button>${r06 ? "" : '<button type="button" id="al-e5-r06" title="${esc(r06Title)}">Use rule 0.6</button>'}</div>` +
    `<div class="alrow"><label title="A message when a setup would be ready if the gap filter were lower, and its result recorded here. Never in the live test"><input type="checkbox" id="al-e5-near_miss"${chk(s.near_miss)}> near-miss messages</label>` +
    `<label title="Also a message at each gap candle under the filter. Busier"><input type="checkbox" id="al-e5-near_gaps"${chk(s.near_gaps)}> every small gap</label>` +
    `${num("near_min", "from gap >", "pts")}</div>` +
    `<div class="alrow"><small>${+s.near_min >= +s.min_gap ? "Near misses are off: the from-gap value is not below the gap filter. " : ""}Near misses (not in the live test): ${(v.near_score || {}).trades || 0} trades · ${(v.near_score || {}).wins || 0} wins · ${esc((v.near_score || {}).net_pts || "0")} pts${(v.near_score || {}).open ? ` · ${v.near_score.open} open` : ""}</small></div>` +
    `<div class="alrow"><small>${status}</small></div>` +
    `<div class="alrow"><small>Live test: ${sc.trades || 0} trades · ${sc.wins || 0} wins · ${esc(sc.net_pts || "0")} pts ($${esc(sc.net_usd || "0")}, ${esc(v.lots || "0.40")} ${v.market && v.market !== "xau" ? "qty" : "lots"}, after fees)${sc.open ? ` · ${sc.open} open` : ""}</small></div>` +
    ((v.trades || []).length ? v.trades.slice(0, 8).map(tr).join("") : "") +
    `<div class="alrow e5pastbar"><label title="The newest trading day is always on the chart. This adds earlier days and the list with results">` +
    `<input type="checkbox" id="al-e5-past"${chk(S.e5p.on)}> Show earlier days and the list</label><span>last</span>` +
    `<select id="al-e5-days">${E5P_DAYS.map((n) => `<option value="${n}"${n === S.e5p.days ? " selected" : ""}>${n} day${n > 1 ? "s" : ""}</option>`).join("")}</select></div>` +
    `<div id="al-e5-pastout"></div>`;
}

// ---- EMA5 past setups (alerts/ema5.py past, /api/alerts/ema5/past): every ready setup of the last N trading days with
// the saved settings, followed to its stop / target on the recorded minutes, one trade at a time like the live test.
// Drawn on the chart (gap / return / confirm / entry / exit markers with a sentence each, and a position box from the
// entry to the exit) and listed under the EMA5 settings with a summary; a row opens the setup candle by candle and
// moves the chart to it. Display only: the page's own choice (this browser), never sent to the alert loop.
const E5P_KEY = "sentinel.ema5past", E5P_DAYS = [1, 2, 3, 5, 7, 10, 20, 30];
S.e5p = (() => {
  try { const o = JSON.parse(localStorage.getItem(E5P_KEY) || "{}"); return { on: !!o.on, days: E5P_DAYS.includes(o.days) ? o.days : 2 }; }
  catch { return { on: false, days: 2 }; }
})();
Object.assign(S.e5p, { data: null, err: "", at: 0, key: null, sel: null, open: null, busy: false });
{ const u = new URLSearchParams(location.search), q = +u.get("ema5past"); if (E5P_DAYS.includes(q)) Object.assign(S.e5p, { on: true, days: q, go: +u.get("e5sel") || null }); }  // a link that opens with them on (e5sel = one setup's entry ms: the strategies page lands on it)

function e5pSave() { try { localStorage.setItem(E5P_KEY, JSON.stringify({ on: S.e5p.on, days: S.e5p.days })); } catch { /* private mode */ } }

async function loadE5Past() {
  const p = S.e5p;
  if (p.busy) return;
  p.busy = true; p.at = Date.now();
  try {
    const d = await (await fetch(`/api/alerts/ema5/past?days=${p.on ? p.days : 1}`)).json();
    if (d.error) { p.err = d.error; p.data = null; } else { p.err = ""; p.data = d; }
  } catch { p.err = "the viewer server did not answer"; }
  p.busy = false;
  renderE5Past(); render();
  const go = p.go && p.data && p.data.setups.find((x) => x.entry_ms === p.go);
  if (go) {  // a deep link: wait for the page's own start (meta + first chart) before moving the chart
    p.go = null; p.sel = p.open = go.entry_ms; renderE5Past();
    for (let i = 0; i < 60 && !(S.meta && S.drawn && S.drawn.length); i++) await new Promise((r) => setTimeout(r, 500));
    e5Focus(go);
  }
}

// Called on every alerts poll: refetch when the settings changed, else once a minute in Live (new setups / results).
function e5pTick(d) {
  const p = S.e5p, key = JSON.stringify([d.settings.ema5, p.on, p.days]);
  if (key !== p.key || (S.mode === "live" && Date.now() - p.at > 60000)) { p.key = key; loadE5Past(); }
}

const e5Side = (x) => (x.side === "short" ? "SELL" : "BUY");
const e5Pts = (v) => (v == null ? "" : `${+v > 0 ? "+" : +v < 0 ? "−" : ""}${Math.abs(+v).toFixed(2)}`);
const e5Hm = (ms) => fmt(ms / 1000).slice(11, 16), e5Day = (ms) => fmt(ms / 1000).slice(5, 10);
const e5Shown = () => (S.e5p.data ? S.e5p.data.setups : []);

// Setups that reached the heads-up stage but are not ready: always on the chart, so every message can be found on it. "forming"
// also draws the close its confirm candle needs; "failed" keeps its marks, greyed, with the close that missed.
// Trading view shows only what can still happen: a setup still forming, or a signal trade still waiting / open. Failed
// and finished setups stay in Analysis view. A picked setup (its 🔔 alert shown from Telegram or the alerts list, or
// clicked in a strategy list) is always drawn, so every message still lands on its marks.
// A strategy's trade that is running at the clock, paper or live: a cleared chart keeps its entry, stop and target.
function strategyTradeOpen(x) {
  return x.entry != null && !x.skipped && !["waiting", "skip", "void"].includes(x.status) && x.entry_ms / 1000 <= S.asOf
    && !(x.exit_ms && x.exit_ms / 1000 <= S.asOf);
}

function setupOnChart(x, selMs) {
  if (S.clear) return (selMs != null && x.entry_ms === selMs) || strategyTradeOpen(x);
  if (!(TVOK && S.view === "trading")) return true;
  if (selMs != null && x.entry_ms === selMs) return true;
  const m = S.al.mark;
  if (m) {
    const at = m.at * 1000, end = x.exit_ms || (x.conf && x.conf.ms) || x.ret.ms;
    if (at >= x.gap.ms - 60000 && at <= end + 900000) return true;
  }
  if (x.state) return x.state === "forming";  // a watch row (heads-up stage)
  return !x.skipped && ["waiting", "open"].includes(x.status);
}

function watchMarks(rows, name, barAt) {
  const out = [];
  for (const x of rows.filter((r) => setupOnChart(r, null))) {
    const sh = x.side === "short", failed = x.state === "failed", rel = sh ? "≤" : "≥", n = (v) => (+v).toFixed(DP);
    const add = (ms, position, color, shape, text, tip) => {
      if (ms / 1000 > S.asOf) return;
      const b = barAt(ms / 1000 + 1);
      if (b) out.push({ time: b.t + IST, position, color: failed ? PAL.k("ink-3") : color, shape, text, tip: `${name} ${e5Side(x)} ${e5Day(x.ret_ms)}: ${tip}` });
    };
    const side = sh ? "aboveBar" : "belowBar", far = sh ? "belowBar" : "aboveBar";
    add(x.gap.ms, side, PAL.k("hold"), "circle", "G", `gap candle ${e5Hm(x.gap.ms)}: the candle does not touch the EMA → ${e5Side(x)} armed`);
    add(x.ret.ms, far, PAL.k("chart-violet"), "circle", `R ${x.share}%${failed ? "" : " forming"}`, `return candle closed ${n(x.ret.c)}, ${x.share}% of its body ${sh ? "below" : "above"} EMA ${n(x.ret.ema)} · ready if the next close is ${rel} ${n(x.need)}`);
    if (failed) add(x.conf.ms, far, PAL.k("ink-3"), "square", "✕ no confirm", `next candle closed ${n(x.conf.c)}, needed ${rel} ${n(x.need)} → setup ended, no trade`);
  }
  return out;
}

function drawWatchLevels(ctx, rows, name, X, right, paneW) {
  for (const x of rows) {
    if (x.state !== "forming" || x.ret.ms / 1000 > S.asOf) continue;
    const a = X(x.ret.ms / 1000), y = candles.priceToCoordinate(+x.need);
    if (a === null || y === null || a > paneW) continue;
    const label = `${name} ${e5Side(x)} forming · ready if the next close is ${x.side === "short" ? "≤" : "≥"} ${(+x.need).toFixed(DP)}`;
    ctx.strokeStyle = PAL.a("chart-violet", 0.9); ctx.lineWidth = 1; ctx.setLineDash([4, 3]);
    ctx.beginPath(); ctx.moveTo(a, y + 0.5); ctx.lineTo(right, y + 0.5); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = PAL.k("chart-violet"); ctx.fillText(label, Math.max(2, Math.min(a, paneW - ctx.measureText(label).width - 4)), y - 12);
  }
}

// The setup's story, one line per candle that mattered (also the chart tips): [ms, label, sentence].
function e5Exits(s) {
  return `stop ${s.stop_mode === "setup" ? `setup high/low ± ${esc(s.stop_buffer)}` : esc(s.stop)} / target ${s.target_mode === "risk" ? `${esc(s.target_r)} × risk` : esc(s.target)}`;
}

function e5Story(x) {
  const sh = x.side === "short", rel = sh ? "above" : "below", n = (v) => (+v).toFixed(DP);
  const out = [[x.gap.ms, "Gap", `gap candle: ${sh ? "low" : "high"} ${n(sh ? x.gap.l : x.gap.h)} ${rel} EMA ${n(x.gap.ema)}, the candle does not touch it → ${e5Side(x)} armed`]];
  if (x.gaps > 1) out.push([x.last_gap_ms, "Last gap", `last of ${x.gaps} gap candles: its ${sh ? "high" : "low"} ${n(x.gap_level)} is the cancel level`]);
  if (x.waits) out.push([x.ret.ms, "", `${x.waits} candle${x.waits > 1 ? "s" : ""} waited near the EMA without cancelling`]);
  out.push([x.ret.ms, "Return", `return candle: ${sh ? "red" : "green"}, ${x.share}% of its body ${sh ? "below" : "above"} EMA ${n(x.ret.ema)}, closed ${n(x.ret.c)} · ready if the next close is ${sh ? "≤" : "≥"} ${n(x.need)}`]);
  out.push([x.conf.ms, "Confirm", `confirm candle closed ${n(x.conf.c)}, ${n(x.margin)} ${sh ? "below" : "above"} the return close → setup ready`]);
  if (x.entry == null) { out.push([x.entry_ms, "Entry", `entry candle ${e5Hm(x.entry_ms)} not recorded yet`]); return out; }
  if (x.status === "void") { out.push([x.entry_ms, "Void", `entry candle opened ${n(x.entry)}; the setup stop ${n(x.setup_extreme)} ${sh ? "+" : "−"} buffer is not ${sh ? "above" : "below"} it → no trade`]); return out; }
  out.push([x.entry_ms, e5Side(x), `${x.skipped ? "not taken (an EMA5 trade was still open) · would " : ""}${sh ? "sell" : "buy"} at the open ${n(x.entry)} · stop ${n(x.stop)} · target ${n(x.target)}`]);
  if (x.status === "win" || x.status === "loss") {
    out.push([x.exit_ms, x.status === "win" ? "Target" : "Stop", `${x.status === "win" ? "target" : "stop"} ${n(x.exit)} reached ${e5Hm(x.exit_ms)} → ${e5Pts(x.net_pts)} pts after fees ($${x.net_usd}, 0.40 lots)${x.skipped ? " · not counted" : ""}`]);
  } else out.push([null, "Open", "still open: neither stop nor target reached in the recorded minutes"]);
  return out;
}

function e5Marks(barAt) {
  const out = [];
  for (const x of e5Shown().filter((r) => setupOnChart(r, S.e5p.sel))) {
    const sh = x.side === "short", sel = S.e5p.sel === x.entry_ms, dim = x.skipped && !sel;
    const add = (ms, position, color, shape, text, tip) => {
      if (ms == null || ms / 1000 > S.asOf) return;
      const b = barAt(ms / 1000 + 1);
      if (b) out.push({ time: b.t + IST, position, color: dim ? PAL.k("ink-3") : color, shape, text, tip: `EMA5 ${e5Side(x)} ${e5Day(x.entry_ms)}: ${tip}` });
    };
    const story = e5Story(x), tip = (label) => (story.find((s) => s[1] === label) || [])[2] || "";
    const side = sh ? "aboveBar" : "belowBar", far = sh ? "belowBar" : "aboveBar";
    if (sel || !S.clear) {
      add(x.gap.ms, side, PAL.k("hold"), "circle", "G", tip("Gap"));
      add(x.ret.ms, far, PAL.k("chart-violet"), "circle", `R ${x.share}%`, tip("Return"));
      add(x.conf.ms, far, PAL.k("chart-sky"), "circle", "C", tip("Confirm"));
    }
    if (x.entry != null) add(x.entry_ms, side, sh ? PAL.k("dn") : PAL.k("up"), sh ? "arrowDown" : "arrowUp",
      `${x.skipped ? "skip " : ""}${e5Side(x)} ${(+x.entry).toFixed(DP)}`, tip(e5Side(x)));
    if (x.exit_ms && x.status !== "void") add(x.exit_ms, x.status === "win" ? far : side, x.status === "win" ? PAL.k("up") : PAL.k("dn"), "square",
      `${e5Pts(x.net_pts)}`, tip(x.status === "win" ? "Target" : "Stop"));
  }
  return out;
}

// Position boxes like a trading platform's: green from entry to target, red from entry to stop, entry → exit in time.
// Skipped setups: a faint dashed outline. The selected one is brighter. A dashed amber line marks the cancel level
// (the last gap candle's high / low) from the first gap candle to the return candle.
function drawE5Boxes(ctx, X, right, paneW, paneH) {
  const pick = e5Shown().find((x) => x.entry_ms === S.e5p.sel);
  if (pick && pick.gap.ms / 1000 <= S.asOf) {  // the clicked setup: a highlighted band from its first gap candle to its entry candle
    const a = X(pick.gap.ms / 1000), b = X(pick.entry_ms / 1000 + 180);
    if (a !== null && b !== null && b > 0 && a < paneW) {
      const w = Math.max(b - a, 6), sh = pick.side === "short";
      ctx.fillStyle = PAL.a("chart-yellow", 0.10); ctx.fillRect(a, 0, w, paneH);
      ctx.strokeStyle = PAL.a("chart-yellow", 0.85); ctx.lineWidth = 1.5; ctx.setLineDash([5, 4]);
      ctx.strokeRect(Math.round(a) + 0.5, 1.5, Math.round(w), paneH - 3); ctx.setLineDash([]);
      const label = `${sh ? "▼" : "▲"} EMA5 ${e5Side(pick)} setup · gap ${e5Hm(pick.gap.ms)} → entry ${e5Hm(pick.entry_ms)}` +
        (pick.status === "win" || pick.status === "loss" ? ` · ${e5Pts(pick.net_pts)} pts` : "") + (pick.skipped ? " · skipped" : "");
      ctx.save(); ctx.font = "700 11px Inter, Segoe UI, sans-serif";
      const lw = ctx.measureText(label).width + 12, lx = Math.min(Math.max(a, 2), paneW - lw - 2);
      ctx.fillStyle = PAL.a("chart-yellow", 0.95); ctx.fillRect(lx, paneH - 26, lw, 20);
      ctx.fillStyle = PAL.k("s1"); ctx.textBaseline = "middle"; ctx.fillText(label, lx + 6, paneH - 16); ctx.restore();
    }
  }
  for (const x of e5Shown().filter((r) => setupOnChart(r, S.e5p.sel))) {
    const sel = S.e5p.sel === x.entry_ms, gy = candles.priceToCoordinate(+x.gap_level);
    const ga = X(x.gap.ms / 1000), gb = X(x.ret.ms / 1000);
    if ((sel || !S.clear) && gy !== null && ga !== null && gb !== null && x.gap.ms / 1000 <= S.asOf) {
      ctx.strokeStyle = PAL.a("hold", sel ? 0.9 : 0.45); ctx.lineWidth = 1; ctx.setLineDash([3, 3]);
      ctx.beginPath(); ctx.moveTo(ga, gy + 0.5); ctx.lineTo(Math.max(gb, ga + 4), gy + 0.5); ctx.stroke(); ctx.setLineDash([]);
    }
    if (x.entry == null || x.status === "void" || x.entry_ms / 1000 > S.asOf) continue;
    const done = x.exit_ms && x.exit_ms / 1000 <= S.asOf;
    const a = X(x.entry_ms / 1000), b = done ? X(x.exit_ms / 1000 + 60) : right;
    const ye = candles.priceToCoordinate(+x.entry), yt = candles.priceToCoordinate(+x.target), ys = candles.priceToCoordinate(+x.stop);
    if (a === null || b === null || ye === null || yt === null || ys === null || b < 0 || a > paneW) continue;
    const w = Math.max(b - a, 3);
    if (x.skipped) {
      ctx.strokeStyle = PAL.a("ink-2", sel ? 0.8 : 0.35); ctx.setLineDash([2, 3]);
      ctx.strokeRect(a + 0.5, Math.min(yt, ys) + 0.5, w, Math.abs(yt - ys)); ctx.setLineDash([]);
    } else {
      ctx.fillStyle = PAL.a("up", sel ? 0.22 : 0.11); ctx.fillRect(a, Math.min(ye, yt), w, Math.abs(yt - ye));
      ctx.fillStyle = PAL.a("dn", sel ? 0.22 : 0.11); ctx.fillRect(a, Math.min(ye, ys), w, Math.abs(ys - ye));
      ctx.strokeStyle = x.side === "short" ? PAL.a("dn", 0.9) : PAL.a("up", 0.9); ctx.lineWidth = sel ? 2 : 1;
      ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
      const label = `${e5Side(x)} ${done ? `${e5Pts(x.net_pts)} pts` : "open"}`;
      if (w > ctx.measureText(label).width + 6) {
        ctx.fillStyle = !done ? PAL.k("ink") : x.status === "win" ? PAL.k("up") : PAL.k("dn");
        ctx.fillText(label, a + 3, (x.side === "short" ? Math.min(ye, ys) : Math.min(ye, yt)) + 2);
      }
    }
    const story = e5Story(x);
    S.hoverBoxes.push({ x: a, y: Math.min(yt, ys), w, h: Math.abs(yt - ys), tip: `EMA5 ${e5Side(x)} ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}: ${story[story.length - 1][2]}` });
  }
}

function renderE5Past() {
  const el = $("al-e5-pastout"), p = S.e5p;
  if (!el) return;
  if (!p.on) { el.innerHTML = ""; return; }
  if (p.err) { el.innerHTML = `<div class="alerr">${esc(p.err)}</div>`; return; }
  if (!p.data) { el.innerHTML = '<small class="mute">reading the recorded candles…</small>'; return; }
  const d = p.data, sm = d.summary, n = (v) => (+v).toFixed(DP);
  const cls = (v) => (+v > 0 ? "pos" : +v < 0 ? "neg" : "");
  const side = (t, label) => (t.trades ? `${label} ${t.wins}/${t.trades} · <b class="${cls(t.net_pts)}">${e5Pts(t.net_pts)}</b>` : `${label} —`);
  const head = `<div class="e5sum"><div class="e5big"><b class="${cls(sm.net_pts)}">${e5Pts(sm.net_pts)} pts</b>` +
    `<span class="${cls(sm.net_usd)}">${+sm.net_usd < 0 ? "−" : "+"}$${Math.abs(+sm.net_usd).toFixed(2)}</span></div>` +
    `<div><b>${sm.trades}</b> trades · <b>${sm.wins}</b> won · <b>${sm.losses}</b> lost${sm.win_pct ? ` · ${sm.win_pct}%` : ""}</div>` +
    `<div class="mute">${side(sm.sells, "▼ sells")} · ${side(sm.buys, "▲ buys")}${sm.best ? ` · best ${e5Pts(sm.best)} · worst ${e5Pts(sm.worst)}` : ""}</div>` +
    `<div class="mute">since ${fmt(d.since_ms / 1000).slice(0, 10)} · ${d.setups.length} setup${d.setups.length === 1 ? "" : "s"}` +
    `${sm.skipped ? ` · ${sm.skipped} skipped (a trade was open)` : ""}${sm.open ? ` · ${sm.open} open` : ""}${sm.void ? ` · ${sm.void} void` : ""} · after fees, 0.40 lots, ${e5Exits(d.settings)}</div></div>`;
  const legend = '<div class="e5legend"><i style="background:var(--hold)"></i>gap <i style="background:var(--chart-violet)"></i>return <i style="background:var(--chart-sky)"></i>confirm ' +
    '<i style="background:var(--dn)"></i>sell <i style="background:var(--up)"></i>buy / target <i style="background:var(--dn)"></i>stop · hover a marker for its candle</div>';
  const rows = [...d.setups].reverse().map((x) => {
    const res = x.status === "win" || x.status === "loss" ? `<b class="${cls(x.net_pts)}">${e5Pts(x.net_pts)}</b>` : x.status === "void" ? '<small class="mute">void</small>' : x.entry == null ? "waiting" : "open";
    const open = p.open === x.entry_ms;
    return `<div class="e5row${x.skipped ? " skip" : ""}${p.sel === x.entry_ms ? " sel" : ""}" data-e5="${x.entry_ms}">` +
      `<span class="e5t">${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}</span><span class="e5s ${x.side}">${x.side === "short" ? "▼ SELL" : "▲ BUY"}</span>` +
      `<span class="e5p">${x.entry == null ? "—" : `${n(x.entry)} → ${x.exit ? n(x.exit) : "…"}`}</span><span class="e5r">${x.skipped ? `<small>skipped</small> ` : ""}${res}</span>` +
      `<span class="e5c">${open ? "▾" : "▸"}</span></div>` +
      (open ? `<div class="e5story">${e5Story(x).map(([ms, label, txt]) => `<div><span class="e5t">${ms ? e5Hm(ms) : ""}</span><b>${esc(label)}</b> ${esc(txt)}</div>`).join("")}</div>` : "");
  }).join("");
  el.innerHTML = head + legend + (rows ? `<div class="e5list">${rows}</div>` : '<small class="mute">No setup in these days with these settings.</small>');
  el.querySelectorAll("[data-e5]").forEach((r) => (r.onclick = () => {
    const ms = +r.dataset.e5;
    p.open = p.open === ms ? null : ms; p.sel = ms;
    renderE5Past(); e5Focus(d.setups.find((x) => x.entry_ms === ms));
  }));
}

// Move the chart to a setup: from a few candles before its gap candle to a few after its exit. 3M or finer keeps the
// candles readable; a larger timeframe switches to 3M. A setup the chart does not hold (Live over a weekend holds no
// 3M candles; Replay may be on another day) opens its day in Replay at once, at the day's end, so every setup of that
// day is marked; "Return to Live" goes back.
async function e5Focus(x, loaded = false) {
  if (!x) return;
  if (TFS.find(([n]) => n === S.tf)[1] > 180 && MT) selectTfFromPanel("3M");
  const sec = () => TFS.find(([n]) => n === S.tf)[1];
  const idx = (ms) => (S.drawn || []).findIndex((b) => b.t <= ms / 1000 && ms / 1000 < b.t + sec());
  render();
  let i = idx(x.gap.ms);
  if (i < 0 && !loaded) {
    const day = new Date(x.gap.ms).toISOString().slice(0, 10);
    alertNote(`<div>Opening ${day} in Replay for EMA5 ${e5Side(x)} ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}…</div>`);
    if (await loadDay(day)) {
      alertNote(`<div>EMA5 ${e5Side(x)} ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)} · ${day} opened in Replay with all its setups marked.</div>` +
        `<div><small>Return to Live (under the chart) goes back.</small></div>`);
      return e5Focus(x, true);
    }
    alertNote(`<div>Could not open ${day} in Replay.</div>`);
    return;
  }
  if (i < 0) return;
  const end = (x.exit_ms || x.entry_ms) / 1000 + 60;
  if (S.mode !== "live" && S.asOf < end) { setAsOf(+$("slider").max); render(); i = idx(x.gap.ms); }
  const j = x.exit_ms ? idx(x.exit_ms) : -1;
  const k = idx(x.entry_ms);  // the setup's formation in view first; a late exit is a scroll away
  const range = { from: i - 18, to: Math.max(k >= 0 ? k : i + 4, Math.min(j, (k >= 0 ? k : i) + 25)) + 15 };
  const zoom = () => { try { chart.timeScale().setVisibleLogicalRange(range); } catch { /* none */ } };
  zoom(); setTimeout(zoom, 150); setTimeout(zoom, 600);  // after a day load's fitContent and its first renders
}

// ---- EMA buy 15M (alerts/emabuy.py, 50_EMA_BUY_15M.md): settings, the watch status at the newest 15M candle, the live
// test (each ready buy followed: ATR skip / void at the entry, 1R → stop to entry → trail, the exit) and past setups on
// the chart. Same layout as the EMA5 block; its own state (S.ebp), endpoint and colours (the trail stop in violet).
function emaBuyHtml(s, v, val, chk) {
  const hm = (ms) => fmt(ms / 1000).slice(11, 16);
  const st = v.status || {};
  const status = v.error ? `<span class="alerr">${esc(v.error)}</span>`
    : st.state === "off" ? "off"
    : st.state === "armed" ? `<b>▲ BUY</b> armed since ${hm(st.since_ms)} · last gap ${hm(st.last_gap_ms)} (low ${esc(st.gap_level)}) · ${st.gaps} gap, ${st.waits} waiting · waiting for the return candle`
    : st.state === "confirm" ? "<b>▲ BUY</b> return candle closed · waiting for the confirm candle"
    : st.state === "watching" ? `watching: no buy armed${st.ema ? ` · EMA34 ${esc(st.ema)}` : ""}` : esc(st.state || "starting");
  const num = (k, label, unit, tip) => `<span${tip ? ` title="${tip}"` : ""}>${label}</span><input id="al-eb-${k}" class="alnum" inputmode="decimal" value="${val(`al-eb-${k}`, s[k])}">${unit ? `<small class="mute">${unit}</small>` : ""}`;
  const sc = v.score || {};
  const tr = (t) => `<div class="alitem">▲ BUY ${hm(t.entry_ms)}` +
    (t.status === "waiting" ? " · waiting for the entry candle"
      : ` @ ${esc(t.entry)} · ${t.status === "void" ? '<span class="mute">void · setup stop not below the entry</span>'
        : t.status === "skip" ? `<span class="mute">skipped · stop ${esc(t.risk)} pts = ${esc(t.ratio)} × ATR</span>`
        : t.status === "open" ? `open · ${t.armed_ms ? `1R reached, trail stop ${esc(t.trail_stop)}` : `stop ${esc(t.stop)} · 1R ${esc(t.target)}`}`
        : `<b class="${t.status === "win" ? "pos" : "neg"}">${t.status}</b> ${esc(t.net_pts)} pts`}`) +
    `${t.overlap ? ' <small class="mute">(overlap, not counted)</small>' : ""}</div>`;
  const rule = s.min_gap === "1" && s.body_pct === "45" && s.cancel === "0.25" && s.confirm === "0.35" && s.stop_buffer === "1" && s.atr_skip === "4" && s.trail;
  return `<div class="mtfgroup">EMA buy 15M signals <small class="mute">${rule ? "rule 1.0" : "custom settings"} · gold 15M EMA34 · buys only · research: never an order · <a href="strategies?id=ema-buy-15m">tracking page</a></small></div>` +
    `<div class="alrow"><label><input type="checkbox" id="al-eb-on"${chk(s.on)}> on</label>` +
    `<label title="A message when the return candle closes, 15 minutes before the setup can be ready"><input type="checkbox" id="al-eb-heads_up"${chk(s.heads_up)}> heads-up</label>` +
    `<label title="On: at 1R the stop moves to the entry and then trails under the last 3 candles' low. Off: exit at the 1R target"><input type="checkbox" id="al-eb-trail"${chk(s.trail)}> trail after 1R</label></div>` +
    `<div class="alrow">${num("min_gap", "gap >", "pts")}${num("body_pct", "body ≥", "%")}${num("cancel", "cancel", "")}${num("confirm", "confirm", "pts")}</div>` +
    `<div class="alrow">${num("stop_buffer", "stop setup low −", "pts")}${num("atr_skip", "skip stop >", "× ATR", "No trade when the stop is more than this many ATR (average 15M range of the last 14 candles) below the entry; 0 = never skip")}` +
    `<button type="button" id="al-eb-save">Save</button>${rule ? "" : '<button type="button" id="al-eb-r10" title="gap 1 · body 45 % · cancel 0.25 · confirm 0.35 · stop setup low − 1 · skip > 4 ATR · trail after 1R">Use rule 1.0</button>'}</div>` +
    `<div class="alrow"><small>${status}</small></div>` +
    `<div class="alrow"><small>Live test: ${sc.trades || 0} trades · ${sc.wins || 0} wins · ${esc(sc.net_pts || "0")} pts ($${esc(sc.net_usd || "0")}, 0.40 lots, after fees)${sc.open ? ` · ${sc.open} open` : ""}</small></div>` +
    ((v.trades || []).length ? v.trades.slice(0, 8).map(tr).join("") : "") +
    `<div class="alrow e5pastbar"><label title="Every buy setup these settings find in the recorded candles, marked on the chart with its trade, trail and result">` +
    `<input type="checkbox" id="al-eb-past"${chk(S.ebp.on)}> Show earlier days and the list</label><span>last</span>` +
    `<select id="al-eb-days">${EBP_DAYS.map((n) => `<option value="${n}"${n === S.ebp.days ? " selected" : ""}>${n} day${n > 1 ? "s" : ""}</option>`).join("")}</select></div>` +
    `<div id="al-eb-pastout"></div>`;
}

function emaBuyBind(d, set) {
  for (const k of ["on", "heads_up", "trail"]) $(`al-eb-${k}`).onchange = (e) => set({ emabuy: { [k]: e.target.checked } });
  $("al-eb-save").onclick = () => set({ emabuy: Object.fromEntries(["min_gap", "body_pct", "cancel", "confirm", "stop_buffer", "atr_skip"]
    .map((k) => [k, $(`al-eb-${k}`).value.trim()])) });
  if ($("al-eb-r10")) $("al-eb-r10").onclick = () => set({ emabuy: { min_gap: "1", body_pct: "45", cancel: "0.25", confirm: "0.35", stop_buffer: "1", atr_skip: "4", trail: true } });
  $("al-eb-past").onchange = (e) => {
    S.ebp.on = e.target.checked; ebpSave();
    if (!S.ebp.on) { S.ebp.sel = S.ebp.open = null; renderEbPast(); }
      S.ebp.data = null; S.ebp.key = null; ebpTick(d); render();
    renderEbPast();
  };
  $("al-eb-days").onchange = (e) => { S.ebp.days = +e.target.value; S.ebp.data = null; ebpSave(); renderEbPast(); ebpTick(d); };
  renderEbPast();
}

const EBP_KEY = "sentinel.emabuypast", EBP_DAYS = [1, 2, 3, 5, 7, 10, 20, 30];
S.ebp = (() => {
  try { const o = JSON.parse(localStorage.getItem(EBP_KEY) || "{}"); return { on: !!o.on, days: EBP_DAYS.includes(o.days) ? o.days : 5 }; }
  catch { return { on: false, days: 5 }; }
})();
Object.assign(S.ebp, { data: null, err: "", at: 0, key: null, sel: null, open: null, busy: false });
{ const u = new URLSearchParams(location.search), q = +u.get("ebpast"); if (EBP_DAYS.includes(q)) Object.assign(S.ebp, { on: true, days: q, go: +u.get("ebsel") || null }); }  // the strategies page's chart ↗ link

function ebpSave() { try { localStorage.setItem(EBP_KEY, JSON.stringify({ on: S.ebp.on, days: S.ebp.days })); } catch { /* private mode */ } }

async function loadEbPast() {
  const p = S.ebp;
  if (p.busy) return;
  p.busy = true; p.at = Date.now();
  try {
    const d = await (await fetch(`/api/alerts/emabuy/past?days=${p.on ? p.days : 1}`)).json();
    if (d.error) { p.err = d.error; p.data = null; } else { p.err = ""; p.data = d; }
  } catch { p.err = "the viewer server did not answer"; }
  p.busy = false;
  renderEbPast(); render();
  const go = p.go && p.data && p.data.setups.find((x) => x.entry_ms === p.go);
  if (go) {
    p.go = null; p.sel = p.open = go.entry_ms; renderEbPast();
    for (let i = 0; i < 60 && !(S.meta && S.drawn && S.drawn.length); i++) await new Promise((r) => setTimeout(r, 500));
    ebFocus(go);
  }
}

function ebpTick(d) {
  const p = S.ebp, key = JSON.stringify([d.settings.emabuy, p.on, p.days]);
  if (key !== p.key || (S.mode === "live" && Date.now() - p.at > 60000)) { p.key = key; loadEbPast(); }
}

const ebShown = () => (S.ebp.data ? S.ebp.data.setups : []);
const EB_KIND = { stop: "stop", entry: "stop at entry", trail: "trail stop", target: "1R target" };

function ebStory(x) {
  const n = (v) => (+v).toFixed(DP);
  const out = [[x.gap.ms, "Gap", `gap candle: high ${n(x.gap.h)} below EMA34 ${n(x.gap.ema)}, the candle does not touch it → BUY armed`]];
  if (x.gaps > 1) out.push([x.last_gap_ms, "Last gap", `last of ${x.gaps} gap candles: its low ${n(x.gap_level)} is the cancel level`]);
  if (x.waits) out.push([x.ret.ms, "", `${x.waits} candle${x.waits > 1 ? "s" : ""} waited near the EMA without cancelling`]);
  out.push([x.ret.ms, "Return", `return candle: green, ${x.share}% of its body above EMA34 ${n(x.ret.ema)}, closed ${n(x.ret.c)} · ready if the next close is ≥ ${n(x.need)}`]);
  out.push([x.conf.ms, "Confirm", `confirm candle closed ${n(x.conf.c)}, ${n(x.margin)} above the return close → setup ready`]);
  if (x.entry == null) { out.push([x.entry_ms, "Entry", `entry candle ${e5Hm(x.entry_ms)} not recorded yet`]); return out; }
  if (x.status === "void") { out.push([x.entry_ms, "Void", `entry opened ${n(x.entry)}; the setup low ${n(x.setup_extreme)} − buffer is not below it → no trade`]); return out; }
  if (x.status === "skip") {
    out.push([x.entry_ms, "Skip", `entry opened ${n(x.entry)}; stop ${n(x.stop)} is ${x.risk} pts = ${x.ratio} × ATR ${(+x.atr).toFixed(1)}, over the ${S.ebp.data.settings.atr_skip} × ATR limit → no trade`]);
    return out;
  }
  out.push([x.entry_ms, "BUY", `${x.skipped ? "not taken (an EMA buy trade was still open) · would " : ""}buy at the open ${n(x.entry)} · stop ${n(x.stop)} (${x.risk} pts = ${x.ratio} × ATR) · 1R ${n(x.target)}`]);
  const raises = Math.max((x.steps || []).length - 1, 0);
  if (x.armed_ms) out.push([x.armed_ms, "1R", `1R ${n(x.target)} reached: stop moved to the entry, then trailed under the last 3 candles' low (${raises} raise${raises === 1 ? "" : "s"})`]);
  if (x.status === "win" || x.status === "loss") {
    out.push([x.exit_ms, "Exit", `${EB_KIND[x.exit_kind] || "exit"} ${n(x.exit)} reached ${e5Hm(x.exit_ms)} → ${e5Pts(x.net_pts)} pts after fees ($${x.net_usd}, 0.40 lots)${x.skipped ? " · not counted" : ""}`]);
  } else out.push([null, "Open", x.armed_ms ? `still open: trail stop ${n(x.trail_stop)}` : "still open: neither the stop nor 1R reached in the recorded minutes"]);
  return out;
}

function ebMarks(barAt) {
  const out = [];
  for (const x of ebShown().filter((r) => setupOnChart(r, S.ebp.sel))) {
    const sel = S.ebp.sel === x.entry_ms, dim = (x.skipped || x.status === "skip") && !sel;
    const add = (ms, position, color, shape, text, tip) => {
      if (ms == null || ms / 1000 > S.asOf) return;
      const b = barAt(ms / 1000 + 1);
      if (b) out.push({ time: b.t + IST, position, color: dim ? PAL.k("ink-3") : color, shape, text, tip: `EMA buy ${e5Day(x.entry_ms)}: ${tip}` });
    };
    const story = ebStory(x), tip = (label) => (story.find((s) => s[1] === label) || [])[2] || "";
    if (sel || (x.status !== "skip" && !S.clear)) {
      add(x.gap.ms, "belowBar", PAL.k("hold"), "circle", "G", tip("Gap"));
      add(x.ret.ms, "aboveBar", PAL.k("chart-violet"), "circle", `R ${x.share}%`, tip("Return"));
      add(x.conf.ms, "aboveBar", PAL.k("chart-sky"), "circle", "C", tip("Confirm"));
    }
    if (x.entry == null) continue;
    if (x.status === "skip") add(x.entry_ms, "belowBar", PAL.k("chart-orange"), "circle", `skip ${x.ratio}×ATR`, tip("Skip"));
    else if (x.status !== "void") add(x.entry_ms, "belowBar", PAL.k("up"), "arrowUp", `${x.skipped ? "skip " : ""}EB BUY ${(+x.entry).toFixed(DP)}`, tip("BUY"));
    if (x.exit_ms && (x.status === "win" || x.status === "loss")) add(x.exit_ms, x.status === "win" ? "aboveBar" : "belowBar", x.status === "win" ? PAL.k("chart-purple") : PAL.k("dn"), "square", `${e5Pts(x.net_pts)}`, tip("Exit"));
  }
  return out;
}

// Boxes as the EMA5 ones (green entry → 1R, red entry → stop, up to 1R in time) plus the trail stop as a violet step
// line from 1R to the exit. An ATR-skipped setup: its stop (red) and the ATR limit (dashed orange) at the entry candle.
function drawEbBoxes(ctx, X, right, paneW, paneH) {
  const pick = ebShown().find((x) => x.entry_ms === S.ebp.sel);
  if (pick && pick.gap.ms / 1000 <= S.asOf) {
    const a = X(pick.gap.ms / 1000), b = X(pick.entry_ms / 1000 + 900);
    if (a !== null && b !== null && b > 0 && a < paneW) {
      const w = Math.max(b - a, 6);
      ctx.fillStyle = PAL.a("chart-yellow", 0.10); ctx.fillRect(a, 0, w, paneH);
      ctx.strokeStyle = PAL.a("chart-yellow", 0.85); ctx.lineWidth = 1.5; ctx.setLineDash([5, 4]);
      ctx.strokeRect(Math.round(a) + 0.5, 1.5, Math.round(w), paneH - 3); ctx.setLineDash([]);
      const label = `▲ EMA buy 15M setup · gap ${e5Hm(pick.gap.ms)} → entry ${e5Hm(pick.entry_ms)}` +
        (pick.status === "win" || pick.status === "loss" ? ` · ${e5Pts(pick.net_pts)} pts` : pick.status === "skip" ? ` · skipped (${pick.ratio} × ATR)` : "") + (pick.skipped ? " · not taken" : "");
      ctx.save(); ctx.font = "700 11px Inter, Segoe UI, sans-serif";
      const lw = ctx.measureText(label).width + 12, lx = Math.min(Math.max(a, 2), paneW - lw - 2);
      ctx.fillStyle = PAL.a("chart-yellow", 0.95); ctx.fillRect(lx, paneH - 26, lw, 20);
      ctx.fillStyle = PAL.k("s1"); ctx.textBaseline = "middle"; ctx.fillText(label, lx + 6, paneH - 16); ctx.restore();
    }
  }
  for (const x of ebShown().filter((r) => setupOnChart(r, S.ebp.sel))) {
    if (x.entry == null || x.status === "void" || x.entry_ms / 1000 > S.asOf) continue;
    const sel = S.ebp.sel === x.entry_ms;
    const a = X(x.entry_ms / 1000);
    const ye = candles.priceToCoordinate(+x.entry), ys = candles.priceToCoordinate(+x.stop);
    if (a === null || ye === null || ys === null || a > paneW) continue;
    if (x.status === "skip") {
      const lim = +x.entry - +S.ebp.data.settings.atr_skip * +x.atr, yl = candles.priceToCoordinate(lim), w = sel ? 90 : 40;
      if (yl !== null) { ctx.fillStyle = PAL.a("chart-orange", sel ? 0.16 : 0.07); ctx.fillRect(a, Math.min(yl, ys), w, Math.abs(ys - yl)); }
      ctx.strokeStyle = PAL.a("dn", 0.9); ctx.lineWidth = sel ? 2 : 1; ctx.beginPath(); ctx.moveTo(a, ys + 0.5); ctx.lineTo(a + w, ys + 0.5); ctx.stroke();
      if (yl !== null) { ctx.strokeStyle = PAL.a("chart-orange", 0.95); ctx.setLineDash([4, 3]); ctx.beginPath(); ctx.moveTo(a, yl + 0.5); ctx.lineTo(a + w, yl + 0.5); ctx.stroke(); ctx.setLineDash([]); }
      if (sel && yl !== null) {
        ctx.fillStyle = PAL.k("chart-orange"); ctx.fillText(`${S.ebp.data.settings.atr_skip} × ATR limit ${lim.toFixed(DP)}`, a + w + 4, yl - 4);
        ctx.fillStyle = PAL.k("dn"); ctx.fillText(`stop ${(+x.stop).toFixed(DP)} = ${x.ratio} × ATR → skip`, a + w + 4, ys - 4);
      }
      S.hoverBoxes.push({ x: a, y: Math.min(ye, ys), w, h: Math.abs(ys - ye), tip: `EMA buy ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}: ${ebStory(x).slice(-1)[0][2]}` });
      continue;
    }
    const done = x.exit_ms && x.exit_ms / 1000 <= S.asOf;
    const b = done ? X(x.exit_ms / 1000 + 60) : right, yt = candles.priceToCoordinate(+x.target);
    if (b === null || yt === null || b < 0) continue;
    const w = Math.max(b - a, 3);
    if (x.skipped) {
      ctx.strokeStyle = PAL.a("ink-2", sel ? 0.8 : 0.35); ctx.setLineDash([2, 3]);
      ctx.strokeRect(a + 0.5, Math.min(yt, ys) + 0.5, w, Math.abs(yt - ys)); ctx.setLineDash([]);
    } else {
      const ab = x.armed_ms && x.armed_ms / 1000 <= S.asOf ? X(x.armed_ms / 1000) : null, wb = ab !== null ? Math.max(ab - a, 3) : w;
      ctx.fillStyle = PAL.a("up", sel ? 0.22 : 0.11); ctx.fillRect(a, Math.min(ye, yt), wb, Math.abs(yt - ye));
      ctx.fillStyle = PAL.a("dn", sel ? 0.22 : 0.11); ctx.fillRect(a, Math.min(ye, ys), wb, Math.abs(ys - ye));
      ctx.strokeStyle = PAL.a("up", 0.9); ctx.lineWidth = sel ? 2 : 1;
      ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
      const steps = (x.steps || []).filter(([ms]) => ms / 1000 <= S.asOf);
      if (steps.length) {
        ctx.strokeStyle = sel ? PAL.k("chart-purple") : PAL.a("chart-purple", 0.85); ctx.lineWidth = sel ? 2 : 1.2; ctx.beginPath();
        steps.forEach(([ms, v], i) => {
          const sx = X(ms / 1000), sy = candles.priceToCoordinate(+v);
          if (sx === null || sy === null) return;
          const nx = i + 1 < steps.length ? X(steps[i + 1][0] / 1000) : a + w;
          if (i === 0) ctx.moveTo(sx, sy); else ctx.lineTo(sx, sy);
          ctx.lineTo(nx ?? a + w, sy);
        });
        ctx.stroke();
      }
      const label = `EB ${done ? `${e5Pts(x.net_pts)} pts` : "open"}`;
      if (w > ctx.measureText(label).width + 6) { ctx.fillStyle = !done ? PAL.k("ink") : x.status === "win" ? PAL.k("up") : PAL.k("dn"); ctx.fillText(label, a + 3, Math.min(ye, yt) + 2); }
    }
    S.hoverBoxes.push({ x: a, y: Math.min(yt, ys), w, h: Math.abs(yt - ys), tip: `EMA buy ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}: ${ebStory(x).slice(-1)[0][2]}` });
  }
}

function renderEbPast() {
  const el = $("al-eb-pastout"), p = S.ebp;
  if (!el) return;
  if (!p.on) { el.innerHTML = ""; return; }
  if (p.err) { el.innerHTML = `<div class="alerr">${esc(p.err)}</div>`; return; }
  if (!p.data) { el.innerHTML = '<small class="mute">reading the recorded candles…</small>'; return; }
  const d = p.data, sm = d.summary, n = (v) => (+v).toFixed(DP);
  const cls = (v) => (+v > 0 ? "pos" : +v < 0 ? "neg" : "");
  const head = `<div class="e5sum"><div class="e5big"><b class="${cls(sm.net_pts)}">${e5Pts(sm.net_pts)} pts</b>` +
    `<span class="${cls(sm.net_usd)}">${+sm.net_usd < 0 ? "−" : "+"}$${Math.abs(+sm.net_usd).toFixed(2)}</span></div>` +
    `<div><b>${sm.trades}</b> buys · <b>${sm.wins}</b> won · <b>${sm.losses}</b> lost${sm.win_pct ? ` · ${sm.win_pct}%` : ""}${sm.best ? ` · best ${e5Pts(sm.best)} · worst ${e5Pts(sm.worst)}` : ""}</div>` +
    `<div class="mute">since ${fmt(d.since_ms / 1000).slice(0, 10)} · ${d.setups.length} setup${d.setups.length === 1 ? "" : "s"}` +
    `${sm.atr_skipped ? ` · ${sm.atr_skipped} skipped (stop over ${esc(d.settings.atr_skip)} × ATR)` : ""}${sm.skipped ? ` · ${sm.skipped} not taken (a trade was open)` : ""}${sm.open ? ` · ${sm.open} open` : ""}${sm.void ? ` · ${sm.void} void` : ""}` +
    ` · after fees, 0.40 lots, ${d.settings.trail ? "trail after 1R" : "1R target"}</div></div>`;
  const legend = '<div class="e5legend"><i style="background:var(--hold)"></i>gap <i style="background:var(--chart-violet)"></i>return <i style="background:var(--chart-sky)"></i>confirm ' +
    '<i style="background:var(--up)"></i>buy / 1R <i style="background:var(--chart-purple)"></i>trail stop <i style="background:var(--dn)"></i>stop <i style="background:var(--chart-orange)"></i>ATR skip · hover a marker for its candle</div>';
  const rows = [...d.setups].reverse().map((x) => {
    const res = x.status === "win" || x.status === "loss" ? `<b class="${cls(x.net_pts)}">${e5Pts(x.net_pts)}</b>` : x.status === "void" ? '<small class="mute">void</small>'
      : x.status === "skip" ? `<small class="mute">ATR skip ${esc(x.ratio)}×</small>` : x.entry == null ? "waiting" : "open";
    const open = p.open === x.entry_ms;
    return `<div class="e5row${x.skipped || x.status === "skip" ? " skip" : ""}${p.sel === x.entry_ms ? " sel" : ""}" data-eb="${x.entry_ms}">` +
      `<span class="e5t">${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}</span><span class="e5s long">▲ BUY</span>` +
      `<span class="e5p">${x.entry == null ? "—" : `${n(x.entry)} → ${x.exit ? n(x.exit) : "…"}`}</span><span class="e5r">${x.skipped ? "<small>not taken</small> " : ""}${res}</span>` +
      `<span class="e5c">${open ? "▾" : "▸"}</span></div>` +
      (open ? `<div class="e5story">${ebStory(x).map(([ms, label, txt]) => `<div><span class="e5t">${ms ? e5Hm(ms) : ""}</span><b>${esc(label)}</b> ${esc(txt)}</div>`).join("")}</div>` : "");
  }).join("");
  el.innerHTML = head + legend + (rows ? `<div class="e5list">${rows}</div>` : '<small class="mute">No buy setup in these days with these settings.</small>');
  el.querySelectorAll("[data-eb]").forEach((r) => (r.onclick = () => {
    const ms = +r.dataset.eb;
    p.open = p.open === ms ? null : ms; p.sel = ms;
    renderEbPast(); ebFocus(d.setups.find((x) => x.entry_ms === ms));
  }));
}

// Move the chart to a buy setup on 15M (switching to 15M when the chart is on another timeframe), from a few candles
// before its gap candle to a few after its exit; a setup the chart does not hold opens its day in Replay (as EMA5).
async function ebFocus(x, loaded = false) {
  if (!x) return;
  if (S.tf !== "15M" && MT) selectTfFromPanel("15M");
  const sec = () => TFS.find(([n]) => n === S.tf)[1];
  const idx = (ms) => (S.drawn || []).findIndex((b) => b.t <= ms / 1000 && ms / 1000 < b.t + sec());
  render();
  const last = x.exit_ms || x.entry_ms;  // a 15M setup often spans midnight: the day that holds its exit (with its look-back)
  const first = () => { const g = idx(x.gap.ms); return g >= 0 ? g : idx(x.entry_ms); };
  let i = idx(last) >= 0 ? first() : -1;
  if (i < 0 && !loaded) {
    const day = new Date(last).toISOString().slice(0, 10);
    alertNote(`<div>Opening ${day} in Replay for EMA buy ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}…</div>`);
    if (await loadDay(day)) {
      alertNote(`<div>EMA buy ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)} · ${day} opened in Replay with all its setups marked.</div><div><small>Return to Live (under the chart) goes back.</small></div>`);
      return ebFocus(x, true);
    }
    alertNote(`<div>Could not open ${day} in Replay.</div>`);
    return;
  }
  if (i < 0) return;
  const end = (x.exit_ms || x.entry_ms) / 1000 + 60;
  if (S.mode !== "live" && S.asOf < end) { setAsOf(+$("slider").max); render(); i = first(); }
  const j = x.exit_ms ? idx(x.exit_ms) : -1, k = idx(x.entry_ms);
  const range = { from: i - 12, to: Math.max(k >= 0 ? k : i + 4, Math.min(j, (k >= 0 ? k : i) + 30)) + 8 };
  const zoom = () => { try { chart.timeScale().setVisibleLogicalRange(range); } catch { /* none */ } };
  zoom(); setTimeout(zoom, 150); setTimeout(zoom, 600);
}

// The open trades the alert loop watched on its last pass (own container: refreshed every poll without touching the
// inputs above it).
function renderAlertTrades(force) {
  const el = $("al-tlist"), d = S.al.data;
  if (!el || !d) return;
  const s = d.settings, html = !s.trades ? '<small class="mute">off</small>'
    : (d.trades_error ? `<div class="alerr">${esc(d.trades_error)}</div>` : "") +
      (d.trades.length ? d.trades.map((t) => `<div class="alitem">${t.side === "long" ? "▲ LONG" : "▼ SHORT"} #${t.id} ${esc(t.qty)} @ ${esc(t.entry)}` +
        ` · stop ${t.stop ? esc(t.stop) : "—"} · target ${t.target ? esc(t.target) : "—"}` +
        `${t.last ? ` · now ${esc(t.last)} · open P&L ${esc(t.open_pnl)} ${esc(t.currency)}` : ""}` +
        `${t.journal_url ? ` <a href="${esc(t.journal_url)}" target="_blank" rel="noopener">journal</a>` : ""}` +
        `${!t.stop && !t.target ? '<br><small class="mute">no stop or target recorded: only the open-P&L alerts apply</small>' : ""}</div>`).join("")
        : '<small class="mute">no open trades in the journal</small>');
  if (force || el.dataset.html !== html) { el.innerHTML = html; el.dataset.html = html; }
}

function initAlerts() {
  const b = $("alertArm");
  if (b) b.onclick = openAlertSheet;  // presets first; "tap the chart" is one of them (doc 73 step 4)
  const wrap = $("chartwrap");
  if (wrap) wrap.addEventListener("contextmenu", alertMenu);
  const ban = $("alertbanner");
  if (ban) ban.onclick = (e) => {
    e.stopPropagation();
    const s = e.target.closest("[data-albanner]");
    if (s) { alertShow(S.al.bannerRows[+s.dataset.albanner]); return; }  // the banner turns into the mark's note
    if (e.target.closest(".abx")) { chartNoteClose(); return; }
    if (e.target.closest(".abhead")) {  // ▾ or the line itself: the whole message; open, it stays until closed
      const open = ban.classList.toggle("open");
      const m = ban.querySelector(".abmore");
      if (m) { m.textContent = open ? "▴" : "▾"; m.setAttribute("aria-expanded", String(open)); }
      clearTimeout(S.al.bannerTimer);
      if (!open) S.al.bannerTimer = setTimeout(() => chartNoteClose(), 20000);
      chartNoteRepaint();
    }
  };
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && S.al.arm) alertArm(false); });
  // browsers allow sound only after the first click on the page
  document.addEventListener("pointerdown", () => { try { if (S.al.audio && S.al.audio.state === "suspended") S.al.audio.resume(); } catch { /* none */ } }, { once: true });
  loadAlerts();
  setInterval(loadAlerts, 10000);
}

// The chart as the trader sees it (candles, zones, sessions, drawings) as a PNG, to attach to the journal review.
function saveChartImage() {
  const shot = chart.takeScreenshot(), out = document.createElement("canvas");
  out.width = shot.width; out.height = shot.height;
  const g = out.getContext("2d");
  g.fillStyle = PAL.k("s1"); g.fillRect(0, 0, out.width, out.height);
  for (const id of ["sessbg", "zonebg"]) { const c = $(id); if (c && c.width) g.drawImage(c, 0, 0, out.width, out.height * c.height / shot.height); }
  g.drawImage(shot, 0, 0);
  for (const id of ["sessfg", "drawfg"]) { const c = $(id); if (c && c.width) g.drawImage(c, 0, 0, out.width, out.height * c.height / shot.height); }
  const a = document.createElement("a");
  a.download = `sentinel_${(S.jn.sel ? `trade${S.jn.sel.id}_` : "")}${fmt(S.asOf).slice(0, 16).replace(/[ :]/g, "-")}.png`;
  a.href = out.toDataURL("image/png");
  a.click();
}

// ---- zone-0.1 overlay (zones01.js): its own layer, drawn as boxes under the candles and listed in its own panel. A
// zone or event appears only once its market instant and its known_at are at or before the replay time; the state is
// projected from the visible events only. The lq-0.5 POI lines (fvg / ob facts) are unchanged and stay a separate
// layer; a zone with an lq-0.5 twin (same anchor) is marked as such, never merged. The chart drawing is off until
// the owner turns it on (the layer has not had its visual review); the panel always lists the zones.
const Z01_KEY = "sentinel.zones01";
const Z01_DEFAULT = { on: false, tfs: ["15M", "1H"], ended: false, rejected: false, actionable: false };
const SETUP_CLS = { ACTIONABLE: "bull", BLOCKED: "bear" };
const SETUP_CODE_TEXT = { "ZONE.FULLY_MITIGATED": "the zone was fully mitigated before this rejection (kept on the chart for context; no new setup)",
  "HTF.AGAINST": "the 4H/1H/15M alignment is against the trade", "HTF.UNKNOWN": "the 4H/1H/15M alignment is not known",
  "NO_TARGET": "no active trade-side liquidity beyond the entry", "ATR.UNKNOWN": "ATR(5M) not available for the stop buffer",
  "RISK.TARGET_TOO_CLOSE": "room below 10.00 points", "RISK.RR_TOO_LOW": "gross RR below 1.5", "RISK.STOP_TOO_TIGHT": "stop below 0.25 × ATR(15M)" };
const setupVersion = () => ((zonePayload() || {}).setup || {}).version || "zsu";
S.z01 = (() => { try { return { ...Z01_DEFAULT, ...JSON.parse(localStorage.getItem(Z01_KEY) || "{}") }; } catch { return { ...Z01_DEFAULT }; } })();
const Z01_RGB = { bull: "56,189,248", bear: "244,114,182" };  // sky / pink: never the lq-0.5 green / red POI lines
const Z01_FILL = { ACTIVE: 0.16, TOUCHED: 0.12, PARTIALLY_MITIGATED: 0.09, FULLY_MITIGATED: 0.05 };
const zState = (st) => st.replaceAll("_", " ").toLowerCase();

function zonePayload() {
  if (!S.day) return null;
  if (S.mode === "live" || S.day.source === "live") return S.day.zones01 || { status: "live_unavailable" };
  return S.day.zones01 || { status: "unavailable" };
}

// Replay: the replay clock. Live: the zone evaluation instant when it is later than the newest close (rows of the
// newest minute become knowable ~20 s after its close, at its settled fetch).
function zoneClock() {
  const p = zonePayload();
  return S.mode === "live" && p && p.as_of_ms ? Math.max(S.asOf, Math.floor(p.as_of_ms / 1000)) : S.asOf;
}

function zoneRows(all = false) {
  if (!ZO) return [];
  return Z01.at(zonePayload(), zoneClock(), all ? { tfs: Z01.TFS, ended: true }
    : { tfs: S.z01.tfs, ended: S.z01.ended, rejected: S.z01.rejected, actionable: S.z01.actionable });
}

function zoneMarkers(barAt) {
  if (!ZO || !S.zSel) return [];
  const r = zoneRows(true).find((x) => x.z.key === S.zSel);
  if (!r) return [];
  const out = [], up = r.z.side === "bear", color = `rgb(${Z01_RGB[r.z.side]})`;
  const cb = barAt(r.z.confirmed_ms / 1000);
  if (cb) out.push({ time: cb.t + IST, position: "inBar", color, shape: "circle", text: "Z" });
  for (const e of r.evs) {
    const b = barAt(e[1] / 1000);
    if (b) out.push({ time: b.t + IST, position: up ? "aboveBar" : "belowBar", color, shape: up ? "arrowDown" : "arrowUp",
      text: "Z" + Z01.EVENT_MARK[e[0]] });
  }
  for (const x of r.rej) {  // rej-0.1: on the bar containing the confirming 3M close
    const b = barAt(x[0] / 1000);
    if (b) out.push({ time: b.t + IST, position: up ? "aboveBar" : "belowBar", color: PAL.k("chart-yellow"), shape: "square", text: "ZR" });
  }
  return out;
}

function drawZones() {
  const el = $("chart"), W = el.clientWidth, H = el.clientHeight, ctx = sizeCanvas($("zonebg"), W, H);
  const sfg = $("storyfg") ? sizeCanvas($("storyfg"), W, H) : null;  // the Story view draws over the candles
  S.hoverBoxes = [];
  if (!S.day || !S.drawn || !S.drawn.length || typeof Sessions === "undefined") return;
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = H - tsc.height();
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const X = (t) => Sessions.timeToX(t, S.drawn, tfSec, (i) => tsc.logicalToCoordinate(i));
  ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip();
  ctx.font = "600 9px Inter, Segoe UI, sans-serif"; ctx.textBaseline = "top";
  const right = X(S.asOf);
  if (typeof Story !== "undefined" && Story.on() && sfg) {
    ctx.restore();
    sfg.save(); sfg.beginPath(); sfg.rect(0, 0, paneW, paneH); sfg.clip();
    Story.draw(sfg, X, paneW, paneH); sfg.restore(); return;
  }
  if (TVOK) drawTvBoxes(ctx, X, right, paneW);
  if (JNOK) drawJnBoxes(ctx, X, right, paneW);
  drawE5Boxes(ctx, X, right, paneW, paneH);
  drawEbBoxes(ctx, X, right, paneW, paneH);
  drawStoryBoxes(ctx, X, right, paneW);
  drawMarkSegments(ctx, X, right);
  drawCoachSegments(ctx, X, right);
  if (!S.clear) drawWatchLevels(ctx, (S.e5p.data && S.e5p.data.watch) || [], "EMA5", X, right, paneW);
  if (!S.clear) drawWatchLevels(ctx, (S.ebp.data && S.ebp.data.watch) || [], "EMA buy", X, right, paneW);
  if (!ZO || !S.z01.on) { ctx.restore(); return; }
  for (const r of zoneRows()) {
    const z = r.z, yTop = candles.priceToCoordinate(+z.top), yBot = candles.priceToCoordinate(+z.bottom);
    const a = X(z.formed_ms / 1000), b = r.endMs !== null ? X(r.endMs / 1000) : right;
    if (yTop === null || yBot === null || a === null || b === null || b < 0 || a > paneW) continue;
    const rgb = r.ended ? "148,163,184" : Z01_RGB[z.side], sel = z.key === S.zSel;
    const x = a, w = Math.max(b - a, 2), y = Math.min(yTop, yBot), h = Math.max(Math.abs(yBot - yTop), 1);
    ctx.fillStyle = `rgba(${rgb},${r.ended ? 0.04 : Z01_FILL[r.state] || 0.1})`; ctx.fillRect(x, y, w, h);
    if (r.paused) { ctx.fillStyle = hatch(ctx, "201,214,232"); ctx.fillRect(x, y, w, h); }
    ctx.strokeStyle = `rgba(${rgb},${sel ? 1 : 0.75})`; ctx.lineWidth = sel ? 2 : 1;
    ctx.setLineDash(z.kind === "fvg" ? [4, 3] : []);  // FVG dashed, OB solid
    ctx.strokeRect(Math.round(x) + 0.5, Math.round(y) + 0.5, Math.round(w), Math.round(h));
    ctx.setLineDash([]);
    const label = `Z ${Z01.tag(z)} · ${zState(r.state)}${r.rej.length ? ` · rejected ×${r.rej.length}` : ""}${r.paused ? " · paused" : ""}`;
    if (w > ctx.measureText(label).width + 6 && h >= 11) { ctx.fillStyle = `rgba(${rgb},1)`; ctx.fillText(label, x + 3, y + 2); }
  }
  ctx.restore();
}

// R5-X1 disclosure: minutes of this day that arrived after their deadline (a catch-up after a sleep or restart) and so
// were never applied to zone-0.1 — counted only once they had arrived (known) by the clock.
function lateNote(p) {
  if (!p || p.status !== "ready" || !p.late) return "";
  const T = zoneClock() * 1000, seen = p.late.in_day.filter(([m, k]) => m < T && k <= T);
  if (!seen.length) return "";
  const t = (ms) => fmt(ms / 1000).slice(5, 16);  // MM-DD HH:MM: a UTC day spans two IST dates
  return `<div class="warn">${seen.length} 1M minute${seen.length > 1 ? "s" : ""} of this day (${t(seen[0][0])}–${t(seen[seen.length - 1][0])} IST) ` +
    `arrived after their 60-open-minute deadline (a catch-up after a pause) and were not applied to zone-0.1: zones that ` +
    `needed them end UNKNOWN. The lq-0.5 facts and the candles do include them.</div>`;
}

function zoneStatus(p) {
  if (!p) return "";
  if (p.status === "ready") return `${p.layer} · params ${p.params_hash} · ${p.source}` +
    (S.mode === "live" ? ` · evaluated ${fmt(Math.floor(p.as_of_ms / 1000)).slice(11)}` : "") +
    (p.rows_sha256 ? ` · rows ${p.rows_sha256.slice(0, 12)} = accepted G5 artifact` : "");
  if (p.status === "sealed") return p.reason;
  if (p.status === "pending") return "zone-0.1 is being computed by the viewer (about 40 s after start); the panel fills in when ready.";
  if (p.status === "error") return `zone-0.1 unavailable: ${p.error}`;
  if (p.status === "live_unavailable") return p.reason || "zone-0.1 is not served for live data by this viewer.";
  return "zone-0.1 is not served by this viewer (restart it to load the overlay).";
}

function renderZones() {
  if (!ZO) { $("z01status").textContent = "zone-0.1 overlay unavailable: restart the viewer to serve zones01.js."; return; }
  const p = zonePayload();
  const u = p && p.status === "ready" ? Z01.unresolved(p.holes, zoneClock()) : null;
  $("z01status").innerHTML = esc(zoneStatus(p)) + (u ? `<div class="warn">1M minute ${esc(fmt(u.minute_ms / 1000).slice(11, 16))} IST has not ` +
    `arrived: zones and events that depend on it are withheld until it arrives or its deadline ${esc(fmt(u.deadline_ms / 1000).slice(5, 16))} IST ` +
    `(then UNKNOWN).</div>` : "") + lateNote(p);
  const rows = zoneRows();
  const ref = NB ? Nearby.refPrice(S.day, S.asOf) : null;
  const px = ref ? ref.price : null;
  const sorted = rows.map((r) => ({ ...r, d: Z01.distance(r.z, px) }))
    .sort((a, b) => (a.d === null ? 0 : Math.abs(a.d)) - (b.d === null ? 0 : Math.abs(b.d)) || b.z.confirmed_ms - a.z.confirmed_ms);
  const shown = sorted.slice(0, 14);
  $("z01list").innerHTML = !p || p.status !== "ready" ? "" : shown.length ? `<table><tr><th>Zone</th><th>Bounds</th><th>Δ</th>` +
    `<th>State</th><th>Rejection</th><th>Setup</th><th>Confirmed</th><th>Last event</th></tr>${shown.map((r) => {
      const z = r.z, last = r.evs[r.evs.length - 1], tw = Z01.twin(z, S.day.facts);
      const d = r.d === null ? "—" : r.d === 0 ? "inside" : r.d > 0 ? `▲ +${r.d.toFixed(DP)}` : `▼ −${(-r.d).toFixed(DP)}`;
      return `<tr data-z="${esc(z.key)}" class="pick${z.key === S.zSel ? " sel" : ""}"><td class="${z.side}">${Z01.tag(z)}` +
        `${tw ? ` <small title="The lq-0.5 POI layer has a ${esc(z.tf)} ${esc(z.kind)} with the same anchor (${esc(tw.id)})${tw.sameBounds ? ", same bounds" : ", different bounds"}; the two are separate definitions">≡ lq-0.5</small>` : ""}</td>` +
        `<td>${(+z.bottom).toFixed(DP)}–${(+z.top).toFixed(DP)}</td><td>${d}</td>` +
        `<td>${zState(r.state)}${r.paused ? ' <small title="The next 1M minute has not arrived; the lifecycle is paused until it arrives or its deadline">paused</small>' : ""}</td>` +
        `<td>${r.rej.length ? `✓ ${fmt(r.rej[r.rej.length - 1][0] / 1000).slice(11, 16)}${r.rej.length > 1 ? ` ×${r.rej.length}` : ""}` : "—"}</td>` +
        `<td class="${SETUP_CLS[r.setup.status] || ""}" title="${esc(r.setup.latest ? r.setup.latest.codes.join(" · ") || "every check passed" : "")}">` +
        `${esc(r.setup.status.replaceAll("_", " ").toLowerCase())}</td>` +
        `<td>${fmt(z.confirmed_ms / 1000).slice(5, 16)}</td><td>${last ? `${Z01.EVENT_TEXT[last[0]]} ${fmt(last[1] / 1000).slice(11, 16)}` : "—"}</td></tr>`;
    }).join("")}</table>${sorted.length > shown.length ? `<div class="note">Nearest ${shown.length} of ${sorted.length} zones shown.</div>` : ""}`
    : `<div class="note">No zone-0.1 zone of ${esc(S.z01.tfs.join(" / ") || "no timeframe")} is ${S.z01.ended ? "" : "live "}at this replay time.</div>`;
  $("z01detail").innerHTML = zoneDetail();
}

function zoneDetail() {
  if (!S.zSel) return "";
  const all = zoneRows(true), r = all.find((x) => x.z.key === S.zSel);
  if (!r) return `<div class="note">The selected zone is not visible at this replay time.</div>`;
  const z = r.z, tw = Z01.twin(z, S.day.facts), ov = Z01.overlapsOf(z, all, zoneClock());
  const t = (ms) => fmt(ms / 1000).slice(5, 16);
  return `<table><tr><th colspan="2">${Z01.tag(z)} · ${z.kind === "fvg" ? "fair value gap" : "order block"} · ${Z01.VERSION}</th></tr>` +
    `<tr><td>setup (${esc(setupVersion())})</td><td>${esc(r.setup.status.replaceAll("_", " ").toLowerCase())}</td></tr>` +
    `<tr><td>state</td><td>${zState(r.state)}${r.paused ? ` · lifecycle paused: minute ${t(r.paused.minute_ms).slice(6)} not arrived (deadline ${t(r.paused.deadline_ms)})` : ""}</td></tr>` +
    `<tr><td>bounds</td><td>${(+z.bottom).toFixed(DP)} – ${(+z.top).toFixed(DP)} (height ${(+z.top - +z.bottom).toFixed(DP)}, mid ${((+z.top + +z.bottom) / 2).toFixed(DP)})</td></tr>` +
    `<tr><td>anchor candle opens</td><td>${t(z.formed_ms)} IST</td></tr>` +
    `<tr><td>confirmed</td><td>${t(z.confirmed_ms)} IST${z.known_ms !== z.confirmed_ms ? ` · known ${t(z.known_ms)} IST (a minute arrived late)` : ""}</td></tr>` +
    `<tr><td>expires</td><td>${t(z.expiry_ms)} IST (120 ${z.tf} session bars)</td></tr>` +
    `<tr><td>events so far</td><td>${r.evs.length ? r.evs.map((e) => `${Z01.EVENT_TEXT[e[0]]} ${t(e[1])}${e[2] !== e[1] ? ` (known ${t(e[2]).slice(6)})` : ""}`).join("<br>") : "none yet"}</td></tr>` +
    `<tr><td>rejections (${esc((zonePayload().rejection || {}).version || "rej-0.1")}, closed 3M)</td><td>${r.rej.length ? r.rej.map((x) =>
      `${t(x[0])} · O ${(+x[2]).toFixed(DP)} H ${(+x[3]).toFixed(DP)} L ${(+x[4]).toFixed(DP)} C ${(+x[5]).toFixed(DP)}${x[1] !== x[0] ? ` (known ${t(x[1]).slice(6)})` : ""}`).join("<br>")
      : "none yet (a closed 3M candle that trades into the zone and closes beyond its near edge in the zone's direction)"}</td></tr>` +
    `<tr><td>overlaps (zone-0.1, live zones)</td><td>${ov.length ? ov.map(({ r: o, o: x }) => `${Z01.tag(o.z)} ${x.bottom.toFixed(DP)}–${x.top.toFixed(DP)} ` +
      `(${(x.share_a * 100).toFixed(0)}% of this zone)`).join("<br>") : "none"}</td></tr>` +
    `<tr><td>lq-0.5 POI layer</td><td>${tw ? `same anchor: ${esc(tw.id)} (${tw.sameBounds ? "same bounds" : `bounds ${(+tw.bottom).toFixed(DP)}–${(+tw.top).toFixed(DP)}`}); separate definition, not merged` : "no POI with this anchor"}</td></tr>` +
    `<tr><td>key</td><td><small>${esc(z.key)}</small></td></tr></table>` + tradePrep(r);
}

// Trade preparation (zsu, experimental): the latest visible assessment's levels, costs and checks. Price points and R only (the
// contract multiplier is unverified); the spread is unknown and shown as such; no order is ever placed from here.
function tradePrep(r) {
  const a = r.setup.latest, p = zonePayload(), c = (p && p.setup) || {};
  if (!a) {
    const why = { WATCHING: "Price has not reached the zone.", IN_ZONE: "Price is in the zone; waiting for a closed 3M rejection candle.",
      REJECTED: "A rejection closed; its assessment waits for the facts and regime build to cover that close." }[r.setup.status];
    return why ? `<div class="note">Trade preparation: ${why}</div>` : "";
  }
  const t = (ms) => fmt(ms / 1000).slice(5, 16), n = (v) => (v === null || v === undefined ? "—" : (+v).toFixed(DP));
  const rk = a.risk;
  const costs = rk ? rk.costs.map(([k, v]) => `${esc(k)} ${v === null ? "<b>unknown</b>" : n(v)}`).join(" · ") +
    ` · slippage ${n(rk.slippage_per_fill)} × 2` : "";
  const checks = rk ? rk.checks.map(([name, code, ok, detail]) => `${ok ? "✓" : "✗"} ${esc(name)}${ok ? "" : ` (${esc(code)})`}` +
    ` <small>${esc(detail)}</small>`).join("<br>") : "";
  return `<h3 style="margin:10px 0 4px">Trade preparation · ${esc(setupVersion())} · <span class="${SETUP_CLS[a.status] || ""}">${esc(a.status)}</span></h3>` +
    `<div class="warn">${esc(c.status || "development · provisional · not evidence")} · ${esc(c.units || "price points and R only")} · read-only, no orders.</div>` +
    `<table><tr><td>assessed at</td><td>rejection #${a.n} closing ${t(a.at_ms)} IST${a.known_ms !== a.at_ms ? ` (known ${t(a.known_ms).slice(6)})` : ""}</td></tr>` +
    `<tr><td>side</td><td>${a.side === "long" ? "▲ long" : "▼ short"}</td></tr>` +
    `<tr><td>entry reference</td><td>${n(a.entry_ref)} (the confirming 3M close, P24; an engine would enter at the next 1M open after close + 20 s)</td></tr>` +
    `<tr><td>stop / invalidation</td><td>${a.stop === null ? "unknown (ATR(5M) not available)" : `${n(a.stop)} (zone far edge ${a.side === "long" ? "−" : "+"} max(0.10 × ATR(5M) ${n(a.atr5)}, 0.20), P30)`}</td></tr>` +
    `<tr><td>target</td><td>${a.target ? `${n(a.target.price)} · ${esc(a.target.tf)} ${esc(a.target.kind)} (lq-0.5, P23 nearest active)` : "none (NO_TARGET)"}</td></tr>` +
    (rk ? `<tr><td>risk / room</td><td>stop ${n(rk.stop_distance)} pts = 1R · room ${n(rk.room)} pts · RR gross ${esc(rk.rr_gross)} · RR net ${esc(rk.rr_net)} (after known costs ${n(rk.cost_total)} pts; the spread is unknown and not included)</td></tr>` +
      `<tr><td>costs (points)</td><td>${costs}</td></tr><tr><td>checks (${esc((c.layers || {}).risk || "")})</td><td>${checks}</td></tr>` : "") +
    `<tr><td>bias (regime-0.3)</td><td>${esc(a.bias.replaceAll("_", " "))} · ${Object.entries(a.bias_labels).map(([tf, l]) => `${tf} ${esc(l || "—")}`).join(" · ")}` +
    `${a.codes.includes("HTF.AGAINST") ? " · <b>against the trade</b>" : ""}</td></tr>` +
    `<tr><td>zone at the rejection</td><td>${esc((a.zone_state || "—").replaceAll("_", " ").toLowerCase())}</td></tr>` +
    `<tr><td>blocked by</td><td>${a.codes.length ? a.codes.map((c) => `${esc(c)} — ${esc(SETUP_CODE_TEXT[c] || "")}`).join("<br>") : "nothing — every check passed"}</td></tr></table>`;
}

// The selected zone's latest assessment on the chart: entry reference, stop and target, labelled ZSU.
function zoneSetupLines() {
  if (!ZO || !S.zSel) return;
  const r = zoneRows(true).find((x) => x.z.key === S.zSel), a = r && r.setup.latest;
  if (!a) return;
  const line = (price, color, title, style = 0) => price !== null && price !== undefined &&
    S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: 1, lineStyle: style, axisLabelVisible: true, title }));
  line(a.entry_ref, PAL.k("chart-yellow"), `ZSU entry ref (${a.status.toLowerCase()})`);
  line(a.stop, PAL.k("dn"), "ZSU stop", 2);
  if (a.target) line(a.target.price, PAL.k("chart-sky"), `ZSU target ${a.target.tf}`, 2);
}

function initZones(meta) {
  const save = () => { try { keepSet(Z01_KEY, JSON.stringify(S.z01)); } catch { /* per-viewer convenience only */ } };
  const m = (meta || {}).zones01;
  $("z01ver").textContent = m ? `${m.layer} · ${m.tfs.join(" / ")}` : "zone-0.1 · not served";
  $("z01-on").checked = S.z01.on; $("z01-ended").checked = S.z01.ended; $("z01-rej").checked = S.z01.rejected;
  $("z01-rej").onchange = (e) => { S.z01.rejected = e.target.checked; save(); render(); };
  $("z01-act").checked = S.z01.actionable;
  $("z01-act").onchange = (e) => { S.z01.actionable = e.target.checked; save(); render(); };
  document.querySelectorAll("[data-z01tf]").forEach((c) => (c.checked = S.z01.tfs.includes(c.dataset.z01tf)));
  $("z01-on").onchange = (e) => { S.z01.on = e.target.checked; save(); render(); };
  $("z01-ended").onchange = (e) => { S.z01.ended = e.target.checked; save(); render(); };
  document.querySelectorAll("[data-z01tf]").forEach((c) => (c.onchange = () => {
    S.z01.tfs = [...document.querySelectorAll("[data-z01tf]")].filter((x) => x.checked).map((x) => x.dataset.z01tf); save(); render();
  }));
  $("z01list").onclick = (e) => {
    const tr = e.target.closest("tr[data-z]"); if (!tr) return;
    S.zSel = S.zSel === tr.dataset.z ? null : tr.dataset.z; render();
  };
  setInterval(() => {  // ez-0.1 for a replay day requested while the server was still loading the cache
    const p = S.day && S.mode !== "live" ? S.day.entryzones : null;
    if (p && p.status === "pending") loadEntryZones(S.day.date);
  }, 10000);
  // A replay day opened while the server is still computing zone-0.1 picks it up once ready.
  setInterval(async () => {
    if (S.mode === "live" || !S.day || !S.day.zones01 || S.day.zones01.status !== "pending") return;
    try {
      const d = await (await fetch(`/api/day?date=${S.day.date}`)).json();
      if (d.zones01 && S.day && S.day.date === d.date && S.mode !== "live") { S.day.zones01 = d.zones01; render(); }
    } catch { /* retried on the next tick */ }
  }, 10000);
}

// ---- Session / kill-zone / Asian-range overlay (sessions.js). Display context only: it never touches the facts,
// markers, replay clock or analysis, and toggling it only redraws these two canvases. -------------------------------
const SESS_KEY = "sentinel.sessionOverlay";
const SESS_DEFAULT = { on: true, bands: true, bounds: true, kz: true, asia: true, labels: true };
const EXCH_SESS_DEFAULT = { on: true, bands: true, bounds: true, labels: true, or: true, pd: true };
const EXCH_RGB = { nse_pre: "148,163,184", nse_open: "45,212,191", nse_mid: "109,124,240", nse_close: "245,179,1",
  mcx_day: "45,212,191", mcx_europe: "109,124,240", mcx_us: "245,179,1" };
const SESS_RGB = { asia: "109,124,240", london: "45,212,191", newyork: "245,179,1", london_kz: "45,212,191", ny_kz: "245,179,1",
  ldn_ny: "192,132,252" };
const ASIA_RGB = "165,180,252";
const sessKey = () => (S.exch ? `${SESS_KEY}.${CMD.key}` : SESS_KEY);
function loadSess() {
  const base = S.exch ? EXCH_SESS_DEFAULT : SESS_DEFAULT;
  try { return { ...base, ...JSON.parse(keepGet(sessKey()) || "{}") }; } catch { return { ...base }; }
}
S.sess = loadSess();
let sessRaf = 0;
function scheduleSessions() { if (!sessRaf) sessRaf = requestAnimationFrame(() => { sessRaf = 0; drawSessions(); drawZones(); drawTrendLines(); drawDrawings(); if (typeof Legs !== "undefined") Legs.draw(); }); }
// Live follows the wall clock (sessions are a function of time, not of the feed); Replay follows the replay time.
const sessClock = () => (S.mode === "live" ? Math.floor(Date.now() / 1000) : S.asOf);
const hm = (sec) => fmt(sec).slice(11, 16);
const utcOff = (sec, tz) => { const o = Sessions.offset(sec, tz) / 3600; return `UTC${o >= 0 ? "+" : "−"}${Math.abs(o)}`; };

function sizeCanvas(c, w, h) {
  const r = window.devicePixelRatio || 1;
  if (c.width !== Math.round(w * r) || c.height !== Math.round(h * r)) {
    c.width = Math.round(w * r); c.height = Math.round(h * r); c.style.width = w + "px"; c.style.height = h + "px";
  }
  const ctx = c.getContext("2d");
  ctx.setTransform(r, 0, 0, r, 0, 0); ctx.clearRect(0, 0, w, h);
  return ctx;
}

const hatchCache = {};
function hatch(ctx, rgb) {
  if (hatchCache[rgb]) return hatchCache[rgb];
  const t = document.createElement("canvas"); t.width = t.height = 8;
  const g = t.getContext("2d"); g.strokeStyle = `rgba(${rgb},0.22)`; g.lineWidth = 1;
  g.beginPath(); g.moveTo(0, 8); g.lineTo(8, 0); g.moveTo(-2, 2); g.lineTo(2, -2); g.moveTo(6, 10); g.lineTo(10, 6); g.stroke();
  return (hatchCache[rgb] = ctx.createPattern(t, "repeat"));
}

function drawSessions() {
  if (typeof Sessions === "undefined") { $("sesssec").title = "Session overlay unavailable: restart the viewer to serve sessions.js"; return; }
  const el = $("chart"), W = el.clientWidth, H = el.clientHeight;
  const bg = sizeCanvas($("sessbg"), W, H), fg = sizeCanvas($("sessfg"), W, H);
  const o = S.sess, clock = sessClock();
  $("sessopts").classList.toggle("disabled", !o.on);
  sessionStatus(clock);
  drawSessionBreak(fg, H);  // independent of the session-overlay toggle
  drawAlertMark(fg, H);
  drawAccountChip(fg);
  renderPos();
  if (S.exch && o.on && S.day && S.drawn && S.drawn.length && clock) { drawExchSessions(bg, fg, clock, o); return; }
  if (!o.on || S.exch || !S.day || !S.drawn || !S.drawn.length || !clock) return;  // FX sessions mean nothing on NSE
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = H - tsc.height();
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const X = (t) => Sessions.timeToX(t, S.drawn, tfSec, (i) => tsc.logicalToCoordinate(i));
  const from = S.drawn[0].t - 86400;
  const wins = Sessions.windowsBetween(from, clock + 1).map((w) => Sessions.clip(w, clock)).filter(Boolean);
  const overlaps = Sessions.overlaps(wins.filter((w) => w.kind === "session")).map((w) => Sessions.clip(w, clock)).filter(Boolean);
  for (const ctx of [bg, fg]) { ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip(); }
  const span = (w) => { const a = X(w.start), b = X(w.shownEnd); return a === null || b === null || b < 0 || a > paneW ? null : [a, Math.max(b, a + 1)]; };

  for (const w of wins) {
    const sp = span(w); if (!sp) continue;
    const [a, b] = sp, rgb = SESS_RGB[w.id];
    if (w.kind === "session" && o.bands) { bg.fillStyle = `rgba(${rgb},0.07)`; bg.fillRect(a, 0, b - a, paneH); }
    if (w.kind === "killzone" && o.kz) {
      bg.fillStyle = hatch(bg, rgb); bg.fillRect(a, 0, b - a, paneH);
      bg.fillStyle = `rgba(${rgb},0.55)`; bg.fillRect(a, 0, b - a, 3);
    }
  }
  if (o.bands) for (const w of overlaps) {
    const sp = span(w); if (!sp) continue;
    bg.fillStyle = `rgba(${SESS_RGB.ldn_ny},0.55)`; bg.fillRect(sp[0], 4, sp[1] - sp[0], 2);
  }
  if (o.bounds) {
    bg.lineWidth = 1;
    for (const w of wins) {
      if (w.kind === "killzone" && !o.kz) continue;
      bg.strokeStyle = `rgba(${SESS_RGB[w.id]},${w.kind === "killzone" ? 0.4 : 0.5})`;
      bg.setLineDash(w.kind === "killzone" ? [2, 3] : [5, 4]);
      for (const t of w.complete ? [w.start, w.end] : [w.start]) {  // an end is drawn only once it has happened
        const x = X(t); if (x === null || x < 0 || x > paneW) continue;
        bg.beginPath(); bg.moveTo(Math.round(x) + 0.5, 0); bg.lineTo(Math.round(x) + 0.5, paneH); bg.stroke();
      }
    }
    bg.setLineDash([]); bg.strokeStyle = PAL.a("ink", 0.38); bg.fillStyle = PAL.a("ink", 0.7); bg.font = "10px Inter, Segoe UI, sans-serif";
    for (let d = Sessions.analysisDay(from); ; d = Sessions.shiftDate(d, 1)) {
      const t = Sessions.analysisDayStart(d); if (t > clock) break;
      const x = X(t); if (x === null || x < 0 || x > paneW) continue;
      bg.beginPath(); bg.moveTo(Math.round(x) + 0.5, 0); bg.lineTo(Math.round(x) + 0.5, paneH); bg.stroke();
      bg.fillText(`Day ${d.slice(8)}/${d.slice(5, 7)} · 05:30`, x + 4, 18);
    }
  }
  if (o.labels) {
    const lane = { asia: 0, newyork: 0, london: 1, london_kz: 2, ny_kz: 2, ldn_ny: 3 }, LH = 11;
    fg.font = "600 9px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
    for (const w of [...wins, ...(o.bands || o.bounds ? overlaps : [])]) {
      if (w.kind === "killzone" && !o.kz) continue;
      const sp = span(w); if (!sp) continue;
      const a = Math.max(sp[0], 0), b = Math.min(sp[1], paneW), y = paneH - (4 - lane[w.id]) * LH - 2;
      fg.fillStyle = `rgba(${SESS_RGB[w.id]},0.28)`; fg.fillRect(a, y, b - a, LH - 1);
      const full = `${w.short} ${hm(w.start)}–${hm(w.end)}${w.complete ? "" : " · running"}`;
      const txt = [full, w.short].find((x) => fg.measureText(x).width + 6 <= b - a);
      if (txt) { fg.fillStyle = PAL.a("ink", 0.92); fg.fillText(txt, a + 3, y + LH / 2); }
    }
  }
  if (o.asia) {
    fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.textBaseline = "alphabetic";
    // owner 18 Dec 2026 ("things are getting collected at both sides"): every older day's Asia range carried its name to
    // the left edge, so eight labels piled up there. Now a range is named at its own start when that is on screen; only
    // the newest range keeps its name at the left edge; a name that would sit on another one is left out (newest first).
    const ranges = Sessions.asianRanges(S.day.bars["15M"] || [], from, clock).filter((r) => r.high !== null);
    const newest = ranges.reduce((m, r) => (m && m.start > r.start ? m : r), null), names = [];
    for (const r of ranges) {
      for (const [px, name, below] of [[r.high, "Asia H", false], [r.low, "Asia L", true]]) {
        const y = candles.priceToCoordinate(+px); if (y === null) continue;
        const a = X(r.start), e = X(r.state === "complete" ? r.end : clock), z = r.extendUntil ? X(r.extendUntil) : null;
        if (a === null || e === null) continue;
        fg.strokeStyle = `rgba(${ASIA_RGB},0.95)`; fg.lineWidth = 1.5;
        fg.setLineDash(r.state === "complete" ? [] : [6, 4]);
        fg.beginPath(); fg.moveTo(a, y); fg.lineTo(e, y); fg.stroke();
        if (z !== null && z > e) { fg.setLineDash([2, 3]); fg.lineWidth = 1; fg.beginPath(); fg.moveTo(e, y); fg.lineTo(z, y); fg.stroke(); }
        fg.setLineDash([]);
        if (a < 0 && r !== newest) continue;  // an older range scrolled off to the left: its line stays, unnamed
        const label = `${name} ${(+px).toFixed(DP)}${r.state === "complete" ? "" : " · forming"}`, lw = fg.measureText(label).width;
        const lx = Math.min(Math.max(a + 4, 2), paneW - lw - 4);  // at the session start: clear of the fact labels on the right
        names.push({ start: r.start, label, x: lx, y: below ? y + 2 : y - 13, w: lw + 4 });
      }
    }
    const put = [];
    for (const l of names.sort((p, q) => q.start - p.start)) {
      if (put.some((q) => l.x < q.x + q.w && l.x + l.w > q.x && l.y < q.y + 13 && l.y + 13 > q.y)) continue;
      put.push(l);
      fg.fillStyle = PAL.a("s1", 0.85); fg.fillRect(l.x - 2, l.y, l.w, 12);
      fg.fillStyle = PAL.k("chart-violet"); fg.fillText(l.label, l.x, l.y + 10);  // a theme token (owner 16 Dec: light mode)
    }
  }
  drawNamedRanges(bg, fg, X, paneW, paneH, from, clock);
  bg.restore(); fg.restore();
}

// ---- session ranges from the one session list (owner 18 Dec 2026: "this session must be available in the Sentinel
// chart too, put it in the gear button under session"): any named window of the catalog (Globex / pre-Tokyo range,
// Tokyo / London / NY / NSE / MCX initial balance, NY cash, CME / NSE / MCX day...) as a light box while it runs, then
// its high and low as named lines that run on with the market until the next instance starts. Only candles closed by
// the clock count (Sessions.namedRanges), so Replay never shows a range before it is known. Display only.
const NAMED_TONES = ["chart-orange", "chart-sky", "chart-pink", "chart-teal", "chart-yellow", "chart-purple"];
const sessSet = () => ((typeof SESSION_CATALOG !== "undefined" && SESSION_CATALOG.market_sets) || {})[String(CMD.key || "").toLowerCase()] || "world";
function namedOpts(save) {
  const box = $("namedopts");
  if (!box || typeof Sessions === "undefined" || !Sessions.namedWindows) return;
  const list = Sessions.namedWindows(sessSet()).filter((w) => w.id !== "asia" || S.exch);  // Asia has its own line above
  if (!Array.isArray(S.sess.named)) S.sess.named = [];
  box.innerHTML = list.map((w) => `<label title="${esc(w.name)}"><input type="checkbox" data-named="${esc(w.id)}"${S.sess.named.includes(w.id) ? " checked" : ""}> ${esc(w.name)}</label>`).join("");
  box.querySelectorAll("[data-named]").forEach((c) => (c.onchange = () => {
    const id = c.dataset.named;
    S.sess.named = c.checked ? [...new Set([...S.sess.named, id])] : S.sess.named.filter((x) => x !== id);
    save(); drawSessions();
  }));
}
function namedBars() {  // the finest candles the page holds: the range's high / low as exact as the chart can know it
  for (const tf of ["1M", "3M", "5M", "15M"]) { const b = S.day && S.day.bars[tf]; if (b && b.length) return b; }
  return [];
}
function drawNamedRanges(bg, fg, X, paneW, paneH, from, clock) {
  const ids = Array.isArray(S.sess.named) ? S.sess.named : [];
  if (!ids.length || !Sessions.namedRanges) return;
  const bars = namedBars(), put = [];
  fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.textBaseline = "alphabetic";
  ids.forEach((id, k) => {
    const tone = NAMED_TONES[k % NAMED_TONES.length];
    for (const r of Sessions.namedRanges(id, bars, from, clock).filter((x) => x.high !== null)) {
      const a = X(r.start), e = X(r.state === "complete" ? r.end : clock), z = r.extendUntil ? X(r.extendUntil) : null;
      const yh = candles.priceToCoordinate(+r.high), yl = candles.priceToCoordinate(+r.low);
      if (a === null || e === null || yh === null || yl === null || e < 0 || a > paneW && (z === null || z < 0)) continue;
      bg.fillStyle = PAL.a(tone, 0.08); bg.fillRect(a, yh, Math.max(e - a, 1), yl - yh);  // the session's own box
      for (const [y, nm] of [[yh, "H"], [yl, "L"]]) {
        fg.strokeStyle = PAL.k(tone); fg.lineWidth = 1.5; fg.setLineDash(r.state === "complete" ? [] : [6, 4]);
        fg.beginPath(); fg.moveTo(a, y); fg.lineTo(e, y); fg.stroke();
        if (z !== null && z > e) { fg.setLineDash([2, 3]); fg.lineWidth = 1; fg.beginPath(); fg.moveTo(e, y); fg.lineTo(z, y); fg.stroke(); }
        fg.setLineDash([]);
        const px = nm === "H" ? r.high : r.low, label = `${r.short} ${nm} ${(+px).toFixed(DP)}${r.state === "complete" ? "" : " · forming"}`;
        const lw = fg.measureText(label).width, end = z !== null && z > e ? z : e;
        const lx = Math.min(Math.max(Math.min(end, paneW) - lw - 6, 2), paneW - lw - 4);  // at the line's newest end: it moves with the market
        let ly = nm === "H" ? y - 13 : y + 2;
        for (const dy of [0, -13, 13, -26, 26]) { const t = ly + dy; if (!put.some((q) => lx < q.x + q.w && lx + lw + 4 > q.x && t < q.y + 13 && t + 13 > q.y)) { ly = t; break; } }
        put.push({ x: lx, y: ly, w: lw + 4 });
        fg.fillStyle = PAL.a("s1", 0.85); fg.fillRect(lx - 2, ly, lw + 4, 12);
        fg.fillStyle = PAL.k(tone); fg.fillText(label, lx, ly + 10);
      }
    }
  });
}

// ---- an exchange market's own sessions (owner 7 Dec 2026): NSE's fixed IST sessions from the one catalog
// (config/sessions.json `indian`), drawn on the trading days on the chart; the opening range (first 15 minutes and first
// hour, from its 15M candles) and the previous day's high / low / close. Context only — never a signal.
function exchCat() { return ((typeof SESSION_CATALOG !== "undefined" && SESSION_CATALOG.indian) || {})[S.exchVenue] || null; }
const istT = (d, hm) => Date.parse(`${d}T${hm}:00+05:30`) / 1000;
const istDay = (t) => new Date((t + 19800) * 1000).toISOString().slice(0, 10);
function exchWindows(clock) {
  const cat = exchCat();
  if (!cat) return [];
  const days = [...new Set((S.drawn || []).map((d) => istDay(d.t)))];
  if (clock && !days.includes(istDay(clock))) days.push(istDay(clock));
  const out = [];
  for (const d of days) for (const b of cat.buckets) {
    if (!/^\d\d:\d\d$/.test(b.end)) continue;
    const start = istT(d, b.start), end = istT(d, b.end);
    if (start > clock) continue;
    out.push({ day: d, id: b.id, name: b.name, short: b.short, start, end, shownEnd: Math.min(end, clock), complete: end <= clock });
  }
  return out;
}
// per trading day: opening range 15 min / 1 hour and the previous trading day's high, low, close — from the 15M candles
function exchLevels(clock) {
  const cat = exchCat(), b15 = ((S.day && S.day.bars["15M"]) || []).filter((b) => b.ct <= clock);
  if (!cat || !b15.length) return [];
  const open = cat.buckets.find((b) => b.id.endsWith("_open")) || cat.buckets[0], close = cat.buckets[cat.buckets.length - 1];
  const by = {};
  for (const b of b15) (by[istDay(b.t)] = by[istDay(b.t)] || []).push(b);
  const days = Object.keys(by).sort(), out = [];
  const hl = (bs) => ({ h: Math.max(...bs.map((b) => +b.h)), l: Math.min(...bs.map((b) => +b.l)) });
  days.forEach((d, i) => {
    const o = istT(d, open.start), endDay = Math.min(istT(d, close.end), clock);
    const first = by[d].filter((b) => b.t >= o);
    if (first.length >= 1) out.push({ kind: "or", name: "OR 15m", from: first[0].ct, to: endDay, ...hl(first.slice(0, 1)) });
    if (first.length >= 4 && first[3].t < o + 3600) out.push({ kind: "or", name: "OR 1h", from: first[3].ct, to: endDay, ...hl(first.slice(0, 4)) });
    if (i > 0) {
      const p = by[days[i - 1]];
      out.push({ kind: "pd", name: "PD", from: o, to: endDay, ...hl(p), c: +p[p.length - 1].c });
    }
  });
  return out;
}
// a trade of several legs at 4H and more: a day is one to three candles, so its session bands and day names only cover them;
// the weeks are marked instead, at 1D the months (drawing 137)
function drawPeriods(ctx, tsc, paneW, paneH, sec) {
  ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip(); ctx.font = "10px Inter, Segoe UI, sans-serif"; ctx.setLineDash([]); ctx.lineWidth = 1;
  let was = null, last = -99;
  S.drawn.forEach((b, i) => {
    const d = new Date((b.t + 19800) * 1000), k = sec >= 86400 ? d.getUTCMonth() : Math.floor((d / 864e5 + 3) / 7);
    if (was !== null && k !== was) {
      const x = Math.round((tsc.logicalToCoordinate(i - 1) + tsc.logicalToCoordinate(i)) / 2) + 0.5;
      ctx.strokeStyle = PAL.a("ink", 0.35); ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, paneH); ctx.stroke();
      if (x >= 0 && x - last > 88) {
        ctx.fillStyle = PAL.a("ink", 0.7);
        ctx.fillText(sec >= 86400 ? d.toLocaleString("en-GB", { month: "long", timeZone: "UTC" }) : `Week of ${d.getUTCDate()} ${d.toLocaleString("en-GB", { month: "short", timeZone: "UTC" })}`, x + 4, paneH - 6);
        last = x;
      }
    }
    was = k;
  });
  ctx.restore();
}
// a phone says a level in words (owner 31 Dec 2026: "what is those line not clear")
const plainLevel = (n) => ({ PDH: "Yesterday high", PDL: "Yesterday low", PDC: "Yesterday close" }[n] || n.replace("OR 15m H", "Opening high").replace("OR 15m L", "Opening low").replace("OR 1h H", "First hour high").replace("OR 1h L", "First hour low"));
function drawExchSessions(bg, fg, clock, o) {
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = $("chart").clientHeight - tsc.height();
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const X = (t) => Sessions.timeToX(t, S.drawn, tfSec, (i) => tsc.logicalToCoordinate(i));
  if (typeof Legs !== "undefined" && Legs.acting()) return;  // a phone in a trade: session colours and day lines are the market's, they stay in Analysis
  if (typeof Legs !== "undefined" && Legs.long()) { drawPeriods(bg, tsc, paneW, paneH, tfSec); return; }
  const wins = exchWindows(clock);
  for (const ctx of [bg, fg]) { ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip(); }
  const span = (a0, b0) => { const a = X(a0), b = X(b0); return a === null || b === null || b < 0 || a > paneW ? null : [a, Math.max(b, a + 1)]; };
  for (const w of wins) {
    const sp = span(w.start, w.shownEnd); if (!sp) continue;
    if (o.bands) { bg.fillStyle = `rgba(${EXCH_RGB[w.id] || "148,163,184"},0.08)`; bg.fillRect(sp[0], 0, sp[1] - sp[0], paneH); }
  }
  const taken = [];  // label boxes already drawn: the level labels below keep clear of them (owner 7 Dec 2026: overlaps)
  if (o.bounds) {
    bg.font = "10px Inter, Segoe UI, sans-serif"; bg.fillStyle = PAL.a("ink", 0.7);
    for (const w of wins) for (const [t, edge] of [[w.start, "start"], ...(w.complete ? [[w.end, "end"]] : [])]) {
      const x = X(t); if (x === null || x < 0 || x > paneW) continue;
      const main = (edge === "start" && w.id.endsWith("_open")) || (edge === "end" && w === wins.filter((v) => v.day === w.day).slice(-1)[0]);
      bg.strokeStyle = main ? PAL.a("ink", 0.45) : `rgba(${EXCH_RGB[w.id] || "148,163,184"},0.45)`;
      bg.lineWidth = 1; bg.setLineDash(main ? [] : [4, 4]);
      bg.beginPath(); bg.moveTo(Math.round(x) + 0.5, 0); bg.lineTo(Math.round(x) + 0.5, paneH); bg.stroke();
      if (main && edge === "start") {  // one label per day, as gold's "Day 07/12 · 05:30"; the close is its line
        const t1 = `Day ${w.day.slice(8)}/${w.day.slice(5, 7)} · ${hm(t)}`;
        if (taken.length && x + 4 - taken[taken.length - 1].x < 88) continue;  // day names never write over each other (1H on a phone)
        bg.fillText(t1, x + 4, 18);
        taken.push({ x: x + 4, y: 18, w: bg.measureText(t1).width });
      }
    }
    bg.setLineDash([]);
  }
  if (o.labels) {
    const LH = 11; fg.font = "600 9px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
    for (const w of wins) {
      const sp = span(w.start, w.shownEnd); if (!sp) continue;
      const a = Math.max(sp[0], 0), b = Math.min(sp[1], paneW), y = paneH - LH - 2;
      fg.fillStyle = `rgba(${EXCH_RGB[w.id] || "148,163,184"},0.3)`; fg.fillRect(a, y, b - a, LH - 1);
      const txt = [`${w.short} ${hm(w.start)}–${hm(w.end)}${w.complete ? "" : " · running"}`, w.short].find((x) => fg.measureText(x).width + 6 <= b - a);
      if (txt) { fg.fillStyle = PAL.a("ink", 0.92); fg.fillText(txt, a + 3, y + LH / 2); }
    }
  }
  const storyOn = typeof Story !== "undefined" && Story.on();  // a story is one trade: its own marks, not the day's levels
  if ((o.or || o.pd) && !storyOn && !(typeof Legs !== "undefined" && Legs.acting())) {
    fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.textBaseline = "alphabetic"; fg.lineWidth = 1;
    const placed = taken.slice();  // labels never pile up (nor on the day labels): a label moves down until it overlaps none
    const tight = paneW < 420 || paneH < 230, edge = paneW < 420 ? 5 : 78;  // a phone or a low chart (wide: left of the price lines' own names): short names by the price axis, never on the candles
    const lanes = tight && typeof Legs !== "undefined" ? Legs.busy(paneH) : [], names = [];
    const today = exchLevels(clock).map((x) => istDay(x.from)).sort().pop();  // the clock's trading day only: a clean chart
    for (const L of exchLevels(clock).filter((x) => istDay(x.from) === today)) {
      if ((L.kind === "or" && !o.or) || (L.kind === "pd" && !o.pd)) continue;
      const a = X(L.from), e = X(L.to); if (a === null || e === null || e < 0 || a > paneW) continue;
      const rows = L.kind === "pd" ? [[L.h, "PDH"], [L.l, "PDL"], [L.c, "PDC"]] : [[L.h, `${L.name} H`], [L.l, `${L.name} L`]];
      fg.strokeStyle = L.kind === "pd" ? PAL.a("ink-2", 0.8) : L.name === "OR 15m" ? PAL.a("chart-teal", 0.9) : PAL.a("hold", 0.9);
      fg.setLineDash(L.kind === "pd" ? [6, 4] : L.name === "OR 15m" ? [] : [2, 3]);
      for (const [px, name] of rows) {
        const y = candles.priceToCoordinate(+px); if (y === null) continue;
        fg.beginPath(); fg.moveTo(Math.max(a, 0), y); fg.lineTo(Math.min(e, paneW), y); fg.stroke();
        if (tight) { names.push({ y, name: paneW < 420 ? plainLevel(name) : name.replace("OR 15m", "OR15").replace("OR 1h", "OR1h"), col: fg.strokeStyle, r: L.kind === "pd" ? 0 : L.name === "OR 15m" ? 1 : 2 }); continue; }
        const label = `${name} ${(+px).toFixed(DP)}`, w = fg.measureText(label).width + 4, lx = Math.min(Math.max(a + 4, 2), paneW - w - 6);
        let ly = y - 3;
        while (placed.some((r) => lx < r.x + r.w && lx + w > r.x && Math.abs(ly - r.y) < 12)) ly += 12;
        placed.push({ x: lx, y: ly, w });
        fg.fillStyle = PAL.a("s1", 0.75); fg.fillRect(lx - 2, ly - 10, w, 12);
        fg.fillStyle = fg.strokeStyle; fg.fillText(label, lx, ly);
      }
    }
    fg.textAlign = "right";
    for (const q of names.sort((a, b) => a.r - b.r)) {  // the more important name keeps its place; one that would touch it is left out (its line stays)
      if (q.y < 8 || q.y > paneH - 16 || lanes.some((v) => Math.abs(v - q.y) < 16) || names.some((k) => k.on && Math.abs(k.y - q.y) < 12)) continue;
      q.on = true;
      const w = fg.measureText(q.name).width;
      fg.fillStyle = PAL.a("s1", 0.85); fg.fillRect(paneW - w - edge - 3, q.y - 6, w + 6, 12); fg.fillStyle = q.col; fg.fillText(q.name, paneW - edge, q.y + 3.5);
    }
    fg.textAlign = "left"; fg.setLineDash([]);
  }
  drawNamedRanges(bg, fg, X, paneW, paneH, S.drawn[0].t - 86400, clock);
  bg.restore(); fg.restore();
}
function exchLegend(clock) {
  const h = exchHeadline(), cat = exchCat();
  const now = clock && exchWindows(clock).find((w) => w.start <= clock && clock < w.end);
  $("sessnow").textContent = S.mode === "live" && h.text ? h.text : clock ? `At ${fmt(clock).slice(5, 16)} IST · ${now ? now.name : "market closed"}` : "";
  if (!cat) { $("sesslegend").innerHTML = ""; return; }
  const rows = cat.buckets.map((b) => `<tr><td><span class="sw" style="background:rgb(${EXCH_RGB[b.id] || "148,163,184"})"></span>${esc(b.name)}</td><td>${esc(b.start)}–${esc(b.end)}</td></tr>`).join("");
  const lv = clock ? exchLevels(clock).filter((x) => istDay(x.from) === istDay(clock)) : [];
  const f = (v) => (+v).toFixed(DP);
  const lines = lv.map((x) => (x.kind === "pd" ? `Previous day: H ${f(x.h)} · L ${f(x.l)} · C ${f(x.c)}` : `${x.name}: H ${f(x.h)} · L ${f(x.l)}`)).join("<br>");
  $("sesslegend").innerHTML = `<table><tr><th>${esc(cat.name)} sessions (IST, Mon–Fri)</th><th>IST</th></tr>${rows}</table>` +
    `<div class="note">${lines || "Opening range and previous day: after the first 15 minutes of a session."}</div>`;
}

// ---- candle-close countdown (owner 7 Dec 2026: "15 mins box goes like 14 13 12 …") ---------------------------------
// The time left until the candle of each chosen timeframe closes, on the chart's own bucketing: an exchange market from
// its session open (NSE 09:15: 1H closes 10:15 … 15:15, the last at 15:30; 4H at 13:15 and 15:30), CoinDCX on UTC (1H at
// :30 IST). Live on the wall clock, Replay on the replay clock; hidden while an exchange is closed. Display only.
const CD_KEY = "sentinel.countdown";
const cdDefault = () => (S.exch ? ["15M", "1H", "1D"] : ["15M", "1H", "4H", "1D"]);
function cdTfs() {
  try { const v = JSON.parse(localStorage.getItem(`${CD_KEY}.${CMD.key}`) || "null"); if (Array.isArray(v)) return v; } catch { /* default */ }
  return cdDefault();
}
function cdSec(tf) { return tf === "1D" ? 86400 : (TFS.find(([n]) => n === tf) || [])[1] || tfSeconds(tf) || null; }
function candleClose(tf, now) {
  const sec = cdSec(tf);
  if (!sec || !now) return null;
  if (S.exch) {
    const cat = exchCat();
    if (!cat) return null;
    if (S.mode === "live" && S.live && S.live.open === false) return null;
    const d = istDay(now), wd = new Date(`${d}T12:00:00Z`).getUTCDay() || 7;
    if (!(cat.days || [1, 2, 3, 4, 5]).includes(wd)) return null;
    const ob = cat.buckets.find((b) => b.id.endsWith("_open")) || cat.buckets[0], cb = cat.buckets[cat.buckets.length - 1];
    const open = istT(d, ob.start), close = istT(d, cb.end);
    if (now < open || now >= close) return null;
    return sec >= 86400 ? close : Math.min(open + (Math.floor((now - open) / sec) + 1) * sec, close);
  }
  if (sec >= 86400) {  // the chart's 1D candle here is the CME trading day (doc 72): it closes at the CME daily close
    for (const t of [now, now + 43200, now + 86400]) { const c = typeof Sessions !== "undefined" && Sessions.cme ? Sessions.cme(t) : null; if (c && c.close > now) return c.close; }
    return (Math.floor(now / 86400) + 1) * 86400;
  }
  return (Math.floor(now / sec) + 1) * sec;
}
function cdFmt(s) {
  s = Math.max(0, Math.floor(s));
  if (s < 60) return `0:${String(s).padStart(2, "0")}`;
  const m = Math.floor(s / 60);
  return m < 60 ? `${m}m` : `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, "0")}m`;
}
// The next close shown in the chip: the first chosen timeframe above the one in view (in view 15M → 1H; 1H → 4H or the
// Day), else the Day; any chosen close inside its last minute takes over (seconds, amber). The rest: tap → popover.
function cdNext(parts) {
  const soon = parts.filter((p) => p.left < 60).sort((a, b) => a.left - b.left)[0];
  if (soon) return soon;
  const cur = cdSec(S.tf) || 0;
  return parts.filter((p) => cdSec(p.tf) > cur).sort((a, b) => cdSec(a.tf) - cdSec(b.tf))[0] || parts.find((p) => p.tf === "1D") || parts[parts.length - 1];
}
const cdName = (tf) => (tf === "1D" ? "Day" : tf);
// the chip's own short form (it keeps the clock's width): 1D 4h23 · 1H 57m · 15M 0:45
const cdShort = (s) => { s = Math.max(0, Math.floor(s)); return s < 60 ? `0:${String(s).padStart(2, "0")}` : s < 3600 ? `${Math.floor(s / 60)}m` : `${Math.floor(s / 3600)}h${String(Math.floor(s / 60) % 60).padStart(2, "0")}`; };
function cdParts(now) { return cdTfs().map((tf) => { const c = candleClose(tf, now); return c == null ? null : { tf, left: c - now, at: c }; }).filter(Boolean); }
function countdownTick() {
  if (!S.day) return;
  const now = S.mode === "live" ? Date.now() / 1000 : S.asOf;
  const parts = cdParts(now), nx = parts.length ? cdNext(parts) : null;
  const txt = nx ? `${nx.tf} ${cdShort(nx.left)}` : "";
  // phone: in the status chip, in place of the clock (the chip keeps its width); closed NSE: "opens 09:15"
  const chip = $("chipcd"), clk = $("chipclk");
  if (chip) {
    const shut = S.mode === "live" && S.exch && S.live && S.live.open === false;
    const h = shut ? exchHeadline().text.match(/opens (.+)$/) : null;
    const t = nx ? txt : h ? (h[1].match(/\d\d:\d\d$/) || [h[1]])[0] : "";  // closed: just the opening time (the strip says when)
    chip.hidden = !t;
    if (chip.textContent !== t) chip.textContent = t;
    chip.title = shut && h ? `${S.exchName} opens ${h[1]}` : "Next candle close · tap for every close";
    chip.classList.toggle("soon", !!nx && nx.left < 60);
    if (clk) clk.classList.toggle("cdon", !!t);
  }
  const pill = $("cdpill");
  const chipShown = !!($("livechip") && $("livechip").offsetParent);  // where the status chip shows, it carries it: never twice
  if (pill) { pill.hidden = !nx || chipShown; if (pill.textContent !== `⏱ ${txt}`) pill.textContent = `⏱ ${txt}`; pill.classList.toggle("soon", !!nx && nx.left < 60); }
  if (!$("cdpop").hidden) cdPopFill(now, parts);
  // the viewed timeframe: under the live price tag on the price axis
  const tag = $("cdtag"), c = candleClose(S.tf, now), y = S.lastPx != null ? candles.priceToCoordinate(+S.lastPx) : null;
  if (!tag) return;
  tag.hidden = c == null || y == null || S.tf === "1D";
  if (tag.hidden) return;
  tag.textContent = cdFmt(c - now);
  tag.classList.toggle("soon", c - now < 60);
  tag.style.top = `${Math.round(y)}px`;
  tag.style.width = `${chart.priceScale("right").width()}px`;
}
function cdPopFill(now, parts) {
  const z = Sessions.ZONES[CLK.zone] || Sessions.ZONES[0];
  $("cdpop").innerHTML = `<div class="cdh">Candle closes · ${S.mode === "live" ? "now" : "replay"} ${Sessions.hhmm(now, z.tz)} ${z.short}</div><table>` +
    (parts.length ? parts.map((p) => `<tr class="${p.tf === S.tf ? "on" : ""}${p.left < 60 ? " soon" : ""}"><td>${cdName(p.tf)}</td><td>${Sessions.hhmm(p.at, z.tz)}</td><td>${cdFmt(p.left)}</td></tr>`).join("")
      : `<tr><td>${esc(S.exch ? exchHeadline().text || "Market closed" : "—")}</td></tr>`) + `</table>`;
}
function cdPopToggle(anchor) {
  const pop = $("cdpop");
  if (!pop.hidden) { pop.hidden = true; return; }
  cdPopFill(S.mode === "live" ? Date.now() / 1000 : S.asOf, cdParts(S.mode === "live" ? Date.now() / 1000 : S.asOf));
  const r = anchor.getBoundingClientRect();
  pop.hidden = false;
  pop.style.top = `${Math.round(r.bottom + 6)}px`;
  pop.style.left = `${Math.max(8, Math.min(Math.round(r.left), innerWidth - pop.offsetWidth - 8))}px`;
}
function initCountdown() {
  const box = $("cdopts");
  if (box) {
    const on = cdTfs(), list = [...TFS.map(([n]) => n).filter((n) => n !== "1D"), "1D"];
    box.innerHTML = list.map((tf) => `<label><input type="checkbox" data-cdtf="${tf}"${on.includes(tf) ? " checked" : ""}> ${tf === "1D" ? "Day" : tf}</label>`).join("");
    box.querySelectorAll("[data-cdtf]").forEach((c) => (c.onchange = () => {
      const v = [...box.querySelectorAll("[data-cdtf]:checked")].map((x) => x.dataset.cdtf);
      try { localStorage.setItem(`${CD_KEY}.${CMD.key}`, JSON.stringify(v)); } catch { /* per-viewer convenience only */ }
      countdownTick();
    }));
  }
  $("cdpill").onclick = (e) => { e.stopPropagation(); cdPopToggle($("cdpill")); };
  document.addEventListener("click", (e) => { if (!$("cdpop").hidden && !e.target.closest("#cdpop, #cdpill, #chipcd")) $("cdpop").hidden = true; });
  try { S.rsiOn = keepGet(RSI_KEY) !== "off"; } catch { S.rsiOn = true; }
  $("rsi-on").checked = S.rsiOn;
  $("rsi-on").onchange = (e) => { S.rsiOn = e.target.checked; try { keepSet(RSI_KEY, S.rsiOn ? "on" : "off"); } catch { /* per device */ } layoutVolume(); render(); };
  if (S.exch) { loadPaper(); clearInterval(S.paperTimer); S.paperTimer = setInterval(loadPaper, 20000); }
  clearInterval(S.cdTimer);
  S.cdTimer = setInterval(countdownTick, 500);
  countdownTick();
}

// The "what session is it" chip and the legend; independent of the feed state shown in the header.
function sessionStatus(clock) {
  $("sessver").textContent = Sessions.VERSION;
  if (!S.sess.on || !clock) { $("sessnow").textContent = ""; $("sesslegend").innerHTML = ""; return; }
  if (S.exch) { exchLegend(clock); return; }
  const on = Sessions.activeAt(clock).filter((w) => S.sess.kz || w.kind !== "killzone");
  $("sessnow").innerHTML = `${S.mode === "live" ? "Now" : "At"} ${fmt(clock).slice(5, 16)} IST · ` + (on.length
    ? on.map((w) => `<b style="color:rgb(${SESS_RGB[w.id]})">${esc(w.short)}</b>`).join(" · ") : "no session window");
  const day = Sessions.analysisDay(clock), d0 = Sessions.analysisDayStart(day);
  const ws = Sessions.windowsBetween(d0, d0 + 86400).filter((w) => w.start >= d0 && w.start < d0 + 86400);
  const rows = [...ws, ...Sessions.overlaps(ws)].sort((a, b) => a.start - b.start).map((w) =>
    `<tr><td><span class="sw" style="background:rgb(${SESS_RGB[w.id]})"></span>${esc(w.name)}</td><td>${hm(w.start)}–${hm(w.end)}</td>` +
    `<td>${w.tz ? utcOff(w.start, w.tz) : ""}</td></tr>`).join("");
  const r = Sessions.asianRanges(S.day ? S.day.bars["15M"] || [] : [], d0, clock).find((x) => x.start >= d0);
  const asia = !r ? "Asian range: session not started at this time." : r.high === null ? `Asian range ${r.state}: no completed 15M candle yet.`
    : r.state === "forming" ? `Asian range forming (so far, ${r.n} × 15M): H ${(+r.high).toFixed(DP)} · L ${(+r.low).toFixed(DP)}. Final only at ${hm(r.end)} IST.`
    : `Asian range complete at ${hm(r.knowableAt)} IST (${r.n} × 15M): H ${(+r.high).toFixed(DP)} (${hm(r.highAt)}) · L ${(+r.low).toFixed(DP)} (${hm(r.lowAt)}); extended to the next Asian session.`;
  $("sesslegend").innerHTML = `<table><tr><th>Analysis day ${day} (05:30 IST →)</th><th>IST</th><th>Zone</th></tr>${rows ||
    '<tr><td colspan="3">No session windows (weekend).</td></tr>'}</table><div class="note">${asia}</div>`;
}

// ---- "Clear all" (owner 24 Dec 2026: "under gear icon I also want clear all, it will give me clear chart"): one tap takes
// every drawing off this market's chart. Candles, the price scale, the trader's own drawings, an open position with its
// orders, SL and TP, and a strategy's running trade (entry, stop, target) stay. Something ticked or picked afterwards is drawn as usual. Kept until Undo.
function clearChart() {
  const st = S.style, off = (xs) => xs.map((c) => ({ ...c, on: false }));
  const lv = st && st.lv ? Object.fromEntries(Object.entries(st.lv).map(([k, v]) => [k, v === true ? false : v])) : null;
  S.clear = {
    ...(st ? { [STYLE_KEY]: JSON.stringify({ ...st, inds: off(st.inds), fema: off(st.fema), tl: st.tl && { ...st.tl, on: false }, lv }) } : {}),
    [sessKey()]: JSON.stringify({ ...S.sess, on: false }), [Z01_KEY]: JSON.stringify({ ...S.z01, on: false }),
    [VOL_KEY]: "off", [RSI_KEY]: "off", [TMODE_KEY]: "off",
  };
  try { localStorage.setItem(clearKey(), JSON.stringify(S.clear)); } catch { /* per-viewer convenience only */ }
  S.sel = S.zSel = S.ezSel = S.jn.sel = S.pick = S.al.mark = S.al.sig = null; S.e5p.sel = S.ebp.sel = null;
  applyKept();
}

function undoClear() {
  const type = S.style && S.style.type;
  S.clear = null;
  try { localStorage.removeItem(clearKey()); } catch { /* per-viewer convenience only */ }
  if (S.style) { S.style = { ...loadStyle(), type }; saveStyle(); }
  applyKept();
}

function readKept() {
  if (S.style) S.style = loadStyle();
  S.vol = keepGet(VOL_KEY) !== "off"; S.rsiOn = keepGet(RSI_KEY) !== "off";
  const t = keepGet(TMODE_KEY); S.tmode = TMODES.includes(t) ? t : "today";
  S.sess = loadSess();
  try { S.z01 = { ...Z01_DEFAULT, ...JSON.parse(keepGet(Z01_KEY) || "{}") }; } catch { S.z01 = { ...Z01_DEFAULT }; }
}

// The switches read again and every control of the menu shown as it now is.
function applyKept() {
  readKept();
  initTradeMarks(); initSessBoxes();
  $("rsi-on").checked = S.rsiOn; $("z01-on").checked = S.z01.on;
  if (S.style) indMenu();
  syncClear(); layoutVolume(); render(); renderAlerts(); scheduleSessions();
}

function syncClear() {
  const b = $("clearbtn");
  b.textContent = S.clear ? "↩ Undo clear" : "✕ Clear all";
  b.title = S.clear ? "Bring back everything that was on this chart" : "Take every line, box and marker off this chart";
  $("clearnote").textContent = S.clear ? "The chart is clear. Tick anything below to add just that, or undo to bring everything back."
    : "Leaves only the candles, your own drawings and an open trade.";
}

function initClear() {
  try { S.clear = JSON.parse(localStorage.getItem(clearKey())); } catch { S.clear = null; }
  if (S.clear) { readKept(); initTradeMarks(); }
  $("clearbtn").onclick = () => (S.clear ? undoClear() : clearChart());
  syncClear();
}

function initSessBoxes() {
  const save = () => { try { keepSet(sessKey(), JSON.stringify(S.sess)); } catch { /* per-viewer convenience only */ } };
  $("sess-on").checked = S.sess.on;
  document.querySelectorAll("[data-sess]").forEach((c) => (c.checked = !!S.sess[c.dataset.sess]));
  $("sess-on").onchange = (e) => { S.sess.on = e.target.checked; save(); layoutVolume(); drawSessions(); };
  document.querySelectorAll("[data-sess]").forEach((c) => (c.onchange = () => { S.sess[c.dataset.sess] = c.checked; save(); layoutVolume(); drawSessions(); }));
  namedOpts(save);
}

function initSessions() {
  // an exchange market (NSE) has its own settings, kept per market (owner 7 Dec 2026: "in NIFTY session settings not working")
  S.sess = loadSess();
  document.querySelectorAll("#sesssec .fxonly").forEach((x) => (x.hidden = !!S.exch));
  document.querySelectorAll("#sesssec .exonly").forEach((x) => (x.hidden = !S.exch));
  initSessBoxes();
  hoursBoxes();
  $("hours-wk").onchange = (e) => setHours(e.target.checked ? "weekend" : "market");
  $("hours-all").onchange = (e) => setHours(e.target.checked ? "all" : $("hours-wk").checked ? "weekend" : "market");
  $("vol-on").onchange = (e) => {
    S.vol = e.target.checked;
    try { keepSet(VOL_KEY, S.vol ? "on" : "off"); } catch { /* per-viewer convenience only */ }
    layoutVolume(); scheduleSessions();
  };
  layoutVolume();
  $("cfgbtn").onclick = (e) => { e.stopPropagation(); $("cfgpop").classList.toggle("open"); };
  $("cfgpop").onclick = (e) => e.stopPropagation();
  document.addEventListener("click", () => $("cfgpop").classList.remove("open"));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") $("cfgpop").classList.remove("open"); });
  setInterval(() => { if (S.mode === "live") drawSessions(); }, 30000);  // wall-clock session changes with a quiet feed
}

const esc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const isZone = (f) => f.kind === "fvg" || f.kind === "ob";
const factName = (f) => isZone(f) ? `${f.tf} ${f.kind === "fvg" ? "fair value gap" : "order block"} (POI)`
  : f.kind === "liq.pdh" ? "Previous-day high" : f.kind === "liq.pdl" ? "Previous-day low"
  : `${f.tf} ${f.kind === "liq.pool" ? "equal highs/lows pool" : "swing level"}`;
const link = (id) => S.day.facts.some((f) => f.id === id && ts(f.confirmed_at) <= S.asOf)
  ? `<a href="#" data-id="${esc(id)}">${esc(id)}</a>` : `${esc(id)} <small>(not shown at this replay time)</small>`;

// Fact inspector: only what is known at the replay time — nothing about a fact before it is confirmed, and only
// the events that have already happened.
function detail(f, st) {
  if (!S.sel) return '<div class="note">Click a fact in the table to inspect it.</div>';
  if (!f || st === "pending") return '<div class="note">The selected fact is not confirmed at this replay time.</div>';
  const seen = f.events.filter((e) => ts(e.at) <= S.asOf);
  const attrs = Object.entries(f.attributes).map(([k, v]) => `<tr><th>${esc(k)}</th><td>${esc(v)}</td></tr>`).join("");
  const evs = seen.length ? `<table><tr><th>Event</th><th>Time</th><th>Details</th><th>Candle</th></tr>${seen.map((e, i) =>
    `<tr><td>${esc(e.kind)}</td><td>${fmt(ts(e.at)).slice(5, 16)}</td><td>${Object.entries(e.attributes).map(([k, v]) =>
      `${esc(k)} ${k === "pool" || k === "superseded_by" ? link(v) : esc(v)}`).join("<br>")}</td><td>${eventCell(f, e, i)}</td></tr>`).join("")}</table>`
    : '<div class="note">No events yet at this replay time.</div>';
  const members = f.derived_from.length ? `<tr><th>member facts</th><td>${f.derived_from.map(link).join("<br>")}</td></tr>` : "";
  return `<table>
    <tr><th>Fact</th><td>${factName(f)}</td></tr>
    <tr><th>Type</th><td>${esc(f.kind)}</td></tr>
    <tr><th>Timeframe</th><td>${esc(f.tf)}</td></tr>
    <tr><th>Side</th><td>${{ buy_side: "buy-side (liquidity above)", sell_side: "sell-side (liquidity below)", bull: "bullish zone",
      bear: "bearish zone" }[f.side] || esc(f.side)}</td></tr>
    <tr><th>${isZone(f) ? "Midpoint" : "Price"}</th><td>${(+f.price).toFixed(DP)}</td></tr>
    <tr><th>Formed</th><td>${fmt(ts(f.formed_at))}</td></tr>
    <tr><th>Confirmed</th><td>${fmt(ts(f.confirmed_at))}</td></tr>
    <tr><th>State now</th><td>${esc(st)}</td></tr>
    <tr><th>Fact id</th><td>${esc(f.id)}</td></tr>${members}${attrs}</table>
    <h2 style="margin-top:10px">Source candle</h2>${sourceDetail(f)}
    <h2 style="margin-top:10px">Later events up to the replay time</h2>${evs}`;
}

// ---- Source-candle navigation (nearby.js): the candle opening at formed_at and the one closing at confirmed_at, by
// exact time only. A candle missing from the loaded data is reported, never replaced by another one. ----------------
const ohlc = (b) => `O ${(+b.o).toFixed(DP)} · H ${(+b.h).toFixed(DP)} · L ${(+b.l).toFixed(DP)} · C ${(+b.c).toFixed(DP)}`;
const barSpan = (b) => `${fmt(b.t).slice(5, 16)} → ${fmt(b.ct).slice(11, 16)}`;
const missingText = (m) => `not loaded — ${esc(m.reason)}${m.loadedFrom !== null && m.loadedFrom !== undefined && /before/.test(m.reason)
  ? ` (loaded ${esc(m.tf)} history starts ${fmt(m.loadedFrom).slice(5, 16)})` : ""}`;

function candleCell(r, label) {
  if (r.status === "missing") return `<span class="bad">${esc(r.tf)} candle ${label} ${fmt(r.at).slice(5, 16)}: ${missingText(r)}</span>`;
  return `${esc(r.tf)} ${barSpan(r.bar)}<br><small>${ohlc(r.bar)}</small>`;
}

function sourceDetail(f) {
  if (!NB) return '<div class="note">Unavailable: restart the viewer to serve nearby.js.</div>';
  const r = Nearby.sources(f, S.day, S.asOf, S.day.facts);
  if (r.status !== "ok") return '<div class="note">Not confirmed at this replay time.</div>';
  const chk = r.source.check ? ` <small class="${r.source.check.ok ? "ok" : "bad"}">${r.source.check.ok ? "✓" : "✗"} ${esc(r.source.check.what)}</small>` : "";
  const rows = [`<tr><th>Source</th><td>${r.source.status === "exact" ? `<b>exact</b> · opens at formed_at${chk}<br>` : ""}${candleCell(r.source, "opening")}</td></tr>`,
    `<tr><th>Confirmed by</th><td>${r.confirm.status === "exact" ? "<b>exact</b> · closes at confirmed_at<br>" : ""}${candleCell(r.confirm, "closing")}</td></tr>`];
  if (r.containing) rows.push(`<tr><th>Contains it</th><td>${r.containing.status === "containing"
    ? `<b>1H candle containing the 1M source minute</b> (verified: opens ≤ ${fmt(r.containing.minute).slice(11, 16)} < closes) — not the source itself<br>${candleCell(r.containing)}`
    : `<span class="bad">${esc(r.containing.reason)}</span>`}</td></tr>`);
  if (r.first) rows.push(`<tr><th>First candle</th><td>${r.first.status === "inferred"
    ? `<b>inferred</b> (not recorded: the loaded candle before the source)${r.first.contiguous ? "" : " · the three candles span a market closure"} · gap edges ${r.first.edgesMatch ? "match" : "do not match"} the zone<br>${candleCell(r.first)}`
    : `<span class="bad">inferred, ${esc(r.first.reason)}</span>`}</td></tr>`);
  if (r.members) rows.push(`<tr><th>${f.kind === "liq.pool" ? "Member pivots" : "Derived from"}</th><td>${r.members.map((m) =>
    m.fact ? `${link(m.id)} · ${m.source.status === "exact" ? `${esc(m.source.tf)} ${barSpan(m.source.bar)}` : missingText(m.source)}`
      : `${esc(m.id)} <small>(${esc(m.reason)})</small>`).join("<br>")}</td></tr>`);
  if (f.kind === "liq.pool") rows.push('<tr><th>Note</th><td><small>A pool\'s formed_at is its earliest member\'s pivot, not the member at the pool price.</small></td></tr>');
  const sh = r.shared;
  if (sh.formed.length) rows.push(`<tr><th>Same source</th><td>${sh.formed.map(link).join("<br>")}</td></tr>`);
  if (sh.confirmed.length) rows.push(`<tr><th>Same confirm</th><td>${sh.confirmed.map(link).join("<br>")}</td></tr>`);
  const tg = Nearby.locateTarget(r);
  return `<table>${rows.join("")}</table>` + (tg ? `<button data-loc="${esc(f.id)}">Locate on ${esc(tg.tf)} chart</button>`
    : '<div class="note">Nothing to highlight: the source candle is not in the loaded data.</div>');
}

function eventCell(f, e, i) {
  if (!NB) return "";
  const c = Nearby.eventCandle(f, e, S.day, S.asOf);
  if (!c || c.status === "none") return `<small>${c ? esc(c.reason) : ""}</small>`;
  if (c.status === "missing" || c.status === "inferred-missing") return `<small class="bad">${c.status === "missing" ? "exact" : "inferred"}: ${esc(c.reason)}</small>`;
  return `<a href="#" data-ev="${i}" title="${esc(c.basis)}">${c.status === "exact" ? "exact" : "inferred"} · ${esc(c.tf)} ${fmt(c.bar.t).slice(11, 16)}</a>`;
}

// The highlight is drawn only while its fact (and event) is known at the replay time and its candle has closed.
function locTarget() {
  const l = S.loc;
  if (!l || !S.day) return null;
  const f = S.day.facts.find((x) => x.id === l.id);
  if (!f || ts(f.confirmed_at) > S.asOf || (l.evAt !== undefined && l.evAt > S.asOf)) return null;
  return l;
}

function showLocated(tg) {
  if (tg.tf !== S.tf) selectTf(tg.tf); else render();
  const i = S.drawn.findIndex((d) => d.t === tg.t);
  if (i >= 0) chart.timeScale().setVisibleLogicalRange({ from: i - 20, to: Math.max(i + 20, S.drawn.length + 2) });
}

function locate(id) {
  const f = S.day.facts.find((x) => x.id === id);
  if (!f) return;
  S.sel = id;
  if (!NB) return render();
  const r = Nearby.sources(f, S.day, S.asOf, S.day.facts);
  const tg = Nearby.locateTarget(r);
  S.loc = tg ? { id, ...tg } : null;
  $("pickmsg").textContent = tg ? (tg.kind === "containing" ? "1M source minute not loaded; highlighted the verified 1H candle containing it." : "")
    : r.status === "ok" ? `Source candle not highlighted: ${r.source.reason}.` : "";
  if (tg) showLocated(tg); else render();
}

function locateEvent(i) {
  const f = S.day.facts.find((x) => x.id === S.sel);
  const e = f && f.events.filter((x) => ts(x.at) <= S.asOf)[i];
  const c = e && Nearby.eventCandle(f, e, S.day, S.asOf);
  if (!c || !c.bar) return;
  S.loc = { id: f.id, tf: c.tf, t: c.bar.t, kind: c.status === "exact" ? "event" : "inferred", evAt: ts(e.at) };
  $("pickmsg").textContent = c.status === "exact" ? `${e.kind}: exact 1M candle from the recorded minute.`
    : `${e.kind}: inferred candle — ${c.basis}; not a recorded identity.`;
  showLocated(S.loc);
}

function factClick(e) {
  const ev = e.target.closest("[data-ev]"), lc = e.target.closest("[data-loc]"), a = e.target.closest("[data-id]");
  if (ev) { e.preventDefault(); return locateEvent(+ev.dataset.ev); }
  if (lc) return locate(lc.dataset.loc);
  if (!a) return;
  e.preventDefault();
  locate(a.dataset.id);
}

const NEAR_KEY = "sentinel.nearbyFilters";
S.nf = !NB ? null : (() => { try { const x = JSON.parse(localStorage.getItem(NEAR_KEY) || "{}"); return { ...Nearby.DEFAULT_FILTERS, ...x,
  groups: { ...Nearby.DEFAULT_FILTERS.groups, ...(x.groups || {}) } }; } catch { return { ...Nearby.DEFAULT_FILTERS }; } })();

function initNearby() {
  if (!NB) return;
  const save = () => { try { localStorage.setItem(NEAR_KEY, JSON.stringify(S.nf)); } catch { /* per-viewer convenience only */ } };
  for (const k of ["side", "tf", "state"]) { const el = $("nf-" + k); el.value = S.nf[k]; el.onchange = () => { S.nf[k] = el.value; save(); render(); }; }
  document.querySelectorAll("[data-nfg]").forEach((c) => {
    c.checked = S.nf.groups[c.dataset.nfg] !== false;
    c.onchange = () => { S.nf.groups = { ...S.nf.groups, [c.dataset.nfg]: c.checked }; save(); render(); };
  });
}

// Replaying today (a live-source day): the clock stops at the latest minute recorded, never in the empty future
// (owner 20 Nov: at 13:38 the natgas replay ran on to 18:18 with the markings moving and no candles).
// Play on an exchange market (NSE, owner 6 Dec 2026 "replay not smooth"): its replay day is 24 hours but the market trades
// 6¼ of them, so the clock skips the closed hours to the next session minute and stops after the session's last candle —
// every step moves a candle. `t` itself when it is inside the session, null when no minute is left. CoinDCX markets
// (24 h, S.exch false) play exactly as before.
function sessionNext(t) {
  if (!S.exch) return t;
  const m = (S.day && S.day.bars["1M"]) || [];
  if (m.some((b) => b.t < t && t <= b.ct)) return t;
  const nx = m.find((b) => b.t >= t);
  return nx ? nx.ct : null;
}

// a positional trade spans days (owner 6 Dec 2026): on an exchange market Play goes on into the next trading day by itself
// (the next day with candles, up to a week ahead) and keeps playing; it stops where the replay data ends
let playHop = false;
// the chart keeps the replay clock's candle in view (a story playing over days, owner 7 Dec 2026)
function followClock() { try { chart.timeScale().scrollToRealTime(); } catch { /* fine */ } }

async function playNextDay(story = false) {
  if ((!S.exch && !story) || playHop) return;
  playHop = true;
  try {
    let d = S.day.date;
    for (let i = 0; i < 7; i++) {
      d = Replay.shiftDay(d, 1);
      if (Replay.sourceFor(d, S.meta.live.gated_last_day, S.meta.live.enabled) === "none") break;
      const start = Date.parse(d + "T00:00:00Z") / 1000;
      let ok = await loadDay(d, start, true);
      // a busy server (market hours) can fail one day's load: try again before moving on, never stop Play on it
      for (let k = 0; !ok && S.loadErr && k < 3; k++) { await new Promise((r) => setTimeout(r, 2000)); ok = await loadDay(d, start, true); }
      if (!ok) continue;
      const first = sessionNext(start);
      if (first === null) continue;
      setAsOfSec(first);
      followClock();
      if (!S.timer) $("play").click();
      return;
    }
    $("pickmsg").textContent = "The replay data ends here.";
  } finally { playHop = false; }
}

function replayEnd() {
  const m = (S.day && S.day.bars["1M"]) || [], last = m.length ? m[m.length - 1].ct : null;
  return S.day.source === "live" && last ? Math.min(S.day.end, last) : S.day.end;
}
function setAsOf(v) {
  const max = Math.ceil((replayEnd() - S.day.start) / 180);
  const i = Math.max(0, Math.min(max, v));
  $("slider").value = i;
  S.asOf = Math.min(replayEnd(), S.day.start + i * 180);
  render();
}

// Replay clock at an exact instant (a candle close), not only on the 3M slider grid.
function setAsOfSec(t) {
  S.asOf = Math.max(S.day.start, Math.min(replayEnd(), t));
  $("slider").value = Math.floor((S.asOf - S.day.start) / 180);
  render();
}

// `at`: start the replay clock there instead of at the end of the day. Gated days come from the loaded snapshot
// (/api/day, unchanged); days after the gated dataset come from the live source (/api/live/day).
// wanted (optional): asked once the day has arrived; false = the trader moved on meanwhile (● Live in a story still
// loading its Replay day, owner 10 Dec 2026), so the day is dropped and the current view kept
async function loadDay(d, at = null, needSession = false, wanted = null) {
  const src = Replay.sourceFor(d, S.meta.live.gated_last_day, S.meta.live.enabled);
  let day;
  try { day = await (await fetch(src === "live" ? `/api/live/day?date=${d}` : `/api/day?date=${d}`)).json(); }
  catch (e) { day = { error: "The viewer server did not answer; is it still running?" }; }
  if (wanted && !wanted()) return false;
  S.loadErr = !!day.error;
  if (day.error) { $("pickmsg").textContent = `Could not open ${d}: ${day.error}`; return false; }  // current view kept
  // Play going on into the next day (owner 7 Dec 2026): a day without a session (weekend, holiday) is skipped unseen,
  // never shown for a moment with the clock days ahead of the last candle
  if (needSession) {
    const open = ((day.bars || {})["1M"] || []).find((b) => b.t >= Date.parse(d + "T00:00:00Z") / 1000);
    if (!open) return false;
    at = open.ct || open.t + 60;  // straight to the session's first minute: the clock never shows the night before it
  }
  stopLive();
  S.day = deriveAll(day);
  autoPrice();
  $("livenote").classList.toggle("show", S.day.source === "live");
  if (day.candles_only) $("pickmsg").textContent = day.candles_only;  // NSE days before the chart's history: candles only
  S.cal = d.slice(0, 7);
  calendar();
  $("slider").max = Math.ceil((replayEnd() - S.day.start) / 180);
  navDay(d);
  $("notes").value = ""; $("verdict").value = ""; document.querySelectorAll("[data-f]").forEach((c) => (c.checked = false));
  $("saved").textContent = "";
  S.sel = null; S.loc = null; S.zSel = null; S.ezSel = null;
  loadEntryZones(d);
  if (at === null) setAsOf(+$("slider").max); else setAsOfSec(at);
  recentView();  // the default candle size (owner 19 Nov): big candles ending at the replay time, never the whole day squeezed
  return true;
}

// ---- Live mode: the latest completed candles + the forming one, polled from /api/live/view -------------------------
function stopLive() {
  if (S.liveTimer) { clearInterval(S.liveTimer); S.liveTimer = null; }
  tickStop();
  S.mode = "replay";
  document.body.classList.remove("live");
  $("modeReplay").classList.add("on"); $("modeLive").classList.remove("on"); document.body.classList.remove("is-live");
}

// Live polls carry patches (livedelta.js, ld-0.1): the full view once, then only what changed; a full view again every
// LIVE_FULL_MS as a self-check, and whenever the server no longer knows the view the page holds.
const LIVE_FULL_MS = 10 * 60 * 1000;
const LD = typeof LiveDelta !== "undefined";
// Chart candle mode (live/source.py HOURS): market hours (default, OANDA style: no weekend, daily break or holiday) or
// market hours plus CoinDCX's Saturday / Sunday candles (the daily break and holidays stay out), or every CoinDCX candle
// (all: holidays and the daily break too). Display only — facts, labels and alerts always use market-hours candles. Per viewer.
const HOURS_KEY = "sentinel.hours";
S.hours = (() => { try { const h = localStorage.getItem(HOURS_KEY); return ["weekend", "all"].includes(h) ? h : "market"; } catch { return "market"; } })();
S.older = {}; S.olderMore = {}; S.olderBusy = false;

// ⚙ Chart: "Include Sat & Sun" and "Include holidays" (all CoinDCX candles, which holds the weekend too)
function hoursBoxes() {
  const wk = $("hours-wk"), all = $("hours-all");
  if (!wk || !all) return;
  all.checked = S.hours === "all";
  wk.checked = S.hours !== "market";
  wk.disabled = S.hours === "all";
}

function resetLiveData() { S.liveRaw = null; S.liveTok = null; S.liveFullAt = 0; S.older = {}; S.olderMore = {}; }

// The Live day the page draws: the server's view with the scroll-back candles in front, copied (the page's own code
// may add to S.day; the held view must stay exactly the server's for the next patch).
function liveDay() {
  const raw = S.liveRaw;
  return deriveAll(structuredClone({ ...raw, bars: LD ? LiveDelta.withOlder(raw.bars, S.older) : raw.bars }));
}

async function liveTick() {
  if (S.liveBusy) return;  // never overlap polls (a facts rebuild can slow a response)
  S.liveBusy = true;
  const full = !LD || !S.liveTok || Date.now() - (S.liveFullAt || 0) > LIVE_FULL_MS;
  const hours = S.hours;
  let v;
  try {
    const q = LD ? `?hours=${hours}&have=${full ? "" : S.liveTok}` : "";
    v = await (await fetch("/api/live/view" + q, { signal: AbortSignal.timeout(LIVE_TIMEOUT_MS) })).json();
  } catch (e) { v = { error: "the viewer server did not answer" }; }
  finally { S.liveBusy = false; }
  if (S.mode !== "live" || hours !== S.hours) return;
  if (v.error) {
    $("pickmsg").textContent = "Live view unavailable: " + v.error + ". Retrying every 5 s; replay still works.";
    showStatus({ state: "DISCONNECTED", error: v.error });
    S.feedState = "DISCONNECTED"; render();
    return;
  }
  let raw = v;
  if (LD) {
    raw = LiveDelta.next(S.liveRaw, S.liveTok, v);
    if (!raw) { S.liveTok = null; setTimeout(liveTick, 0); return; }  // the server lost our base: take the full view
    if (!v.patch) S.liveFullAt = Date.now();
    // candles that slid out of the view's window stay on the chart as scroll-back candles (no gap when scrolled back)
    if (S.liveRaw && S.liveRaw.hours === raw.hours) {
      for (const [tf, rows] of Object.entries(S.liveRaw.bars || {})) {
        const own = (raw.bars || {})[tf] || [], first = own.length ? own[0].t : Infinity;
        const gone = rows.filter((b) => b.t < first);
        if (gone.length) S.older[tf] = mergeOlder(S.older[tf], gone);
      }
    }
    S.liveTok = v.token;
  }
  S.liveRaw = raw;
  $("pickmsg").textContent = "";
  S.live = Replay.liveSession(raw);
  S.day = LD ? liveDay() : deriveAll(raw); S.asOf = raw.asof; S.feedState = S.live.state;
  render();
  if (!S.liveFit) { recentView(); S.liveFit = true; S.liveFitAt = Date.now(); }
  if (S.al.mark && S.al.mark.pending) alertFocus();  // "show" from a notification: the live data has arrived
  if (S.storyPending && typeof Story !== "undefined") { const id = S.storyPending; S.storyPending = null; Story.open(id); }
  showStatus(raw.status);
}

// held scroll-back candles plus candles that just left the view's window (all oldest first; by open time, no repeats)
function mergeOlder(held, gone) {
  const m = new Map();
  for (const b of held || []) m.set(b.t, b);
  for (const b of gone) m.set(b.t, b);
  return [...m.values()].sort((a, b) => a.t - b.t);
}

// Scroll-back (Live): near the left edge, the next older candles of the shown timeframe's source come from the server
// (/api/live/older) and go in front; the view stays on the same candles. Display only: no facts or labels with them.
const OLDER_EDGE = 20, OLDER_N = 500;
async function loadOlder() {
  if (!LD || S.mode !== "live" || S.olderBusy || !S.liveRaw || !S.drawn || !S.drawn.length) return;
  const r = chart.timeScale().getVisibleLogicalRange();
  if (!r || r.from > OLDER_EDGE || !S.liveFit || Date.now() - (S.liveFitAt || 0) < 1500) return;  // not before the first fit
  const sec = (TFS.find(([n]) => n === S.tf) || [])[1];
  if (!sec) return;
  const src = sourceTf(sec);
  if (S.olderMore[src] === false) return;
  const own = (S.day.bars[src] || []);
  if (!own.length) return;
  const hours = S.hours, before = own[0].t;
  S.olderBusy = true;
  let d;
  try { d = await (await fetch(`/api/live/older?tf=${src}&before=${before}&n=${OLDER_N}&hours=${hours}`, { signal: AbortSignal.timeout(LIVE_TIMEOUT_MS) })).json(); }
  catch { d = { error: "the viewer server did not answer" }; }
  finally { S.olderBusy = false; }
  if (S.mode !== "live" || hours !== S.hours || d.error || !Array.isArray(d.bars)) return;
  S.olderMore[src] = !!d.more && d.bars.length > 0;
  if (!d.bars.length) return;
  const firstT = S.drawn[0].t, range = chart.timeScale().getVisibleLogicalRange();
  S.older[src] = mergeOlder(S.older[src], d.bars);
  S.day = liveDay();
  render();
  const k = S.drawn.findIndex((b) => b.t === firstT);
  if (k > 0 && range) chart.timeScale().setVisibleLogicalRange({ from: range.from + k, to: range.to + k });
}
let olderRaf = 0;
chart.timeScale().subscribeVisibleLogicalRangeChange(() => {
  if (!olderRaf && S.mode === "live") olderRaf = requestAnimationFrame(() => { olderRaf = 0; loadOlder(); });
});

function setHours(h) {
  S.hours = ["weekend", "all"].includes(h) ? h : "market";
  try { localStorage.setItem(HOURS_KEY, S.hours); } catch { /* per-viewer convenience only */ }
  hoursBoxes();
  femaCache.clear();
  resetLiveData();
  if (S.mode === "live") { S.liveFit = false; liveTick(); } else render();
}

// Back on the page (phone unlocked, app switched, network back): show the newest data now, not at the next timer.
const liveNow = () => { if (S.mode === "live" && !document.hidden) liveTick(); };
document.addEventListener("visibilitychange", liveNow);
window.addEventListener("online", liveNow);

// Market-session pill, separate from the feed pill: a fresh feed while the spot session is closed shows the last
// completed session bar and the newest CoinDCX price as an off-session observation (it is in no completed bar).
function sessionPill() {
  const el = $("session"), ls = S.live;
  el.hidden = S.mode !== "live" || !ls;
  if (el.hidden) return;
  el.classList.toggle("closed", !ls.open);
  if (ls.open) { el.innerHTML = '<span class="lbl">Spot session </span>open'; el.title = "Completed candles and labels are current session bars"; return; }
  const last = ls.lastSessionClose ? fmt(ls.lastSessionClose).slice(5) : "—";
  const px = ls.price !== null && ls.price !== undefined ? (+ls.price).toFixed(DP) : "—";
  el.innerHTML = `Session closed<span class="lbl"> (${esc((ls.window || "closed").replaceAll("_", " "))}) · last bar ${last} · ` +
    `off-session ${px}${ls.priceAt ? ` @ ${fmt(ls.priceAt).slice(11, 16)}` : ""}${ls.provisional ? " (prov.)" : ""}</span>`;
  el.title = `Spot session closed (${ls.window || "closed"}). Last completed session bar ${last}. Newest CoinDCX price ` +
    `${px}${ls.priceAt ? ` at ${fmt(ls.priceAt)}` : ""}${ls.provisional ? " (forming minute, provisional)" : ""}. ` +
    "Completed candles, facts and regime/structure labels stop at the last session bar; off-session minutes update only " +
    "the faded forming candle right of the dashed session-break line.";
}

// Live, spot session closed: a dashed line between the last completed session candle and the off-session observation.
function drawSessionBreak(fg, H) {
  const ls = S.live;
  if (S.mode !== "live" || !ls || ls.open || !S.drawn) return;
  const i = Replay.breakIndex(S.drawn, ls.lastSessionClose);
  if (i < 1) return;
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = H - tsc.height();
  const a = tsc.logicalToCoordinate(i - 1), b = tsc.logicalToCoordinate(i);
  if (a === null || b === null) return;
  const x = Math.round((a + b) / 2) + 0.5;
  if (x < 0 || x > paneW) return;
  fg.save();
  fg.strokeStyle = PAL.a("hold", 0.9); fg.lineWidth = 1.5; fg.setLineDash([6, 4]);
  fg.beginPath(); fg.moveTo(x, 0); fg.lineTo(x, paneH); fg.stroke(); fg.setLineDash([]);
  fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.fillStyle = PAL.a("hold", 0.95); fg.textBaseline = "top";
  fg.textAlign = "right"; fg.fillText(`session closed ${fmt(ls.lastSessionClose).slice(5, 16)}`, x - 4, 22);
  fg.textAlign = "left"; fg.fillText("off-session →", x + 4, 22);
  fg.restore();
}

function enterLive() {
  if (!S.meta.live.enabled) { $("pickmsg").textContent = "Live view is off: " + S.meta.live.reason; return; }
  if (S.timer) $("play").click();
  stopLive();
  S.mode = "live"; S.liveFit = false; S.sel = null; S.loc = null;
  resetLiveData();
  document.body.classList.add("live");
  $("modeLive").classList.add("on"); $("modeReplay").classList.remove("on"); document.body.classList.add("is-live"); if (S.exch && typeof loadPaper === "function") setTimeout(loadPaper, 0);  // the paper trade follows Live at once
  navDay(null);
  $("pickmsg").textContent = "";
  S.cal = new Date().toISOString().slice(0, 7); calendar();
  liveTick();
  S.liveTimer = setInterval(liveTick, 5000);
  tickStart();
}

// ---- Live price: CoinDCX's public trades, relayed by this viewer (live/ticks.py; CoinDCX refuses the stream from a web
// page). Moves the forming candle, the price line and the P&L; see livetick.js for what it may not touch.
const TICK_POLL_MS = 500, TICK_PAINT_MS = 250, TICK_INFO_MS = 1000, TICK_TIMEOUT_MS = 5000;

function tickFresh() { return !!S.tick.st && S.mode === "live" && LiveTick.fresh(S.tick.st, S.tick.connected, Date.now()); }

// The polled feed always runs underneath. Tapping the pill / ⚡ goes back to it alone, as it was before the live price
// (grey forming candle included), and back again. The choice lasts only while this page is open: every chart opens
// with the live price on (owner 11 Dec 2026: an accidental tap on the ⚡ inside the LIVE chip was remembered for good
// and the candles only jumped every 10 s). The old remembered "off" is cleared.
const TICK_KEY = "sentinel.livePrice", tickUrlOff = () => new URLSearchParams(location.search).get("ticks") === "0";
try { localStorage.removeItem(TICK_KEY); } catch { /* private mode */ }
let tickOffNow = false;
function tickChosenOff() { return tickOffNow; }

function tickToggle() {
  const off = !tickChosenOff();
  tickOffNow = off;
  tickStop();
  if (!off) tickStart();
  tickFallback();
}
$("tickpill").onclick = tickToggle;

function tickStart() {
  if (tickUrlOff() || tickChosenOff() || typeof LiveTick === "undefined") { tickPill(); return; }
  const k = S.tick;
  k.st = LiveTick.empty(); k.on = true; k.seq = 0; k.wasLive = false; k.busy = false;
  k.poll = setInterval(tickPoll, TICK_POLL_MS);
  k.timer = setInterval(tickPaint, TICK_PAINT_MS);
  tickPoll();
  tickPill();
}

async function tickPoll() {
  const k = S.tick;
  if (k.busy || !k.on || document.hidden) return;
  k.busy = true;
  let d = null;
  try { d = await (await fetch(`/api/live/ticks?since=${k.seq}`, { signal: AbortSignal.timeout(TICK_TIMEOUT_MS) })).json(); } catch { d = null; }
  k.busy = false;
  if (!k.on) return;
  const was = k.connected;
  k.connected = LiveTick.connectedAfter(was, d);  // a missed poll is not a lost stream (FRESH_MS decides)
  if (d && !d.error && d.seq !== undefined) {
    k.seq = d.seq;
    const now = Date.now();
    for (const [T, p] of d.trades || []) if (LiveTick.add(k.st, p, T, now)) k.dirty = true;
    if (k.connected) k.st.lastRecv = now;  // a quiet market is not a dead stream: the viewer watches for that (live/ticks.py)
  }
  if (was && !k.connected) { k.wasLive = false; tickFallback(); }
}

function tickStop() {
  const k = S.tick;
  for (const n of ["timer", "poll"]) if (k[n]) { clearInterval(k[n]); k[n] = null; }
  k.on = false; k.connected = false; k.st = null;
  tickPill();
}

// Back to the polled feed: redraw from the server's numbers at once, so nothing stays on an old trade.
function tickFallback() {
  tickPill();
  if (S.pfRaw) { S.pf = S.pfRaw; renderPortfolio(); renderPos(); }
  if (S.mode === "live" && S.day) render();
}

function tickPill() {
  const el = $("tickpill");
  if (!el) return;
  el.hidden = S.mode !== "live" || tickUrlOff();
  if (el.hidden) return;
  const live = tickFresh(), chosen = !S.tick.on;
  el.className = `feed ${live ? "PRICE_LIVE" : chosen ? "" : "PRICE_DELAYED"}`;
  el.textContent = live ? "PRICE LIVE" : chosen ? "PRICE 10 S" : "PRICE DELAYED";
  el.title = (live ? `Forming candle and P&L move with ${S.exch ? "the broker's live ticks (Fyers, display only)" : "CoinDCX's trades"}. Closed candles, facts and alerts stay on the settled feed.`
    : chosen ? "Showing only the feed polled every 10 s."
    : "The live price is not reaching this page (stream reconnecting, or no answer from the viewer). Showing the feed polled every 10 s.") +
    (chosen ? " Tap to turn the live price on." : " Tap to use only the 10 s feed.");
}

function tickPaint() {
  const k = S.tick, now = Date.now();
  if (S.mode !== "live" || !S.day || !k.st || document.hidden) return;
  const live = tickFresh();
  if (now - k.lastInfo >= TICK_INFO_MS) {
    const wasLive = k.wasLive;
    k.wasLive = live; k.lastInfo = now;
    tickPill();
    if (wasLive && !live) return tickFallback();
    if (live && S.pfRaw && (S.pfRaw.positions || []).length) {
      S.pf = LiveTick.revalue(S.pfRaw, S.meta.instrument.feed_pair, k.st.price);
      renderPortfolio(); renderPos(); scheduleSessions();
    }
  }
  if (!k.dirty || !live) return;
  k.dirty = false;
  const list = unfinished(S.tf), bar = list[list.length - 1], last = S.drawn && S.drawn[S.drawn.length - 1];
  if (!bar) return;
  if (!last || last.t !== bar.t) { render(); return; }  // a new candle: a full draw keeps every overlay's indexes right
  const pt = formingPoint(bar);
  if (IN && S.style && S.style.type === "line") {
    const clear = "transparent";
    candles.update({ ...pt, color: clear, wickColor: clear, borderColor: clear });
    lineSeries.update({ time: pt.time, value: pt.close });
  } else candles.update(pt);
}

const istTime = (iso) => (iso ? fmt(ts(iso)).slice(5) : "—");

function setFeedInfo(text) {
  $("feedinfo").textContent = text;
  $("feedfull").textContent = text || "—";
  $("feed").title = text || "Live feed state";
}

function showStatus(st) {
  if (!st || st.error) {
    const off = st && st.state === "DISABLED";
    $("feed").className = "feed" + (off ? "" : " DISCONNECTED"); $("feed").textContent = off ? "LIVE OFF" : "DISCONNECTED";
    setFeedInfo(st ? st.error || "" : ""); return;
  }
  const state = st.state === "LIVE" && st.market_window ? "LIVE_OFF_SESSION" : st.state;  // a pre-fix server says LIVE
  $("feed").className = "feed " + state;
  $("feed").textContent = state === "LIVE_OFF_SESSION" ? "LIVE · OFF-SESSION" : state.replaceAll("_", " ");
  $("feed").title = state === "LIVE_OFF_SESSION" ? "Feed fresh; spot session closed (" + st.market_window + ")" : "Live feed state";
  const warn = [st.fact_revision_count ? `⚠ ${st.fact_revision_count} fact revision(s) detected` : "",
    st.consistency && st.consistency.differing_facts ? `⚠ ${st.consistency.differing_facts} facts differ from the gated snapshot` : "",
    st.missing_open_minute_count ? `${st.missing_open_minute_count} missing open-market minute(s)` : "",
    st.last_error ? `last error: ${st.last_error}` : ""].filter(Boolean).join(" · ");
  setFeedInfo(`last candle ${istTime(st.latest_completed_open)} (closed ${istTime(st.latest_completed_close)})` +
    `${st.forming_open ? ` · forming ${istTime(st.forming_open)}` : ""} · updated ${istTime(st.last_success)}` +
    `${st.market_window ? ` · spot session closed (${st.market_window.replaceAll("_", " ")})${st.last_session_bar_close ? `, last session bar ${istTime(st.last_session_bar_close)}` : ""}` : ""}` +
    ` · facts as of ${st.facts_building && !st.facts_asof ? "building…" : istTime(st.facts_asof)}${warn ? " · " + warn : ""}`);
}

async function statusTick() {
  try {
    const r = await fetch("/api/live/status");
    showStatus(await r.json());
  } catch (e) { showStatus({ state: "DISCONNECTED", error: "viewer server unreachable" }); }
}

// ---- Replay from any candle ---------------------------------------------------------------------------------------
function selectCandle(p) {
  if (!S.day || !p || p.time === undefined) return;
  const list = [...bars(S.tf), ...(S.mode === "live" ? unfinished(S.tf) : [])];
  S.pick = Replay.candleAt(list, p.time, IST);
  $("pick").textContent = S.pick ? `${S.tf} candle ${fmt(S.pick.t).slice(0, 16)} → closes ${fmt(S.pick.ct).slice(11)}` +
    (S.pick.forming ? " (forming)" : "") : "No candle at that point.";
  S.pickTf = S.tf;
  if (S.pick) loadCandleStories();
  $("replayHere").disabled = !S.pick;
  if ($("logHere")) $("logHere").disabled = !S.pick || !S.jn || !S.jn.meta || !!S.jn.meta.error;
  $("pickmsg").textContent = "";
  render();  // recolours the selected candle and fills the deck
}

function clearPick() {
  S.pick = null;
  $("pick").textContent = "";
  $("replayHere").disabled = true;
  if ($("logHere")) $("logHere").disabled = true;
  render();
}

// The selected candle (doc 73 step 3): its window, OHLC, range against ATR(14) of its own timeframe at its close, body
// and wicks. Display only; ✕ clears it. In a trade it sits above the position card.
// owner 1 Dec 2026: a tapped candle says which stories have a numbered step on it (near misses labelled), and a tap opens
// that story on the step. Step candles come from /api/stories/steps (the same stories /api/story opens), read once a minute.
const CANDLE_STORIES = { at: 0, list: [], busy: false };
function loadCandleStories() {
  if (CANDLE_STORIES.busy || Date.now() - CANDLE_STORIES.at < 60000) return;
  CANDLE_STORIES.busy = true;
  fetch("/api/stories/steps").then((r) => r.json()).then((d) => {
    CANDLE_STORIES.list = (d && d.stories) || []; CANDLE_STORIES.at = Date.now();
    if (S.pick) renderDeckOnly();
  }).catch(() => {}).finally(() => { CANDLE_STORIES.busy = false; });
}
// the stories with a step on the candle [t0, t1) ms, one per story (its first step there), newest first — as story_phases.on_candle
function candleStories(list, t0, t1) {
  const out = [];
  for (const s of list || []) {
    const hit = (s.steps || []).find((x) => x.from_ms < t1 && x.to_ms > t0);
    if (hit) out.push({ id: s.id, name: s.name, side: s.side, near: s.near, count: s.count, step: hit });
  }
  return out.sort((a, b) => b.step.from_ms - a.step.from_ms);
}
// the nearest numbered step to the candle [t0, t1) within 6 hours (owner 1 Dec: an empty card confused — always answer)
function nearestStoryStep(list, t0, t1) {
  let best = null;
  for (const s of list || []) for (const x of s.steps || []) {
    const gap = x.from_ms >= t1 ? x.from_ms - t1 : t0 - x.to_ms;
    if (gap >= 0 && gap <= 6 * 3600000 && (!best || gap < best.gap)) best = { gap, id: s.id, name: s.name, side: s.side, near: s.near, count: s.count, step: x };
  }
  return best;
}
function candleStoryLines(k) {
  const ph = typeof COACH !== "undefined" ? COACH.PHASE : {};
  if (!CANDLE_STORIES.at) return '<div class="cnostory">📖 Looking for stories on this candle…</div>';
  const hits = candleStories(CANDLE_STORIES.list, k.t * 1000, k.ct * 1000);
  if (!hits.length) {
    const n = nearestStoryStep(CANDLE_STORIES.list, k.t * 1000, k.ct * 1000);
    return '<div class="cnostory">📖 No story on this candle.' + (n ? ` Nearest:</div>` +
      `<button type="button" class="cstory" data-story="${esc(n.id)}" data-step-n="${n.step.n}">${fmt(n.step.from_ms / 1000).slice(11, 16)} · <b>${esc(n.name)} ${n.side === "sell" ? "▼ sell" : "▲ buy"}</b>` +
      `${n.near ? ' <span class="cnear">⚪ not a setup</span>' : ""} · step ${n.step.n} of ${n.count} · ${esc(n.step.step || "")} ›</button>` : "</div>");
  }
  return hits.map((r) =>
    `<button type="button" class="cstory" data-story="${esc(r.id)}" data-step-n="${r.step.n}">📖 <b>${esc(r.name)} ${r.side === "sell" ? "▼ sell" : "▲ buy"}</b>` +
    `${r.near ? ' <span class="cnear">⚪ not a setup</span>' : ""} · step ${r.step.n} of ${r.count} · ${esc(r.step.step || "")}` +
    ` <small>${ph[r.step.phase] || esc(r.step.phase || "")}</small> ›</button>`).join("");
}

function candleCard(k, tf) {
  const n = (v) => (+v).toFixed(DP), o = +k.o, h = +k.h, l = +k.l, c = +k.c, rng = h - l;
  const prior = bars(tf).filter((b) => b.ct <= k.ct && b.t !== k.t);
  const atr = TVOK ? TV.atr([...prior, k]) : null;
  const body = Math.abs(c - o), up = h - Math.max(o, c), dn = Math.min(o, c) - l, pct = (x) => (rng > 0 ? Math.round((100 * x) / rng) : 0);
  const dir = c > o ? "up" : c < o ? "down" : "";
  return `<div class="ccard"><div class="c1"><b>${esc(tf)}</b> ${fmt(k.t).slice(5, 16)} → ${fmt(k.ct).slice(11, 16)}${k.forming ? " <small>(forming)</small>" : ""}` +
    `<button type="button" class="cx" data-deck="unpick" title="Clear the selection">✕</button></div>` + candleStoryLines(k) +
    `<div class="c2"><span>O ${n(o)}</span><span>H ${n(h)}</span><span>L ${n(l)}</span><span class="${dir}">C ${n(c)}</span></div>` +
    `<div class="c3">range ${n(rng)}${atr ? ` · <b>${(rng / atr).toFixed(1)} ATR</b>` : ""} · body ${pct(body)}% <span class="${dir}">${dir === "up" ? "▲" : dir === "down" ? "▼" : "·"}</span> · wicks ↑${pct(up)}% ↓${pct(dn)}%</div></div>`;
}

async function replayFromHere() {
  const r = Replay.replayStart(S.pick);
  if (!r.ok) { $("pickmsg").textContent = r.reason; return; }
  const src = Replay.sourceFor(r.day, S.meta.live.gated_last_day, S.meta.live.enabled);
  if (src === "none") { $("pickmsg").textContent = `No replay data for ${r.day}: it is after the gated dataset and the live view is off.`; return; }
  if (S.timer) $("play").click();
  const tf = S.pickTf;
  if (!(await loadDay(r.day, r.asOf))) return;
  const have = (S.day.bars[tf] || []).some((b) => b.t === S.pick.t && b.ct === r.asOf);
  if (!have) {
    const until = S.day.data_end ? ` Live facts are built up to ${fmt(S.day.data_end)}; try again after the next build.` : "";
    $("pickmsg").textContent = `That ${tf} candle is not in the replay data for ${r.day}; the clock was not moved to another candle.${until}`;
    setAsOf(+$("slider").max);
    return;
  }
  $("pickmsg").textContent = `Replaying from the ${tf} candle closing ${fmt(r.asOf)} (${S.day.source === "live" ? "live data, ungated" : "gated snapshot"}).`;
}

// One candle of the selected timeframe forward / back; crosses into the next / previous UTC day when needed.
async function stepCandle(dir) {
  const list = S.day.bars[S.tf] || [];
  const t = dir > 0 ? Replay.nextClose(list, S.asOf) : Replay.prevClose(list, S.asOf);
  if (t !== null && t >= S.day.start && t <= S.day.end) { setAsOfSec(t); return; }
  if (dir > 0 && S.asOf < S.day.end) { $("pickmsg").textContent = "No later candle in the replay data."; return; }
  const d = Replay.shiftDay(S.day.date, dir);
  if (Replay.sourceFor(d, S.meta.live.gated_last_day, S.meta.live.enabled) === "none") { $("pickmsg").textContent = "No replay data beyond this day."; return; }
  const asOf = S.asOf, from = S.day.date;
  if (!(await loadDay(d, asOf))) return;
  const list2 = (S.day.bars[S.tf] || []).filter((b) => b.ct > S.day.start && b.ct <= S.day.end);
  const t2 = dir > 0 ? Replay.nextClose(list2, asOf) : Replay.prevClose(list2, asOf);
  if (t2 === null) {  // nothing there (future, before history, weekend with no data): go back to where we were
    await loadDay(from, asOf);
    $("pickmsg").textContent = `No ${dir > 0 ? "later" : "earlier"} ${S.tf} candle in the replay data (${d} has none); the clock stays at ${fmt(asOf)}.`;
    return;
  }
  setAsOfSec(t2);
}

// Month calendar (UTC dates, same as /api/day); only days with closed 15M bars are clickable.
const shiftMonth = (ym, n) => {
  const [y, mo] = ym.split("-").map(Number);
  const t = new Date(Date.UTC(y, mo - 1 + n, 1));
  return t.toISOString().slice(0, 7);
};

function calendar() {
  const ym = S.cal, [y, mo] = ym.split("-").map(Number);
  const first = new Date(Date.UTC(y, mo - 1, 1)), n = new Date(Date.UTC(y, mo, 0)).getUTCDate();
  const all = S.meta.data_days, review = new Set(S.meta.review_days.map((r) => r.date));
  $("calmonth").textContent = first.toLocaleString("en-GB", { month: "long", year: "numeric", timeZone: "UTC" });
  $("calprev").disabled = !all.length || ym <= all[0].slice(0, 7);
  $("calnext").disabled = !all.length || ym >= all[all.length - 1].slice(0, 7);
  const lead = (first.getUTCDay() + 6) % 7;
  let html = ["Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"].map((w) => `<div class="dow">${w}</div>`).join("");
  html += "<div></div>".repeat(lead);
  for (let i = 1; i <= n; i++) {
    const d = `${ym}-${String(i).padStart(2, "0")}`;
    const cls = [review.has(d) ? "rd" : "", S.meta.reviews[d] ? "ok" : "", S.day && S.day.date === d ? "on" : ""].join(" ");
    html += `<button data-d="${d}" class="${cls}" ${S.dataDays.has(d) ? "" : "disabled"}>${i}</button>`;
  }
  $("calgrid").innerHTML = html;
  $("calgrid").querySelectorAll("button:not(:disabled)").forEach((b) => b.onclick = () => { $("calpop").classList.remove("open"); loadDay(b.dataset.d); });
}

// Top navigation: current day label, preset review-day select and prev/next day; `d` null = Live.
function navDay(d) {
  $("curday").textContent = d || "LIVE";
  $("days").value = d && S.meta.review_days.some((r) => r.date === d) ? d : "";
  const all = S.meta.data_days;
  $("dayprev").disabled = !d || !all.some((x) => x < d);
  $("daynext").disabled = !d || !all.some((x) => x > d);
}

function stepDay(dir) {
  const d = S.day && S.mode !== "live" ? S.day.date : null;
  if (!d) return;
  const all = S.meta.data_days;
  const next = dir > 0 ? all.find((x) => x > d) : [...all].reverse().find((x) => x < d);
  if (next) loadDay(next);
}

const CUSTOM_KEY = "sentinel.customTfs";
function savedTfs() { try { return JSON.parse(localStorage.getItem(CUSTOM_KEY)) || DEFAULT_DERIVED; } catch { return DEFAULT_DERIVED; } }
function saveTfs() {
  try { localStorage.setItem(CUSTOM_KEY, JSON.stringify(TFS.filter(([n]) => !NATIVE.some(([x]) => x === n)).map(([n]) => n))); } catch { /* per-viewer only */ }
}

// Switching timeframe never moves the replay clock (S.asOf); the visible window keeps its width (at least 20 bars of
// the new timeframe) and stays on the latest bar if it showed it, else keeps its centre (MTF.keepRange). Only a chart
// with no window yet is fitted.
function selectTf(label) {
  const prev = S.day ? chart.timeScale().getVisibleRange() : null;
  const lastT = () => (S.drawn && S.drawn.length ? S.drawn[S.drawn.length - 1].t + IST : null);
  const prevLast = lastT();
  S.tf = label; tabs();
  if (!S.day) return;
  autoPrice();
  deriveAll(S.day); render();
  const sec = TFS.find(([n]) => n === label)[1];
  const r = MT ? MTF.keepRange(prev && { from: prev.from, to: prev.to }, sec, 20, { prevLast, newLast: lastT() }) : null;
  if (!r) { recentView(); return; }
  try { chart.timeScale().setVisibleRange(r); } catch { recentView(); return; }
  requestAnimationFrame(() => bigCandles(r.to));  // the default candle size on the new timeframe too (owner 19 Nov), once the chart applied the range
}

// The default candle size (owner 19 Nov 2026: "on load big candles, full page, not small"): ChartNav's ~18 px a bar.
// A view showing more candles than that is narrowed to it, ending where it ended (`toSec`, chart time).
function bigCandles(toSec) {
  const tsc = chart.timeScale(), w = tsc.width(), lr = tsc.getVisibleLogicalRange();
  if (!CN || !w || !lr || !S.drawn || !S.drawn.length) return;
  const want = Math.max(ChartNav.MIN_BARS, Math.round(w / ChartNav.PX_PER_BAR));
  if (lr.to - lr.from <= want * 1.3) return;
  let end = S.drawn.length - 1 + ChartNav.RIGHT_PAD;
  if (toSec != null) {
    const i = S.drawn.findIndex((d) => d.t + IST >= toSec);
    if (i >= 0) end = Math.min(end, i + 1);
  }
  try { tsc.setVisibleLogicalRange({ from: end - want, to: end }); } catch { /* none */ }
}

// A regime-panel row drives the same chart timeframe control as the tabs; a timeframe without a tab gets a
// display-only derived tab, as if typed into "+ TF".
function selectTfFromPanel(tf) {
  const tg = MTF.chartTarget(tf, TFS);
  if (tg.add) { addTf(tg.label); saveTfs(); }
  selectTf(tg.label);
}

function tabs() {
  const derived = (n) => !NATIVE.some(([x]) => x === n);
  $("tabs").innerHTML = TFS.map(([n, sec]) => `<button data-tf="${n}" class="${n === S.tf ? "on" : ""}${derived(n) ? " derived" : ""}"` +
    (derived(n) ? ` title="Built in the viewer from ${sourceTf(sec)} candles · display only, not a fact timeframe · right-click to remove"` : "") +
    `>${n}</button>`).join("") +
    `<form id="tfadd" title="Any timeframe: minutes (e.g. 45M) or hours (e.g. 2H)"><input id="tfnew" placeholder="+ TF" maxlength="5" autocomplete="off"></form>`;
  // a pane of the multi-chart page tells it which market and timeframe it shows (remembered per pane)
  if (window.parent !== window && document.documentElement.classList.contains("pane")) {
    try { window.parent.postMessage({ tgPane: { path: location.pathname, tf: S.tf } }, "*"); } catch { /* not the app */ }  // on its own port the page is another origin
  }
  // the row swipes sideways on narrow screens: the chosen timeframe is always in view
  const on = $("tabs").querySelector("button.on"), row = $("tabs");
  if (on && row.scrollWidth > row.clientWidth) row.scrollLeft = Math.max(0, on.offsetLeft - row.offsetLeft - (row.clientWidth - on.offsetWidth) / 2);
  document.querySelectorAll("#tabs button").forEach((b) => {
    b.onclick = () => selectTf(b.dataset.tf);
    if (b.classList.contains("derived")) b.oncontextmenu = (e) => {
      e.preventDefault();
      TFS.splice(TFS.findIndex(([n]) => n === b.dataset.tf), 1); saveTfs();
      selectTf(S.tf === b.dataset.tf ? "15M" : S.tf);
    };
  });
  $("tfadd").onsubmit = (e) => {
    e.preventDefault();
    const raw = $("tfnew").value.trim().toUpperCase().replace(/MIN$/, "M");
    const sec = tfSeconds(/^\d+$/.test(raw) ? raw + "M" : raw);
    if (!sec || sec > 86400) { $("tfnew").value = ""; $("tfnew").placeholder = "e.g. 45M"; return; }
    const label = tfLabel(sec);
    addTf(label); saveTfs(); selectTf(label);
  };
}

// The market this viewer serves (instrument/profile.py): its name in the header, its price decimals and tick on the chart
// and in every price on the page. Gold's meta gives 2 decimals and a 0.01 tick, so gold's page is unchanged.
function applyInstrument(inst) {
  if (!inst) return;  // a viewer started before profiles existed: gold's defaults stay
  DP = inst.display_decimals;
  const fmtp = { priceFormat: { type: "price", precision: DP, minMove: +inst.tick } };
  candles.applyOptions(fmtp); lineSeries.applyOptions(fmtp);
  indSeries.forEach((x) => x.applyOptions(fmtp)); femaSeries.forEach((x) => x.applyOptions(fmtp));
  const el = document.querySelector("header .inst");
  // the venue ("CoinDCX · ") drops on a phone, the instrument stays
  if (el && inst.label) el.innerHTML = esc(inst.label).replace(/^(.+? · )/, '<span class="lbl">$1</span>');
  CMD.key = inst.key || "xau";
  S.exch = !!inst.venue && inst.venue !== "coindcx";  // an exchange market (NSE): its own session, no FX sessions / Asia range
  S.exchName = (inst.venue || "").toUpperCase();
  S.exchVenue = (inst.venue || "").toLowerCase();
  if (S.exch) { try { const v = +localStorage.getItem(clkKey()); CLK.zone = Number.isInteger(v) && v >= 0 ? v : 0; } catch { CLK.zone = 0; } }
  if ($("mktbtn")) $("mktbtn").textContent = `${CMD.NAMES[CMD.key] || inst.label} ▾`;
  if (inst.key !== "xau") document.title = `${inst.label} · TradeGenome Sentinel`;
}

async function init() {
  initLayout();  // first: drawers, side tabs and open positions work while the day loads
  initChartNav();
  initTradeMarks();
  initTradeView();
  if (typeof Legs !== "undefined") Legs.init();
  initStyle();
  initDrawings();
  S.meta = await (await fetch("/api/meta")).json();
  applyInstrument(S.meta.instrument);
  initClear();
  if (S.style) indMenu();
  const m = S.meta;
  $("regver").textContent = m.regime_version;
  if (m.mtf && MT) {
    MTF.setCoverage([...m.mtf.regime_tfs, ...(m.mtf.regime_x_tfs || [])]);
    $("regver").textContent = `${m.regime_version} · ${m.mtf.regime_version} · ${m.mtf.struct_version}`;
  }
  initExec();
  regverText();
  initBias();
  initLiq();
  // A replay day opened while the server is still computing regime-0.3 / struct-0.1 picks them up once ready.
  setInterval(async () => {
    if (S.mode === "live" || !S.day || !S.day.mtf || S.day.mtf.status !== "pending") return;
    try {
      const d = await (await fetch(`/api/day?date=${S.day.date}`)).json();
      if (d.mtf && S.day && S.day.date === d.date && S.mode !== "live") { S.day.mtf = d.mtf; render(); }
    } catch { /* retried on the next tick */ }
  }, 10000);
  initSessions();
  initCountdown();
  $("meta").innerHTML = `dataset ${m.identity.lq02_dataset_id} · ${m.definition} · ${m.regime_version} · ${m.source.store}<br>facts ${m.facts_sha256.slice(0, 12)} · snapshot key ${m.source.snapshot_key} · ${m.source.counts.facts} facts · history from ${m.identity.history_start_utc.slice(0, 16)} UTC` +
    (m.identity.no_trade_fill && m.identity.no_trade_fill.filled_minutes ? ` · ${m.identity.no_trade_fill.filled_minutes} minutes filled` +
      (m.identity.no_trade_fill.closed_window ? ` (${m.identity.no_trade_fill.open_market} no-trade, ${m.identity.no_trade_fill.closed_window} closed-window in mixed 4H candles)` : "") +
      ` — flat at the previous close, volume 0, marked synthetic` : "");
  initNearby();
  initZones(m);
  $("facts").onclick = factClick; $("detail").onclick = factClick;
  $("days").innerHTML = '<option value="">Review days…</option>' + m.review_days.map((r) =>
    `<option value="${r.date}">${r.date}${m.reviews[r.date] ? " ✓" : ""} — ${esc(r.why)}</option>`).join("");
  $("days").onchange = (e) => e.target.value && loadDay(e.target.value);
  $("calbtn").onclick = (e) => { e.stopPropagation(); $("calpop").classList.toggle("open"); };
  $("calpop").onclick = (e) => e.stopPropagation();
  document.addEventListener("click", () => $("calpop").classList.remove("open"));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") $("calpop").classList.remove("open"); });
  $("dayprev").onclick = () => stepDay(-1);
  $("daynext").onclick = () => stepDay(1);
  if (m.live.enabled) {  // days after the gated dataset are replayed from the live source
    const today = new Date().toISOString().slice(0, 10);
    for (let d = Replay.shiftDay(m.live.gated_last_day, 1); d <= today; d = Replay.shiftDay(d, 1)) m.data_days.push(d);
    m.data_days = [...new Set(m.data_days)].sort();
  }
  S.dataDays = new Set(m.data_days);
  $("modeReplay").onclick = () => { if (S.mode === "live") loadDay(Replay.dayOf(S.asOf - 1), S.asOf); };
  $("modeLive").onclick = enterLive;
  initCommandBar();
  initTools();
  loadDeckInfo(); setInterval(() => { if (S.mode === "live") loadDeckInfo(); }, 30000);
  $("deck").onclick = (e) => {
    if (e.target.closest("[data-deck=unpick]")) { clearPick(); return; }
    const sc = e.target.closest("[data-story]"); if (sc && typeof Story !== "undefined") { Story.open(sc.dataset.story, sc.dataset.stepN); return; }  // doc 102 chip
    const r = e.target.closest("[data-fid]"); if (r) { S.sel = S.sel === r.dataset.fid ? null : r.dataset.fid; render(); }
  };
  const deckNews = () => fetch("/api/news/next").then((r) => r.json()).then((d) => { CLK.news = d && d.event; CLK.newsAt = performance.now(); }).catch(() => {});
  deckNews(); setInterval(deckNews, 300000);
  $("toLive").onclick = enterLive;
  $("replayHere").onclick = replayFromHere;
  chart.subscribeClick((p) => { if (!alertClick(p)) selectCandle(p); });
  $("cback").onclick = () => stepCandle(-1);
  $("cfwd").onclick = () => stepCandle(1);
  statusTick();
  setInterval(() => { if (S.mode !== "live") statusTick(); }, 10000);
  $("calprev").onclick = () => { S.cal = shiftMonth(S.cal, -1); calendar(); };
  $("calnext").onclick = () => { S.cal = shiftMonth(S.cal, 1); calendar(); };
  const q = new URLSearchParams(location.search);
  savedTfs().forEach(addTf);
  if (MT) addTf("1D");  // the CME trading day (doc 72), always offered
  if (q.get("tf")) addTf(tfLabel(tfSeconds(q.get("tf").toUpperCase())));
  if (TFS.some(([n]) => n === q.get("tf"))) S.tf = q.get("tf");
  tabs();
  $("slider").oninput = (e) => setAsOf(+e.target.value);
  $("speed").onchange = () => { S.realClock = $("speed").value.startsWith("r"); render(); };
  S.realClock = $("speed").value.startsWith("r");
  $("back").onclick = () => setAsOf(+$("slider").value - 1);
  $("fwd").onclick = () => setAsOf(+$("slider").value + 1);
  $("play").onclick = () => {
    if (S.timer) { clearInterval(S.timer); S.timer = null; $("play").innerHTML = '▶<span class="lbl"> Play</span>'; render(); return; }
    // owner 7 Dec 2026 ("I clicked story then play — where is it playing what?"): with a story open, Play plays THAT
    // trade — from its first step when the clock is outside it, one story candle a tick, across its days, the chart
    // following the clock, and it stops at the story's last step.
    const story = typeof Story !== "undefined" && Story.on() && S.mode !== "live" ? Story.range() : null;
    // owner 30 Dec 2026 (natgas FVG, Play at 16:34 did nothing): at today's last candle Play plays the story from its start
    const edge = story && S.day.source === "live" && S.asOf >= replayEnd() - story.tf_ms / 1000;
    if (story && (S.asOf * 1000 < story.from - story.tf_ms * 10 || S.asOf * 1000 >= story.to || edge)) { Story.replay(); return; }
    if (!story && +$("slider").value >= +$("slider").max) setAsOf(0);
    const storyMs = { 1: 800, 4: 350, 16: 120 };
    S.timer = setInterval(() => {
      const v = $("speed").value;
      if (story) {
        if (S.asOf * 1000 >= story.to) { $("play").click(); Story.ended(); return; }
        const t = Math.min(S.asOf + story.tf_ms / 1000, story.to / 1000), open = sessionNext(t);
        if (open === null || t > replayEnd()) {
          const m1 = S.day.bars["1M"] || [], close = S.exch && m1.length ? m1[m1.length - 1].ct : replayEnd();  // the session's close, not midnight
          if (S.asOf < close) { setAsOfSec(close); followClock(); return; }  // the day's last candle closes first
          if (S.day.source === "live") { $("play").click(); Story.ended(); return; }  // today's last candle: an open story goes on in Live
          $("play").click(); playNextDay(true); return;
        }
        setAsOfSec(open); followClock();
        return;
      }
      if (v.startsWith("r")) {  // real time × the factor: the clock moves in seconds, candles form inside the minute
        if (S.asOf >= replayEnd()) { $("play").click(); if (S.day.source === "live") $("pickmsg").textContent = "The replay reached now: ● Live shows the market from here."; return; }
        const t = S.asOf + 0.25 * +v.slice(1), open = sessionNext(t);
        if (open === null) { $("play").click(); playNextDay(); return; }
        setAsOfSec(open);
        return;
      }
      if (+$("slider").value >= +$("slider").max) { $("play").click(); if (S.day.source === "live") $("pickmsg").textContent = "The replay reached now: ● Live shows the market from here."; return; }
      const next = S.day.start + (+$("slider").value + +v) * 180, open = sessionNext(next);
      if (open === null) { $("play").click(); playNextDay(); return; }  // the session's last candle has closed: on to the next day
      if (open !== next) setAsOfSec(open); else setAsOf(+$("slider").value + +v);
    }, story ? storyMs[$("speed").value] || 800 : 250);
    $("play").innerHTML = '❚❚<span class="lbl"> Pause</span>';
    autoPrice();
  };
  $("save").onclick = async () => {
    if (S.mode === "live" || S.day.source === "live") {
      $("saved").textContent = "Not saved: reviews are saved only for gated replay days."; return;
    }
    const families = {}; document.querySelectorAll("[data-f]").forEach((c) => (families[c.dataset.f] = c.checked ? "wrong" : "ok"));
    const body = { date: S.day.date, verdict: $("verdict").value, families, notes: $("notes").value,
      as_of_utc: new Date(S.asOf * 1000).toISOString(), snapshot: m.snapshot, facts_sha256: m.facts_sha256,
      snapshot_key: m.source.snapshot_key, mode: S.mode, source: S.day.source || "gated" };
    const r = await (await fetch("/api/review", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).json();
    $("saved").textContent = r.saved ? `Saved as ${r.saved}` : `Not saved: ${r.error}`;
  };
  // ?at=<ISO instant> opens the day at that replay time; ?zones=15M,1H draws those zone-0.1 timeframes (this visit only).
  const atQ = q.get("at") ? Math.floor(Date.parse(q.get("at")) / 1000) : NaN;
  if (q.get("zones") !== null) {
    S.z01 = { ...S.z01, on: true, tfs: q.get("zones").split(",").filter((x) => ZO && Z01.TFS.includes(x)) };
    $("z01-on").checked = true;
    document.querySelectorAll("[data-z01tf]").forEach((c) => (c.checked = S.z01.tfs.includes(c.dataset.z01tf)));
  }
  await loadDay(/^\d{4}-\d{2}-\d{2}$/.test(q.get("date") || "") ? q.get("date") : (m.review_days.length ? m.review_days[0].date : m.data_days[m.data_days.length - 1]),
    Number.isFinite(atQ) ? atQ : null);
  if (q.get("zone")) { S.zSel = q.get("zone"); render(); }  // ?zone=<zone key> selects a zone-0.1 zone
  initJournal();
  initAlerts();
  initAccount();
  // ?show=<ISO>&tf=&levels=a,b (an alert's Windows / Telegram link): the Live chart with that moment marked
  const showQ = q.get("show") ? Math.floor(Date.parse(q.get("show")) / 1000) : NaN;
  if (Number.isFinite(showQ)) {
    const lv = (q.get("levels") || "").split(","), nm = (q.get("names") || "").split(",");
    const keep = lv.map((x, i) => [x, nm[i] || ""]).filter(([x]) => x && Number.isFinite(+x));
    const fromQ = q.get("from") ? Math.floor(Date.parse(q.get("from")) / 1000) : NaN, toQ = q.get("to") ? Math.floor(Date.parse(q.get("to")) / 1000) : NaN;
    S.al.mark = { id: null, at: showQ, tf: q.get("tf"), levels: keep.map((k) => k[0]), names: keep.map((k) => k[1]),
      text: "alert", pending: true, fromLink: true, from: Number.isFinite(fromQ) ? fromQ : null, to: Number.isFinite(toQ) ? toQ : null };
    if (S.al.mark.tf && S.al.mark.tf !== S.tf && MT) selectTfFromPanel(S.al.mark.tf);
  }
  if (q.get("story") && typeof Story !== "undefined") {  // ?story=<card id>: a strategy trade's Story view (89_TRADE_STORY.md)
    S.al.mark = null;  // owner 1 Dec: no other alert's marks while the story opens
    Story.prefetch(q.get("story"));
    // owner 10 Dec 2026 (mockup 108): a story link opens in REPLAY at the trade's first step, Play one tap away, also a
    // Telegram link with mode=live (it had stayed Live: Play hidden, the live strip and cards over the story).
    // A step link (?step_at= / ?step=) lands on that step's day instead; "● Live" in the story panel follows it live.
    if (!q.get("step_at") && !q.get("step") && !q.get("date") && !q.get("at")) Story.openReplay(q.get("story"));
    else Story.open(q.get("story"), q.get("step"));
  } else if (/^\d+$/.test(q.get("trade") || "")) await openTrade(+q.get("trade"));  // ?trade=<journal id>: Analyze in Sentinel
  // Live by default (owner 2026-10-27); Replay with ?mode=replay or a replay link (?date= / ?at= / ?zone=)
  else if (q.get("mode") !== "replay" && !q.get("date") && !q.get("at") && !q.get("zone")) enterLive();
  document.querySelector(`.hdrbtn[data-drawer="drawer-${q.get("drawer")}"]`)?.click();  // ?drawer=pf|journal|alerts: links from the home page
}
init();

// ---- Linked panes (mockup 95, doc 90 L3): in the multi-chart page this pane tells the page where the pointer is and
// what the trader scrolled to, and follows what the page passes on from the other panes (crosshair, time range,
// timeframe). The page decides which links are on. Only times travel (UTC seconds); nothing is ordered or saved here.
(() => {
  if (window.parent === window || !document.documentElement.classList.contains("pane")) return;
  const q = new URLSearchParams(location.search), post = (m) => { try { window.parent.postMessage({ tgPane: { path: location.pathname, ...m } }, "*"); } catch { /* not the app */ } };
  if (q.get("text")) document.documentElement.dataset.text = q.get("text");  // a saved layout's text size (the Wall: extra large)
  if (q.get("tools") === "0") {  // tools hidden (the Wall): the chart and a one-line label only
    document.documentElement.classList.add("notools");
    const ph = document.createElement("div"); ph.id = "wallph"; $("chartwrap").appendChild(ph);
    const name = () => CMD.NAMES[CMD.key] || CMD.key.toUpperCase();
    setInterval(() => { const p = tkLastPrice(); ph.textContent = `${name()}  ${p != null ? (+p).toFixed(DP) : ""}  ${S.tf}`; }, 1000);
  }
  let hover = false, quietUntil = 0, rangeRaf = 0;
  const box = $("chart");
  box.addEventListener("pointerenter", () => { hover = true; });
  box.addEventListener("pointerleave", () => { hover = false; post({ cross: null }); });
  chart.subscribeCrosshairMove((param) => {
    if (!hover || Date.now() < quietUntil) return;
    post({ cross: param.time != null ? param.time - IST : null });
  });
  chart.timeScale().subscribeVisibleLogicalRangeChange(() => {
    if (!hover || Date.now() < quietUntil || rangeRaf) return;
    rangeRaf = requestAnimationFrame(() => {
      rangeRaf = 0;
      const r = chart.timeScale().getVisibleRange();
      if (r) post({ range: { from: r.from - IST, to: r.to - IST } });
    });
  });
  // the bar of this pane's timeframe that holds moment t (UTC seconds): the last one opening at or before it
  const barAt = (t) => {
    const d = candles.data(), x = t + IST;
    let lo = 0, hi = d.length - 1, hit = null;
    while (lo <= hi) { const mid = (lo + hi) >> 1; if (d[mid].time <= x) { hit = d[mid]; lo = mid + 1; } else hi = mid - 1; }
    return hit;
  };
  window.addEventListener("message", (e) => {
    const m = e.source === window.parent && e.data && e.data.tgLink;
    if (!m || hover) return;  // the pane under the pointer leads; it never follows itself
    quietUntil = Date.now() + 120;
    if ("cross" in m) {
      const b = m.cross != null ? barAt(m.cross) : null;
      if (b) chart.setCrosshairPosition(b.close, b.time, candles); else chart.clearCrosshairPosition();
    }
    if (m.range) { try { chart.timeScale().setVisibleRange({ from: m.range.from + IST, to: m.range.to + IST }); } catch { /* not loaded yet */ } }
    if (m.tf && m.tf !== S.tf) selectTfFromPanel(m.tf);
  });
})();
