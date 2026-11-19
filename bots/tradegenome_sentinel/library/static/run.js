"use strict";
// Run view + review chart (doc 48 §5). Candles and marks come straight from the run's files; times shown in IST.
const IST = 19800;
const q = new URLSearchParams(location.search);
const PATH = q.get("path"), WHO = q.get("who") || "owner";
const $ = id => document.getElementById(id);
const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;"}[c]));
const money = v => v == null ? "—" : `<span class="${v < 0 ? "neg" : v > 0 ? "pos" : ""}">${v < 0 ? "−" : ""}$${Math.abs(v).toFixed(2)}</span>`;
const pct = v => v == null ? "—" : v.toFixed(1) + " %";
const secs = s => Date.parse(s) / 1000;
const ist = s => new Date((secs(s) + IST) * 1000).toISOString().slice(0, 16).replace("T", " ");
const VMARK = { match: "✓", mismatch: "✗", unsure: "?" };

let B, trades = [], shown = [], cur = 0, chart, candles, eq, lines = [], times = [], segments = [], curSeg = null, segRows = [], indSeries = [];

fetch(`/api/run?path=${encodeURIComponent(PATH)}&who=${WHO}`).then(r => r.json()).then(d => {
  if (d.error) { document.querySelector("main").innerHTML = `<div class="banner sealed">${esc(d.error)}</div>`; return; }
  B = d; trades = d.trades;
  header(); tiles(); splits(); buildChart(); buildEquity();
  const want = q.get("signal");
  applyFilter(Math.max(0, want ? trades.findIndex(t => t.signal === want) : 0));
});

function header() {
  const r = B.run;
  document.title = `${r.title} · ${B.entry.name}`;
  $("title").textContent = `${B.entry.name} · ${r.title}`;
  $("crumbs").innerHTML = `<a href="./">Library</a> › ${esc(B.entry.name)} › version ${esc(B.version.id)} (rules ${esc(B.version.fingerprint || "")})`;
  $("sibs").innerHTML = B.siblings.map(s => `<option value="${esc(s.path)}" ${s.id === r.id ? "selected" : ""}>${esc(s.title)}</option>`).join("");
  $("sibs").onchange = e => {
    const t = shown[cur];
    location.href = `/run?path=${encodeURIComponent(e.target.value)}&who=${WHO}${t ? "&signal=" + t.signal : ""}`;
  };
  const p = r.period, sealed = ["validation", "holdout"].includes(p.name);
  $("banners").innerHTML = (sealed ? `<div class="banner sealed">This run uses the sealed ${esc(p.name)} period.</div>` : "")
    + ((r.code || {}).uncommitted_changes ? `<div class="banner warn">Made from uncommitted code.</div>` : "");
  const c = r.costs || {}, code = r.code || {}, data = r.data || {};
  $("setup").innerHTML = `<span class="badge ${sealed ? "sealed" : p.name === "development" ? "dev" : ""}">${esc(p.name)}</span>
    ${esc(p.from.slice(0, 10))} → ${esc(p.to.slice(0, 10))} · ${esc(r.market)} ${esc(r.timeframe)} · ${esc(r.settings.describe || "")}<br>
    Fees ${esc(c.fee_per_fill)} per fill · slippage ${esc(c.slippage_pts)} pts · spread ${esc(c.spread)} · $${esc(c.usd_per_point)} per point ·
    signals ${r.counts?.signals_in_period ?? "—"} · skipped (one at a time) ${r.counts?.skipped_one_at_a_time ?? "—"} · not filled ${r.counts?.not_filled ?? "—"}<br>
    Code ${esc(code.branch)} @ ${esc(code.commit)} · data ${esc((data.sha256 || "").slice(0, 12))} · like-for-like key ${esc(r.comparable_key)}`;
}

function tiles() {
  const m = B.run.measures || {};
  const t = (k, v) => `<div class="tile"><div class="k">${k}</div><div class="v">${v}</div></div>`;
  const sens = Object.entries(B.run.sensitivity || {}).map(([k, v]) => `${esc(k)}: ${money(+v.total_net_usd)}`).join(" · ");
  $("tiles").innerHTML = t("Trades", m.trades) + t("Win %", `${pct(m.win_pct)} <span class="dim" style="font-size:12px">± ${m.win_pct_noise}</span>`)
    + t("Break-even win %", m.breakeven_win_pct != null ? pct(m.breakeven_win_pct) : `<span class="dim" style="font-size:12px">${esc(m.breakeven_note || "—")}</span>`)
    + t("Total", money(m.total_net_usd)) + t("Avg net / trade", `${m.avg_net_pts} pts`) + t("Avg R", m.avg_net_r ?? "—")
    + t("Profit factor", m.profit_factor ?? "—") + t("Worst drawdown", money(m.max_drawdown_usd == null ? null : -m.max_drawdown_usd))
    + t("Worst losing streak", m.worst_losing_streak) + t("Median time in trade", m.median_minutes != null ? m.median_minutes + " min" : "—")
    + t("Avg fees", m.avg_fees_pts != null ? m.avg_fees_pts + " pts" : "—")
    + (sens ? `<div class="tile"><div class="k">With slippage</div><div style="font-size:13px">${sens}</div></div>` : "");
}

