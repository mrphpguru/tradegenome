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
const BI = typeof Bias !== "undefined";  // likewise bias.js for the Stage A bias panel
const LQ = typeof Liq !== "undefined";  // likewise liquidity.js for the Stage A liquidity panel
const CH = typeof Chain !== "undefined" && BI && LQ;  // likewise chain.js for the Stage A chain (needs bias.js and liquidity.js)
const DR = typeof Draw !== "undefined";  // likewise drawings.js for the drawing tools
const IN = typeof Ind !== "undefined";  // likewise indicators.js for the chart type and indicators
const TVOK = typeof TV !== "undefined";  // likewise tradeview.js for the Trading / Analysis views (doc 32)
const JNOK = typeof JN !== "undefined";  // likewise journal.js for the trader's journal trades (doc 33)
// Every page opens in Analysis view (owner 2026-10-27); ?view=trading opens Trading. The switch lasts for the page.
S.view = TVOK ? TV.view(new URLSearchParams(location.search).get("view")) : "analysis";
S.tick = { st: null, on: false, connected: false, seq: 0, busy: false, timer: null, poll: null, dirty: false, lastInfo: 0, wasLive: false };
// Phone layout (index.html max-width 760px): level labels show the price only, and only the levels nearest price
const PHONE = () => matchMedia("(max-width: 760px)").matches;
const PHONE_LABELS = 3;  // per side of price
// Price decimals of the market shown (instrument profile via /api/meta; gold 2). Set once at start-up, before any render.
let DP = 2;
const fmt = (sec) => new Date((sec + IST) * 1000).toISOString().slice(0, 16).replace("T", " ") + " IST";
const ts = (iso) => Math.floor(Date.parse(iso) / 1000);

const chart = LightweightCharts.createChart($("chart"), {
  layout: { background: { type: "solid", color: "transparent" }, textColor: "#c9d6e8" },  // #chartwrap paints #111a2c under the session layer
  grid: { vertLines: { color: "#1a2438" }, horzLines: { color: "#1a2438" } },
  timeScale: { timeVisible: true, secondsVisible: false, borderColor: "#1e2a40" },
  rightPriceScale: { borderColor: "#1e2a40" },
  crosshair: { mode: 0 },
  localization: { dateFormat: "dd-MM-yyyy" },
});
const candles = chart.addCandlestickSeries({
  upColor: "#22c55e", downColor: "#ef4444", borderVisible: false, wickUpColor: "#22c55e", wickDownColor: "#ef4444",
});
// Volume as CoinDCX reports it (summed from 1M; a candle with any unknown minute volume has none), in its own strip
// under the candles and above the session labels. Display only.
const volume = chart.addHistogramSeries({ priceScaleId: "vol", priceFormat: { type: "volume" }, lastValueVisible: false,
  priceLineVisible: false });
// Line chart type: closes as a line, the candles kept (transparent) so markers and price lines stay on their series.
const lineSeries = chart.addLineSeries({ color: "#60a5fa", lineWidth: 2, priceLineVisible: false, lastValueVisible: true, visible: false });
const indSeries = [];  // one line series per indicator slot (indicators.js), reused across renders
const VOL_KEY = "sentinel.volume";
S.vol = (() => { try { return localStorage.getItem(VOL_KEY) !== "off"; } catch { return true; } })();
function layoutVolume() {
  volume.applyOptions({ visible: S.vol });
  chart.priceScale("vol").applyOptions({ scaleMargins: { top: 0.8, bottom: S.sess && S.sess.on && S.sess.labels ? 0.075 : 0.01 } });
  candles.priceScale().applyOptions({ scaleMargins: { top: 0.06, bottom: S.vol ? 0.24 : 0.08 } });
  $("vol-on").checked = S.vol;
}
new ResizeObserver(() => { chart.applyOptions({ width: $("chart").clientWidth, height: $("chart").clientHeight }); scheduleSessions(); }).observe($("chart"));
// The header's height for the right column's sticky offset (index.html section.side); it changes when the header wraps.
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
    color: `rgba(${rgb},0.5)`, wickColor: `rgba(${rgb},0.85)`, borderColor: "#c9d6e8" };
}

function render() {
  if (!S.day) return;
  const degraded = S.mode === "live" && S.feedState && !["LIVE", "LIVE_OFF_SESSION"].includes(S.feedState);
  $("asof").innerHTML = `<span class="lbl">${S.mode === "live" ? (degraded ? `Live view · feed ${S.feedState.replaceAll("_", " ")} · last close ` : "Live · feed last close ")
    : "Replay time "}</span>${S.mode === "live" ? `<span class="lbl">${fmt(S.asOf).slice(0, 11)}</span>${fmt(S.asOf).slice(11)}` : fmt(S.asOf)}`;
  $("asof").classList.toggle("degraded", degraded);
  sessionPill();
  const shown = bars(S.tf);
  const data = shown.map((b) => ({ time: b.t + IST, open: +b.o, high: +b.h, low: +b.l, close: +b.c }));
  const vols = shown.map((b) => b.v == null ? { time: b.t + IST }
    : { time: b.t + IST, value: +b.v, color: +b.c >= +b.o ? "rgba(34,197,94,0.45)" : "rgba(239,68,68,0.45)" });
  for (const fb of S.mode === "live" ? unfinished(S.tf) : []) {  // unfinished candles: drawn faded, never a fact input
    if (shown.length && fb.t <= shown[shown.length - 1].t) continue;
    data.push(formingPoint(fb));
    vols.push(fb.v == null ? { time: fb.t + IST } : { time: fb.t + IST, value: +fb.v, color: "rgba(148,163,184,0.35)" });
  }
  const loc = locTarget();
  const locBar = loc && loc.tf === S.tf ? shown.find((b) => b.t === loc.t) : null;
  if (locBar) Object.assign(data.find((d) => d.time === locBar.t + IST), { color: "#60a5fa", wickColor: "#bfdbfe", borderColor: "#ffffff" });
  const alBar = S.al.mark && !S.al.mark.pending ? alertBarAt(S.al.mark.at) : null;  // "show": the alert's candle in yellow
  const alD = alBar && data.find((d) => d.time === alBar.t + IST);
  if (alD) Object.assign(alD, { color: "#facc15", wickColor: "#fde68a", borderColor: "#ffffff" });
  // the candle shown in the trade deck (doc 73 step 3): violet with a white outline, on its own timeframe only
  const pkD = S.pick && (S.pickTf || S.tf) === S.tf ? data.find((d) => d.time === S.pick.t + IST) : null;
  if (pkD) Object.assign(pkD, { color: "#a78bfa", wickColor: "#ddd6fe", borderColor: "#ffffff" });
  const asLine = IN && S.style && S.style.type === "line", clear = "rgba(0,0,0,0)";
  candles.setData(asLine ? data.map((d) => ({ time: d.time, open: d.open, high: d.high, low: d.low, close: d.close,
    color: clear, wickColor: clear, borderColor: clear })) : data);
  volume.setData(vols);
  S.drawn = data.map((d) => ({ t: d.time - IST }));
  renderStyle(data, shown);
  for (const l of S.lines) candles.removePriceLine(l);
  S.lines = [];
  S.lineTips = []; S.factBoxes = [];
  // Trading view (tradeview.js): only what a decision needs; Analysis view: every fact, named.
  const trading = TVOK && S.view === "trading";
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
  // inside the Stage A liquidity window (tradeview.js liquidity); zones come from the Stage A entry zones instead.
  const shownFacts = trading ? TV.liquidity(S.day.facts.filter((f) => !isZone(f) && ts(f.confirmed_at) <= S.asOf).map((f) => {
    const tk = f.events.filter((e) => ["taken", "sweep"].includes(e.kind) && ts(e.at) <= S.asOf);
    return { f, st: stateAt(f, S.asOf), price: +f.price, taken_at: tk.length ? ts(tk[tk.length - 1].at) : null };
  }), S.ref, S.atr15, S.asOf, (S.liq ? S.liq.window_min : 240) * 60) : drawn;
  const labelled = phoneLabels(shownFacts.filter(({ f }) => !isZone(f)).map(({ f }) => +f.price), S.ref);
  for (const { f, st } of shownFacts) {
    if (isZone(f)) { S.factBoxes.push({ f, st }); continue; }  // Analysis view: drawn as a named box (drawZones)
    const pd = f.kind === "liq.pdh" || f.kind === "liq.pdl";
    const color = pd ? "#c084fc" : f.side === "buy_side" ? "#fb923c" : "#2dd4bf";
    const label = (MT ? MTF.factTag(f) : pd ? (f.kind === "liq.pdh" ? "PDH" : "PDL") : f.tf + (f.kind === "liq.pool" ? " EQ" : "")) +
      (st === "active" ? "" : " " + st.replaceAll("_", " "));
    S.lines.push(candles.createPriceLine({ price: +f.price, color, lineWidth: f.id === S.sel ? 4 : f.kind === "liq.pool" ? 3 : 1,
      lineStyle: st === "active" ? 0 : 2, axisLabelVisible: !labelled || f.id === S.sel || labelled.delete(+f.price),  // one label per price
      title: labelled ? "" : label }));
    S.lineTips.push({ price: +f.price, tip: liqTip(f, st, label) });
  }
  if (trading) tvState();
  const candOn = S.mode !== "live" && !!S.cands;
  const candRaw = candOn && S.candSel ? S.cands.candidates.find((c) => c.id === S.candSel) : null;
  const cv = candRaw ? Candidates.at(candRaw, S.asOf) : null;
  if (cv && cv.levels) candidateLines(cv);
  zoneSetupLines();
  ezLines();
  if (trading) tvLines();
  jnLines();
  acctLines();
  alertMarkLines();
  // P6 Trade Review (p6review.js): the selected review trade's P6 lines, causal at the replay time, labelled P6.
  const p6s = P6 && S.p6 && S.p6Sel && S.mode !== "live" ? S.p6.trades.find((x) => x.id === S.p6Sel) : null;
  const p6t = p6s && [P6R.jump(p6s, "entry").day, P6R.jump(p6s, "exit").day].includes(S.day.date) ? p6s : null;
  if (p6t) for (const l of P6R.lines(p6t, S.asOf)) S.lines.push(candles.createPriceLine({ price: +l.price, color: l.color,
    lineWidth: l.width, lineStyle: l.style, axisLabelVisible: true, title: l.title }));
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
      if (cb) marks.push({ time: cb.t + IST, position: "inBar", color: "#6d7cf0", shape: "circle", text: TVOK ? "Confirmed" : "C",
        tip: `${name}: the selected fact was confirmed on this candle` });
    }
    for (const e of f.events) {
      const at = ts(e.at);
      if (at > S.asOf || !(["taken", "sweep", "run", "sweep_failed", "sweep_unresolved", "touch", "invalid", "mitigated"].includes(e.kind) || sel)) continue;
      // Trading view: only liquidity taken / swept inside the Stage A liquidity window (what the chain reads)
      if (trading && (!["taken", "sweep"].includes(e.kind) || at < S.asOf - liqWindow)) continue;
      const bar = barAt(at);
      if (!bar) continue;
      const up = f.side === "buy_side" || f.side === "bear";
      marks.push({ time: bar.t + IST, position: up ? "aboveBar" : "belowBar", color: { taken: "#f5b301", sweep: "#22c55e",
        run: "#ef4444", sweep_failed: "#8ea0b8", sweep_unresolved: "#c9d6e8", touch: "#a3e635", invalid: "#f43f5e", mitigated: "#94a3b8" }[e.kind] || "#6d7cf0",
        shape: up ? "arrowDown" : "arrowUp",
        text: TVOK ? TV.EVENT_WORD[e.kind] || e.kind : { taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U", pooled: "P", expired: "X", gap: "G",
                touch: "Z", ce: "CE", fill: "FL", invalid: "I", mitigated: "M" }[e.kind] || e.kind,
        tip: `${name} ${f.kind.startsWith("liq") ? (+f.price).toFixed(DP) : ""}: ${TVOK ? TV.EVENT_TIP[e.kind] || e.kind : e.kind} · ${fmt(at).slice(11, 16)} IST` });
    }
  }
  if (p6t) for (const m of P6R.markers(p6t, S.asOf)) {
    const b = barAt(m.at);
    if (b) marks.push({ time: b.t + IST, position: m.position, color: m.color, shape: m.shape, text: m.text });
  }
  if (S.pick && (S.pickTf || S.tf) === S.tf && (S.drawn || []).some((d) => d.t === S.pick.t)) {
    marks.push({ time: S.pick.t + IST, position: "aboveBar", color: "#a78bfa", shape: "arrowDown", text: "selected" });
  }
  if (locBar) marks.push({ time: locBar.t + IST, position: "aboveBar", color: "#60a5fa", shape: "square",
    text: { source: "SOURCE", containing: "CONTAINS 1M SOURCE", event: "EVENT", inferred: "INFERRED" }[loc.kind] });
  if (!trading) marks.push(...execMarkers(barAt));
  marks.push(...ezMarkers(barAt, trading));
  if (!trading) marks.push(...zoneMarkers(barAt));
  if (trading) marks.push(...tvMarkers(barAt));
  marks.push(...jnMarkers(barAt));
  marks.push(...acctMarkers(barAt));
  marks.push(...alertMarks());
  marks.push(...e5Marks(barAt), ...watchMarks((S.e5p.data && S.e5p.data.watch) || [], "EMA5", barAt));
  marks.push(...ebMarks(barAt), ...watchMarks((S.ebp.data && S.ebp.data.watch) || [], "EMA buy", barAt));
  marks.sort((a, b) => a.time - b.time);
  const cmarks = candOn ? Candidates.markers(S.cands.candidates, S.asOf, S.cf).map((m) => {
    const b = barAt(m.t);
    return b ? { time: b.t + IST, position: m.position, color: m.id === S.candSel ? "#ffffff" : m.color, shape: m.shape,
      text: m.text, id: "cand:" + m.id } : null;
  }).filter(Boolean) : [];
  // Markers on one candle and side merge into one chip (tradeview.js); each keeps a plain-language tip for the hover.
  const merged = TVOK ? TV.mergeMarkers(marks) : marks;
  S.markTips = new Map(merged.map((m) => [`tv:${m.time}|${m.position}`, m.tips || [m.tip || m.text]]));
  candles.setMarkers(Candidates.merge(merged.map((m) => ({ time: m.time, position: m.position, color: m.color, shape: m.shape,
    text: m.text, id: `tv:${m.time}|${m.position}` })), cmarks));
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
  renderCandidates(cv);
  renderP6();
  renderTrade();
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
  return `<div class="pcard ${p.side}"><div class="p1"><b>${p.side === "long" ? "▲ LONG" : "▼ SHORT"} ${p.qty} @ ${n(p.entry)}</b>` +
    `${age ? `<small>${age}</small>` : ""}<span class="${cls}">${pts == null ? "no price" : `${pts >= 0 ? "+" : "−"}${Math.abs(pts).toFixed(DP)} pts${rr != null ? ` · ${rr >= 0 ? "+" : "−"}${Math.abs(rr).toFixed(1)}R` : ""}`}</span></div>` +
    (money ? `<div class="p2 ${p.pnl >= 0 ? "up" : "down"}">${money}</div>` : "") + bar +
    `<div class="p3">${dist(stop, "SL")}${dist(tgt, "TP")}</div>${trail}${acts}</div>`;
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
// Stage A verdict in one line (entry / stop / target / R on ENTER), the nearest level above and below price with the
// distance in points and ATR(15M), and a news countdown inside two hours. Display only; tapping a level selects it.
function deckLevels() {
  const out = [];
  for (const f of S.day.facts) {
    if (isZone(f) || f.price == null || stateAt(f, S.asOf) !== "active") continue;
    out.push({ price: +f.price, name: MT ? MTF.factTag(f) : f.kind, id: f.id });
  }
  const r = Sessions.asianRanges(S.day.bars["15M"] || [], S.asOf - 86400, S.asOf).filter((x) => x.high !== null).pop();
  if (r) {
    const tag = r.state === "forming" ? "Asia H (forming)" : "Asia H";
    out.push({ price: +r.high, name: tag, id: null }, { price: +r.low, name: tag.replace("H", "L"), id: null });
  }
  return out;
}

