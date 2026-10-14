// TradeGenome Sentinel replay viewer. Everything drawn is filtered to the replay time `asOf` (epoch seconds, UTC).
const IST = 19800; // display shift only
const TFS = [["1M", 60], ["3M", 180], ["5M", 300], ["15M", 900], ["1H", 3600], ["4H", 14400]];
const S = { meta: null, day: null, tf: "15M", asOf: 0, lines: [], timer: null, sel: null,
  mode: "replay", liveTimer: null, pick: null, liveFit: false };

const $ = (id) => document.getElementById(id);
const fmt = (sec) => new Date((sec + IST) * 1000).toISOString().slice(0, 16).replace("T", " ") + " IST";
const ts = (iso) => Math.floor(Date.parse(iso) / 1000);

const chart = LightweightCharts.createChart($("chart"), {
  layout: { background: { color: "#111a2c" }, textColor: "#c9d6e8" },
  grid: { vertLines: { color: "#1a2438" }, horzLines: { color: "#1a2438" } },
  timeScale: { timeVisible: true, secondsVisible: false, borderColor: "#1e2a40" },
  rightPriceScale: { borderColor: "#1e2a40" },
  crosshair: { mode: 0 },
});
const candles = chart.addCandlestickSeries({
  upColor: "#22c55e", downColor: "#ef4444", borderVisible: false, wickUpColor: "#22c55e", wickDownColor: "#ef4444",
});
new ResizeObserver(() => chart.applyOptions({ width: $("chart").clientWidth, height: $("chart").clientHeight })).observe($("chart"));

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

