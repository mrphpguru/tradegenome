// TradeGenome Sentinel replay viewer. Everything drawn is filtered to the replay time `asOf` (epoch seconds, UTC).
const IST = 19800; // display shift only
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
const fmt = (sec) => new Date((sec + IST) * 1000).toISOString().slice(0, 16).replace("T", " ") + " IST";
const ts = (iso) => Math.floor(Date.parse(iso) / 1000);

const chart = LightweightCharts.createChart($("chart"), {
  layout: { background: { type: "solid", color: "transparent" }, textColor: "#c9d6e8" },  // #chartwrap paints #111a2c under the session layer
  grid: { vertLines: { color: "#1a2438" }, horzLines: { color: "#1a2438" } },
  timeScale: { timeVisible: true, secondsVisible: false, borderColor: "#1e2a40" },
  rightPriceScale: { borderColor: "#1e2a40" },
  crosshair: { mode: 0 },
});
const candles = chart.addCandlestickSeries({
  upColor: "#22c55e", downColor: "#ef4444", borderVisible: false, wickUpColor: "#22c55e", wickDownColor: "#ef4444",
});
// Volume as CoinDCX reports it (summed from 1M; a candle with any unknown minute volume has none), in its own strip
// under the candles and above the session labels. Display only.
const volume = chart.addHistogramSeries({ priceScaleId: "vol", priceFormat: { type: "volume" }, lastValueVisible: false,
  priceLineVisible: false });
const VOL_KEY = "sentinel.volume";
S.vol = (() => { try { return localStorage.getItem(VOL_KEY) !== "off"; } catch { return true; } })();
function layoutVolume() {
  volume.applyOptions({ visible: S.vol });
  chart.priceScale("vol").applyOptions({ scaleMargins: { top: 0.8, bottom: S.sess && S.sess.on && S.sess.labels ? 0.075 : 0.01 } });
  candles.priceScale().applyOptions({ scaleMargins: { top: 0.06, bottom: S.vol ? 0.24 : 0.08 } });
  $("volbtn").classList.toggle("on", S.vol);
}
new ResizeObserver(() => { chart.applyOptions({ width: $("chart").clientWidth, height: $("chart").clientHeight }); scheduleSessions(); }).observe($("chart"));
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
  return out;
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