function renderDeck() {
  const el = $("deck");
  if (!el) return;
  const pick = S.day && S.pick ? candleCard(S.pick, S.pickTf || S.tf) : "";
  if (S.day && S.posNow) { el.hidden = false; el.innerHTML = pick + positionCard(S.posNow); return; }  // in a trade: the card replaces the deck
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
  const dec = SBR_ON ? S.tvDec : null;
  let sa = '<div class="sa NONE"><b>🧪 SBR</b><small>not loaded for this day</small></div>', setup = "";
  if (dec) {
    // SBR (formerly Stage A) is an experiment until its verdict (doc 74): every line says so
    const head = dec.state === "ENTER" ? (dec.side === "long" ? "🧪 SBR ▲ LONG" : "🧪 SBR ▼ SHORT") : dec.state === "WAIT" ? "🧪 SBR · WAIT" : "🧪 SBR · no setup";
    const sub = dec.state === "ENTER" ? `${dec.tf} · every step passes` : dec.state === "WAIT" ? dec.title.replace(/^Wait for /, "")
      : S.tvWhy ? `stopped at ${S.tvWhy.step.replaceAll("_", " ")}` : "no entry zone";
    sa = `<div class="sa ${dec.state}" title="${esc(`${dec.title}\n${dec.note}`)}"><b>${head}</b><small>${esc(sub)}</small></div>`;
    if (dec.state === "ENTER" && S.tvSetup) {
      const [, , side, entry, stop, risk] = S.tvSetup.it.entry, tg = TV.target(side, entry, liqLevels());
      const r = tg ? Math.abs(+tg.price - +entry) / +risk : null;
      setup = `<div class="setup"><span><small>Entry</small>${(+entry).toFixed(DP)}</span><span><small>Stop</small>${(+stop).toFixed(DP)}</span>` +
        `<span><small>Target</small>${tg ? (+tg.price).toFixed(DP) : "—"}</span><span><small>R</small>${r ? r.toFixed(1) : "—"}</span></div>`;
    }
  }
  const n = CLK.news, left = n && n.scheduled_ms ? n.scheduled_ms / 1000 - S.asOf : null;
  const news = left != null && left > 0 && left <= 7200 ? `<span class="nw" title="${esc(n.name)}">📅 ${esc(n.name.length > 18 ? n.name.slice(0, 17) + "…" : n.name)} ${Sessions.dur(left)}</span>` : "";
  el.innerHTML = pick || `${SBR_ON || news ? `<div class="dk1">${SBR_ON ? sa : ""}${news}</div>` : ""}${setup}${row(up, "up")}${row(dn, "dn")}`;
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
  const bias = renderBias(rows);  // Stage A bias-0.1: the panel's one direction result
  const flips = MTF.flips(rd.day.regime, S.asOf, MTF.COVERED).slice(0, 4);
  const selSec = (TFS.find(([n]) => n === S.tf) || [])[1];
  const hm = (t) => fmt(t).slice(11, 16);
  const dur = (s) => (s >= 3600 ? `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m` : `${Math.max(0, Math.ceil(s / 60))}m`);
  const words = (l) => l.replace("_", " ");
  // one line per timeframe (doc 37): the label and the Stage A vote; the details (run, volatility, ATR, bar times,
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
    const voteTxt = !v ? "" : `Stage A: ${v.vote === "bull" ? "bullish vote"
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
      `<small>Stage A ${Bias.VERSION} · ${bias.config.mode === "ALL" ? "All agree" : "Majority"} of ${bias.config.tfs.join(" · ")} · labels below: ${src}</small>` +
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
const CMD = { key: "xau", NAMES: { xau: "GOLD", xag: "SILVER", natgas: "NATGAS", cl: "CRUDE", btc: "BTC", eth: "ETH" } };
const ARW = { up: "▲", turning_up: "↗", neutral: "↔", turning_down: "↘", down: "▼", na: "·" };
const CLK_KEY = "sentinel.clockzone";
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
  el.hidden = mt.score == null;
  if (el.hidden) return;
  const cls = mt.score >= 25 ? "up" : mt.score <= -25 ? "down" : "";
  const tfs = ["1D", "4H", "1H", "30M", "15M"].map((tf) => { const r = rows.find((x) => x.tf === tf); return `${tf}${ARW[r ? r.dir : "na"]}`; }).join(" ");
  el.className = `biasribbon ${cls}`;
  el.innerHTML = `<b class="${cls}">${cls === "up" ? "▲" : cls === "down" ? "▼" : "↔"} ${mt.word} ${mt.score > 0 ? "+" : ""}${mt.score}</b>` +
    `<span class="tfs">${tfs}</span><span class="mbar"><span class="mmark" style="left:${(mt.score + 100) / 2}%"></span></span>` +
    (() => { const h = Sessions.headline(S.asOf); return h.text ? `<span class="sess${h.on ? " on" : ""}">${esc(h.text)}</span>` : ""; })();
}

function sheet(id, open) {
  document.querySelectorAll(".msheet").forEach((s) => (s.hidden = s.id !== id || !open));
}

function syncChip() {
  const c = $("livechip");
  if (!c) return;
  const live = S.mode === "live", feed = $("feed"), tp = $("tickpill");
  const fstate = live ? (feed.className || "").replace(/\bfeed\b/, "").trim() : "";
  c.className = `m-only livechip${live ? " live " + fstate : ""}`;
  const d = S.day && S.day.date;
  // the clock lives in the chip (the time pill is hidden on a phone in Live): the last closed minute, IST
  // the clock lives in the chip (the time pill is hidden on a phone in Live), in the zone picked by tapping it
  const z = Sessions.ZONES[CLK.zone] || Sessions.ZONES[0];
  c.querySelector(".txt").textContent = live ? "LIVE" : `⏪ ${d ? d.slice(8, 10) + "-" + d.slice(5, 7) : "REPLAY"}`;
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
  const host = `${location.protocol}//${location.hostname}`;
  let d;
  try { d = await (await fetch("/api/markets")).json(); } catch (e) { d = { markets: [], error: String(e) }; }
  const rows = (d.markets || []).map((m) => {
    const sc = m.score, cls = sc == null ? "flat" : sc >= 25 ? "up" : sc <= -25 ? "down" : "flat";
    const px = m.price == null ? "—" : (+m.price).toLocaleString("en-IN", { maximumFractionDigits: m.dp });
    const chg = m.chg == null ? "" : `<small class="${m.chg >= 0 ? "up" : "down"}">${m.chg >= 0 ? "+" : "−"}${Math.abs(m.chg).toFixed(m.dp)} (${m.chg >= 0 ? "+" : "−"}${Math.abs(m.chg_pct).toFixed(2)}%)</small>`;
    const ps = m.position;
    const pos = ps ? `<small class="mpos ${+ps.pnl_usdt >= 0 ? "up" : "down"}" title="your open CoinDCX position">● ${ps.side === "long" ? "LONG" : "SHORT"} ${esc(ps.qty)} · ${usd(ps.pnl_usdt)}</small>` : "";
    return `<a class="msrow mkrow${m.key === CMD.key ? " cur" : ""}" href="${host}:${m.port}/"><span class="mkname"><b>${esc(m.label)}</b>${pos}</span>` +
      `<span class="mkpx">${px} ${chg}</span><span class="mkb ${cls}" title="bias meter (1D ×3 · 4H ×3 · 1H ×2 · 30M · 15M)">${sc == null ? (m.error ? "off" : "—") : `${sc >= 25 ? "▲" : sc <= -25 ? "▼" : "↔"} ${sc > 0 ? "+" : ""}${sc}`}</span></a>`;
  }).join("");
  $("mktlist").innerHTML = '<div class="mkhead"><span>Market</span><span>Price · since today\'s open</span><span>Bias</span></div>' +
    (rows || `<small class="mute">markets not available${d.error ? ": " + esc(d.error) : ""}</small>`) +
    `<a class="msrow" href="${host}:8760/"><span>⌂ Home</span><small>every market, strategy and doc</small></a>`;
}

function openMenu() {
  const pf = ($("hdr-pf-txt") || {}).textContent || "";
  const fi = ($("feedfull") || {}).innerText || "", line = ($("feedinfo") || {}).textContent || "";
  $("menulist").innerHTML =
    `<button type="button" class="msrow" data-act="pf"><span>◉ Positions · all markets</span><small>${esc(pf || "—")}</small></button>` +
    `<button type="button" class="msrow" data-act="live"><span>${S.mode === "live" ? "⏪ Replay a day" : "● Back to Live"}</span><small>${S.mode === "live" ? "calendar" : ""}</small></button>` +
    `<a class="msrow" href="${location.protocol}//${location.hostname}:8760/"><span>⌂ Home</span><small>every market, strategy and doc</small></a>` +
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
      if (!held) { CLK.zone = (CLK.zone + 1) % Sessions.ZONES.length; try { localStorage.setItem(CLK_KEY, String(CLK.zone)); } catch { /* per-viewer */ } syncChip(); }
      return;
    }
    if (e.target.id === "chipzap" && S.mode === "live") { tickToggle(); syncChip(); return; }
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
    $("regime").scrollIntoView({ behavior: "smooth", block: "start" });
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

// ---- Stage A bias (bias.js), shown in the Market context panel: the selected timeframes' labels from that panel's own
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
  if (!BI) { $("biasctl").innerHTML = '<small class="mute">Stage A bias unavailable: restart the viewer to serve bias.js (the legacy context rule is shown instead).</small>'; return; }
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

// ---- Stage A liquidity taken (liquidity.js): opposite-side lq-0.5 liquidity taken / swept within the window, read
// from the page's own facts at the replay instant, checked for the Stage A bias direction. Display only. The selection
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
  if (!LQ) { $("liqout").innerHTML = '<div class="note">Stage A liquidity unavailable: restart the viewer to serve liquidity.js.</div>'; return; }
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
    `<small>Stage A bias: ${dir === "WAIT" ? "WAIT" : dir} · ${S.liq.tfs.join("/")} liq.level / liq.pool · ` +
    `${S.liq.events === "SWEEP_ONLY" ? "sweep only" : "sweep or taken"} · within ${Liq.windowTxt(S.liq.window_min)} of ${fmt(S.asOf).slice(5)}</small>` +
    '<small>Events are lq-0.5 lifecycle events stamped when they became knowable; only those at or before the replay time count. Every sweep starts with a take. A description of recorded events, not a forecast.</small>' +
    `</span></span></div></div>` +
    side("long") + side("short");
  renderChain();
}

// ---- Stage A chain (chain.js): each ez-0.1 rejection checked at its own close C — bias at C (the regime panel's rows
// at C), liquidity at C, the break that created the zone, first rejection. Results depend only on data at C, so they
// are cached per day and configuration. Display only.
function chainState() {
  const sig = JSON.stringify([S.bias, S.liq, S.mode]);
  if (S.chainDay !== S.day || S.chainSig !== sig) {
    S.chainDay = S.day; S.chainSig = sig; S.chainCache = new Map();
    S.chainCands = Liq.candidates(S.liq, S.day.facts);
  }
  return S.chainCache;
}

function biasAt(tsec) {
  const rd = regimeDay();
  const rows = MTF.rows(rd.day, tsec, { pendingTfs: rd.pendingTfs });
  return Bias.decide(S.bias, Object.fromEntries(rows.map((r) => [r.tf, { status: r.status, label: r.label === undefined ? null : r.label,
    unverified: rowUnverified(r) }])));
}

// The page's chain rule: stagea-0.2, whose last step is the ez-0.2 valid rejection (32_TRADER_DECISION_VIEW.md §4).
const CHAIN_RULE = "valid";
function chainFor(z, entry, tf) {
  if (!CH || !MT || !S.bias || !S.liq || !entry) return null;
  const p = ezPayload();
  if (!p || p.status !== "ready") return null;
  const cache = chainState(), k = `${z.key}|${entry[0]}`;
  if (!cache.has(k)) cache.set(k, Chain.evaluate(z, entry, p.zones[tf] || [], biasAt(entry[0] / 1000), S.liq, S.chainCands, CHAIN_RULE));
  return cache.get(k);
}

function chainBadge(z, entry, tf) {
  const c = chainFor(z, entry, tf);
  return c && c.pass ? ` <span class="stagea" title="Stage A chain: every step passes at this close">Stage A ✓</span>` : "";
}

function chainChecklist(z, entry, tf) {
  const c = chainFor(z, entry, tf);
  if (!c) return "";
  return `<div class="mtfgroup">Stage A · ${c.version} · rejection ${fmt(c.at_ms / 1000).slice(11, 16)} · ${c.pass ? "passes" : "stops at " + c.failed.replace("_", " ")}</div>` +
    `<table class="chainsteps">${c.steps.map((x) => `<tr><td class="${x.pass ? "ok" : "no"}">${x.pass ? "✓" : "✗"} ${x.step.replace("_", " ")}</td><td>${esc(x.reason)}</td></tr>`).join("")}</table>`;
}

// The entry timeframe's rejections closing this day up to the clock: the ones that pass every step, and where the
// others stop.
function renderChain() {
  const el = $("chainout");
  if (!el) return;
  if (!CH) { el.innerHTML = '<div class="note">Stage A chain unavailable: restart the viewer to serve chain.js.</div>'; return; }
  const p = ezPayload();
  if (!S.exec || !p || p.status !== "ready") { el.innerHTML = `<small class="mute">${p && p.status === "sealed" ? esc(p.reason) : "FVG / OB rejections not loaded for this day."}</small>`; return; }
  const tf = S.exec.entry;
  const items = EZ.items(p, tf, ezClock(), EZ.KINDS).filter((it) => it.type === "rejected" && it.at_ms >= S.day.start * 1000);  // this day's closes only
  const STEPS = Chain.STEPS_BY_RULE[CHAIN_RULE];
  const fun = Object.fromEntries(STEPS.map((x) => [x, 0]));
  const pass = [];
  for (const it of items) {
    const c = chainFor(it.z, it.entry, tf);
    if (!c) continue;
    if (c.pass) pass.push([it, c]); else fun[c.failed]++;
  }
  const n2 = (v) => (+v).toFixed(DP);
  el.innerHTML =
    `<div class="mtfsum ${pass.length ? "bias long" : "bias WAIT"}"><div class="t">${pass.length ? `✓ ${pass.length} setup${pass.length === 1 ? "" : "s"} pass` : "No rejection passes"} · entry ${tf}</div>` +
    `<small>${items.length} ${tf} rejection${items.length === 1 ? "" : "s"} today up to ${fmt(ezClock()).slice(11, 16)} IST, each checked at its own close.</small></div>` +
    `<div class="chainfun">Stopped at: ${STEPS.map((x) => `${x.replace("_", " ")} <b>${fun[x]}</b>`).join(" · ")}</div>` +
    pass.slice(0, 12).map(([it, c]) => { const [, , side, entry, stop, risk] = it.entry;
      return `<div class="chainrow${it.z.key === S.ezSel ? " sel" : ""}" data-chain-ez="${esc(it.z.key)}" data-at="${it.at_ms / 1000}">` +
        `<small>${fmt(it.at_ms / 1000).slice(11, 16)}</small> <span class="ezv ${it.z.side}">${EZ.tag(it.z)}</span> ${side === "long" ? "▲ long" : "▼ short"} ` +
        `<small>entry ${n2(entry)} · stop ${n2(stop)} · risk ${n2(risk)} pts</small><small> · ${esc(c.steps[3].reason)}</small></div>`; }).join("") +
    '<small class="mtfnote">Every step uses only what was known at that rejection\'s close, with the bias and liquidity settings above. Click a setup to select its zone. A description of recorded conditions, not a forecast or an order.</small>';
  el.onclick = (e) => { const r = e.target.closest("[data-chain-ez]"); if (r) { S.ezSel = r.dataset.chainEz; render(); } };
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
  if (!EX || !S.exec || !S.day.mtf || S.day.mtf.status !== "ready" || ![S.exec.entry, S.exec.exit].includes(S.tf)) return [];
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
        color: ok ? ExecSel.INTERNAL_MARK.color : "#64748b", text });
      continue;
    }
    out.push({ time: b.t + IST, position: up !== failed ? "belowBar" : "aboveBar", shape: failed ? "circle" : up ? "arrowUp" : "arrowDown",
      color: !ok ? "#64748b" : failed ? "#94a3b8" : e.label === "MSS" ? "#e879f9" : e.label === "CHoCH" ? "#fbbf24" : up ? "#34d399" : "#fb7185",
      text: ExecSel.markerText(e, ok) });
  }
  return out;
}

// ---- P5 candidate overlay (candidates.js): the P4 opportunity ledger, read-only, as of the replay time. Replay only:
// a candidate, transition, reason or level appears only once its ledger record's time is at or before the replay
// time, so stepping back removes it again. Nothing is recomputed; a value the ledger does not hold says so. ---------
const CAND_KEY = "sentinel.candidateOverlay";
S.cf = (() => { try { return { sr: true, bo: true, ended: true, ...JSON.parse(localStorage.getItem(CAND_KEY) || "{}") }; }
  catch { return { sr: true, bo: true, ended: true }; } })();
S.cands = null; S.candErr = null; S.candSel = null; S.candMeta = null; S.candRun = null;  // run: null = newest
const runQ = (sep) => (S.candRun ? `${sep}run=${encodeURIComponent(S.candRun)}` : "");
const candTag = (id) => Candidates.STYLE[id].tag;
const px2 = (v) => (v === null || v === undefined ? "unavailable" : (+v).toFixed(DP));

async function loadCandidates(d) {
  S.cands = null; S.candErr = null;
  if (!S.candMeta || S.candMeta.error) { S.candErr = S.candMeta ? S.candMeta.error : "the candidate ledger was not loaded"; return; }
  let x;
  try { x = await (await fetch(`/api/candidates/day?date=${d}${runQ("&")}`)).json(); } catch (e) { x = { error: "the viewer server did not answer" }; }
  if (!S.day || S.day.date !== d) return;  // another day was opened meanwhile
  const why = Candidates.validate(x);
  if (why) S.candErr = why; else S.cands = x;
  if (S.cands && S.regOpen && S.regOpen.run === S.cands.run && S.cands.candidates.some((c) => c.id === S.regOpen.id)) {
    S.candSel = S.regOpen.id;
    const t = S.regOpen.t; S.regOpen = null;
    setAsOfSec(t);
    return;
  }
  render();
}

function candidateLines(cv) {
  const st = Candidates.STYLE[cv.module_id], lv = cv.levels, tag = st.tag;
  const line = (price, title, style, w = 1) => S.lines.push(candles.createPriceLine({ price: +price, color: st.color,
    lineWidth: w, lineStyle: style, axisLabelVisible: true, title }));
  if (lv.entry_zone) { line(lv.entry_zone[0], `${tag} zone`, 1); line(lv.entry_zone[1], "", 1); }
  line(lv.entry_ref, `${tag} entry ref`, 0, 2);
  line(lv.stop, `${tag} stop`, 2);
  (lv.targets || []).forEach((tg, i) => line(tg.price, `${tag} target${i ? " " + (i + 1) : ""}`, 0));
}