function splits() {
  const m = B.run.measures || {};
  const tab = (name, g) => `<div><h3>${name}</h3><table><thead><tr><th></th><th>Trades</th><th>Win %</th><th>Net</th></tr></thead><tbody>
    ${Object.entries(g || {}).map(([k, v]) => `<tr><td>${esc(k)}</td><td>${v.trades}</td><td>${pct(v.win_pct)}</td><td>${money(v.net_usd)}</td></tr>`).join("")}
    </tbody></table></div>`;
  $("splits").innerHTML = tab("By session (UTC hours, approximate)", m.by_session) + tab("By side", m.by_side) + tab("By month (IST)", m.by_month)
    + `<p class="meta" style="grid-column:1/-1">Each slice is small; the win % of ${m.trades} trades moves about ± ${m.win_pct_noise} points by chance alone.</p>`;
}

function buildChart() {
  const opts = { layout: { background: { color: "#0f1115" }, textColor: "#cfd3dc" },
    grid: { vertLines: { color: "#1b1f28" }, horzLines: { color: "#1b1f28" } },
    timeScale: { timeVisible: true, secondsVisible: false, rightOffset: 4 }, crosshair: { mode: 0 }, localization: { dateFormat: "dd-MM-yyyy" } };
  chart = LightweightCharts.createChart($("chart"), { ...opts, autoSize: true });
  candles = chart.addCandlestickSeries({ upColor: "#2fbf71", downColor: "#e5534b", wickUpColor: "#2fbf71", wickDownColor: "#e5534b", borderVisible: false });
  const cols = B.chart ? B.chart.columns : [];
  // the chart file holds only windows around trades; each trade draws just its own stretch so lines never join across days
  for (const c of (B.chart ? B.chart.candles : [])) {
    const seg = segments[segments.length - 1];
    if (seg && c[0] - seg[seg.length - 1][0] <= 1800) seg.push(c); else segments.push([c]);
  }
  indSeries = (B.chart?.indicators || []).map(ind => ({ col: cols.indexOf(ind.column),
    s: chart.addLineSeries({ color: "#e0a526", lineWidth: 2, title: ind.label, priceLineVisible: false, lastValueVisible: false }) }));
}

// the stretches a trade spans from its first mark to its exit (a session break inside a trade stays drawn)
function useSegment(from, to) {
  const i0 = Math.max(0, segments.findIndex(s => s[s.length - 1][0] >= from));
  let i1 = i0;
  while (i1 + 1 < segments.length && segments[i1 + 1][0][0] <= to) i1++;
  const key = `${i0}-${i1}`;
  if (key !== curSeg) {
    curSeg = key;
    const seg = segments.slice(i0, i1 + 1).flat();
    segRows = seg;
    times = seg.map(c => c[0]);
    indSeries.forEach(({ col, s }) => s.setData(seg.map(c => ({ time: c[0] + IST, value: c[col] }))));
  }
}

// the entry candle in its own colour: a buy in bright lime, a sell in magenta-red, both outlined in white
const ENTRY_COLOUR = { long: "#b6ff3b", short: "#ff2d75" };
function paintCandles(entryT, side) {
  candles.setData(segRows.map(c => {
    const bar = { time: c[0] + IST, open: c[1], high: c[2], low: c[3], close: c[4] };
    return c[0] === entryT ? { ...bar, color: ENTRY_COLOUR[side], wickColor: ENTRY_COLOUR[side], borderColor: "#ffffff" } : bar;
  }));
}