function render() {
  if (!S.day) return;
  const degraded = S.mode === "live" && S.feedState && S.feedState !== "LIVE";
  $("asof").textContent = (S.mode === "live" ? (degraded ? `Live view · feed ${S.feedState.replace("_", " ")} · last close ` : "Live · last close ")
    : "Replay time ") + fmt(S.asOf);
  $("asof").classList.toggle("degraded", degraded);
  const shown = bars(S.tf);
  const data = shown.map((b) => ({ time: b.t + IST, open: +b.o, high: +b.h, low: +b.l, close: +b.c }));
  for (const fb of S.mode === "live" ? unfinished(S.tf) : []) {  // unfinished candles: drawn faded, never a fact input
    if (shown.length && fb.t <= shown[shown.length - 1].t) continue;
    data.push({ time: fb.t + IST, open: +fb.o, high: +fb.h, low: +fb.l, close: +fb.c,
      color: "rgba(148,163,184,0.45)", wickColor: "rgba(148,163,184,0.8)", borderColor: "#c9d6e8" });
  }
  candles.setData(data);
  for (const l of S.lines) candles.removePriceLine(l);
  S.lines = [];
  const last = shown.length ? +shown[shown.length - 1].c : null;
  // Facts confirmed by asOf that are still relevant: active / pooled-pool, or changed in the last 2 hours.
  const rel = S.day.facts.map((f) => ({ f, st: stateAt(f, S.asOf) })).filter(({ f, st }) => {
    if (st === "pending" || st === "pooled" || st === "expired" || st === "unknown") return false;
    if (st === "active" || st === "touched") return true;
    const lastEv = f.events.filter((e) => ts(e.at) <= S.asOf).pop();
    return lastEv && S.asOf - ts(lastEv.at) <= 7200;
  });
  rel.sort((a, b) => Math.abs(+a.f.price - last) - Math.abs(+b.f.price - last));
  const near = last === null ? [] : [...rel.filter(({ f }) => !isZone(f)).slice(0, 12), ...rel.filter(({ f }) => isZone(f)).slice(0, 6)];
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
        title: `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}${st === "active" ? "" : " " + st}` }));
      S.lines.push(candles.createPriceLine({ price: +f.attributes.bottom, color, lineWidth: w, lineStyle: style, axisLabelVisible: false, title: "" }));
      continue;
    }
    const pd = f.kind === "liq.pdh" || f.kind === "liq.pdl";
    const color = pd ? "#c084fc" : f.side === "buy_side" ? "#fb923c" : "#2dd4bf";
    const label = (pd ? (f.kind === "liq.pdh" ? "PDH" : "PDL") : f.tf + (f.kind === "liq.pool" ? " EQ" : "")) +
      (st === "active" ? "" : " " + st);
    S.lines.push(candles.createPriceLine({ price: +f.price, color, lineWidth: f.id === S.sel ? 4 : f.kind === "liq.pool" ? 3 : 1,
      lineStyle: st === "active" ? 0 : 2, axisLabelVisible: true, title: label }));
  }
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
  marks.sort((a, b) => a.time - b.time);
  candles.setMarkers(marks);
  // Regime
  $("regime").innerHTML = ["15M", "1H", "4H"].map((tf) => {
    const rows = (S.day.regime[tf] || []).filter((r) => ts(r.at) <= S.asOf);
    const r = rows[rows.length - 1];
    return `<b>${tf}</b><div>${r ? `<span class="badge ${r.label}">${r.label.replace("_", " ")}</span>
      <small style="color:#8ea0b8"> vol ${r.volatility} · ATR ${r.atr ? (+r.atr).toFixed(2) : "n/a"} · ${fmt(ts(r.at)).slice(11)}</small>`
      : '<span class="badge unknown">no closed bar yet</span>'}</div>`;
  }).join("");
  // Facts table
  $("facts").innerHTML = near.length ? `<table><tr><th>Fact</th><th>Price</th><th>State</th><th>Confirmed</th></tr>${near.map(({ f, st }) => {
    const cls = isZone(f) ? f.side : f.kind.startsWith("liq.pd") ? "pd" : f.side === "buy_side" ? "buy" : "sell";
    const name = isZone(f) ? `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}` : f.kind === "liq.pdh" ? "PDH"
      : f.kind === "liq.pdl" ? "PDL" : `${f.tf} ${f.kind === "liq.pool" ? "pool" : "level"}`;
    const px = isZone(f) ? `${(+f.attributes.bottom).toFixed(2)}–${(+f.attributes.top).toFixed(2)}` : (+f.price).toFixed(2);
    return `<tr data-id="${f.id}" class="pick${f.id === S.sel ? " sel" : ""}"><td class="${cls}">${name}</td><td>${px}</td><td>${st}</td><td>${fmt(ts(f.confirmed_at)).slice(5, 16)}</td></tr>`;
  }).join("")}</table>` : '<div class="note">No confirmed facts near price yet.</div>';
  $("detail").innerHTML = detail(selF, selSt);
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
  const evs = seen.length ? `<table><tr><th>Event</th><th>Time</th><th>Details</th></tr>${seen.map((e) =>
    `<tr><td>${esc(e.kind)}</td><td>${fmt(ts(e.at)).slice(5, 16)}</td><td>${Object.entries(e.attributes).map(([k, v]) =>
      `${esc(k)} ${k === "pool" || k === "superseded_by" ? link(v) : esc(v)}`).join("<br>")}</td></tr>`).join("")}</table>`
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
    <h2 style="margin-top:10px">Events up to the replay time</h2>${evs}`;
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
  S.day = day;
  $("livenote").classList.toggle("show", S.day.source === "live");
  S.cal = d.slice(0, 7);
  calendar();
  $("slider").max = (S.day.end - S.day.start) / 180;
  navDay(d);
  $("notes").value = ""; $("verdict").value = ""; document.querySelectorAll("[data-f]").forEach((c) => (c.checked = false));
  $("saved").textContent = "";
  S.sel = null;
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
  S.day = v; S.asOf = v.asof; S.feedState = v.status.state;
  render();
  if (!S.liveFit) { chart.timeScale().fitContent(); S.liveFit = true; }
  showStatus(v.status);
}

function enterLive() {
  if (!S.meta.live.enabled) { $("pickmsg").textContent = "Live view is off: " + S.meta.live.reason; return; }
  if (S.timer) $("play").click();
  stopLive();
  S.mode = "live"; S.liveFit = false; S.sel = null;
  document.body.classList.add("live");
  $("modeLive").classList.add("on"); $("modeReplay").classList.remove("on");
  navDay(null);
  $("pickmsg").textContent = "";
  S.cal = new Date().toISOString().slice(0, 7); calendar();
  liveTick();
  S.liveTimer = setInterval(liveTick, 5000);
}

const istTime = (iso) => (iso ? fmt(ts(iso)).slice(5) : "—");

function showStatus(st) {
  if (!st || st.error) {
    const off = st && st.state === "DISABLED";
    $("feed").className = "feed" + (off ? "" : " DISCONNECTED"); $("feed").textContent = off ? "LIVE OFF" : "DISCONNECTED";
    $("feedinfo").textContent = st ? st.error || "" : ""; return;
  }
  $("feed").className = "feed " + st.state;
  $("feed").textContent = st.state.replace("_", " ");
  const warn = [st.fact_revision_count ? `⚠ ${st.fact_revision_count} fact revision(s) detected` : "",
    st.consistency && st.consistency.differing_facts ? `⚠ ${st.consistency.differing_facts} facts differ from the gated snapshot` : "",
    st.missing_open_minute_count ? `${st.missing_open_minute_count} missing open-market minute(s)` : "",
    st.last_error ? `last error: ${st.last_error}` : ""].filter(Boolean).join(" · ");
  $("feedinfo").textContent = `last candle ${istTime(st.latest_completed_open)} (closed ${istTime(st.latest_completed_close)})` +
    `${st.forming_open ? ` · forming ${istTime(st.forming_open)}` : ""} · updated ${istTime(st.last_success)}` +
    ` · facts as of ${st.facts_building && !st.facts_asof ? "building…" : istTime(st.facts_asof)}${warn ? " · " + warn : ""}`;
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

function tabs() {
  $("tabs").innerHTML = TFS.map(([n]) => `<button data-tf="${n}" class="${n === S.tf ? "on" : ""}">${n}</button>`).join("");
  document.querySelectorAll("#tabs button").forEach((b) => b.onclick = () => { S.tf = b.dataset.tf; tabs(); render(); chart.timeScale().fitContent(); });
}

async function init() {
  S.meta = await (await fetch("/api/meta")).json();
  const m = S.meta;
  $("regver").textContent = m.regime_version;
  $("meta").innerHTML = `dataset ${m.identity.lq02_dataset_id} · ${m.definition} · ${m.regime_version} · ${m.source.store}<br>facts ${m.facts_sha256.slice(0, 12)} · snapshot key ${m.source.snapshot_key} · ${m.source.counts.facts} facts · history from ${m.identity.history_start_utc.slice(0, 16)} UTC`;
  const pick = (e) => { const a = e.target.closest("[data-id]"); if (!a) return; e.preventDefault(); S.sel = a.dataset.id; render(); };
  $("facts").onclick = pick; $("detail").onclick = pick;
  $("days").innerHTML = '<option value="">Choose a review day…</option>' + m.review_days.map((r) =>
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