function renderCandidates(cv) {
  const live = S.mode === "live";
  $("candpanel").classList.toggle("off", live);
  if (live) {
    $("candengine").innerHTML = '<div class="note">Candidates come from the P4 replay ledger; they are shown in Replay only.</div>';
    $("candlist").innerHTML = ""; $("canddetail").innerHTML = ""; return;
  }
  if (S.candErr) {
    $("candengine").innerHTML = `<div class="warn">Candidate overlay unavailable: ${esc(S.candErr)}. Candles and facts are unaffected.</div>`;
    $("candlist").innerHTML = ""; $("canddetail").innerHTML = ""; return;
  }
  if (!S.cands) { $("candengine").innerHTML = '<div class="note">Loading candidates…</div>'; $("candlist").innerHTML = ""; $("canddetail").innerHTML = ""; return; }
  const cov = S.cands.covered || [];
  const a = Candidates.assessmentAt(S.cands.assessments, S.asOf);
  $("candengine").innerHTML = a ? `Engine at ${fmt(a.t).slice(11, 16)}: <b class="dec ${esc(a.decision)}">${esc(a.decision)}</b>` +
    `${a.reasons.length ? " · " + a.reasons.map(esc).join(", ") : ""}`
    : `<span class="note">No engine assessment at or before this replay time (ledger ${esc(S.cands.run)} covers ${esc((cov[0] || "").slice(0, 10))} → ${esc((cov[1] || "").slice(0, 10))}).</span>`;
  const vis = Candidates.visible(S.cands.candidates, S.asOf, S.cf);
  const rev = S.cands.reviews || {};
  $("candlist").innerHTML = vis.length ? `<table><tr><th>Candidate</th><th>Phase · state</th><th>Reason</th><th>Since</th></tr>${vis.map((v) =>
    `<tr data-cid="${esc(v.id)}" class="pick${v.id === S.candSel ? " sel" : ""}${v.terminal ? " ended" : ""}"><td><span class="tag ${candTag(v.module_id)}">${candTag(v.module_id)}</span> ${esc(v.direction)}` +
    `${rev[v.id] ? ` <span class="vd ${esc(rev[v.id].verdict)}" title="saved verdict">${esc(rev[v.id].verdict)}</span>` : ""}</td>` +
    `<td>${esc(v.phase)} · ${esc(v.state)}</td><td>${v.reason ? esc(v.reason) + (v.engine_reason ? " <small>(engine)</small>" : "") : "—"}</td>` +
    `<td>${fmt(v.since).slice(11, 16)}</td></tr>`).join("")}</table>`
    : '<div class="note">No candidate detected at or before this replay time (with the current filters).</div>';
  $("canddetail").innerHTML = candidateDetail(cv, a);
}

function candidateDetail(cv, a) {
  if (!S.candSel) return '<div class="note">Click a candidate in the list to inspect it; its levels are drawn on the chart.</div>';
  if (!cv) return '<div class="note">The selected candidate is not detected at this replay time.</div>';
  const st = Candidates.STYLE[cv.module_id], mod = S.cands.modules[cv.module_id] || {};
  const lv = cv.levels;
  const levels = lv ? `<table>
      <tr><th>as recorded</th><td>${fmt(cv.levelsAt).slice(5, 16)}</td></tr>
      <tr><th>entry ref</th><td>${px2(lv.entry_ref)}</td></tr>
      <tr><th>stop</th><td>${px2(lv.stop)} <small>(${esc(lv.stop_basis)})</small></td></tr>
      ${(lv.targets || []).map((t) => `<tr><th>target</th><td>${px2(t.price)} <small>${link(t.basis)}</small></td></tr>`).join("")}
      <tr><th>entry zone</th><td>${lv.entry_zone ? `${px2(lv.entry_zone[1])}–${px2(lv.entry_zone[0])}` : "none (market at trigger)"}</td></tr>
      <tr><th>expires at</th><td>${lv.expires_at ? fmt(ts(lv.expires_at)).slice(5, 16) : "unavailable"}</td></tr>
      <tr><th>invalidation</th><td>${(lv.invalidation || []).map((x) => esc(Object.entries(x).map(([k, v]) => `${k} ${v}`).join(" "))).join("<br>") || "none recorded"}</td></tr></table>`
    : '<div class="note">No levels recorded yet at this replay time (levels exist from AWAITING_CONFIRMATION on).</div>';
  const r = a && a.risk[cv.id];
  const risk = r ? `<table><tr><th>room</th><td>${px2(r.room)}</td></tr><tr><th>stop distance</th><td>${px2(r.stop_distance)}</td></tr>
      <tr><th>R:R gross · net</th><td>${esc(r.rr_gross_display)} · ${esc(r.rr_net_display)} <small>(truncated)</small></td></tr>
      ${r.checks.map(([n, ok, d]) => `<tr><th>${esc(n)}</th><td class="${ok ? "ok" : "bad"}">${ok ? "pass" : "fail"} <small>${esc(d)}</small></td></tr>`).join("")}</table>`
    : '<div class="note">Not computed by the engine at this instant (only for candidates with levels).</div>';
  const recs = `<table><tr><th>Time</th><th>Record</th><th>Phase · state</th><th>Reason</th></tr>${cv.seen.map((h) =>
    `<tr><td>${fmt(h.t).slice(5, 16)}</td><td>${esc(h.kind)}</td><td>${esc(h.phase)} · ${esc(h.state)}</td><td>${h.reason ? esc(h.reason) : "—"}</td></tr>`).join("")}</table>`;
  const ev = cv.evidence.length ? `<table>${cv.evidence.map((e) => `<tr><td>${esc(e.code)}</td><td>${esc(e.polarity)} · ${esc(e.kind)}</td>` +
    `<td><small>${esc(Object.entries(e.inputs || {}).map(([k, v]) => `${k} ${v}`).join(" · "))}</small></td></tr>`).join("")}</table>`
    : '<div class="note">No evidence in the latest record.</div>';
  const saved = (S.cands.reviews || {})[cv.id];
  return `<table>
      <tr><th>Module</th><td><span class="tag ${st.tag}">${st.tag}</span> ${esc(cv.module_id)}@${esc(cv.version)} <small>params ${esc(cv.params_hash)}</small></td></tr>
      <tr><th>Candidate</th><td>${esc(cv.id)}</td></tr>
      <tr><th>Direction</th><td>${esc(cv.direction)}</td></tr>
      <tr><th>Detected</th><td>${fmt(cv.detected)}</td></tr>
      <tr><th>Now</th><td>${esc(cv.phase)} · <b>${esc(cv.state)}</b>${cv.reason ? " · " + esc(cv.reason) : ""} <small>since ${fmt(cv.since).slice(11, 16)}</small></td></tr>
      <tr><th>Anchor</th><td>${cv.anchors.map(link).join("<br>")}</td></tr>
      ${cv.secondary_anchors.length ? `<tr><th>Also</th><td>${cv.secondary_anchors.map(link).join("<br>")}</td></tr>` : ""}</table>
    <h2 style="margin-top:10px">Levels at the replay time</h2>${levels}
    <h2 style="margin-top:10px">Engine risk view</h2>${risk}
    <h2 style="margin-top:10px">Ledger records up to the replay time</h2>${recs}
    <h2 style="margin-top:10px">Evidence (latest record)</h2>${ev}
    <h2 style="margin-top:10px">Your verdict on this candidate</h2>
    ${saved ? verdictState(saved) : ""}
    <div class="${saved ? "locked" : ""}"><select id="cverdict"><option value="">Verdict…</option><option value="correct">correct — matches the spec on the chart</option>
      <option value="minor">minor — mostly right, something off</option><option value="wrong">wrong — does not follow the spec</option></select>
    <textarea id="cnotes" placeholder="What is off? Note the IST time, phase and price."></textarea>
    <button class="save" id="csave">Save candidate verdict</button></div>
    <button id="cregback" title="Back to the review register">📋 Review register</button>
    <div class="note">A minor or wrong verdict flags ${esc(mod.spec_doc || "the module spec")} for follow-up; the spec itself is never changed here. Every verdict is a new file; nothing is overwritten or deleted.</div>
    <div class="note" id="csaved"></div>`;
}

async function saveCandidateReview() {
  if (S.mode === "live" || !S.candSel) return;
  const body = { candidate_id: S.candSel, date: S.day.date, verdict: $("cverdict").value, notes: $("cnotes").value,
    as_of_utc: new Date(S.asOf * 1000).toISOString(), mode: S.mode, ledger_run: S.cands.run };
  let r;
  try { r = await (await fetch("/api/candidate-review", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).json(); }
  catch (e) { r = { error: "the viewer server did not answer" }; }
  const msg = r.saved ? `Saved as ${r.saved}${r.spec_follow_up ? " · spec flagged for follow-up" : ""}` : `Not saved: ${r.error}`;
  if (r.saved || r.exists) {
    try { const d = await (await fetch(`/api/candidates/day?date=${S.day.date}&run=${encodeURIComponent(S.cands.run)}`)).json(); if (!d.error) S.cands.reviews = d.reviews; } catch (e) { /* the message below still shows */ }
    await refreshCandidateMeta();
    render();
    if (S.reg) loadRegister();
  }
  if ($("csaved")) $("csaved").textContent = msg;
}

// ---- Superseding verdicts: a correction is a new record naming the effective verdict it replaces; the original stays.
// The draft lives in S.sup (the inspector is rebuilt on every clock change). Nothing is edited or deleted. ------------
S.sup = null;
const vlabel = (v) => `<span class="vd ${esc(v)}">${esc(v)}</span>`;

function verdictHistory(saved) {
  const rows = saved.history.map((h, i) => `<tr><td>${i + 1}.</td><td>${vlabel(h.verdict)}</td>` +
    `<td>${esc((h.saved_at || "").slice(0, 16).replace("T", " "))} UTC<br><small>${esc(h.id)}</small></td>` +
    `<td>${h.notes ? esc(h.notes) : "<small>no note</small>"}${h.supersedes ? `<br><small>supersedes ${esc(h.supersedes)} · because: ${esc(h.supersede_reason || "")}</small>` : ""}</td></tr>`).join("");
  return `<details${saved.history.length > 1 ? " open" : ""}><summary>Verdict history (${saved.history.length} record${saved.history.length > 1 ? "s" : ""}, oldest first)</summary>` +
    `<table class="hist">${rows}</table></details>`;
}

function verdictState(saved) {
  if (saved.status === "conflict") {
    return `<div class="warn">The verdict history of this candidate in run ${esc(S.cands.run)} is inconsistent: ${esc(saved.problem)}. ` +
      `No verdict is treated as effective and nothing can supersede it; the owner must resolve the files.</div>${verdictHistory(saved)}`;
  }
  const open = S.sup && S.sup.id === S.candSel;
  return `<div class="warn">Effective verdict in run ${esc(S.cands.run)}: ${vlabel(saved.verdict)} (${esc(saved.saved_at.slice(0, 16))} UTC)` +
    `${saved.notes ? ` — ${esc(saved.notes)}` : ""}. Verdicts are write-once: an ordinary save never replaces it; a correction is a separate superseding verdict.</div>` +
    verdictHistory(saved) + (open ? supersedeForm(saved) :
      `<button id="csupopen" title="Record a correction as a new record that replaces this verdict; the original is kept">Supersede verdict…</button>`);
}

function supersedeForm(saved) {
  const d = S.sup, opt = (v, t) => `<option value="${v}"${d.verdict === v ? " selected" : ""}>${t}</option>`;
  return `<div class="supform"><b>Supersede verdict</b> — replaces <code>${esc(saved.file)}</code> with a new record; the original stays on file.
    <select id="snverdict">${opt("", "New verdict…")}${opt("correct", "correct")}${opt("minor", "minor")}${opt("wrong", "wrong")}</select>
    <textarea id="snnotes" placeholder="Note for the new verdict (optional)">${esc(d.notes)}</textarea>
    <textarea id="snreason" placeholder="Why is the earlier verdict being corrected? (required)">${esc(d.reason)}</textarea>
    <div class="preview" id="snpreview">${supPreview(saved)}</div>
    <label><input type="checkbox" id="snconfirm"${d.confirm ? " checked" : ""}> I confirm this new verdict replaces the current one</label><br>
    <button id="snsubmit"${supReady() ? "" : " disabled"}>Record superseding verdict</button> <button id="csupcancel">Cancel</button>
    <div class="note" id="snmsg"></div></div>`;
}

const supReady = () => !!(S.sup && S.sup.verdict && S.sup.reason.trim() && S.sup.confirm);

function supPreview(saved) {
  const d = S.sup;
  return `Current: ${vlabel(saved.verdict)}${saved.notes ? ` “${esc(saved.notes)}”` : ""} → Proposed: ${d.verdict ? vlabel(d.verdict) : "<i>choose a verdict</i>"}` +
    `${d.notes.trim() ? ` “${esc(d.notes.trim())}”` : ""}<br>Reason: ${d.reason.trim() ? esc(d.reason.trim()) : "<i>required</i>"}`;
}

function supInput(e) {
  if (!S.sup || !["snverdict", "snnotes", "snreason", "snconfirm"].includes(e.target.id)) return;
  S.sup.verdict = $("snverdict").value; S.sup.notes = $("snnotes").value; S.sup.reason = $("snreason").value;
  S.sup.confirm = $("snconfirm").checked;
  const saved = (S.cands.reviews || {})[S.candSel];
  if (saved) $("snpreview").innerHTML = supPreview(saved);
  $("snsubmit").disabled = !supReady();
}

async function submitSupersede() {
  const saved = (S.cands.reviews || {})[S.candSel];
  if (S.mode === "live" || !saved || !supReady()) return;
  const body = { candidate_id: S.candSel, date: S.day.date, verdict: S.sup.verdict, notes: S.sup.notes.trim(),
    supersede_reason: S.sup.reason.trim(), supersedes: saved.file, confirm: true,
    as_of_utc: new Date(S.asOf * 1000).toISOString(), mode: S.mode, ledger_run: S.cands.run };
  $("snsubmit").disabled = true;
  let r;
  try { r = await (await fetch("/api/candidate-review/supersede", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).json(); }
  catch (e) { r = { error: "the viewer server did not answer" }; }
  if (r.saved) S.sup = null;
  try { const d = await (await fetch(`/api/candidates/day?date=${S.day.date}&run=${encodeURIComponent(S.cands.run)}`)).json(); if (!d.error) S.cands.reviews = d.reviews; } catch (e) { /* the message below still shows */ }
  await refreshCandidateMeta();
  render();
  if (S.reg) loadRegister();
  const msg = r.saved ? `Recorded ${r.saved}, superseding ${r.supersedes}.` : `Not recorded: ${r.error}`;
  if (r.saved && $("csaved")) $("csaved").textContent = msg;
  else if ($("snmsg")) $("snmsg").textContent = msg;
}

async function refreshCandidateMeta() {
  try { S.candMeta = await (await fetch(`/api/candidates/meta${runQ("?")}`)).json(); } catch (e) { S.candMeta = { error: "the viewer server did not answer" }; }
  const m = S.candMeta;
  if (m.error) { $("canddays").innerHTML = '<option value="">Candidate days unavailable</option>'; $("candfollow").innerHTML = ""; return; }
  $("candrun").innerHTML = (m.runs || [{ run: m.run, modules: Object.entries(m.modules).map(([k, v]) => `${k}@${v.version}`) }]).map((r) =>
    `<option value="${esc(r.run)}"${r.run === m.run ? " selected" : ""}>${esc(r.run)} · ${esc(r.modules.map((x) => x.split("@")[1]).join(" + "))}</option>`).join("");
  const byDay = Object.fromEntries(m.days.map((r) => [r.date, r]));
  const opt = (d) => { const r = byDay[d] || {}; return `<option value="${d}">${d} · ${r.detected || 0} cand · ${r.setups || 0} setup${r.setups === 1 ? "" : "s"}${r.sr_setups ? ` (sr ${r.sr_setups})` : ""}</option>`; };
  $("canddays").innerHTML = '<option value="">Candidate review days…</option>' +
    `<optgroup label="Suggested (~10)">${m.suggested.map(opt).join("")}</optgroup>` +
    `<optgroup label="Every day with candidates">${m.days.map((r) => opt(r.date)).join("")}</optgroup>`;
  const f = Object.entries(m.reviews.spec_follow_up || {});
  $("candfollow").innerHTML = f.length ? `<div class="warn">Spec follow-up: ${f.map(([doc, xs]) => `${esc(doc.split("/").pop())} — ${xs.length} candidate${xs.length > 1 ? "s" : ""} marked minor/wrong`).join("; ")}. Review the spec; nothing was changed automatically.</div>` : "";
}

function stepCandidateEvent(dir) {
  if (!S.cands || S.mode === "live") return;
  const times = Candidates.eventTimes(S.cands.candidates, S.cf).filter((t) => t >= S.day.start && t <= S.day.end);
  const t = dir > 0 ? Candidates.next(times, S.asOf) : Candidates.prev(times, S.asOf);
  if (t === null) { $("pickmsg").textContent = `No ${dir > 0 ? "later" : "earlier"} candidate event on ${S.day.date}.`; return; }
  $("pickmsg").textContent = "";
  setAsOfSec(t);
}

async function initCandidates() {
  document.querySelectorAll("[data-cf]").forEach((c) => {
    c.checked = S.cf[c.dataset.cf] !== false;
    c.onchange = () => { S.cf[c.dataset.cf] = c.checked; try { localStorage.setItem(CAND_KEY, JSON.stringify(S.cf)); } catch { /* convenience only */ } render(); };
  });
  $("candprev").onclick = () => stepCandidateEvent(-1);
  $("candnext").onclick = () => stepCandidateEvent(1);
  $("canddays").onchange = (e) => e.target.value && loadDay(e.target.value);
  $("canddetail").addEventListener("input", supInput);
  $("canddetail").addEventListener("change", supInput);
  $("candrun").onchange = async (e) => {  // another P4 run: its own candidates, ids and verdicts; the clock stays
    S.candRun = e.target.value; S.candSel = null;
    await refreshCandidateMeta();
    if (S.day && S.mode !== "live") loadCandidates(S.day.date);
  };
  $("candlist").onclick = (e) => { const r = e.target.closest("[data-cid]"); if (!r) return; S.candSel = r.dataset.cid === S.candSel ? null : r.dataset.cid; render(); };
  $("canddetail").onclick = (e) => {
    if (e.target.id === "csave") return saveCandidateReview();
    if (e.target.id === "cregback") return openRegister();
    if (e.target.id === "csupopen") { S.sup = { id: S.candSel, verdict: "", notes: "", reason: "", confirm: false }; return render(); }
    if (e.target.id === "csupcancel") { S.sup = null; return render(); }
    if (e.target.id === "snsubmit") return submitSupersede();
    const a = e.target.closest("[data-id]"); if (!a) return; e.preventDefault(); S.sel = a.dataset.id; render();
  };
  initRegister();
  await refreshCandidateMeta();
}

// ---- P6 Trade Review (SIM-OW-1; p6review.js, served by /api/p6/trades): the five review trades of the immutable P6
// run. Selecting one opens its UTC day with the replay clock at the close of the entry candle; Jump to exit advances
// the clock to the exit candle's close. Everything shown is masked until the replay time reaches it. Owner results are
// append-only records (POST /api/p6/review); the run itself is never written. ------------------------------------
const P6 = typeof P6R !== "undefined";
S.p6 = null; S.p6Err = null; S.p6Sel = null; S.p6q = ""; S.p6Draft = null;
const p6T = (sec) => (sec === null ? '<span class="masked">after replay time</span>' : esc(fmt(sec).slice(5, 16)));
const p6P = (v) => (v === null || v === undefined ? '<span class="masked">—</span>' : esc((+v).toFixed(DP)));
const p6Label = { pass: "Pass", discrepancy: "Discrepancy", unable_to_verify: "Unable to verify" };

async function initP6() {
  if (!P6) { S.p6Err = "restart the viewer to serve p6review.js"; return renderP6(); }
  try {
    const x = await (await fetch("/api/p6/trades")).json();
    if (x.error) S.p6Err = x.error; else S.p6 = x;
  } catch (e) { S.p6Err = "the viewer server did not answer"; }
  $("p6q").oninput = (e) => { S.p6q = e.target.value; renderP6(); };
  $("p6list").onclick = (e) => { const r = e.target.closest("[data-p6]"); if (r) openP6(r.dataset.p6); };
  $("p6prev").onclick = () => stepP6(-1);
  $("p6next").onclick = () => stepP6(1);
  $("p6entry").onclick = () => S.p6Sel && openP6(S.p6Sel, "entry");
  $("p6exit").onclick = () => S.p6Sel && openP6(S.p6Sel, "exit");
  $("p6p4").onchange = toggleP6P4;
  $("p6detail").addEventListener("input", p6DraftInput);
  $("p6detail").addEventListener("change", p6DraftInput);
  $("p6detail").onclick = (e) => { if (e.target.id === "p6save") saveP6Review(); };
  renderP6();
}

// Open a review trade at the close of its entry (or exit) candle: its UTC day, the 1M chart, the clock set there.
async function openP6(id, which = "entry") {
  const t = S.p6 && S.p6.trades.find((x) => x.id === id);
  if (!t) return;
  S.p6Sel = id;
  const j = P6R.jump(t, which);
  if ($("p6p4").checked) {
    if (S.candRun !== S.p6.ledger_run) { S.candRun = S.p6.ledger_run; await refreshCandidateMeta(); }
    S.regOpen = { run: S.p6.ledger_run, id, t: j.at };  // the P5 register's hook: select it once candidates load
  }
  if (S.tf !== "1M") { S.tf = "1M"; tabs(); }
  if (S.mode === "live" || !S.day || S.day.date !== j.day) { if (!(await loadDay(j.day, j.at))) return; }
  else { if ($("p6p4").checked) S.candSel = id; S.regOpen = null; setAsOfSec(j.at); }
  try {  // the entry candle in view, with an hour of context before it
    chart.timeScale().setVisibleRange({ from: t.entry.at - 3600 + IST, to: Math.max(j.at, t.entry.close) + 900 + IST });
  } catch (e) { /* the default fit stays */ }
  $("pickmsg").textContent = which === "exit" ? `P6 review: the clock is at the close of ${t.id}'s exit candle.`
    : `P6 review: the clock is at the close of ${t.id}'s entry candle; use Jump to exit to advance to its exit.`;
}

function stepP6(dir) {
  if (!S.p6) return;
  const id = P6R.step(P6R.filter(S.p6.trades, S.p6q), S.p6Sel, dir);
  if (id === null) { $("pickmsg").textContent = `No ${dir > 0 ? "next" : "previous"} P6 review trade in the list.`; return; }
  openP6(id);
}

async function toggleP6P4() {
  if (!S.p6Sel || !S.day) return render();
  if (!$("p6p4").checked) { S.candSel = null; return render(); }
  if (S.candRun !== S.p6.ledger_run) {
    S.candRun = S.p6.ledger_run; await refreshCandidateMeta();
    S.regOpen = { run: S.p6.ledger_run, id: S.p6Sel, t: S.asOf };
    return loadCandidates(S.day.date);
  }
  S.candSel = S.p6Sel; render();
}

function p6DraftInput(e) {
  if (!S.p6Sel || !["p6result", "p6notes"].includes(e.target.id)) return;
  S.p6Draft = S.p6Draft && S.p6Draft.id === S.p6Sel ? S.p6Draft : { id: S.p6Sel, result: "", notes: "" };
  S.p6Draft[e.target.id === "p6result" ? "result" : "notes"] = e.target.value;
}

async function saveP6Review() {
  const d = S.p6Draft && S.p6Draft.id === S.p6Sel ? S.p6Draft : null;
  if (!d || !d.result) { $("p6msg").textContent = "Choose Pass, Discrepancy or Unable to verify first."; return; }
  let x;
  try {
    x = await (await fetch("/api/p6/review", { method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ run: S.p6.run, candidate: d.id, result: d.result, notes: d.notes }) })).json();
  } catch (e) { x = { error: "the viewer server did not answer" }; }
  if (x.error) { $("p6msg").textContent = `Not saved: ${x.error}`; return; }
  S.p6.reviews[d.id] = x.history; S.p6Draft = null;
  render();
  $("p6msg").textContent = `Saved as a new record (${x.saved}); earlier records are kept.`;
}