function buildEquity() {
  const ch = LightweightCharts.createChart($("equity"), { autoSize: true, localization: { dateFormat: "dd-MM-yyyy" }, layout: { background: { color: "#0f1115" }, textColor: "#cfd3dc" },
    grid: { vertLines: { visible: false }, horzLines: { color: "#1b1f28" } }, timeScale: { timeVisible: false } });
  eq = ch.addBaselineSeries({ baseValue: { type: "price", price: 0 }, lineWidth: 2 });
  let cum = 0, last = 0;
  eq.setData(trades.map(t => { cum += +t.net_usd; last = Math.max(last + 1, secs(t.exit_time) + IST); return { time: last, value: +cum.toFixed(2) }; }));
  ch.timeScale().fitContent();
}

// index of the last candle opening at or before t (UTC seconds)
function barAt(t) {
  let lo = 0, hi = times.length - 1, ans = -1;
  while (lo <= hi) { const m = (lo + hi) >> 1; if (times[m] <= t) { ans = m; lo = m + 1; } else hi = m - 1; }
  return ans;
}

function applyFilter(keepIdx) {
  const f = $("filter").value, rv = B.reviews;
  const keep = t => f === "all" || t.result === f || t.side === f
    || (f === "todo" && !rv[t.signal]?.verdict) || (f === "mismatch" && rv[t.signal]?.verdict === "mismatch");
  const target = keepIdx != null ? trades[keepIdx] : shown[cur];
  shown = trades.filter(keep);
  cur = Math.max(0, shown.indexOf(target));
  rowsTable(); show();
}

function rowsTable() {
  $("rows").innerHTML = shown.map((t, i) => `<tr data-i="${i}" class="${i === cur ? "sel" : ""}"><td>${esc(t.id.replace(/^T0*/, ""))}</td><td>${t.side}</td>
    <td>${ist(t.entry_time)}</td><td class="${t.result === "win" ? "pos" : "neg"}">${t.result}</td><td>${money(+t.net_usd)}</td>
    <td>${VMARK[B.reviews[t.signal]?.verdict] || ""}${B.reviews[t.signal]?.note ? " ✎" : ""}</td></tr>`).join("");
  document.querySelectorAll("#rows tr").forEach(tr => tr.onclick = () => { cur = +tr.dataset.i; rowsTable(); show(); });
  const n = trades.filter(t => B.reviews[t.signal]?.verdict).length;
  const c = k => trades.filter(t => B.reviews[t.signal]?.verdict === k).length;
  $("revcount").textContent = `Reviewed ${n} of ${trades.length} · ✓ ${c("match")} · ✗ ${c("mismatch")} · ? ${c("unsure")} (as ${WHO}; shared by every run of this version)`;
}

