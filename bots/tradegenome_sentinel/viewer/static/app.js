// TradeGenome Sentinel replay viewer. Everything drawn is filtered to the replay time `asOf` (epoch seconds, UTC).
const IST = 19800; // display shift only
const TFS = [["3M", 180], ["5M", 300], ["15M", 900], ["1H", 3600], ["4H", 14400]];
const S = { meta: null, day: null, tf: "15M", asOf: 0, lines: [], timer: null, sel: null };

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
           sweep_failed: "sweep_failed", sweep_unresolved: "swept" }[e.kind] || st;
  }
  return st;
}

function bars(tf) { return (S.day.bars[tf] || []).filter((b) => b.ct <= S.asOf); }

function render() {
  if (!S.day) return;
  $("asof").textContent = "Replay time " + fmt(S.asOf);
  const shown = bars(S.tf);
  candles.setData(shown.map((b) => ({ time: b.t + IST, open: +b.o, high: +b.h, low: +b.l, close: +b.c })));
  for (const l of S.lines) candles.removePriceLine(l);
  S.lines = [];
  const last = shown.length ? +shown[shown.length - 1].c : null;
  // Facts confirmed by asOf that are still relevant: active / pooled-pool, or changed in the last 2 hours.
  const rel = S.day.facts.map((f) => ({ f, st: stateAt(f, S.asOf) })).filter(({ f, st }) => {
    if (st === "pending" || st === "pooled" || st === "expired" || st === "unknown") return false;
    if (st === "active") return true;
    const lastEv = f.events.filter((e) => ts(e.at) <= S.asOf).pop();
    return lastEv && S.asOf - ts(lastEv.at) <= 7200;
  });
  rel.sort((a, b) => Math.abs(+a.f.price - last) - Math.abs(+b.f.price - last));
  const near = last === null ? [] : rel.slice(0, 14);
  // The selected fact is drawn too, but only once it is confirmed at the replay time.
  const selF = S.sel && S.day.facts.find((f) => f.id === S.sel);
  const selSt = selF ? stateAt(selF, S.asOf) : null;
  const drawn = selF && selSt !== "pending" && !near.some(({ f }) => f.id === S.sel) ? [...near, { f: selF, st: selSt }] : near;
  for (const { f, st } of drawn) {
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
      if (at > S.asOf || !(["taken", "sweep", "run", "sweep_failed", "sweep_unresolved"].includes(e.kind) || sel)) continue;
      const bar = barAt(at);
      if (!bar) continue;
      const up = f.side === "buy_side";
      marks.push({ time: bar.t + IST, position: up ? "aboveBar" : "belowBar", color: { taken: "#f5b301", sweep: "#22c55e",
        run: "#ef4444", sweep_failed: "#8ea0b8", sweep_unresolved: "#c9d6e8" }[e.kind] || "#6d7cf0", shape: up ? "arrowDown" : "arrowUp",
        text: { taken: "T", sweep: "S", run: "R", sweep_failed: "F", sweep_unresolved: "U", pooled: "P", expired: "X", gap: "G" }[e.kind] || e.kind });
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
    const cls = f.kind.startsWith("liq.pd") ? "pd" : f.side === "buy_side" ? "buy" : "sell";
    const name = f.kind === "liq.pdh" ? "PDH" : f.kind === "liq.pdl" ? "PDL" : `${f.tf} ${f.kind === "liq.pool" ? "pool" : "level"}`;
    return `<tr data-id="${f.id}" class="pick${f.id === S.sel ? " sel" : ""}"><td class="${cls}">${name}</td><td>${(+f.price).toFixed(2)}</td><td>${st}</td><td>${fmt(ts(f.confirmed_at)).slice(5, 16)}</td></tr>`;
  }).join("")}</table>` : '<div class="note">No confirmed liquidity facts near price yet.</div>';
  $("detail").innerHTML = detail(selF, selSt);
}

const esc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const factName = (f) => f.kind === "liq.pdh" ? "Previous-day high" : f.kind === "liq.pdl" ? "Previous-day low"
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
    <tr><th>Side</th><td>${f.side === "buy_side" ? "buy-side (liquidity above)" : "sell-side (liquidity below)"}</td></tr>
    <tr><th>Price</th><td>${(+f.price).toFixed(2)}</td></tr>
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

async function loadDay(d) {
  S.day = await (await fetch(`/api/day?date=${d}`)).json();
  if (S.day.error) { alert(S.day.error); return; }
  $("slider").max = (S.day.end - S.day.start) / 180;
  document.querySelectorAll(".days button").forEach((b) => b.classList.toggle("on", b.dataset.d === d));
  $("notes").value = ""; $("verdict").value = ""; document.querySelectorAll("[data-f]").forEach((c) => (c.checked = false));
  $("saved").textContent = "";
  S.sel = null;
  setAsOf(+$("slider").max);
  chart.timeScale().fitContent();
}

function tabs() {
  $("tabs").innerHTML = TFS.map(([n]) => `<button data-tf="${n}" class="${n === S.tf ? "on" : ""}">${n}</button>`).join("");
  document.querySelectorAll("#tabs button").forEach((b) => b.onclick = () => { S.tf = b.dataset.tf; tabs(); render(); chart.timeScale().fitContent(); });
}

async function init() {
  S.meta = await (await fetch("/api/meta")).json();
  const m = S.meta;
  $("meta").innerHTML = `dataset ${m.identity.lq02_dataset_id} · ${m.definition} · ${m.regime_version} · ${m.source.store}<br>facts ${m.facts_sha256.slice(0, 12)} · snapshot key ${m.source.snapshot_key} · ${m.source.counts.facts} facts · history from ${m.identity.history_start_utc.slice(0, 16)} UTC`;
  const pick = (e) => { const a = e.target.closest("[data-id]"); if (!a) return; e.preventDefault(); S.sel = a.dataset.id; render(); };
  $("facts").onclick = pick; $("detail").onclick = pick;
  $("days").innerHTML = m.review_days.map((r) =>
    `<button data-d="${r.date}">${r.date} ${m.reviews[r.date] ? '<span class="done">✓ reviewed</span>' : ""}<small>${r.why}</small></button>`).join("");
  document.querySelectorAll(".days button").forEach((b) => b.onclick = () => loadDay(b.dataset.d));
  $("anyday").onchange = (e) => e.target.value && loadDay(e.target.value);
  tabs();
  $("slider").oninput = (e) => setAsOf(+e.target.value);
  $("back").onclick = () => setAsOf(+$("slider").value - 1);
  $("fwd").onclick = () => setAsOf(+$("slider").value + 1);
  $("play").onclick = () => {
    if (S.timer) { clearInterval(S.timer); S.timer = null; $("play").textContent = "▶ Play"; return; }
    if (+$("slider").value >= +$("slider").max) setAsOf(0);
    S.timer = setInterval(() => { if (+$("slider").value >= +$("slider").max) $("play").click(); else setAsOf(+$("slider").value + 1); }, 250);
    $("play").textContent = "❚❚ Pause";
  };
  $("save").onclick = async () => {
    const families = {}; document.querySelectorAll("[data-f]").forEach((c) => (families[c.dataset.f] = c.checked ? "wrong" : "ok"));
    const body = { date: S.day.date, verdict: $("verdict").value, families, notes: $("notes").value,
      as_of_utc: new Date(S.asOf * 1000).toISOString(), snapshot: m.snapshot, facts_sha256: m.facts_sha256,
      snapshot_key: m.source.snapshot_key };
    const r = await (await fetch("/api/review", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).json();
    $("saved").textContent = r.saved ? `Saved as ${r.saved}` : `Not saved: ${r.error}`;
  };
  loadDay(m.review_days[0].date);
}
init();