function renderP6() {
  if (!$("p6panel")) return;
  const live = S.mode === "live";
  $("p6panel").classList.toggle("off", live);
  if (S.p6Err || !S.p6) {
    $("p6status").innerHTML = S.p6Err ? `P6 Trade Review unavailable: ${esc(S.p6Err)}. Candles, facts and candidates are unaffected.`
      : "Loading the P6 review trades…";
    $("p6list").innerHTML = ""; $("p6detail").innerHTML = ""; return;
  }
  const r = S.p6;
  $("p6status").innerHTML = `<span class="pending">Owner verification pending.</span> ${esc(r.status)} Run <b>${esc(r.run)}</b> ` +
    `(${esc(r.sim_version)}, ${esc(r.variant)} variant, module book; sim.jsonl ${esc(r.sim_sha256.slice(0, 12))}… hash-verified). ` +
    `Values appear only once the replay time reaches them.${live ? " Replay only." : ""}`;
  const list = P6R.filter(r.trades, S.p6q);
  $("p6list").innerHTML = list.length ? `<table><tr><th>Trade</th><th>Dir</th><th>Setup</th><th>Entry</th><th>Exit</th><th>Reason</th>` +
    `<th>Fill</th><th>Stop</th><th>Target</th><th>Exit px</th><th>Review</th></tr>${list.map((t) => {
      const v = P6R.view(t, S.asOf), rev = P6R.latest(r.reviews, t.id), tag = Candidates.STYLE[t.module_id].tag;
      return `<tr data-p6="${esc(t.id)}" class="pick${t.id === S.p6Sel ? " sel" : ""}"><td><span class="tag ${tag}">${tag}</span> ${esc(t.id.slice(0, 8))}</td>` +
        `<td>${esc(t.direction)}</td><td>${esc(fmt(t.C).slice(0, 16))}</td><td>${p6T(v.entry_at)}</td><td>${p6T(v.exit_at)}</td>` +
        `<td>${v.exit_reason === null ? '<span class="masked">—</span>' : esc(v.exit_reason)}</td><td>${p6P(v.entry_price)}</td>` +
        `<td>${p6P(v.stop)}</td><td>${p6P(v.target)}</td><td>${p6P(v.exit_price)}</td>` +
        `<td>${rev ? `<span class="vd">${esc(p6Label[rev.result])}</span>` : '<span class="masked">pending</span>'}</td></tr>`;
    }).join("")}</table>` : '<div class="note">No review trade matches the search.</div>';
  const t = S.p6Sel && r.trades.find((x) => x.id === S.p6Sel);
  if (!t) { $("p6detail").innerHTML = '<div class="note">Select a trade: its day opens at the close of the entry candle (1M).</div>'; return; }
  const v = P6R.view(t, S.asOf), h = r.reviews[t.id] || { records: [], errors: [] };
  const d = S.p6Draft && S.p6Draft.id === t.id ? S.p6Draft : { result: "", notes: "" };
  const row = (k, val) => `<tr><td>${k}</td><td>${val}</td></tr>`;
  $("p6detail").innerHTML = `<table>` +
    row("Trade (= P4 candidate)", `${esc(t.id)} · ${esc(t.book)} · ${esc(t.module)} · ${esc(t.direction)}`) +
    row("Source records", `P6 ${esc(r.run)} record #${t.sim_seq} · P4 ${esc(r.ledger_run)} ledger seq ${t.ledger_seq}`) +
    row("SETUP (C) / decision (A)", `${esc(fmt(t.C))} / ${esc(fmt(t.A).slice(11))}`) +
    row("P6 stop level / target", `${p6P(v.stop)} / ${p6P(v.target)}`) +
    row("P6 entry (fill at the eligible open)", v.entry_at === null ? '<span class="masked">after replay time</span>'
      : `${esc(fmt(v.entry_at))} · ${p6P(v.entry_price)}`) +
    row("P6 exit", v.exit_at === null ? '<span class="masked">after replay time — use Jump to exit</span>'
      : `${esc(fmt(v.exit_at))} candle · ${p6P(v.exit_price)} · ${esc(v.exit_reason)} · ${v.bars_held} bars`) +
    row("P6 result (gross / net at fee + 0.10)", v.gross_r === null ? '<span class="masked">after replay time</span>'
      : `${esc((+v.gross_r).toFixed(2))}R / ${esc((+v.net_r).toFixed(2))}R`) +
    `</table><div class="note">Expected from the immutable P6 run, not an observation. The P4 setup levels (P4 entry ref = the ` +
    `confirming close) are drawn only with "show P4 setup levels" and keep their P4 labels.</div>` +
    `<div style="margin-top:6px"><b>Your chart check</b> (append-only; every save is a new record)</div>` +
    `<select id="p6result"><option value="">Result…</option>${r.results.map((x) =>
      `<option value="${x}"${d.result === x ? " selected" : ""}>${p6Label[x]}</option>`).join("")}</select>` +
    `<textarea id="p6notes" placeholder="What the chart shows; the evidence for a discrepancy">${esc(d.notes)}</textarea>` +
    `<button id="p6save">Save review record</button> <span id="p6msg"></span>` +
    `<div style="margin-top:6px">${h.records.length ? `<table><tr><th>Saved (UTC)</th><th>Result</th><th>Notes</th></tr>${h.records.slice().reverse().map((x, i) =>
      `<tr><td>${esc(x.saved_at.slice(0, 19))}${i === 0 ? " <b>(latest)</b>" : ""}</td><td>${esc(p6Label[x.result])}</td><td>${esc(x.notes)}</td></tr>`).join("")}</table>`
      : '<div class="note">No review record yet for this trade.</div>'}` +
    `${h.errors.length ? `<div class="warn">${h.errors.length} unreadable record(s) ignored: ${h.errors.map((x) => esc(x.record)).join(", ")}</div>` : ""}</div>`;
}

// ---- P5 review register: every candidate of a run with its verdict (read-only aggregation of the ledger and the
// write-once verdict files, served by /api/candidates/register). Rows open the candidate in Replay. ----------------
S.reg = null; S.regRun = null; S.regOpen = null;

function regFilter(rows) {
  const mod = $("regmod").value, verd = $("regverd").value, setup = $("regsetup").value, q = $("regq").value.trim().toLowerCase();
  return rows.filter((r) => (!mod || r.module_id === mod) && (!verd || verd.split(",").includes(r.verdict))
    && (!setup || (setup === "setup") === (r.setup_at !== null))
    && (!q || r.id.includes(q) || fmt(r.detected).slice(0, 10).includes(q)));
}

function renderRegister() {
  if (!S.reg) return;
  if (S.reg.error) { $("regcounts").innerHTML = `<span class="warn">Register unavailable: ${esc(S.reg.error)}</span>`; $("regtable").innerHTML = ""; return; }
  const c = S.reg.counts, rows = regFilter(S.reg.rows);
  const mods = Object.entries(c.by_module).map(([m, x]) => `${candTag(m)} ${x.reviewed}/${x.total}`).join(" · ");
  $("regcounts").innerHTML = `Run <b>${esc(S.reg.run)}</b> (${esc(Object.values(S.reg.modules).join(" + "))}) · <b>${c.total}</b> candidates · ` +
    `<b>${c.reviewed}</b> reviewed · <b>${c.unreviewed}</b> unreviewed · correct <b>${c.correct}</b> · minor <b>${c.minor}</b> · wrong <b>${c.wrong}</b>` +
    ` · corrected <b>${c.superseded}</b>${c.conflict ? ` · <span class="bad">conflict <b>${c.conflict}</b></span>` : ""}` +
    ` · ${c.setups} reached SETUP · by module ${mods} · showing ${rows.length}`;
  $("regtable").innerHTML = rows.length ? `<table><tr><th>Verdict</th><th>Module</th><th>Candidate</th><th>Dir</th><th>Detected (IST)</th>` +
    `<th>Outcome</th><th>Note</th><th>Reviewed (UTC)</th></tr>${rows.map((r) =>
      `<tr class="row" data-rid="${esc(r.id)}"><td><span class="vd ${esc(r.verdict)}"${r.problem ? ` title="${esc(r.problem)}"` : ""}>${esc(r.verdict)}</span>` +
      `${r.history_len > 1 && r.verdict !== "conflict" ? ` <span class="sup" title="${r.history_len} records: corrected ${r.history_len - 1}×">↻${r.history_len - 1}</span>` : ""}</td>` +
      `<td><span class="tag ${candTag(r.module_id)}">${candTag(r.module_id)}</span> ${esc(r.version)}</td><td>${esc(r.id)}</td><td>${esc(r.direction)}</td>` +
      `<td>${fmt(r.detected).slice(0, 16)}</td><td>${r.setup_at !== null ? "★ SETUP · " : ""}${esc(r.final_state)}` +
      `${r.final_reason ? ` <small>${esc(r.final_reason)}</small>` : ""}</td><td class="note">${esc(r.notes || "")}</td>` +
      `<td>${r.saved_at ? esc(r.saved_at.slice(0, 16).replace("T", " ")) : ""}</td></tr>`).join("")}</table>`
    : '<div class="note">No candidate matches these filters.</div>';
}

async function loadRegister() {
  const run = S.regRun || (S.cands && S.cands.run) || (S.candMeta && S.candMeta.run) || "";
  try { S.reg = await (await fetch(`/api/candidates/register${run ? `?run=${encodeURIComponent(run)}` : ""}`)).json(); }
  catch (e) { S.reg = { error: "the viewer server did not answer" }; }
  if (!S.reg.error) S.regRun = S.reg.run;
  const runs = (S.candMeta && S.candMeta.runs) || [];
  $("regrun").innerHTML = runs.map((r) => `<option value="${esc(r.run)}"${r.run === S.regRun ? " selected" : ""}>${esc(r.run)} · ` +
    `${esc(r.modules.map((x) => x.split("@")[1]).join(" + "))}</option>`).join("");
  renderRegister();
}

function openRegister() {
  if (S.mode === "live") { $("pickmsg").textContent = "The review register works in Replay (candidates come from the P4 replay ledger)."; return; }
  $("regpop").classList.add("open");
  loadRegister();
}

// A row: switch the candidate panel to the row's run, open the day of its last record, select it there.
async function openRegisterRow(id) {
  const r = S.reg && S.reg.rows.find((x) => x.id === id);
  if (!r) return;
  $("regpop").classList.remove("open");
  if (S.candRun !== S.reg.run) { S.candRun = S.reg.run; await refreshCandidateMeta(); }
  S.regOpen = { run: S.reg.run, id: r.id, t: r.last_t };
  const day = Replay.dayOf(r.last_t - 1);
  if (S.day && S.day.date === day && S.mode !== "live") { S.candSel = null; loadCandidates(day); }
  else if (!(await loadDay(day))) { S.regOpen = null; }
  $("pickmsg").textContent = `Opened ${r.id} (${r.version}) from the register at its last ledger record; step back to watch it form.`;
}

function initRegister() {
  $("candreg").onclick = openRegister;
  $("regclose").onclick = () => $("regpop").classList.remove("open");
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") $("regpop").classList.remove("open"); });
  for (const id of ["regmod", "regverd", "regsetup"]) $(id).onchange = renderRegister;
  $("regq").oninput = renderRegister;
  $("regrun").onchange = (e) => { S.regRun = e.target.value; loadRegister(); };
  $("regtable").onclick = (e) => { const row = e.target.closest("[data-rid]"); if (row) openRegisterRow(row.dataset.rid); };
}

// ---- Chart type and indicators (indicators.js): Candles or Line, and EMA overlays of the closed candles of the shown
// timeframe. Display only; the choice is a per-viewer convenience (localStorage).
const STYLE_KEY = "sentinel.chartStyle";
function loadStyle() {
  try {
    const raw = JSON.parse(localStorage.getItem(STYLE_KEY));
    if (raw && (raw.type === "candles" || raw.type === "line")) return { type: raw.type, inds: Ind.load(raw.inds), fema: Ind.femaLoad(raw.fema) };
  } catch { /* default */ }
  return { type: "candles", inds: Ind.load(null), fema: [] };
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
    femaSeries[i].applyOptions({ color: c.color, lineWidth: c.width, visible: c.on, lineType: fsec > chartSec ? 1 : 0, title: "" });
    femaSeries[i].setData(c.on ? Ind.femaLine(femaPoints(c, from - fsec, to), data, chartSec, S.asOf, IST) : []);
  });
  for (let i = list.length; i < femaSeries.length; i++) { femaSeries[i].applyOptions({ visible: false }); femaSeries[i].setData([]); }
}
function saveStyle() { try { localStorage.setItem(STYLE_KEY, JSON.stringify(S.style)); } catch { /* per-viewer only */ } }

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
    indSeries[i].applyOptions({ color: Ind.PALETTE[i], visible: cfg.on, title: "" });  // no name on the chart (owner, 2026-10-27); the ⚙ Chart menu names it
    indSeries[i].setData(cfg.on ? Ind.series(cfg, closed) : []);
  });
  for (let i = S.style.inds.length; i < indSeries.length; i++) { indSeries[i].applyOptions({ visible: false }); indSeries[i].setData([]); }
  renderFema(data);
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
    femaMenu();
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
function scheduleDraw() { if (!drawRaf) drawRaf = requestAnimationFrame(() => { drawRaf = 0; drawDrawings(); }); }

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
    if (sel) for (const h of g.handles) { ctx.fillStyle = "#0b1220"; ctx.strokeStyle = "#e6edf7"; ctx.lineWidth = 1.5; ctx.beginPath(); ctx.arc(h.x, h.y, 4.5, 0, 2 * Math.PI); ctx.fill(); ctx.stroke(); }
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
// fixed range, which then squashes the candles into a flat line (owner, 16 Nov 2026).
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
      `<small>${hm(it.at_ms)}</small> ✓ rejected ${name} <small>close ${n(entry)} · stop ${n(stop)} · risk ${n(risk)} pts · ${side === "long" ? "▲ long" : "▼ short"}</small>${move}${chainBadge(z, it.entry, tf)}</div>`;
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
      : "none yet"}</td></tr></table>` + chainChecklist(z, ents[ents.length - 1], z.tf) +
    `<div class="note">Rejection: ${esc(p.rule)}. Entry reference = that close; stop = zone far edge ${z.side === "bull" ? "−" : "+"} ${esc(p.stop_buffer)} points. ` +
    `Price points from this feed (CoinDCX); a broker's prices may differ, so use the risk distance from your own fill. Display only — no orders.</div>`;
}