function deriveTf(day, label, step) {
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

function render() {
  if (!S.day) return;
  const degraded = S.mode === "live" && S.feedState && !["LIVE", "LIVE_OFF_SESSION"].includes(S.feedState);
  $("asof").textContent = (S.mode === "live" ? (degraded ? `Live view · feed ${S.feedState.replaceAll("_", " ")} · last close ` : "Live · feed last close ")
    : "Replay time ") + fmt(S.asOf);
  $("asof").classList.toggle("degraded", degraded);
  sessionPill();
  const shown = bars(S.tf);
  const data = shown.map((b) => ({ time: b.t + IST, open: +b.o, high: +b.h, low: +b.l, close: +b.c }));
  const vols = shown.map((b) => b.v == null ? { time: b.t + IST }
    : { time: b.t + IST, value: +b.v, color: +b.c >= +b.o ? "rgba(34,197,94,0.45)" : "rgba(239,68,68,0.45)" });
  for (const fb of S.mode === "live" ? unfinished(S.tf) : []) {  // unfinished candles: drawn faded, never a fact input
    if (shown.length && fb.t <= shown[shown.length - 1].t) continue;
    data.push({ time: fb.t + IST, open: +fb.o, high: +fb.h, low: +fb.l, close: +fb.c,
      color: "rgba(148,163,184,0.45)", wickColor: "rgba(148,163,184,0.8)", borderColor: "#c9d6e8" });
    vols.push(fb.v == null ? { time: fb.t + IST } : { time: fb.t + IST, value: +fb.v, color: "rgba(148,163,184,0.35)" });
  }
  const loc = locTarget();
  const locBar = loc && loc.tf === S.tf ? shown.find((b) => b.t === loc.t) : null;
  if (locBar) Object.assign(data.find((d) => d.time === locBar.t + IST), { color: "#60a5fa", wickColor: "#bfdbfe", borderColor: "#ffffff" });
  candles.setData(data);
  volume.setData(vols);
  S.drawn = data.map((d) => ({ t: d.time - IST }));
  for (const l of S.lines) candles.removePriceLine(l);
  S.lines = [];
  // Facts near price (nearby.js): eligible facts sorted by distance from the latest completed 1M close at asOf.
  const ref = NB ? Nearby.refPrice(S.day, S.asOf) : null;
  const nb = NB ? Nearby.list(S.day.facts, ref, S.asOf, stateAt, S.nf) : { rows: [], eligible: 0, matching: 0 };
  const near = nb.rows;
  // The selected fact is drawn too, but only once it is confirmed at the replay time.
  const selF = S.sel && S.day.facts.find((f) => f.id === S.sel);
  const selSt = selF ? stateAt(selF, S.asOf) : null;
  const drawn = selF && selSt !== "pending" && !near.some(({ f }) => f.id === S.sel) ? [...near, { f: selF, st: selSt }] : near;
  for (const { f, st } of drawn) {
    if (isZone(f)) {
      const color = f.side === "bull" ? "#4ade80" : "#f87171";
      const w = f.id === S.sel ? 3 : 1;
      const style = st === "active" ? 0 : 2;
      S.lines.push(candles.createPriceLine({ price: +f.attributes.top, color, lineWidth: w, lineStyle: style, axisLabelVisible: false,
        title: `${MT ? MTF.factTag(f) : `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}`}${st === "active" ? "" : " " + st}` }));
      S.lines.push(candles.createPriceLine({ price: +f.attributes.bottom, color, lineWidth: w, lineStyle: style, axisLabelVisible: false, title: "" }));
      continue;
    }
    const pd = f.kind === "liq.pdh" || f.kind === "liq.pdl";
    const color = pd ? "#c084fc" : f.side === "buy_side" ? "#fb923c" : "#2dd4bf";
    const label = (MT ? MTF.factTag(f) : pd ? (f.kind === "liq.pdh" ? "PDH" : "PDL") : f.tf + (f.kind === "liq.pool" ? " EQ" : "")) +
      (st === "active" ? "" : " " + st);
    S.lines.push(candles.createPriceLine({ price: +f.price, color, lineWidth: f.id === S.sel ? 4 : f.kind === "liq.pool" ? 3 : 1,
      lineStyle: st === "active" ? 0 : 2, axisLabelVisible: true, title: label }));
  }
  const candOn = S.mode !== "live" && !!S.cands;
  const candRaw = candOn && S.candSel ? S.cands.candidates.find((c) => c.id === S.candSel) : null;
  const cv = candRaw ? Candidates.at(candRaw, S.asOf) : null;
  if (cv && cv.levels) candidateLines(cv);
  // P6 Trade Review (p6review.js): the selected review trade's P6 lines, causal at the replay time, labelled P6.
  const p6s = P6 && S.p6 && S.p6Sel && S.mode !== "live" ? S.p6.trades.find((x) => x.id === S.p6Sel) : null;
  const p6t = p6s && [P6R.jump(p6s, "entry").day, P6R.jump(p6s, "exit").day].includes(S.day.date) ? p6s : null;
  if (p6t) for (const l of P6R.lines(p6t, S.asOf)) S.lines.push(candles.createPriceLine({ price: +l.price, color: l.color,
    lineWidth: l.width, lineStyle: l.style, axisLabelVisible: true, title: l.title }));
  // Event markers on the bar of the current timeframe that contains the event.
  const tfSec = TFS.find(([n]) => n === S.tf)[1];
  const marks = [];
  const barAt = (at) => shown.find((b) => b.t <= at - 1 && at - 1 < b.ct);
  for (const { f } of drawn) {
    const sel = f.id === S.sel;
    if (sel) {
      const cb = barAt(ts(f.confirmed_at));
      if (cb) marks.push({ time: cb.t + IST, position: "inBar", color: "#6d7cf0", shape: "circle", text: "C" });
    }
    for (const e of f.events) {
      const at = ts(e.at);
      if (at > S.asOf || !(["taken", "sweep", "run", "sweep_failed", "sweep_unresolved", "touch", "invalid", "mitigated"].includes(e.kind) || sel)) continue;
      const bar = barAt(at);
      if (!bar) continue;
      const up = f.side === "buy_side" || f.side === "bear";
      marks.push({ time: bar.t + IST, position: up ? "aboveBar" : "belowBar", color: { taken: "#f5b301", sweep: "#22c55e",
        run: "#ef4444", sweep_failed: "#8ea0b8", sweep_unresolved: "#c9d6e8", touch: "#a3e635", invalid: "#f43f5e", mitigated: "#94a3b8" }[e.kind] || "#6d7cf0",
        shape: up ? "arrowDown" : "arrowUp",
        text: { taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U", pooled: "P", expired: "X", gap: "G",
                touch: "Z", ce: "CE", fill: "FL", invalid: "I", mitigated: "M" }[e.kind] || e.kind });
    }
  }
  if (p6t) for (const m of P6R.markers(p6t, S.asOf)) {
    const b = barAt(m.at);
    if (b) marks.push({ time: b.t + IST, position: m.position, color: m.color, shape: m.shape, text: m.text });
  }
  if (locBar) marks.push({ time: locBar.t + IST, position: "aboveBar", color: "#60a5fa", shape: "square",
    text: { source: "SOURCE", containing: "CONTAINS 1M SOURCE", event: "EVENT", inferred: "INFERRED" }[loc.kind] });
  marks.push(...execMarkers(barAt));
  marks.sort((a, b) => a.time - b.time);
  const cmarks = candOn ? Candidates.markers(S.cands.candidates, S.asOf, S.cf).map((m) => {
    const b = barAt(m.t);
    return b ? { time: b.t + IST, position: m.position, color: m.id === S.candSel ? "#ffffff" : m.color, shape: m.shape,
      text: m.text, id: "cand:" + m.id } : null;
  }).filter(Boolean) : [];
  candles.setMarkers(Candidates.merge(marks, cmarks));
  renderRegime();
  // Facts table
  $("nearref").innerHTML = ref ? `Reference: last completed 1M close <b>${(+ref.price).toFixed(2)}</b> (candle closing ` +
    `${fmt(ref.ct).slice(5, 16)}) · ${nb.matching} of ${nb.eligible} eligible facts match the filters` +
    `${nb.matching > near.length ? ` · nearest ${near.length} shown` : ""}. Distance is a price difference only, not a likelihood of being reached.`
    : NB ? "No completed 1M candle in the loaded data at or before this time: distances are unavailable."
    : "Facts near price unavailable: restart the viewer to serve nearby.js.";
  $("facts").innerHTML = near.length ? `<table><tr><th>Fact</th><th>Price</th><th>Δ</th><th>|Δ|</th><th>State</th><th>Confirmed</th></tr>${near.map((r) => {
    const { f, st } = r;
    const cls = isZone(f) ? f.side : f.kind.startsWith("liq.pd") ? "pd" : f.side === "buy_side" ? "buy" : "sell";
    const name = MT ? MTF.factTag(f) : isZone(f) ? `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}` : f.kind === "liq.pdh" ? "PDH"
      : f.kind === "liq.pdl" ? "PDL" : `${f.tf} ${f.kind === "liq.pool" ? "pool" : "level"}`;
    const px = isZone(f) ? `${(+f.attributes.bottom).toFixed(2)}–${(+f.attributes.top).toFixed(2)}` : (+f.price).toFixed(2);
    const d = r.inside ? "inside" : r.signed > 0 ? `▲ +${Nearby.price(r.signed)}` : r.signed < 0 ? `▼ −${Nearby.price(-r.signed)}` : "at";
    return `<tr data-id="${f.id}" class="pick${f.id === S.sel ? " sel" : ""}"><td class="${cls}">${name}</td><td>${px}</td>` +
      `<td class="dist ${r.where}">${d}</td><td>${Nearby.price(r.abs)}</td><td>${st}</td><td>${fmt(ts(f.confirmed_at)).slice(5, 16)}</td></tr>`;
  }).join("")}</table>` : `<div class="note">${ref && nb.eligible ? "No eligible fact matches the filters." : "No confirmed facts near price yet."}</div>`;
  $("detail").innerHTML = detail(selF, selSt);
  renderCandidates(cv);
  renderP6();
  scheduleSessions();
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
  const regime = { ...(ready ? m.regime : {}), ...S.day.regime };
  const pendingTfs = MTF.COVERED.filter((tf) => !(tf in regime) && !(m && m.status === "error"));
  // R4: stale detection needs the timeframe's closed bars; a covered timeframe without a chart tab (30M removed by
  // the viewer) gets them derived here for the panel only — closed buckets, as for a tab, and no tab is added.
  const bars = { ...S.day.bars };
  for (const tf of MTF.COVERED) {
    if (bars[tf] || !(tf in MTF.TF_SEC)) continue;
    const tmp = { bars: { ...S.day.bars } };
    deriveTf(tmp, tf, MTF.TF_SEC[tf]);
    bars[tf] = tmp.bars[tf];
  }
  return { day: { ...S.day, regime, bars }, pendingTfs, ready, error: m && m.status === "error" ? m.error : null };
}