function show() {
  const t = shown[cur];
  $("pos").textContent = shown.length ? `Trade ${cur + 1} of ${shown.length}` : "No trades in this filter";
  lines.forEach(l => candles.removePriceLine(l)); lines = [];
  if (!t) { candles.setMarkers([]); $("trade").innerHTML = ""; return; }
  const long = t.side === "long";
  useSegment(secs(t.marks?.length ? t.marks[0].time : t.entry_time), secs(t.exit_time) - 60);
  const ei = barAt(secs(t.entry_time)), xi = barAt(secs(t.exit_time) - 60);
  paintCandles(times[ei], t.side);
  const marks = (t.marks || []).map(m => ({ time: times[barAt(secs(m.time))] + IST, position: long ? "belowBar" : "aboveBar",
    color: m.label === "A" ? "#6b7385" : "#9aa4b8", shape: "circle", text: m.label }));
  marks.push({ time: times[ei] + IST, position: long ? "belowBar" : "aboveBar", color: long ? "#2fbf71" : "#e5534b",
    shape: long ? "arrowUp" : "arrowDown", text: long ? "BUY" : "SELL" });
  marks.push({ time: times[xi] + IST, position: long ? "aboveBar" : "belowBar", color: t.result === "win" ? "#2fbf71" : "#e5534b",
    shape: "square", text: `exit ${t.result}` });
  const seen = new Map();
  marks.sort((a, b) => a.time - b.time).forEach(m => { const k = m.time + m.position; if (seen.has(k)) seen.get(k).text += " " + m.text; else seen.set(k, m); });
  candles.setMarkers([...seen.values()]);
  const pl = (price, color, title, style) => lines.push(candles.createPriceLine({ price: +price, color, lineWidth: 1, lineStyle: style, axisLabelVisible: true, title }));
  pl(t.entry, "#4c8dff", "entry", 0); pl(t.stop, "#e5534b", "stop", 2); pl(t.target, "#2fbf71", "target", 2);
  if (t.exit !== t.stop && t.exit !== t.target) pl(t.exit, "#9aa4b8", "exit", 1);
  const first = t.marks?.length ? barAt(secs(t.marks[0].time)) : ei;
  // open on the pattern: a few candles before C1, through the exit, at least ~26 candles wide (owner's zoom, ref.png)
  const from = first - 5, to = Math.max(Math.max(xi, ei) + 8, from + 26);
  chart.timeScale().setVisibleLogicalRange({ from, to });
  const f = t.facts || {};
  const steps = t.explain || [];
  const explainHtml = steps.length ? `<h3>How this trade fits the rule</h3><table class="explain"><tbody>${steps.map(s => `
     <tr><td>${s.ok ? "✓" : "✗"} <b>${esc(s.candle)}</b> <span class="dim">${esc(s.time)}</span></td>
     <td style="text-align:left;white-space:normal">${esc(s.rule)}<br><span class="dim">${esc(s.values)}</span>
     ${s.margin != null ? `<br><span class="${+s.margin < 0.1 ? "neg" : "dim"}">by ${esc(s.margin)} pts${+s.margin < 0.1 ? " (thin)" : ""}</span>` : ""}</td></tr>`).join("")}
     </tbody></table>` : "";
  $("trade").innerHTML = `<b>${esc(t.id)} · ${t.side.toUpperCase()}</b> <span class="${t.result === "win" ? "pos" : "neg"}">${t.result}</span>
   <dl><dt>Entry</dt><dd>${ist(t.entry_time)} · ${t.entry}</dd><dt>Exit</dt><dd>${ist(t.exit_time)} · ${t.exit}</dd>
   <dt>Stop / target</dt><dd>${t.stop} / ${t.target}</dd><dt>Net</dt><dd>${(+t.net_pts).toFixed(2)} pts · ${money(+t.net_usd)}</dd>
   <dt>Fees</dt><dd>${t.fees_pts != null ? (+t.fees_pts).toFixed(2) + " pts" : "—"}</dd><dt>Time in trade</dt><dd>${t.minutes ?? "—"} min</dd>
   ${Object.entries(f).map(([k, v]) => `<dt>${esc(k.replace(/_/g, " "))}</dt><dd>${esc(v)}</dd>`).join("")}</dl>
   <div class="meta">Signal ${esc(t.signal)}</div>${explainHtml}`;
  const r = B.reviews[t.signal] || {};
  document.querySelectorAll(".verdicts button").forEach(b => b.className = r.verdict === b.dataset.v ? "on-" + b.dataset.v : "");
  $("note").value = r.note || "";
  $("saved").textContent = r.saved ? `Saved ${r.saved.replace("T", " ").slice(0, 16)} UTC` : "";
  document.querySelectorAll("#rows tr").forEach(tr => tr.classList.toggle("sel", +tr.dataset.i === cur));
  const box = document.querySelector(".list"), row = document.querySelector("#rows tr.sel");
  if (row && (row.offsetTop < box.scrollTop + 30 || row.offsetTop > box.scrollTop + box.clientHeight - 30))
    box.scrollTop = row.offsetTop - box.clientHeight / 2;
}

function save(verdict) {
  const t = shown[cur]; if (!t) return;
  const old = B.reviews[t.signal] || {};
  const v = verdict === undefined ? (old.verdict ?? null) : (old.verdict === verdict ? null : verdict);
  const body = { who: WHO, run: PATH, signal: t.signal, verdict: v, note: $("note").value };
  fetch("/api/review", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })
    .then(r => r.json()).then(d => {
      if (d.error) { $("saved").textContent = "Not saved: " + d.error; return; }
      if (v == null && !body.note) delete B.reviews[t.signal];
      else B.reviews[t.signal] = { verdict: v, note: body.note, saved: d.saved };
      rowsTable(); show();
    }).catch(e => $("saved").textContent = "Not saved: " + e);
}

$("prev").onclick = () => { if (cur > 0) { cur--; show(); } };
$("next").onclick = () => { if (cur < shown.length - 1) { cur++; show(); } };
$("filter").onchange = () => applyFilter();
$("savenote").onclick = () => save(undefined);
document.querySelectorAll(".verdicts button").forEach(b => b.onclick = () => save(b.dataset.v));
document.addEventListener("keydown", e => {
  if (e.target.tagName === "TEXTAREA" || e.target.tagName === "SELECT") return;
  if (e.key === "ArrowLeft") $("prev").click();
  else if (e.key === "ArrowRight") $("next").click();
  else if (e.key === "1") save("match"); else if (e.key === "2") save("mismatch"); else if (e.key === "3") save("unsure");
});