function ezLines() {
  if (!EZOK || !S.ezSel) return;
  const p = ezPayload();
  if (!p || p.status !== "ready") return;
  const t = ezClock(), z = Object.values(p.zones).flat().find((r) => r.key === S.ezSel);
  if (!z || !EZ.visible(z, t) || !(S.exec.zones || []).includes(z.kind.toUpperCase())) return;
  const color = z.side === "bull" ? "#38bdf8" : "#f472b6", style = z.kind === "fvg" ? 2 : 0;
  const line = (price, c, title, st = 0, w = 1) => S.lines.push(candles.createPriceLine({ price: +price, color: c, lineWidth: w,
    lineStyle: st, axisLabelVisible: true, title }));
  line(z.top, color, `EZ ${z.tf} ${EZ.tag(z)}`, style);
  line(z.bottom, color, "", style);
  const ents = EZ.entries(z, t), x = ents[ents.length - 1];
  if (x) { line(x[3], "#fde047", `EZ entry ${x[2]}`, 0, 2); line(x[4], "#f43f5e", `EZ stop (${p.stop_buffer} beyond)`, 2, 2); }
}

// On the entry / exit timeframe's chart. Trading view: only setups where every Stage A step passes (stagea-0.2), on the
// entry timeframe. Analysis view: per zone created by a structure move, its ez-0.2 valid rejections ("✓ Rejection") and
// its first ez-0.1 rejection ("R1"); later ones are collapsed into the hover (all are shown for the selected zone).
function ezMarkers(barAt, trading = false) {
  if (!EZOK || !S.exec || ![S.exec.entry, S.exec.exit].includes(S.tf)) return [];
  const out = [], n2 = (v) => (+v).toFixed(DP);
  for (const it of ezItems(S.tf)) {
    const sel = it.z.key === S.ezSel, up = it.z.side === "bull";
    if (trading) {
      if (!SBR_ON || S.tf !== S.exec.entry || it.type !== "rejected") continue;
      const c = chainFor(it.z, it.entry, S.tf);
      const b = c && c.pass ? barAt(it.at_ms / 1000) : null;
      if (!b) continue;
      const [, , side, entry, stop, risk] = it.entry;
      out.push({ time: b.t + IST, position: up ? "belowBar" : "aboveBar", color: "#fde047", shape: up ? "arrowUp" : "arrowDown",
        text: side === "long" ? "SBR ▲" : "SBR ▼",  // SBR (formerly Stage A), an experiment (doc 74)
        tip: `Stage A setup (${c.version}): ${c.steps[4].reason} · entry ${n2(entry)} · stop ${n2(stop)} · risk ${n2(risk)} pts` });
      continue;
    }
    if (it.type === "touch" || !(sel || it.move)) continue;
    const b = barAt(it.at_ms / 1000);
    if (!b) continue;
    if (it.type === "zone") {
      if (sel) out.push({ time: b.t + IST, position: "inBar", color: "#fde047", shape: "circle", text: "Valid from here",
        tip: `${EZ.tag(it.z)} ${it.z.tf}: the zone became valid (confirmed) on this candle` });
      continue;
    }
    const q = it.entry[7], valid = !!q && q[0] === "VALID", n = it.entry[6];
    if (!sel && !valid && n !== 1) continue;
    const all = EZ.entries(it.z, ezClock()).length;
    out.push({ time: b.t + IST, position: up ? "belowBar" : "aboveBar", color: valid ? "#fde047" : "#94a3b8", shape: "square",
      text: valid ? "✓ Rejection" : `R${n}`,
      tip: `${it.z.tf} ${EZ.tag(it.z)} ${n2(it.z.bottom)}–${n2(it.z.top)}: ${valid ? "valid rejection (ez-0.2)" : `close-outside ${n} of ${all} (ez-0.1, not a valid rejection)`}` +
        ` — ${CH ? Chain.qualityReason(q) : ""}` });
  }
  return out;
}

// ---- Trader decision view (tradeview.js; 32_TRADER_DECISION_VIEW.md). Trading view: the Stage A entry zones
// as boxes from the candle that made them, liquidity near price, valid setups only, and one decision with its levels.
// Analysis view: every fact, zones as named boxes, merged markers. Hover any box, line or marker for what it is.
// Display only — nothing here detects, decides for the trader or places an order.
function liqTip(f, st, label) {
  const what = f.kind === "liq.pdh" ? "previous-day high: buy-side liquidity" : f.kind === "liq.pdl" ? "previous-day low: sell-side liquidity"
    : f.kind === "liq.pool" ? `equal ${f.side === "buy_side" ? "highs" : "lows"} pool: ${f.side === "buy_side" ? "buy" : "sell"}-side liquidity`
    : `${f.side === "buy_side" ? "buy-side liquidity above (stops of shorts)" : "sell-side liquidity below (stops of longs)"}`;
  return `${label} ${(+f.price).toFixed(DP)}: ${what} · ${st} · confirmed ${fmt(ts(f.confirmed_at)).slice(11, 16)} IST`;
}

function liqLevels() {
  return S.day.facts.filter((f) => !isZone(f) && stateAt(f, S.asOf) === "active").map((f) => ({ price: f.price,
    side: f.kind === "liq.pdh" ? "buy_side" : f.kind === "liq.pdl" ? "sell_side" : f.side, label: MT ? MTF.factTag(f) : f.kind }));
}

// Stage A entry zones at the clock (doc 32 §3): entry-timeframe FVG / OB, active, near price, whose first four chain
// steps pass now; the newest stagea-0.2 setup of the day; and, when there is no entry zone, the furthest step reached.
// SBR (formerly Stage A) was removed from every view on 13 Nov 2026 (owner): it is now a research experiment
// (research_sbr_2026-11-13, doc 74). The Trading view keeps liquidity near price and your position; a strategy chosen
// later will add its own signals there.
const SBR_ON = false;

function tvState() {
  if (!SBR_ON) { S.tvZones = []; S.tvWhy = null; S.tvSetup = null; S.tvFresh = false; return; }
  const r = tvCompute(ezClock(), S.ref, S.atr15);
  S.tvZones = r.zones; S.tvWhy = r.why; S.tvSetup = r.setup; S.tvFresh = r.fresh;
}

// The Stage A picture at instant t (s): entry zones near `ref` (within 3 x `atr`), the furthest step reached when
// there are none, and the newest setup of the day closed by t. Reads only rows known at t, so it is the same for a
// past instant (the journal's "system at entry") as it was live.
function tvCompute(t, ref, atr) {
  const out = { zones: [], why: null, setup: null, fresh: false };
  if (!CH || !MT || !EZOK || !S.exec || !S.bias || !S.liq) return out;
  const p = ezPayload();
  if (!p || p.status !== "ready") return out;
  const tf = S.exec.entry, T = t * 1000;
  const rows = (p.zones[tf] || []).filter((z) => EZ.visible(z, t));
  chainState();
  const bias = biasAt(t);
  let best = null;
  for (const z of rows) {
    const st = EZ.state(z, t);
    if (EZ.ENDED.includes(st) || st === "FULLY_MITIGATED" || !TV.near(+z.bottom, +z.top, ref, atr)) continue;
    const c = Chain.evaluate(z, TV.probe(z, T), rows, bias, S.liq, S.chainCands, CHAIN_RULE);
    if (TV.isEntryZone(c)) { out.zones.push({ z, c, ob: Chain.moveOb(z, rows, T) }); continue; }
    const i = c.steps.findIndex((x) => !x.pass);
    if (!best || i > best.i) best = { i, step: c.steps[i].step, reason: c.steps[i].reason };
  }
  out.zones.sort((a, b) => Math.abs((+a.z.top + +a.z.bottom) / 2 - ref) - Math.abs((+b.z.top + +b.z.bottom) / 2 - ref));
  out.why = best || (bias.direction === "WAIT" ? { step: "bias", reason: bias.reason }
    : { step: "zone", reason: `no active ${tf} FVG / OB near price` });
  for (const it of EZ.items(p, tf, t, EZ.KINDS)) {  // newest first
    if (it.type !== "rejected" || it.at_ms < S.day.start * 1000) continue;
    const c = chainFor(it.z, it.entry, tf);
    if (c && c.pass) { out.setup = { it, c }; break; }
  }
  const eb = (S.day.bars[tf] || []).filter((b) => b.ct <= t);
  out.fresh = !!out.setup && eb.length > 0 && out.setup.it.at_ms / 1000 >= eb[eb.length - 1].ct;
  out.bias = bias;
  return out;
}

// The newest setup's entry, stop and next-liquidity target, unless a zone is selected (ezLines draws that one).
function tvLines() {
  if (!S.tvSetup || S.ezSel) return;
  const [, , side, entry, stop] = S.tvSetup.it.entry, tg = TV.target(side, entry, liqLevels());
  const line = (price, color, title, style = 0) => S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: 2,
    lineStyle: style, axisLabelVisible: true, title }));
  line(entry, "#fde047", `Entry ${side}`);
  line(stop, "#f43f5e", "Stop", 2);
  if (tg) line(tg.price, "#22c55e", `Target · ${tg.label}`, 1);
  S.lineTips.push({ price: +entry, tip: `Entry reference: the setup candle's close ${(+entry).toFixed(DP)}` },
    { price: +stop, tip: `Stop: beyond the zone's far edge ${(+stop).toFixed(DP)}` });
  if (tg) S.lineTips.push({ price: +tg.price, tip: `First target: the next opposite-side liquidity, ${tg.label} ${(+tg.price).toFixed(DP)}` });
}

// Trading view markers: the structure break that created each entry zone.
function tvMarkers(barAt) {
  const out = [];
  for (const { z, ob } of S.tvZones || []) {
    if (!ob || ob.tf !== S.tf) continue;
    const b = barAt(ob.confirmed_ms / 1000);
    if (!b) continue;
    const up = ob.side === "bull", lab = (ob.attributes || {}).break_label || "break";
    out.push({ time: b.t + IST, position: up ? "belowBar" : "aboveBar", color: up ? "#34d399" : "#fb7185", shape: up ? "arrowUp" : "arrowDown",
      text: `${lab} ${up ? "▲" : "▼"}`, tip: `${lab} ${up ? "up" : "down"}: the structure break that created the ${EZ.tag(z)} entry zone` });
  }
  return out;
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
  if (w > ctx.measureText(o.label).width + 6) ctx.fillText(o.label, x + 3, h >= 11 ? y + 2 : y - 11);
  S.hoverBoxes.push({ x, y, w, h, tip: o.tip, zone: o.zone || null });
}

function drawTvBoxes(ctx, X, right, paneW) {
  const hm = (ms) => fmt(ms / 1000).slice(11, 16), trading = S.view === "trading";
  if (trading) {
    for (const { z, ob } of S.tvZones || []) {
      const lf = TV.life(z, EZ.events(z, ezClock()), tfSeconds(z.tf)), st = EZ.state(z, ezClock()).replaceAll("_", " ").toLowerCase();
      const n = EZ.entries(z, ezClock()).length;
      tvBox(ctx, X, right, paneW, { start: lf.start, end: lf.end, top: z.top, bottom: z.bottom, rgb: TV.RGB[z.side],
        alpha: st === "active" ? 0.16 : 0.1, dash: z.kind === "fvg", hl: z.key === S.ezSel || z.key === S.tvHl, valid_ms: lf.valid_ms, zone: z,
        origin: z.tf === S.tf ? lf.origin : null, label: `Entry zone · ${TV.zoneLabel(z, DP, hm)} · ${st}`,
        tip: `Stage A entry zone: ${TV.zoneLabel(z, DP, hm)} (formed ${hm(z.formed_ms)}, valid from ${hm(z.confirmed_ms)} IST) · ${st}` +
          `${n ? ` · price closed outside it ${n}×` : ""} · created by ${ob ? `${(ob.attributes || {}).break_label || "a break"} ${ob.tf} ${hm(ob.confirmed_ms)}` : "a structure break"}` +
          ` · waiting for a valid rejection candle` });
    }
    const su = S.tvSetup;  // the zone that delivered the newest setup (no longer waiting once rejected)
    if (su && !(S.tvZones || []).some(({ z }) => z.key === su.it.z.key)) {
      const z = su.it.z, lf = TV.life(z, EZ.events(z, ezClock()), tfSeconds(z.tf));
      tvBox(ctx, X, right, paneW, { start: lf.start, end: lf.end, top: z.top, bottom: z.bottom, rgb: TV.RGB[z.side], alpha: 0.2,
        dash: z.kind === "fvg", hl: true, valid_ms: lf.valid_ms, origin: z.tf === S.tf ? lf.origin : null,
        label: `Setup zone · ${TV.zoneLabel(z, DP, hm)}`,
        tip: `The zone of the setup at ${hm(su.it.at_ms)} IST: ${TV.zoneLabel(z, DP, hm)} (valid from ${hm(z.confirmed_ms)} IST) · ${su.c.steps[4].reason}` });
    }
    return;
  }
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
    if ((EZ.ENDED.includes(st) || st === "FULLY_MITIGATED") && z.key !== S.ezSel) continue;
    if (!TV.near(+z.bottom, +z.top, S.ref, S.atr15) && z.key !== S.ezSel) continue;
    const lf = TV.life(z, EZ.events(z, t), tfSeconds(z.tf)), n = EZ.entries(z, t).length;
    tvBox(ctx, X, right, paneW, { start: lf.start, end: lf.end, top: z.top, bottom: z.bottom, rgb: TV.RGB[z.side], alpha: 0.07,
      dash: z.kind === "fvg", hl: z.key === S.ezSel || z.key === S.tvHl, valid_ms: lf.valid_ms, origin: lf.origin, zone: z,
      label: `${TV.zoneLabel(z, DP, hm)} · ${st.replaceAll("_", " ").toLowerCase()}`,
      tip: `ez-0.1 ${TV.zoneLabel(z, DP, hm)} · ${st.replaceAll("_", " ").toLowerCase()}${n ? ` · closed outside ${n}×` : ""}` });
  }
}

// The decision card and the "On this chart" list (side panel, both views).
function renderTrade() {
  const el = $("tvout");
  if (!el) return;
  if (!TVOK) { el.innerHTML = '<div class="note">Trading view unavailable: restart the viewer to serve tradeview.js.</div>'; return; }
  const sw = $("viewsw");
  sw.dataset.view = S.view; sw.textContent = S.view === "trading" ? "Trading view" : "Analysis view";
  if (S.view !== "trading") tvState();  // the card is the same in both views
  $("tvsbr").hidden = !SBR_ON;
  const tf = S.exec ? S.exec.entry : "—", n2 = (v) => (+v).toFixed(DP), hm = (ms) => fmt(ms / 1000).slice(11, 16);
  const p = ezPayload();
  S.tvDec = null;
  if (!S.exec || !p || p.status !== "ready") {
    el.innerHTML = `<div class="tvcard NONE"><div class="t">Decision unavailable</div><small>${p && p.status === "sealed" ? esc(p.reason) : "FVG / OB zones not loaded for this day yet."}</small></div>`;
    return;
  }
  const d = TV.decision({ setup: S.tvSetup, fresh: S.tvFresh, zones: S.tvZones.map((x) => x.z), why: S.tvWhy, tf });
  S.tvDec = { ...d, tf };  // the trade deck's one-line verdict (doc 73)
  let body = "";
  if (S.tvSetup) {
    const [, , side, entry, stop, risk] = S.tvSetup.it.entry, tg = TV.target(side, entry, liqLevels());
    const r = tg ? Math.abs(+tg.price - +entry) / +risk : null;
    body += `<table class="tvlev"><tr><td>${d.state === "ENTER" ? "Setup" : "Last setup"}</td><td>${hm(S.tvSetup.it.at_ms)} IST · ${EZ.tag(S.tvSetup.it.z)} ${S.tvSetup.it.z.tf}</td></tr>` +
      `<tr><td>Entry</td><td>${n2(entry)} <small>(setup close)</small></td></tr><tr><td>Stop</td><td>${n2(stop)} <small>risk ${n2(risk)} pts</small></td></tr>` +
      `<tr><td>Target</td><td>${tg ? `${n2(tg.price)} <small>${esc(tg.label)} · ${r.toFixed(1)} R</small>` : "<small>no opposite-side liquidity beyond the entry</small>"}</td></tr></table>` +
      `<details class="why"><summary>Setup steps (${S.tvSetup.c.steps.length} ✓)</summary>` +
      `<table class="chainsteps">${S.tvSetup.c.steps.map((x) => `<tr><td class="ok">✓ ${x.step.replace("_", " ")}</td><td>${esc(x.reason)}</td></tr>`).join("")}</table></details>`;
  }
  // compact (doc 37): one line per entry zone, its step reason in the tooltip; the decision's note cut to two lines,
  // in full in its tooltip
  if (S.tvZones.length) {
    body += `<div class="mtfgroup">Entry zones (${tf}) · waiting for a valid rejection</div>` + S.tvZones.map(({ z, c }) =>
      `<div class="tvzone pick${z.key === S.ezSel ? " sel" : ""}" data-tvz="${esc(z.key)}" title="${esc(`formed ${hm(z.formed_ms)} IST · ${c.steps[3].reason}`)}"><span class="ezv ${z.side}">${EZ.tag(z)}</span> ` +
      `${n2(z.bottom)}–${n2(z.top)} <small>formed ${hm(z.formed_ms)}</small></div>`).join("");
  }
  const lines = (S.lineTips || []).length, marks = S.markTips ? S.markTips.size : 0;
  el.innerHTML = `<div class="tvcard ${d.state}" title="${esc(`${d.title}\n${d.note}`)}"><div class="t">${esc(d.title)}</div><small class="clamp">${esc(d.note)}</small>` +
    '<small class="expbadge">🧪 SBR is an experiment: no backtest verdict yet (doc 74). Not an instruction.</small></div>' + body;
  // the legend is reference, not decision: it sits behind the ⓘ in the card's title (doc 37)
  $("tvlegend").innerHTML = `<div class="mtfgroup">On this chart</div><div class="tvlegend">` +
    `<div><i class="sw" style="background:rgba(${TV.RGB.bull},.5)"></i> bullish zone <i class="sw" style="background:rgba(${TV.RGB.bear},.5)"></i> bearish zone ` +
    `<small>(dashed = FVG, solid = OB; ▾ = became valid; dotted outline = the candle that made it)</small></div>` +
    `<div><i class="sw" style="background:#fb923c"></i> buy-side <i class="sw" style="background:#2dd4bf"></i> sell-side <i class="sw" style="background:#c084fc"></i> previous day ` +
    `<small>liquidity · ${lines} line${lines === 1 ? "" : "s"}</small></div>` +
    `<div><small>${S.view === "trading" ? `${S.tvZones.length} entry zone${S.tvZones.length === 1 ? "" : "s"} · ${marks} marker${marks === 1 ? "" : "s"} · objects beyond 3 × ATR(15M) of price hidden` : `${marks} marker${marks === 1 ? "" : "s"} (same candle merged)`}. Hover anything on the chart for what it is.</small></div></div>` +
    `<small class="mtfnote">Stage A ${Chain.VERSIONS[CHAIN_RULE]} with the bias and liquidity settings of the panels below; each step reads only what was known at its time. A description of recorded conditions, not a forecast or an order.</small>`;
  el.onclick = (e) => { const r = e.target.closest("[data-tvz]"); if (r) { S.ezSel = S.ezSel === r.dataset.tvz ? null : r.dataset.tvz; render(); } };
  el.onmouseover = (e) => { const r = e.target.closest("[data-tvz]"); const k = r ? r.dataset.tvz : null; if (k !== S.tvHl) { S.tvHl = k; scheduleSessions(); } };
}