function renderRegime() {
  const el = $("regime");
  if (!MT) { el.innerHTML = '<div class="note">Multi-timeframe panel unavailable: restart the viewer to serve mtf.js.</div>'; return; }
  const live = S.mode === "live";
  const rd = regimeDay();
  const rows = MTF.rows(rd.day, S.asOf, { mode: S.mode, feedState: S.feedState, pendingTfs: rd.pendingTfs });
  const al = MTF.alignment(rows);
  const flips = MTF.flips(rd.day.regime, S.asOf, MTF.COVERED).slice(0, 4);
  const selSec = (TFS.find(([n]) => n === S.tf) || [])[1];
  const hm = (t) => fmt(t).slice(11, 16);
  const dur = (s) => (s >= 3600 ? `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m` : `${Math.max(0, Math.ceil(s / 60))}m`);
  const words = (l) => l.replace("_", " ");
  const row = (r) => {
    let body;
    const ds = MTF.dataState(r, rd.day);
    if (r.status === "unavailable") {
      const lb = EX ? ExecSel.latestBreak(S.day.mtf, r.tf, S.asOf) : null;
      const struct = EX && S.meta.mtf && S.meta.mtf.struct_tfs.includes(r.tf)
        ? (lb ? `<small>structure ${S.meta.mtf.struct_version}: <span class="evt ${lb.direction}">${BREAK_TXT(lb)}</span> ${hm(lb.at_ms / 1000)}${lb.qualifier ? " · " + words(lb.qualifier) : ""}${ExecSel.verified(S.day.mtf, "struct:" + r.tf, lb) ? "" : " · unverified"}</small>`
          : `<small>structure ${S.meta.mtf.struct_version}: ${S.day.mtf && S.day.mtf.status === "ready" ? "no break yet" : DATA_STATE.pending}</small>`) : "";
      body = `<span class="badge unknown">${DATA_STATE[ds]}</span> <small>no regime for ${r.tf} (regime covers ${MTF.COVERED.join(" · ")})</small>${struct}`;
    } else if (r.status === "pending") {
      body = `<span class="badge unknown">${DATA_STATE.pending}</span> <small>regime-0.3 rows not served yet</small>`;
    } else if (r.status === "missing") {
      body = '<span class="badge unknown">no closed bar yet</span>';
    } else {
      const stale = r.status === "stale" ? ` <span class="badge stale">stale</span>` : "";
      const flip = r.flipped ? ` <span class="badge flip">changed</span>` : "";
      // regime-0.3 rows (5M / 30M): a latest row newer than its part's last check is resumable output not yet verified
      const fromMtf = EX && !(r.tf in S.day.regime) && S.day.mtf && S.day.mtf.status === "ready";
      const unv = fromMtf && !ExecSel.verified(S.day.mtf, "regime:" + r.tf, { at_ms: r.at * 1000 })
        ? ` <span class="badge unv" title="resumable output newer than the last check of regime:${r.tf}">unverified</span>` : "";
      const why = r.status !== "stale" ? "" : r.staleReason === "feed" ? " · Live feed not current" : " · a newer bar closed without a label";
      body = `<span class="badge ${r.label}" title="${MTF.LABEL_HELP[r.label] || ""}">${REG_LABEL[r.label] || words(r.label)}</span>${stale}${flip}${unv}
        <small>${r.runTruncated ? "≥" : ""}${r.runBars} bar${r.runBars === 1 ? "" : "s"}${r.prev ? ` · was ${words(r.prev)}` : ""} · vol ${r.volatility} · ATR ${r.atr ? (+r.atr).toFixed(2) : "n/a"}</small>
        <small>closed bar ${hm(r.at)}${why}${r.nextClose ? ` · next close ${hm(r.nextClose)} (in ${dur(r.nextClose - S.asOf)})` : ""}</small>`;
    }
    return `<div class="mtfrow ${r.status}${r.sec === selSec ? " sel" : ""}" data-tf="${r.tf}" data-state="${ds}" ` +
      `title="Show ${r.tf} on the chart · ${DATA_STATE[ds]}"><b>${r.tf}</b><div>${body}</div></div>`;
  };
  const degraded = live && MTF.STALE_FEED.includes(S.feedState);
  const offSession = live && S.live && !S.live.open;
  const mode = live ? (degraded ? `Live · feed ${S.feedState.toLowerCase()} · labels may lag the market`
    : offSession ? `Live · spot session closed · labels as of the last session bar ${S.live.lastSessionClose ? fmt(S.live.lastSessionClose).slice(5) : "—"}; off-session prices are not in them`
    : "Live · labels from closed candles only (ungated)") : `Replay · as of ${fmt(S.asOf).slice(5)}`;
  el.innerHTML =
    `<div class="mtfsum ${al.state}"><div class="t"><span class="ic">${ALIGN_ICON[al.state]}</span> ${al.title}</div>` +
    `<small>${al.detail}</small><small>Summary uses ${al.used.join(" · ")} · not covered: ${al.notCovered.join(", ")}</small>` +
    `<small class="mtfmode">${mode}</small></div>` +
    MTF.GROUPS.map((g) => `<div class="mtfgroup">${g.name}</div>` +
      g.tfs.map((tf) => row(rows.find((r) => r.tf === tf))).join("")).join("") +
    `<div class="mtfflips"><div class="mtfgroup">Label changes, last 4 h</div>${flips.length
      ? flips.map((f) => {
        const ok = !EX || ExecSel.regimeVerified(S.day.mtf, f.tf, f.at, Object.keys(S.day.regime));
        return `<div class="${ok ? "" : "unverified"}"><small>${hm(f.at)}</small> <b>${f.tf}</b> ${words(f.from)} → ` +
          `<span class="badge ${f.to}" title="${MTF.LABEL_HELP[f.to] || ""}">${words(f.to)}</span>` +
          `${ok ? "" : ` <span class="badge unv" title="resumable output newer than the last check of regime:${f.tf}">unverified</span>`}</div>`;
      }).join("")
      : '<small class="mute">none</small>'}</div>` +
    `<small class="mtfnote">Labels classify structure on closed bars; they are not forecasts of the next candle. Hover a label for its rule.</small>` +
    (rd.error ? `<div class="note">regime-0.3 / struct-0.1 unavailable: ${esc(rd.error)}</div>` : "");
  el.onclick = (e) => { const r = e.target.closest("[data-tf]"); if (r) selectTfFromPanel(r.dataset.tf); };
  renderExec(rd);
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
      `<span class="exconf">${c.confirmations.map((x) => `<label><input type="checkbox" data-conf="${x}"${S.exec.confirmations.includes(x) ? " checked" : ""}> ${x}</label>`).join("")}` +
      `<label title="wick attempts, exact-level closes and failed breaks (not qualifying breaks)"><input type="checkbox" id="ex-ctx"${S.exec.context ? " checked" : ""}> attempts / failed</label></span>`;
    const set = (patch) => { S.exec = ExecSel.validate({ ...S.exec, ...patch }); ExecSel.save(localStorage, S.exec); draw(); if (S.day) render(); };
    $("ex-style").onchange = (e) => set(ExecSel.defaults(e.target.value));
    $("ex-entry").onchange = (e) => set({ entry: e.target.value });
    $("ex-exit").onchange = (e) => set({ exit: e.target.value });
    $("ex-ctx").onchange = (e) => set({ context: e.target.checked });
    document.querySelectorAll("#execsel [data-conf]").forEach((b) => (b.onchange = () => {
      const conf = [...document.querySelectorAll("#execsel [data-conf]")].filter((x) => x.checked).map((x) => x.dataset.conf);
      set({ confirmations: conf.length ? conf : S.exec.confirmations });
    }));
  };
  draw();
  $("execlist").onclick = (e) => {
    const r = e.target.closest("[data-at]");
    if (!r) return;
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
  const list = (tf, role) => {
    const evs = ExecSel.events(m, tf, S.asOf, S.exec).slice(0, 8);
    return `<div class="mtfgroup">${role} evidence · ${tf}</div>` + (evs.length ? evs.map((e) => {
      // D-1: the context known at this event's own close, not at the viewing instant
      const rel = ExecSel.relation(e, MTF.alignmentAt(rd.day, e.at_ms / 1000, { pendingTfs: rd.pendingTfs }).state);
      const name = ExecSel.BREAKS.includes(e.label) ? BREAK_TXT(e) : e.label.replace(/_/g, " ") + (e.direction ? (e.direction === "up" ? " ↑" : " ↓") : "");
      const ok = ExecSel.verified(m, "struct:" + tf, e);
      return `<div class="exev pick${ok ? "" : " unverified"}" data-tf="${tf}" data-at="${e.at_ms / 1000}"><small>${hm(e.at_ms / 1000)}</small> ` +
        `<span class="evt ${ExecSel.BREAKS.includes(e.label) ? e.direction : "ctx"}">${name}</span>` +
        `${e.qualifier ? ` <small>${e.qualifier.replace(/_/g, " ")}</small>` : ""}` +
        `${e.ref_price ? ` <small>@ ${(+e.ref_price).toFixed(2)}</small>` : ""}` +
        `${rel ? ` <span class="rel ${rel}" title="relation to the ${S.meta.mtf.selector.primary_alignment.join(" + ")} summary known at this event's close">${ExecSel.RELATION_TEXT[rel]}</span>` : ""}` +
        `${ok ? "" : ` <span class="badge unv" title="resumable output newer than the last check of struct:${tf}">unverified</span>`}</div>`;
    }).join("") : '<small class="mute">no matching confirmed event yet</small>') + partLine(tf);
  };
  const partLine = (tf) => {
    const st = ExecSel.partStatus(m, "struct:" + tf);
    return `<small class="verif${st.full || st.current ? "" : " stale"}">struct:${tf} · ${st.text}` +
      `${st.asof ? " · rows to " + hm(st.asof / 1000) + " verified" : ""}</small>`;
  };
  const warn = ExecSel.warnings(S.exec);
  el.innerHTML = list(S.exec.entry, "Entry") + list(S.exec.exit, "Exit") +
    (warn.length ? `<div class="note">${warn.join(" · ")}</div>` : "") +
    `<div class="note">Context = ${S.meta.mtf.selector.primary_alignment.join(" + ")} summary (unchanged), as known at each event's own close. ${S.meta.mtf.selector.note} ` +
    `${S.meta.mtf.struct_version}, ${m.source}.</div>` +
    `<div class="exlegend"><div class="mtfgroup">Chart markers (entry / exit timeframe chart)</div>` +
    ExecSel.MARKER_LEGEND.map(([k, txt]) => `<div><b>${k}</b> <small>${txt}</small></div>`).join("") + `</div>`;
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
const px2 = (v) => (v === null || v === undefined ? "unavailable" : (+v).toFixed(2));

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
const p6P = (v) => (v === null || v === undefined ? '<span class="masked">—</span>' : esc((+v).toFixed(2)));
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

// ---- Session / kill-zone / Asian-range overlay (sessions.js). Display context only: it never touches the facts,
// markers, replay clock or analysis, and toggling it only redraws these two canvases. -------------------------------
const SESS_KEY = "sentinel.sessionOverlay";
const SESS_DEFAULT = { on: true, bands: true, bounds: true, kz: true, asia: true, labels: true };
const SESS_RGB = { asia: "109,124,240", london: "45,212,191", newyork: "245,179,1", london_kz: "45,212,191", ny_kz: "245,179,1",
  ldn_ny: "192,132,252" };
const ASIA_RGB = "165,180,252";
S.sess = (() => { try { return { ...SESS_DEFAULT, ...JSON.parse(localStorage.getItem(SESS_KEY) || "{}") }; } catch { return { ...SESS_DEFAULT }; } })();
let sessRaf = 0;
function scheduleSessions() { if (!sessRaf) sessRaf = requestAnimationFrame(() => { sessRaf = 0; drawSessions(); }); }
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
  if (typeof Sessions === "undefined") { $("sessbtn").title = "Session overlay unavailable: restart the viewer to serve sessions.js"; return; }
  const el = $("chart"), W = el.clientWidth, H = el.clientHeight;
  const bg = sizeCanvas($("sessbg"), W, H), fg = sizeCanvas($("sessfg"), W, H);
  const o = S.sess, clock = sessClock();
  $("sessbtn").classList.toggle("off", !o.on);
  $("sessopts").classList.toggle("disabled", !o.on);
  sessionStatus(clock);
  drawSessionBreak(fg, H);  // independent of the session-overlay toggle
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
        const label = `${name} ${(+px).toFixed(2)}${r.state === "complete" ? "" : " · forming"}`, lw = fg.measureText(label).width;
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
    : r.state === "forming" ? `Asian range forming (so far, ${r.n} × 15M): H ${(+r.high).toFixed(2)} · L ${(+r.low).toFixed(2)}. Final only at ${hm(r.end)} IST.`
    : `Asian range complete at ${hm(r.knowableAt)} IST (${r.n} × 15M): H ${(+r.high).toFixed(2)} (${hm(r.highAt)}) · L ${(+r.low).toFixed(2)} (${hm(r.lowAt)}); extended to the next Asian session.`;
  $("sesslegend").innerHTML = `<table><tr><th>Analysis day ${day} (05:30 IST →)</th><th>IST</th><th>Zone</th></tr>${rows ||
    '<tr><td colspan="3">No session windows (weekend).</td></tr>'}</table><div class="note">${asia}</div>`;
}

function initSessions() {
  const save = () => { try { localStorage.setItem(SESS_KEY, JSON.stringify(S.sess)); } catch { /* per-viewer convenience only */ } };
  $("sess-on").checked = S.sess.on;
  document.querySelectorAll("[data-sess]").forEach((c) => (c.checked = !!S.sess[c.dataset.sess]));
  $("sess-on").onchange = (e) => { S.sess.on = e.target.checked; save(); layoutVolume(); drawSessions(); };
  document.querySelectorAll("[data-sess]").forEach((c) => (c.onchange = () => { S.sess[c.dataset.sess] = c.checked; save(); layoutVolume(); drawSessions(); }));
  $("volbtn").onclick = () => {
    S.vol = !S.vol;
    try { localStorage.setItem(VOL_KEY, S.vol ? "on" : "off"); } catch { /* per-viewer convenience only */ }
    layoutVolume(); scheduleSessions();
  };
  layoutVolume();
  $("sessbtn").onclick = (e) => { e.stopPropagation(); $("sesspop").classList.toggle("open"); };
  $("sesspop").onclick = (e) => e.stopPropagation();
  document.addEventListener("click", () => $("sesspop").classList.remove("open"));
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
    <tr><th>${isZone(f) ? "Midpoint" : "Price"}</th><td>${(+f.price).toFixed(2)}</td></tr>
    <tr><th>Formed</th><td>${fmt(ts(f.formed_at))}</td></tr>
    <tr><th>Confirmed</th><td>${fmt(ts(f.confirmed_at))}</td></tr>
    <tr><th>State now</th><td>${esc(st)}</td></tr>
    <tr><th>Fact id</th><td>${esc(f.id)}</td></tr>${members}${attrs}</table>
    <h2 style="margin-top:10px">Source candle</h2>${sourceDetail(f)}
    <h2 style="margin-top:10px">Later events up to the replay time</h2>${evs}`;
}

// ---- Source-candle navigation (nearby.js): the candle opening at formed_at and the one closing at confirmed_at, by
// exact time only. A candle missing from the loaded data is reported, never replaced by another one. ----------------
const ohlc = (b) => `O ${(+b.o).toFixed(2)} · H ${(+b.h).toFixed(2)} · L ${(+b.l).toFixed(2)} · C ${(+b.c).toFixed(2)}`;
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
  S.sel = null; S.candSel = null; S.loc = null;
  loadCandidates(d);
  if (at === null) setAsOf(+$("slider").max); else setAsOfSec(at);
  chart.timeScale().fitContent();
  return true;
}

// ---- Live mode: the latest completed candles + the forming one, polled from /api/live/view -------------------------
function stopLive() {
  if (S.liveTimer) { clearInterval(S.liveTimer); S.liveTimer = null; }
  S.mode = "replay";
  document.body.classList.remove("live");
  $("modeReplay").classList.add("on"); $("modeLive").classList.remove("on");
}

async function liveTick() {
  if (S.liveBusy) return;  // never overlap polls (a facts rebuild can slow a response)
  S.liveBusy = true;
  let v;
  try { v = await (await fetch("/api/live/view")).json(); } catch (e) { v = { error: "the viewer server did not answer" }; }
  finally { S.liveBusy = false; }
  if (S.mode !== "live") return;
  if (v.error) {
    $("pickmsg").textContent = "Live view unavailable: " + v.error + ". Retrying every 5 s; replay still works.";
    showStatus({ state: "DISCONNECTED", error: v.error });
    S.feedState = "DISCONNECTED"; render();
    return;
  }
  $("pickmsg").textContent = "";
  S.live = Replay.liveSession(v);
  S.day = deriveAll(v); S.asOf = v.asof; S.feedState = S.live.state;
  render();
  if (!S.liveFit) { chart.timeScale().fitContent(); S.liveFit = true; }
  showStatus(v.status);
}

// Market-session pill, separate from the feed pill: a fresh feed while the spot session is closed shows the last
// completed session bar and the newest CoinDCX price as an off-session observation (it is in no completed bar).
function sessionPill() {
  const el = $("session"), ls = S.live;
  el.hidden = S.mode !== "live" || !ls;
  if (el.hidden) return;
  el.classList.toggle("closed", !ls.open);
  if (ls.open) { el.textContent = "Spot session open"; el.title = "Completed candles and labels are current session bars"; return; }
  const last = ls.lastSessionClose ? fmt(ls.lastSessionClose).slice(5) : "—";
  const px = ls.price !== null && ls.price !== undefined ? (+ls.price).toFixed(2) : "—";
  el.textContent = `Session closed (${(ls.window || "closed").replaceAll("_", " ")}) · last bar ${last} · ` +
    `off-session ${px}${ls.priceAt ? ` @ ${fmt(ls.priceAt).slice(11, 16)}` : ""}${ls.provisional ? " (prov.)" : ""}`;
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
  document.body.classList.add("live");
  $("modeLive").classList.add("on"); $("modeReplay").classList.remove("on");
  navDay(null);
  $("pickmsg").textContent = "";
  S.cal = new Date().toISOString().slice(0, 7); calendar();
  liveTick();
  S.liveTimer = setInterval(liveTick, 5000);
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
  $("pickmsg").textContent = "";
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

async function init() {
  S.meta = await (await fetch("/api/meta")).json();
  const m = S.meta;
  $("regver").textContent = m.regime_version;
  if (m.mtf && MT) {
    MTF.setCoverage(m.mtf.regime_tfs);
    $("regver").textContent = `${m.regime_version} · ${m.mtf.regime_version} · ${m.mtf.struct_version}`;
  }
  initExec();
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
  $("meta").innerHTML = `dataset ${m.identity.lq02_dataset_id} · ${m.definition} · ${m.regime_version} · ${m.source.store}<br>facts ${m.facts_sha256.slice(0, 12)} · snapshot key ${m.source.snapshot_key} · ${m.source.counts.facts} facts · history from ${m.identity.history_start_utc.slice(0, 16)} UTC`;
  initNearby();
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
  $("toLive").onclick = enterLive;
  $("replayHere").onclick = replayFromHere;
  chart.subscribeClick(selectCandle);
  $("cback").onclick = () => stepCandle(-1);
  $("cfwd").onclick = () => stepCandle(1);
  statusTick();
  setInterval(() => { if (S.mode !== "live") statusTick(); }, 10000);
  $("calprev").onclick = () => { S.cal = shiftMonth(S.cal, -1); calendar(); };
  $("calnext").onclick = () => { S.cal = shiftMonth(S.cal, 1); calendar(); };
  const q = new URLSearchParams(location.search);
  savedTfs().forEach(addTf);
  if (q.get("tf")) addTf(tfLabel(tfSeconds(q.get("tf").toUpperCase())));
  if (TFS.some(([n]) => n === q.get("tf"))) S.tf = q.get("tf");
  tabs();
  $("slider").oninput = (e) => setAsOf(+e.target.value);
  $("back").onclick = () => setAsOf(+$("slider").value - 1);
  $("fwd").onclick = () => setAsOf(+$("slider").value + 1);
  $("play").onclick = () => {
    if (S.timer) { clearInterval(S.timer); S.timer = null; $("play").textContent = "▶ Play"; return; }
    if (+$("slider").value >= +$("slider").max) setAsOf(0);
    S.timer = setInterval(() => { if (+$("slider").value >= +$("slider").max) $("play").click(); else setAsOf(+$("slider").value + +$("speed").value); }, 250);
    $("play").textContent = "❚❚ Pause";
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
  await loadDay(/^\d{4}-\d{2}-\d{2}$/.test(q.get("date") || "") ? q.get("date") : m.review_days[0].date);
  if (q.get("mode") === "live") enterLive();
}
init();