function initTradeView() {
  const sw = $("viewsw");
  if (!TVOK || !sw) return;
  sw.hidden = false;
  sw.onclick = () => {
    S.view = TV.view(S.view === "trading" ? "analysis" : "trading");
    render();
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
    try { localStorage.setItem(TMODE_KEY, S.tmode); } catch { /* per-viewer convenience only */ }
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
  const f = S.mode === "live" && S.day.forming && S.day.forming["1M"];
  const b = f || (S.day.bars["1M"] || []).filter((x) => x.ct <= S.asOf).pop();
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
    line(pos.avg, "#3b82f6", "", 0, 2);
    S.lineTips.push({ price: pos.avg, tip: `Your open ${t.direction} #${t.id}: ${pos.open} @ ${n(pos.avg)} (average entry) · ${esc(t.strategy)}` });
    if (t.target != null) { line(t.target, "#22c55e", "TP", 2); S.lineTips.push({ price: +t.target, tip: `Take profit ${n(t.target)} (journal #${t.id})` }); }
    if (t.stop != null) { line(t.stop, "#ef4444", "SL", 2); S.lineTips.push({ price: +t.stop, tip: `Stop loss ${n(t.stop)} (journal #${t.id}; the time it was set is not recorded)` }); }
  }
  const t = S.jn.sel;
  if (!t || t.opened_ms > now || JN.position(t, now).open) return;
  const e = t.legs.find((l) => l.kind === "entry");
  if (e) { line(e.price, "#22d3ee", `Your entry ${n(e.price)}`, 2); S.lineTips.push({ price: +e.price, tip: `Your entry fill ${n(e.price)} (journal #${t.id})` }); }
  if (t.stop != null) { line(t.stop, "#f43f5e", "Your stop", 2); S.lineTips.push({ price: +t.stop, tip: `Your stop ${n(t.stop)} — the time it was set is not recorded` }); }
  if (t.target != null) { line(t.target, "#22c55e", "Your target", 2); S.lineTips.push({ price: +t.target, tip: `Your target ${n(t.target)}` }); }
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
      top.fillStyle = "#2563eb"; top.fillRect(x0, y - h / 2, wq, h);
      top.fillStyle = "#f8fafc"; top.fillRect(x0 + wq, y - h / 2, wm, h);
      top.strokeStyle = "#2563eb"; top.lineWidth = 1; top.strokeRect(x0 + 0.5, y - h / 2 + 0.5, wq + wm, h);
      top.fillStyle = "#ffffff"; top.fillText(qty, x0 + 8, y + 0.5);
      top.fillStyle = pnl == null ? "#475569" : pnl >= 0 ? "#16a34a" : "#dc2626"; top.fillText(money, x0 + wq + 8, y + 0.5);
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
    ctx.strokeStyle = `rgba(34,211,238,${sel ? 1 : 0.7})`; ctx.lineWidth = sel ? 2 : 1;
    ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
    const label = `#${t.id} ${t.direction.toUpperCase()} ${+t.planned_quantity || ""} · ${JN.money(pos.realized)} ${t.currency}${t.legs.some((l) => l.fees_pending) ? " before fees" : ""}`;
    ctx.fillStyle = "rgba(34,211,238,1)"; ctx.fillText(label, a + 3, ye + 3);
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
    if (e && TVOK) {
      const at = Math.floor(e.at_ms / 1000);
      const atr = TV.atr((S.day.bars["15M"] || []).filter((b) => b.ct <= at));
      const c = tvCompute(at, +e.price, atr), d = TV.decision({ setup: c.setup, fresh: c.fresh, zones: c.zones.map((x) => x.z), why: c.why, tf: S.exec ? S.exec.entry : "" });
      html += `<div class="mtfgroup">System at your entry (${hm(e.at_ms)}, ${S.exec ? S.exec.entry : ""} entry timeframe)</div>` +
        `<div class="tvcard ${d.state}"><div class="t">${esc(d.title)}</div><small>${esc(d.note)}</small>` +
        `${c.bias ? `<br><small>Bias: ${esc(c.bias.direction)} — ${esc(c.bias.reason)}</small>` : ""}</div>`;
    }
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

// ---- Alerts (34_ALERTS.md): the page side. The alert loop (alerts/__main__.py) checks Stage A setups, price levels and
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
  b.innerHTML = rows.slice(0, 3).map((r, i) => `<div>🔔 ${esc(r.text)}${r.kind === "health" || r.kind === "test" ? ""
    : ` <button type="button" data-albanner="${i}">show</button>`}</div>`).join("") + '<small>click to close</small>';
  b.hidden = false;
  clearTimeout(S.al.bannerTimer);
  S.al.bannerTimer = setTimeout(() => (b.hidden = true), 30000);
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
  const n = (v) => (+v).toFixed(DP), p = S.acct.position;
  const line = (price, color, title, style, width = 1) => S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: width,
    lineStyle: style, axisLabelVisible: true, title }));
  const inJournal = acctPositionInJournal();
  if (p && inJournal) {
    // the journal draws its own stop / target; CoinDCX's real triggers are drawn too unless the journal shows the same
    // level (a synced trade often has none: then these were missing from the chart — owner 13-11-2026)
    const jt = JNOK && ((S.jn && S.jn.trades) || []).find((t) => t.imported_from === "coindcx_futures" && JN.position(t, S.asOf * 1000).open);
    const same = (a, b) => a != null && b != null && (+a).toFixed(DP) === (+b).toFixed(DP);
    if (p.take_profit && !same(jt && jt.target, p.take_profit)) { line(p.take_profit, "#22c55e", "TP", 2); S.lineTips.push({ price: +p.take_profit, tip: `CoinDCX take profit ${n(p.take_profit)} (whole position)` }); }
    if (p.stop_loss && !same(jt && jt.stop, p.stop_loss)) { line(p.stop_loss, "#ef4444", "SL", 2); S.lineTips.push({ price: +p.stop_loss, tip: `CoinDCX stop loss ${n(p.stop_loss)} (whole position)` }); }
    if (p.liquidation) { line(p.liquidation, "#f97316", "Liq", 1); S.lineTips.push({ price: +p.liquidation, tip: `CoinDCX liquidation price ${n(p.liquidation)}` }); }
  } else if (p) {
    line(p.entry, "#3b82f6", "", 0, 2);
    S.lineTips.push({ price: +p.entry, tip: `CoinDCX: your open ${p.side} ${p.qty} @ ${n(p.entry)} (average entry) · ${p.leverage}× · ${p.margin}-margined` });
    if (p.take_profit) { line(p.take_profit, "#22c55e", "TP", 2); S.lineTips.push({ price: +p.take_profit, tip: `CoinDCX take profit ${n(p.take_profit)} (whole position)` }); }
    if (p.stop_loss) { line(p.stop_loss, "#ef4444", "SL", 2); S.lineTips.push({ price: +p.stop_loss, tip: `CoinDCX stop loss ${n(p.stop_loss)} (whole position)` }); }
    if (p.liquidation) { line(p.liquidation, "#f97316", "Liq", 1); S.lineTips.push({ price: +p.liquidation, tip: `CoinDCX liquidation price ${n(p.liquidation)}` }); }
  }
  const tpsl = new Set([p && p.take_profit, p && p.stop_loss].filter(Boolean).map((v) => (+v).toFixed(DP)));
  // lots (38): each lot's entry, and its name on its own SL / TP orders; typed levels dotted
  const pr = S.pf && (S.pf.positions || []).find((x) => x.pair === S.acct.pair);
  const lots = pr && (pr.lots || []).length && (pr.lots.length > 1 || pr.lots.some((l) => l.split)) ? pr.lots : [];
  const lotOf = new Map();
  for (const l of lots) {
    line(l.entry, "#60a5fa", `Lot ${l.name} ${l.qty}`, 1, 1);
    S.lineTips.push({ price: +l.entry, tip: `Lot ${l.name}: ${l.side} ${l.qty} @ ${n(l.entry)} · open ${usd(l.pnl_usdt)}` });
    for (const o of [l.sl, l.tp, ...(l.extra || [])]) if (o && o.id) lotOf.set(o.id, l.name);
    if (l.sl_source === "manual") { line(l.stop_loss, "#ef4444", `Lot ${l.name} SL (typed)`, 1); S.lineTips.push({ price: +l.stop_loss, tip: `Lot ${l.name} stop typed in Sentinel: there is NO stop order on CoinDCX` }); }
    if (l.tp_source === "manual") { line(l.take_profit, "#22c55e", `Lot ${l.name} TP (typed)`, 1); S.lineTips.push({ price: +l.take_profit, tip: `Lot ${l.name} target typed in Sentinel: no order on CoinDCX` }); }
  }
  for (const o of S.acct.orders) {  // a position's own TP / SL are already drawn above
    if (!o.level || (o.whole_position && tpsl.has((+o.level).toFixed(DP)))) continue;
    const ln = lotOf.get(o.id);
    line(o.level, "#a78bfa", `${ln ? `Lot ${ln} ` : ""}${o.name} ${o.side.toUpperCase()}${o.qty ? " " + o.qty : ""}`, 2);
    S.lineTips.push({ price: +o.level, tip: `CoinDCX open order: ${o.name} ${o.side} ${o.whole_position ? "whole position" : o.qty} at ${n(o.level)} (${o.status})` });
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
    out.push({ time: b.t + IST, position: buy ? "belowBar" : "aboveBar", color: buy ? "#3b82f6" : "#f97316",
      shape: buy ? "arrowUp" : "arrowDown", text: `${buy ? "B" : "S"} ${f.qty}`,
      tip: `CoinDCX fill: ${f.side.toUpperCase()} ${f.qty} @ ${n(f.price)} · fee ${f.fee} · ${fmt(f.at_ms / 1000).slice(5, 19)} IST` +
        `${f.pieces > 1 ? ` (${f.pieces} pieces of one order)` : ""}${f.maker ? " · maker" : ""}` });
  }
  return out;
}

// The position chip (quantity | open P&L), like the journal's and the CoinDCX app's, on the entry line.
function drawAccountChip(fg) {
  if (!acctLive() || !S.acct.position || acctPositionInJournal()) return;  // the journal draws its own chip
  const p = S.acct.position, y = candles.priceToCoordinate(+p.entry), px = jnPrice();
  if (y === null) return;
  const pnl = acctPnl(p, px), qty = `${p.side === "short" ? "−" : ""}${p.qty}`;
  const money = pnl == null ? "—" : `${pnl >= 0 ? "+" : "−"}${Math.abs(pnl).toFixed(2)} USDT`;
  const paneW = chart.timeScale().width();
  fg.save();
  fg.font = "600 12px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
  const x0 = Math.max(8, Math.round(paneW * 0.08)), h = 22, wq = fg.measureText(qty).width + 16, wm = fg.measureText(money).width + 16;
  fg.fillStyle = "#2563eb"; fg.fillRect(x0, y - h / 2, wq, h);
  fg.fillStyle = "#f8fafc"; fg.fillRect(x0 + wq, y - h / 2, wm, h);
  fg.strokeStyle = "#2563eb"; fg.lineWidth = 1; fg.strokeRect(x0 + 0.5, y - h / 2 + 0.5, wq + wm, h);
  fg.fillStyle = "#ffffff"; fg.fillText(qty, x0 + 8, y + 0.5);
  fg.fillStyle = pnl == null ? "#475569" : pnl >= 0 ? "#16a34a" : "#dc2626"; fg.fillText(money, x0 + wq + 8, y + 0.5);
  fg.restore();
  S.hoverBoxes.push({ x: x0, y: y - h / 2, w: wq + wm, h, tip: `CoinDCX: your open ${p.side} ${p.qty} @ ${(+p.entry).toFixed(DP)}` +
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
S.stab = (() => { try { return localStorage.getItem(STAB_KEY) || "now"; } catch { return "now"; } })();

function applySideTab() {
  const tab = TVOK && S.view === "trading" ? "now" : S.stab;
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
}

// The open position in one or two lines: CoinDCX's in Live mode, else the journal's at the clock.
function renderPos() {
  const el = $("poscard");
  if (!el || !S.day) return;
  const n = (v) => (+v).toFixed(DP), px = jnPrice();
  let p = null;
  if (acctLive() && S.acct.position) {
    const a = S.acct.position;
    p = { side: a.side, qty: +a.qty, entry: +a.entry, stop: a.stop_loss, target: a.take_profit, liq: a.liquidation, cur: "USDT",
      wallet: a.margin || "INR", acct: true };
    const jt = JNOK && S.jn && (S.jn.trades || []).find((t) => t.imported_from === "coindcx_futures" && JN.position(t, S.asOf * 1000).open);
    if (jt) p.opened = jt.opened_ms;
  } else if (JNOK && S.jn && S.jn.trades) {
    const now = S.asOf * 1000;
    for (const t of S.jn.trades) {
      const pos = JN.position(t, now);
      if (pos.open) { p = { side: t.direction, qty: pos.open, entry: pos.avg, stop: t.stop, target: t.target, liq: null, cur: t.currency, id: t.id, opened: t.opened_ms }; break; }
    }
  }
  S.posNow = null;
  el.hidden = true;  // the trade deck under the chart shows the open position now (doc 73 step 2)
  if (!p) { renderDeck(); return; }
  // CoinDCX's own position: the header's numbers (LTP, ₹ at its rate, ROE on margin), so card, drawer and app agree
  const row = acctLive() && S.acct.position && S.pf && (S.pf.positions || []).find((x) => x.pair === S.acct.pair);
  const sign = p.side === "long" ? 1 : -1, pnl = row && row.pnl_usdt != null ? +row.pnl_usdt : px == null ? null : sign * (px - p.entry) * p.qty;
  const pnlInr = row && row.pnl_inr != null ? +row.pnl_inr : pnl != null && S.pf && S.pf.rate ? pnl * +S.pf.rate : null;
  S.posNow = { ...p, px, pnl, pnlInr, roe: row && row.roe_pct != null ? +row.roe_pct : null };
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
const sameHost = (url) => { const u = new URL(url); u.protocol = location.protocol; u.hostname = location.hostname; return u.href; };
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
  return Number.isFinite(at) ? { id: r.id, at, tf, levels, text: r.text || "", pending: true } : null;
}

function alertBarAt(at) {
  const sec = TFS.find(([n]) => n === S.tf)[1];
  return [...bars(S.tf), ...(S.mode === "live" ? unfinished(S.tf) : [])].find((b) => b.t <= at && at < (b.ct || b.t + sec)) || null;
}

function alertMarks() {
  const m = S.al.mark, b = m && !m.pending ? alertBarAt(m.at) : null;
  return b ? [{ time: b.t + IST, position: "aboveBar", color: "#facc15", shape: "arrowDown", text: "🔔", tip: m.text }] : [];
}

function alertMarkLines() {
  const m = S.al.mark;
  if (!m) return;
  for (const p of m.levels) S.lines.push(candles.createPriceLine({ price: +p, color: "#facc15", lineWidth: 2, lineStyle: 2,
    axisLabelVisible: true, title: "🔔 alert" }));
}

function alertNote(html) {
  const b = $("alertbanner");
  if (!b) return;
  b.innerHTML = html + "<small>click to close</small>";
  b.hidden = false;
  clearTimeout(S.al.bannerTimer);
  S.al.bannerTimer = setTimeout(() => (b.hidden = true), 20000);
}

async function alertShow(r) {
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
    if (r) { m.id = r.id; m.text = r.text; S.al.sig = null; renderAlerts(); }
  }
  render();
  const b = alertBarAt(m.at), when = fmt(m.at).slice(5, 16);
  if (b) {
    // by candle count, not by time: a time window across a weekend holds almost no candles and stretches them
    const i = (S.drawn || []).findIndex((d) => d.t === b.t);
    if (i >= 0) { try { chart.timeScale().setVisibleLogicalRange({ from: i - 80, to: i + 20 }); } catch { /* none */ } }
    const off = S.mode === "live" && S.live && !S.live.open && unfinished(S.tf).some((x) => x.t === b.t);
    alertNote(`<div>🔔 ${esc(m.text)}</div><div><small>marked on the ${esc(S.tf)} candle of ${fmt(b.t).slice(5, 16)} IST` +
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
  fg.strokeStyle = "rgba(250,204,21,0.95)"; fg.lineWidth = 1.5; fg.setLineDash([5, 4]);
  fg.beginPath(); fg.moveTo(x, 0); fg.lineTo(x, paneH); fg.stroke(); fg.setLineDash([]);
  fg.font = "600 11px Inter, Segoe UI, sans-serif"; fg.textBaseline = "middle";
  const w = fg.measureText(label).width + 10, left = x + w + 4 > paneW ? x - w - 4 : x + 4, y = 40;
  fg.fillStyle = "rgba(250,204,21,0.95)"; fg.fillRect(left, y - 9, w, 18);
  fg.fillStyle = "#111827"; fg.textAlign = "left"; fg.fillText(label, left + 5, y);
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
    `<div class="alrow"><span>Send to</span><label><input type="checkbox" id="al-toast"${chk(s.toast)}> Windows</label>` +
    `<label${d.telegram ? "" : ' title="Not set up: see 34_ALERTS.md (telegram-setup)"'}><input type="checkbox" id="al-telegram"${chk(s.telegram && d.telegram)}${d.telegram ? "" : " disabled"}> Telegram${d.telegram ? "" : " (not set up)"}</label>` +
    `<label><input type="checkbox" id="al-sound"${chk(s.sound)}> chime</label></div>` +
    (SBR_ON ? `<div class="alrow"><span>Setups</span>${["1M", "3M", "5M", "15M"].map((tf) => `<label><input type="checkbox" data-alsetup="${tf}"${chk(s.setup_tfs.includes(tf))}> ${tf}</label>`).join("")}</div>` : "") +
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
  el.querySelectorAll("[data-alsetup]").forEach((c) => (c.onchange = () =>
    set({ setup_tfs: [...el.querySelectorAll("[data-alsetup]")].filter((x) => x.checked).map((x) => x.dataset.alsetup) })));
  el.querySelectorAll("[data-alsnooze]").forEach((b) => (b.onclick = () => set({ snooze_minutes: +b.dataset.alsnooze })));
  if ($("al-resume")) $("al-resume").onclick = () => set({ snooze_minutes: 0 });
  $("al-test").onclick = () => alertPost("/api/alerts/test", {}).then(() => setTimeout(loadAlerts, 3000));
  $("al-sound").onchange = (e) => { if (e.target.checked) alertChime(); set({ sound: e.target.checked }); };
  $("al-lsave").onclick = () => set({ level_near: $("al-lnear").value.trim() });
  for (const k of ["toast", "telegram", "trades", "session", "levels"]) {
    $(`al-${k}`).onchange = (e) => set({ [k === "session" ? "session_only" : k]: e.target.checked });
  }
  $("al-tsave").onclick = () => set({ near: $("al-near").value.trim(), pnl_loss: $("al-loss").value.trim(), pnl_gain: $("al-gain").value.trim() });
  if (d.ema5) {
    for (const k of ["on", "sells", "buys", "heads_up", "near_miss", "near_gaps"]) $(`al-e5-${k}`).onchange = (e) => set({ ema5: { [k]: e.target.checked } });
    $("al-e5-save").onclick = () => set({ ema5: Object.fromEntries(["near_min", "min_gap", "body_pct", "cancel", "confirm", "stop", "target", "stop_buffer", "target_r"]
      .filter((k) => $(`al-e5-${k}`)).map((k) => [k, $(`al-e5-${k}`).value.trim()])) });
    for (const k of ["stop_mode", "target_mode"]) $(`al-e5-${k}`).onchange = (e) => set({ ema5: { [k]: e.target.value } });
    if ($("al-e5-r06")) $("al-e5-r06").onclick = () => set({ ema5: { sells: true, buys: false, min_gap: "1", body_pct: "45", cancel: "0.25",
      confirm: "0.35", stop_mode: "setup", stop_buffer: "1", target_mode: "risk", target_r: "1" } });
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
  const r06 = s.sells && !s.buys && s.min_gap === "1" && s.body_pct === "45" && s.cancel === "0.25" && s.confirm === "0.35" &&
    s.stop_mode === "setup" && s.stop_buffer === "1" && s.target_mode === "risk" && s.target_r === "1";
  const sel = (k, opts) => `<select id="al-e5-${k}">${opts.map(([v, l]) => `<option value="${v}"${s[k] === v ? " selected" : ""}>${l}</option>`).join("")}</select>`;
  return `<div class="mtfgroup">EMA5 strategy signals <small class="mute">${r06 ? "rule 0.6" : "rule 0.5 · custom settings"} · gold 3M · research: never an order · <a href="/strategies?id=ema5-snapback">tracking page</a></small></div>` +
    `<div class="alrow"><label><input type="checkbox" id="al-e5-on"${chk(s.on)}> on</label>` +
    `<label><input type="checkbox" id="al-e5-sells"${chk(s.sells)}> sells</label><label><input type="checkbox" id="al-e5-buys"${chk(s.buys)}> buys</label>` +
    `<label title="A message when the return candle closes, 3 minutes before the setup can be ready"><input type="checkbox" id="al-e5-heads_up"${chk(s.heads_up)}> heads-up</label></div>` +
    `<div class="alrow">${num("min_gap", "gap >", "pts")}${num("body_pct", "body ≥", "%")}${num("cancel", "cancel", "")}${num("confirm", "confirm", "pts")}</div>` +
    `<div class="alrow"><span>stop</span>${sel("stop_mode", [["fixed", "fixed pts"], ["setup", "setup high/low ±"]])}` +
    (s.stop_mode === "setup" ? num("stop_buffer", "", "pts") : num("stop", "", "pts")) + `</div>` +
    `<div class="alrow"><span>target</span>${sel("target_mode", [["points", "fixed pts"], ["risk", "× risk"]])}` +
    (s.target_mode === "risk" ? num("target_r", "", "R") : num("target", "", "pts")) +
    `<button type="button" id="al-e5-save">Save</button>${r06 ? "" : '<button type="button" id="al-e5-r06" title="sells only · gap 1 · body 45 % · cancel 0.25 · confirm 0.35 · stop setup high + 1 · target 1 × risk">Use rule 0.6</button>'}</div>` +
    `<div class="alrow"><label title="A message when a setup would be ready if the gap filter were lower, and its result recorded here. Never in the live test"><input type="checkbox" id="al-e5-near_miss"${chk(s.near_miss)}> near-miss messages</label>` +
    `<label title="Also a message at each gap candle under the filter. Busier"><input type="checkbox" id="al-e5-near_gaps"${chk(s.near_gaps)}> every small gap</label>` +
    `${num("near_min", "from gap >", "pts")}</div>` +
    `<div class="alrow"><small>${+s.near_min >= +s.min_gap ? "Near misses are off: the from-gap value is not below the gap filter. " : ""}Near misses (not in the live test): ${(v.near_score || {}).trades || 0} trades · ${(v.near_score || {}).wins || 0} wins · ${esc((v.near_score || {}).net_pts || "0")} pts${(v.near_score || {}).open ? ` · ${v.near_score.open} open` : ""}</small></div>` +
    `<div class="alrow"><small>${status}</small></div>` +
    `<div class="alrow"><small>Live test: ${sc.trades || 0} trades · ${sc.wins || 0} wins · ${esc(sc.net_pts || "0")} pts ($${esc(sc.net_usd || "0")}, 0.40 lots, after fees)${sc.open ? ` · ${sc.open} open` : ""}</small></div>` +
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
function setupOnChart(x, selMs) {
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
      if (b) out.push({ time: b.t + IST, position, color: failed ? "#64748b" : color, shape, text, tip: `${name} ${e5Side(x)} ${e5Day(x.ret_ms)}: ${tip}` });
    };
    const side = sh ? "aboveBar" : "belowBar", far = sh ? "belowBar" : "aboveBar";
    add(x.gap.ms, side, "#f59e0b", "circle", "G", `gap candle ${e5Hm(x.gap.ms)}: the candle does not touch the EMA → ${e5Side(x)} armed`);
    add(x.ret.ms, far, "#a78bfa", "circle", `R ${x.share}%${failed ? "" : " forming"}`, `return candle closed ${n(x.ret.c)}, ${x.share}% of its body ${sh ? "below" : "above"} EMA ${n(x.ret.ema)} · ready if the next close is ${rel} ${n(x.need)}`);
    if (failed) add(x.conf.ms, far, "#64748b", "square", "✕ no confirm", `next candle closed ${n(x.conf.c)}, needed ${rel} ${n(x.need)} → setup ended, no trade`);
  }
  return out;
}

function drawWatchLevels(ctx, rows, name, X, right, paneW) {
  for (const x of rows) {
    if (x.state !== "forming" || x.ret.ms / 1000 > S.asOf) continue;
    const a = X(x.ret.ms / 1000), y = candles.priceToCoordinate(+x.need);
    if (a === null || y === null || a > paneW) continue;
    const label = `${name} ${e5Side(x)} forming · ready if the next close is ${x.side === "short" ? "≤" : "≥"} ${(+x.need).toFixed(DP)}`;
    ctx.strokeStyle = "rgba(167,139,250,0.9)"; ctx.lineWidth = 1; ctx.setLineDash([4, 3]);
    ctx.beginPath(); ctx.moveTo(a, y + 0.5); ctx.lineTo(right, y + 0.5); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = "#c4b5fd"; ctx.fillText(label, Math.max(2, Math.min(a, paneW - ctx.measureText(label).width - 4)), y - 12);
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
      if (b) out.push({ time: b.t + IST, position, color: dim ? "#64748b" : color, shape, text, tip: `EMA5 ${e5Side(x)} ${e5Day(x.entry_ms)}: ${tip}` });
    };
    const story = e5Story(x), tip = (label) => (story.find((s) => s[1] === label) || [])[2] || "";
    const side = sh ? "aboveBar" : "belowBar", far = sh ? "belowBar" : "aboveBar";
    add(x.gap.ms, side, "#f59e0b", "circle", "G", tip("Gap"));
    add(x.ret.ms, far, "#a78bfa", "circle", `R ${x.share}%`, tip("Return"));
    add(x.conf.ms, far, "#38bdf8", "circle", "C", tip("Confirm"));
    if (x.entry != null) add(x.entry_ms, side, sh ? "#f43f5e" : "#22c55e", sh ? "arrowDown" : "arrowUp",
      `${x.skipped ? "skip " : ""}${e5Side(x)} ${(+x.entry).toFixed(DP)}`, tip(e5Side(x)));
    if (x.exit_ms && x.status !== "void") add(x.exit_ms, x.status === "win" ? far : side, x.status === "win" ? "#22c55e" : "#ef4444", "square",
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
      ctx.fillStyle = "rgba(250,204,21,0.10)"; ctx.fillRect(a, 0, w, paneH);
      ctx.strokeStyle = "rgba(250,204,21,0.85)"; ctx.lineWidth = 1.5; ctx.setLineDash([5, 4]);
      ctx.strokeRect(Math.round(a) + 0.5, 1.5, Math.round(w), paneH - 3); ctx.setLineDash([]);
      const label = `${sh ? "▼" : "▲"} EMA5 ${e5Side(pick)} setup · gap ${e5Hm(pick.gap.ms)} → entry ${e5Hm(pick.entry_ms)}` +
        (pick.status === "win" || pick.status === "loss" ? ` · ${e5Pts(pick.net_pts)} pts` : "") + (pick.skipped ? " · skipped" : "");
      ctx.save(); ctx.font = "700 11px Inter, Segoe UI, sans-serif";
      const lw = ctx.measureText(label).width + 12, lx = Math.min(Math.max(a, 2), paneW - lw - 2);
      ctx.fillStyle = "rgba(250,204,21,0.95)"; ctx.fillRect(lx, paneH - 26, lw, 20);
      ctx.fillStyle = "#111827"; ctx.textBaseline = "middle"; ctx.fillText(label, lx + 6, paneH - 16); ctx.restore();
    }
  }
  for (const x of e5Shown().filter((r) => setupOnChart(r, S.e5p.sel))) {
    const sel = S.e5p.sel === x.entry_ms, gy = candles.priceToCoordinate(+x.gap_level);
    const ga = X(x.gap.ms / 1000), gb = X(x.ret.ms / 1000);
    if (gy !== null && ga !== null && gb !== null && x.gap.ms / 1000 <= S.asOf) {
      ctx.strokeStyle = `rgba(245,158,11,${sel ? 0.9 : 0.45})`; ctx.lineWidth = 1; ctx.setLineDash([3, 3]);
      ctx.beginPath(); ctx.moveTo(ga, gy + 0.5); ctx.lineTo(Math.max(gb, ga + 4), gy + 0.5); ctx.stroke(); ctx.setLineDash([]);
    }
    if (x.entry == null || x.status === "void" || x.entry_ms / 1000 > S.asOf) continue;
    const done = x.exit_ms && x.exit_ms / 1000 <= S.asOf;
    const a = X(x.entry_ms / 1000), b = done ? X(x.exit_ms / 1000 + 60) : right;
    const ye = candles.priceToCoordinate(+x.entry), yt = candles.priceToCoordinate(+x.target), ys = candles.priceToCoordinate(+x.stop);
    if (a === null || b === null || ye === null || yt === null || ys === null || b < 0 || a > paneW) continue;
    const w = Math.max(b - a, 3);
    if (x.skipped) {
      ctx.strokeStyle = `rgba(148,163,184,${sel ? 0.8 : 0.35})`; ctx.setLineDash([2, 3]);
      ctx.strokeRect(a + 0.5, Math.min(yt, ys) + 0.5, w, Math.abs(yt - ys)); ctx.setLineDash([]);
    } else {
      ctx.fillStyle = `rgba(34,197,94,${sel ? 0.22 : 0.11})`; ctx.fillRect(a, Math.min(ye, yt), w, Math.abs(yt - ye));
      ctx.fillStyle = `rgba(244,63,94,${sel ? 0.22 : 0.11})`; ctx.fillRect(a, Math.min(ye, ys), w, Math.abs(ys - ye));
      ctx.strokeStyle = x.side === "short" ? "rgba(244,63,94,0.9)" : "rgba(34,197,94,0.9)"; ctx.lineWidth = sel ? 2 : 1;
      ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
      const label = `${e5Side(x)} ${done ? `${e5Pts(x.net_pts)} pts` : "open"}`;
      if (w > ctx.measureText(label).width + 6) {
        ctx.fillStyle = !done ? "#c9d6e8" : x.status === "win" ? "#4ade80" : "#f87171";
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
  const legend = '<div class="e5legend"><i style="background:#f59e0b"></i>gap <i style="background:#a78bfa"></i>return <i style="background:#38bdf8"></i>confirm ' +
    '<i style="background:#f43f5e"></i>sell <i style="background:#22c55e"></i>buy / target <i style="background:#ef4444"></i>stop · hover a marker for its candle</div>';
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
  return `<div class="mtfgroup">EMA buy 15M signals <small class="mute">${rule ? "rule 1.0" : "custom settings"} · gold 15M EMA34 · buys only · research: never an order · <a href="/strategies?id=ema-buy-15m">tracking page</a></small></div>` +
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
      if (b) out.push({ time: b.t + IST, position, color: dim ? "#64748b" : color, shape, text, tip: `EMA buy ${e5Day(x.entry_ms)}: ${tip}` });
    };
    const story = ebStory(x), tip = (label) => (story.find((s) => s[1] === label) || [])[2] || "";
    if (sel || x.status !== "skip") {
      add(x.gap.ms, "belowBar", "#f59e0b", "circle", "G", tip("Gap"));
      add(x.ret.ms, "aboveBar", "#a78bfa", "circle", `R ${x.share}%`, tip("Return"));
      add(x.conf.ms, "aboveBar", "#38bdf8", "circle", "C", tip("Confirm"));
    }
    if (x.entry == null) continue;
    if (x.status === "skip") add(x.entry_ms, "belowBar", "#fb923c", "circle", `skip ${x.ratio}×ATR`, tip("Skip"));
    else if (x.status !== "void") add(x.entry_ms, "belowBar", "#22c55e", "arrowUp", `${x.skipped ? "skip " : ""}EB BUY ${(+x.entry).toFixed(DP)}`, tip("BUY"));
    if (x.exit_ms && (x.status === "win" || x.status === "loss")) add(x.exit_ms, x.status === "win" ? "aboveBar" : "belowBar", x.status === "win" ? "#c084fc" : "#ef4444", "square", `${e5Pts(x.net_pts)}`, tip("Exit"));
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
      ctx.fillStyle = "rgba(250,204,21,0.10)"; ctx.fillRect(a, 0, w, paneH);
      ctx.strokeStyle = "rgba(250,204,21,0.85)"; ctx.lineWidth = 1.5; ctx.setLineDash([5, 4]);
      ctx.strokeRect(Math.round(a) + 0.5, 1.5, Math.round(w), paneH - 3); ctx.setLineDash([]);
      const label = `▲ EMA buy 15M setup · gap ${e5Hm(pick.gap.ms)} → entry ${e5Hm(pick.entry_ms)}` +
        (pick.status === "win" || pick.status === "loss" ? ` · ${e5Pts(pick.net_pts)} pts` : pick.status === "skip" ? ` · skipped (${pick.ratio} × ATR)` : "") + (pick.skipped ? " · not taken" : "");
      ctx.save(); ctx.font = "700 11px Inter, Segoe UI, sans-serif";
      const lw = ctx.measureText(label).width + 12, lx = Math.min(Math.max(a, 2), paneW - lw - 2);
      ctx.fillStyle = "rgba(250,204,21,0.95)"; ctx.fillRect(lx, paneH - 26, lw, 20);
      ctx.fillStyle = "#111827"; ctx.textBaseline = "middle"; ctx.fillText(label, lx + 6, paneH - 16); ctx.restore();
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
      if (yl !== null) { ctx.fillStyle = `rgba(251,146,60,${sel ? 0.16 : 0.07})`; ctx.fillRect(a, Math.min(yl, ys), w, Math.abs(ys - yl)); }
      ctx.strokeStyle = "rgba(239,68,68,0.9)"; ctx.lineWidth = sel ? 2 : 1; ctx.beginPath(); ctx.moveTo(a, ys + 0.5); ctx.lineTo(a + w, ys + 0.5); ctx.stroke();
      if (yl !== null) { ctx.strokeStyle = "rgba(251,146,60,0.95)"; ctx.setLineDash([4, 3]); ctx.beginPath(); ctx.moveTo(a, yl + 0.5); ctx.lineTo(a + w, yl + 0.5); ctx.stroke(); ctx.setLineDash([]); }
      if (sel && yl !== null) {
        ctx.fillStyle = "#fdba74"; ctx.fillText(`${S.ebp.data.settings.atr_skip} × ATR limit ${lim.toFixed(DP)}`, a + w + 4, yl - 4);
        ctx.fillStyle = "#fca5a5"; ctx.fillText(`stop ${(+x.stop).toFixed(DP)} = ${x.ratio} × ATR → skip`, a + w + 4, ys - 4);
      }
      S.hoverBoxes.push({ x: a, y: Math.min(ye, ys), w, h: Math.abs(ys - ye), tip: `EMA buy ${e5Day(x.entry_ms)} ${e5Hm(x.entry_ms)}: ${ebStory(x).slice(-1)[0][2]}` });
      continue;
    }
    const done = x.exit_ms && x.exit_ms / 1000 <= S.asOf;
    const b = done ? X(x.exit_ms / 1000 + 60) : right, yt = candles.priceToCoordinate(+x.target);
    if (b === null || yt === null || b < 0) continue;
    const w = Math.max(b - a, 3);
    if (x.skipped) {
      ctx.strokeStyle = `rgba(148,163,184,${sel ? 0.8 : 0.35})`; ctx.setLineDash([2, 3]);
      ctx.strokeRect(a + 0.5, Math.min(yt, ys) + 0.5, w, Math.abs(yt - ys)); ctx.setLineDash([]);
    } else {
      const ab = x.armed_ms && x.armed_ms / 1000 <= S.asOf ? X(x.armed_ms / 1000) : null, wb = ab !== null ? Math.max(ab - a, 3) : w;
      ctx.fillStyle = `rgba(34,197,94,${sel ? 0.22 : 0.11})`; ctx.fillRect(a, Math.min(ye, yt), wb, Math.abs(yt - ye));
      ctx.fillStyle = `rgba(244,63,94,${sel ? 0.22 : 0.11})`; ctx.fillRect(a, Math.min(ye, ys), wb, Math.abs(ys - ye));
      ctx.strokeStyle = "rgba(34,197,94,0.9)"; ctx.lineWidth = sel ? 2 : 1;
      ctx.beginPath(); ctx.moveTo(a, ye + 0.5); ctx.lineTo(a + w, ye + 0.5); ctx.stroke();
      const steps = (x.steps || []).filter(([ms]) => ms / 1000 <= S.asOf);
      if (steps.length) {
        ctx.strokeStyle = sel ? "#e9d5ff" : "rgba(192,132,252,0.85)"; ctx.lineWidth = sel ? 2 : 1.2; ctx.beginPath();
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
      if (w > ctx.measureText(label).width + 6) { ctx.fillStyle = !done ? "#c9d6e8" : x.status === "win" ? "#4ade80" : "#f87171"; ctx.fillText(label, a + 3, Math.min(ye, yt) + 2); }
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
  const legend = '<div class="e5legend"><i style="background:#f59e0b"></i>gap <i style="background:#a78bfa"></i>return <i style="background:#38bdf8"></i>confirm ' +
    '<i style="background:#22c55e"></i>buy / 1R <i style="background:#c084fc"></i>trail stop <i style="background:#ef4444"></i>stop <i style="background:#fb923c"></i>ATR skip · hover a marker for its candle</div>';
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
    const s = e.target.closest("[data-albanner]");
    if (s) { alertShow(S.al.bannerRows[+s.dataset.albanner]); return; }  // the banner turns into the mark's note
    ban.hidden = true;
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
  g.fillStyle = "#111a2c"; g.fillRect(0, 0, out.width, out.height);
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
    if (b) out.push({ time: b.t + IST, position: up ? "aboveBar" : "belowBar", color: "#fde047", shape: "square", text: "ZR" });
  }
  return out;
}

function drawZones() {
  const el = $("chart"), W = el.clientWidth, H = el.clientHeight, ctx = sizeCanvas($("zonebg"), W, H);
  S.hoverBoxes = [];
  if (!S.day || !S.drawn || !S.drawn.length || typeof Sessions === "undefined") return;
  const tsc = chart.timeScale(), paneW = tsc.width(), paneH = H - tsc.height();
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const X = (t) => Sessions.timeToX(t, S.drawn, tfSec, (i) => tsc.logicalToCoordinate(i));
  ctx.save(); ctx.beginPath(); ctx.rect(0, 0, paneW, paneH); ctx.clip();
  ctx.font = "600 9px Inter, Segoe UI, sans-serif"; ctx.textBaseline = "top";
  const right = X(S.asOf);
  if (TVOK) drawTvBoxes(ctx, X, right, paneW);
  if (JNOK) drawJnBoxes(ctx, X, right, paneW);
  drawE5Boxes(ctx, X, right, paneW, paneH);
  drawEbBoxes(ctx, X, right, paneW, paneH);
  drawWatchLevels(ctx, (S.e5p.data && S.e5p.data.watch) || [], "EMA5", X, right, paneW);
  drawWatchLevels(ctx, (S.ebp.data && S.ebp.data.watch) || [], "EMA buy", X, right, paneW);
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
  line(a.entry_ref, "#fde047", `ZSU entry ref (${a.status.toLowerCase()})`);
  line(a.stop, "#f43f5e", "ZSU stop", 2);
  if (a.target) line(a.target.price, "#38bdf8", `ZSU target ${a.target.tf}`, 2);
}

function initZones(meta) {
  const save = () => { try { localStorage.setItem(Z01_KEY, JSON.stringify(S.z01)); } catch { /* per-viewer convenience only */ } };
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
const SESS_RGB = { asia: "109,124,240", london: "45,212,191", newyork: "245,179,1", london_kz: "45,212,191", ny_kz: "245,179,1",
  ldn_ny: "192,132,252" };
const ASIA_RGB = "165,180,252";
S.sess = (() => { try { return { ...SESS_DEFAULT, ...JSON.parse(localStorage.getItem(SESS_KEY) || "{}") }; } catch { return { ...SESS_DEFAULT }; } })();
let sessRaf = 0;
function scheduleSessions() { if (!sessRaf) sessRaf = requestAnimationFrame(() => { sessRaf = 0; drawSessions(); drawZones(); drawDrawings(); }); }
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
  if (!o.on || !S.day || !S.drawn || !S.drawn.length || !clock) return;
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
    bg.setLineDash([]); bg.strokeStyle = "rgba(201,214,232,0.38)"; bg.fillStyle = "rgba(201,214,232,0.7)"; bg.font = "10px Inter, Segoe UI, sans-serif";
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
      if (txt) { fg.fillStyle = "rgba(230,237,247,0.92)"; fg.fillText(txt, a + 3, y + LH / 2); }
    }
  }
  if (o.asia) {
    fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.textBaseline = "alphabetic";
    for (const r of Sessions.asianRanges(S.day.bars["15M"] || [], from, clock)) {
      if (r.high === null) continue;
      for (const [px, name, below] of [[r.high, "Asia H", false], [r.low, "Asia L", true]]) {
        const y = candles.priceToCoordinate(+px); if (y === null) continue;
        const a = X(r.start), e = X(r.state === "complete" ? r.end : clock), z = r.extendUntil ? X(r.extendUntil) : null;
        if (a === null || e === null) continue;
        fg.strokeStyle = `rgba(${ASIA_RGB},0.95)`; fg.lineWidth = 1.5;
        fg.setLineDash(r.state === "complete" ? [] : [6, 4]);
        fg.beginPath(); fg.moveTo(a, y); fg.lineTo(e, y); fg.stroke();
        if (z !== null && z > e) { fg.setLineDash([2, 3]); fg.lineWidth = 1; fg.beginPath(); fg.moveTo(e, y); fg.lineTo(z, y); fg.stroke(); }
        fg.setLineDash([]);
        const label = `${name} ${(+px).toFixed(DP)}${r.state === "complete" ? "" : " · forming"}`, lw = fg.measureText(label).width;
        const lx = Math.min(Math.max(a + 4, 2), paneW - lw - 4);  // at the session start: clear of the fact labels on the right
        fg.fillStyle = "rgba(17,26,44,0.75)"; fg.fillRect(lx - 2, below ? y + 2 : y - 13, lw + 4, 12);
        fg.fillStyle = `rgba(${ASIA_RGB},1)`; fg.fillText(label, lx, below ? y + 12 : y - 3);
      }
    }
  }
  bg.restore(); fg.restore();
}

// The "what session is it" chip and the legend; independent of the feed state shown in the header.
function sessionStatus(clock) {
  $("sessver").textContent = Sessions.VERSION;
  if (!S.sess.on || !clock) { $("sessnow").textContent = ""; $("sesslegend").innerHTML = ""; return; }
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

function initSessions() {
  const save = () => { try { localStorage.setItem(SESS_KEY, JSON.stringify(S.sess)); } catch { /* per-viewer convenience only */ } };
  $("sess-on").checked = S.sess.on;
  document.querySelectorAll("[data-sess]").forEach((c) => (c.checked = !!S.sess[c.dataset.sess]));
  $("sess-on").onchange = (e) => { S.sess.on = e.target.checked; save(); layoutVolume(); drawSessions(); };
  document.querySelectorAll("[data-sess]").forEach((c) => (c.onchange = () => { S.sess[c.dataset.sess] = c.checked; save(); layoutVolume(); drawSessions(); }));
  hoursBoxes();
  $("hours-wk").onchange = (e) => setHours(e.target.checked ? "weekend" : "market");
  $("hours-all").onchange = (e) => setHours(e.target.checked ? "all" : $("hours-wk").checked ? "weekend" : "market");
  $("vol-on").onchange = (e) => {
    S.vol = e.target.checked;
    try { localStorage.setItem(VOL_KEY, S.vol ? "on" : "off"); } catch { /* per-viewer convenience only */ }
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

function setAsOf(v) {
  const max = (S.day.end - S.day.start) / 180;
  const i = Math.max(0, Math.min(max, v));
  $("slider").value = i;
  S.asOf = S.day.start + i * 180;
  render();
}

// Replay clock at an exact instant (a candle close), not only on the 3M slider grid.
function setAsOfSec(t) {
  S.asOf = Math.max(S.day.start, Math.min(S.day.end, t));
  $("slider").value = Math.floor((S.asOf - S.day.start) / 180);
  render();
}

// `at`: start the replay clock there instead of at the end of the day. Gated days come from the loaded snapshot
// (/api/day, unchanged); days after the gated dataset come from the live source (/api/live/day).
async function loadDay(d, at = null) {
  const src = Replay.sourceFor(d, S.meta.live.gated_last_day, S.meta.live.enabled);
  let day;
  try { day = await (await fetch(src === "live" ? `/api/live/day?date=${d}` : `/api/day?date=${d}`)).json(); }
  catch (e) { day = { error: "The viewer server did not answer; is it still running?" }; }
  if (day.error) { $("pickmsg").textContent = `Could not open ${d}: ${day.error}`; return false; }  // current view kept
  stopLive();
  S.day = deriveAll(day);
  $("livenote").classList.toggle("show", S.day.source === "live");
  S.cal = d.slice(0, 7);
  calendar();
  $("slider").max = (S.day.end - S.day.start) / 180;
  navDay(d);
  $("notes").value = ""; $("verdict").value = ""; document.querySelectorAll("[data-f]").forEach((c) => (c.checked = false));
  $("saved").textContent = "";
  S.sel = null; S.candSel = null; S.loc = null; S.zSel = null; S.ezSel = null;
  loadCandidates(d);
  loadEntryZones(d);
  if (at === null) setAsOf(+$("slider").max); else setAsOfSec(at);
  chart.timeScale().fitContent();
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
  fg.strokeStyle = "rgba(245,158,11,0.9)"; fg.lineWidth = 1.5; fg.setLineDash([6, 4]);
  fg.beginPath(); fg.moveTo(x, 0); fg.lineTo(x, paneH); fg.stroke(); fg.setLineDash([]);
  fg.font = "600 10px Inter, Segoe UI, sans-serif"; fg.fillStyle = "rgba(245,158,11,0.95)"; fg.textBaseline = "top";
  fg.textAlign = "right"; fg.fillText(`session closed ${fmt(ls.lastSessionClose).slice(5, 16)}`, x - 4, 22);
  fg.textAlign = "left"; fg.fillText("off-session →", x + 4, 22);
  fg.restore();
}

function enterLive() {
  if (!S.meta.live.enabled) { $("pickmsg").textContent = "Live view is off: " + S.meta.live.reason; return; }
  if (S.timer) $("play").click();
  stopLive();
  S.mode = "live"; S.liveFit = false; S.sel = null; S.candSel = null; S.loc = null;
  resetLiveData();
  document.body.classList.add("live");
  $("modeLive").classList.add("on"); $("modeReplay").classList.remove("on"); document.body.classList.add("is-live");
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

// The polled feed always runs underneath. Tapping the pill goes back to it alone, as it was before the live price
// (grey forming candle included), and back again; each browser remembers its choice.
const TICK_KEY = "sentinel.livePrice", tickUrlOff = () => new URLSearchParams(location.search).get("ticks") === "0";
function tickChosenOff() { try { return localStorage.getItem(TICK_KEY) === "off"; } catch { return false; } }

function tickToggle() {
  const off = !tickChosenOff();
  try { off ? localStorage.setItem(TICK_KEY, "off") : localStorage.removeItem(TICK_KEY); } catch { /* private mode: this page only */ }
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
  k.connected = !!(d && d.connected);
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
  el.title = (live ? "Forming candle and P&L move with CoinDCX's trades. Closed candles, facts and alerts stay on the settled feed."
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
    const clear = "rgba(0,0,0,0)";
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
function candleCard(k, tf) {
  const n = (v) => (+v).toFixed(DP), o = +k.o, h = +k.h, l = +k.l, c = +k.c, rng = h - l;
  const prior = bars(tf).filter((b) => b.ct <= k.ct && b.t !== k.t);
  const atr = TVOK ? TV.atr([...prior, k]) : null;
  const body = Math.abs(c - o), up = h - Math.max(o, c), dn = Math.min(o, c) - l, pct = (x) => (rng > 0 ? Math.round((100 * x) / rng) : 0);
  const dir = c > o ? "up" : c < o ? "down" : "";
  return `<div class="ccard"><div class="c1"><b>${esc(tf)}</b> ${fmt(k.t).slice(5, 16)} → ${fmt(k.ct).slice(11, 16)}${k.forming ? " <small>(forming)</small>" : ""}` +
    `<button type="button" class="cx" data-deck="unpick" title="Clear the selection">✕</button></div>` +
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
  deriveAll(S.day); render();
  const sec = TFS.find(([n]) => n === label)[1];
  const r = MT ? MTF.keepRange(prev && { from: prev.from, to: prev.to }, sec, 20, { prevLast, newLast: lastT() }) : null;
  if (!r) { chart.timeScale().fitContent(); return; }
  try { chart.timeScale().setVisibleRange(r); } catch { chart.timeScale().fitContent(); }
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
  if ($("mktbtn")) $("mktbtn").textContent = `${CMD.NAMES[CMD.key] || inst.label} ▾`;
  if (inst.key !== "xau") document.title = `${inst.label} · TradeGenome Sentinel`;
}

async function init() {
  initLayout();  // first: drawers, side tabs and open positions work while the day loads
  initChartNav();
  initTradeMarks();
  initTradeView();
  initStyle();
  initDrawings();
  S.meta = await (await fetch("/api/meta")).json();
  applyInstrument(S.meta.instrument);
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
  await initCandidates();
  await initP6();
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
  $("back").onclick = () => setAsOf(+$("slider").value - 1);
  $("fwd").onclick = () => setAsOf(+$("slider").value + 1);
  $("play").onclick = () => {
    if (S.timer) { clearInterval(S.timer); S.timer = null; $("play").innerHTML = '▶<span class="lbl"> Play</span>'; return; }
    if (+$("slider").value >= +$("slider").max) setAsOf(0);
    S.timer = setInterval(() => { if (+$("slider").value >= +$("slider").max) $("play").click(); else setAsOf(+$("slider").value + +$("speed").value); }, 250);
    $("play").innerHTML = '❚❚<span class="lbl"> Pause</span>';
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
    S.al.mark = { id: null, at: showQ, tf: q.get("tf"), levels: (q.get("levels") || "").split(",").filter((x) => x && Number.isFinite(+x)),
      text: "alert", pending: true };
    if (S.al.mark.tf && S.al.mark.tf !== S.tf && MT) selectTfFromPanel(S.al.mark.tf);
  }
  if (/^\d+$/.test(q.get("trade") || "")) await openTrade(+q.get("trade"));  // ?trade=<journal id>: Analyze in Sentinel
  // Live by default (owner 2026-10-27); Replay with ?mode=replay or a replay link (?date= / ?at= / ?zone=)
  else if (q.get("mode") !== "replay" && !q.get("date") && !q.get("at") && !q.get("zone")) enterLive();
  document.querySelector(`.hdrbtn[data-drawer="drawer-${q.get("drawer")}"]`)?.click();  // ?drawer=pf|journal|alerts: links from the home page
}
init();
