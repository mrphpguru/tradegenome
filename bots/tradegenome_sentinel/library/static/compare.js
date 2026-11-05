"use strict";
// Chart review (doc 47 §9): the owner's marked screenshot beside our real candles; every setup the rule sees and every
// owner mark, one by one. Data: chart_reviews/<id>/review.json (make_chart_review.py). Times shown in IST.
const IST = 19800;
const q = new URLSearchParams(location.search);
const PATH = q.get("path");
const $ = id => document.getElementById(id);
const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;"}[c]));
const secs = s => Date.parse(s) / 1000;
const hm = s => new Date((secs(s) + IST) * 1000).toISOString().slice(11, 16);
const num = v => v == null ? "—" : (+v).toFixed(2);
const signed = v => v == null ? "—" : `<span class="${v < 0 ? "neg" : v > 0 ? "pos" : ""}">${v > 0 ? "+" : v < 0 ? "−" : ""}${Math.abs(v).toFixed(2)}</span>`;
const SIDE_COL = { short: "#ff2d75", long: "#b6ff3b" };

let R, chart, candles, emaLine, lines = [], cur = 0, times = [];

fetch(`/api/compare?path=${encodeURIComponent(PATH)}`).then(r => r.json()).then(d => {
  if (d.error) { document.querySelector("main").innerHTML = `<div class="banner sealed">${esc(d.error)}</div>`; return; }
  R = d;
  head(); rule(); score(); buildChart(); list();
  const want = +(q.get("case") || 0);
  select(want ? R.cases.findIndex(c => c.n === want) : 0);
});

function head() {
  document.title = `${R.title} · chart review`;
  $("title").textContent = R.title;
  $("crumbs").innerHTML = `<a href="/">Library</a> › EMA5 snap-back › chart review · rule ${esc(R.rule_version)}`;
  $("owner").src = `/libfile?path=${encodeURIComponent(R.image)}`;
  const sealed = ["validation", "holdout"].includes(R.period);
  $("banners").innerHTML = sealed ? `<div class="banner sealed">Sealed ${esc(R.period)} period. This page defines what the rule means;
    it is not a test result.</div>` : "";
}

function rule() {
  const r = R.rule;
  $("rule").innerHTML = `<b>Rule ${esc(R.rule_version)}</b>
    <div class="meta">SELL (short)</div><ol>${r.short.map(s => `<li>${esc(s)}</li>`).join("")}</ol>
    <div class="meta">BUY (long): ${esc(r.long)}</div>
    <div class="meta" style="margin-top:6px"><b>Exit A</b>: ${esc(r.exits.A)}<br><b>Exit B</b>: ${esc(r.exits.B)}<br>${esc(r.notes)}</div>`;
}

function score() {
  const c = R.cases, marked = c.filter(x => x.owner);
  const agree = marked.filter(x => x.agree).length;
  const ruleOnly = c.filter(x => !x.owner && x.rule_says === "trade");
  const res = (k, list) => { const w = list.filter(x => x.exits?.[k]?.result === "win").length, l = list.filter(x => x.exits?.[k]?.result === "loss").length; return `${w} win / ${l} loss`; };
  const ruleTrades = c.filter(x => x.rule_says === "trade");
  $("score").innerHTML = `<div class="cmp">
    <div><div class="k">Your marks</div><b>${marked.length}</b>: ${marked.filter(x => x.owner.verdict.startsWith("trade")).length} trades,
      ${marked.filter(x => !x.owner.verdict.startsWith("trade")).length} no-trade</div>
    <div><div class="k">Rule agrees with your marks</div><b class="${agree === marked.length ? "pos" : "neg"}">${agree} of ${marked.length}</b></div>
    <div><div class="k">Rule trades in this window</div><b>${ruleTrades.length}</b> · A ${res("A", ruleTrades)} · B ${res("B", ruleTrades)}</div>
    <div><div class="k">Rule trades you did not mark</div><b>${ruleOnly.length}</b> · A ${res("A", ruleOnly)}</div></div>`;
}

function buildChart() {
  chart = LightweightCharts.createChart($("chart"), { autoSize: true, localization: { dateFormat: "dd-MM-yyyy" }, layout: { background: { color: "#0f1115" }, textColor: "#cfd3dc" },
    grid: { vertLines: { color: "#1b1f28" }, horzLines: { color: "#1b1f28" } },
    timeScale: { timeVisible: true, secondsVisible: false, rightOffset: 3 }, crosshair: { mode: 0 } });
  candles = chart.addCandlestickSeries({ upColor: "#2fbf71", downColor: "#e5534b", wickUpColor: "#2fbf71", wickDownColor: "#e5534b", borderVisible: false });
  emaLine = chart.addLineSeries({ color: "#4c8dff", lineWidth: 2, title: "EMA 5", priceLineVisible: false, lastValueVisible: false });
  times = R.candles.map(c => c[0]);
  emaLine.setData(R.candles.map(c => ({ time: c[0] + IST, value: c[5] })));
}

function barAt(t) { let a = -1; for (let i = 0; i < times.length && times[i] <= t; i++) a = i; return a; }

function tagFor(c) {
  if (c.agree === true) return `<span class="tag ok">agree</span>`;
  if (c.agree === false) return `<span class="tag bad">differ</span>`;
  return c.rule_says === "trade" ? `<span class="tag info">rule only</span>` : `<span class="tag">both skip</span>`;
}
const ownerWord = o => !o ? "not marked" : o.verdict === "trade-success" ? "trade ✓ success" : o.verdict === "trade-fail" ? "trade ✗ fail" : "no trade";
const exitWord = x => !x ? "" : x.result === "win" ? `<span class="pos">win</span>` : x.result === "loss" ? `<span class="neg">loss</span>` : "open";

function list() {
  $("cases").innerHTML = R.cases.map((c, i) => `<div class="case" data-i="${i}">
    <b>#${c.n}</b> ${c.side === "short" ? "SELL" : "BUY"} · C5 ${c.c5_time ? hm(c.c5_time) : "—"} ${tagFor(c)}
    <span class="meta">· you: ${ownerWord(c.owner)} · rule: ${c.rule_says === "trade" ? `trade (A ${exitWord(c.exits.A)}, B ${exitWord(c.exits.B)})` : "no trade"}</span></div>`).join("");
  document.querySelectorAll(".case").forEach(el => el.onclick = () => select(+el.dataset.i));
}

function select(i) {
  cur = Math.max(0, Math.min(R.cases.length - 1, i));
  document.querySelectorAll(".case").forEach(el => el.classList.toggle("sel", +el.dataset.i === cur));
  draw(R.cases[cur]); detail(R.cases[cur]);
  $("pos").textContent = `Setup ${cur + 1} of ${R.cases.length}`;
}

function draw(c, whole) {
  const entryT = c?.entry ? secs(c.entry.time) : null;
  candles.setData(R.candles.map(k => {
    const bar = { time: k[0] + IST, open: k[1], high: k[2], low: k[3], close: k[4] };
    return !whole && k[0] === entryT ? { ...bar, color: SIDE_COL[c.side], wickColor: SIDE_COL[c.side], borderColor: "#fff" } : bar;
  }));
  const m = [];
  // every owner mark and every rule trade, always visible
  for (const o of R.owner_marks) {
    const t = times[barAt(secs(o.time.replace(" ", "T") + ":00+05:30"))];
    m.push({ time: t + IST, position: o.side === "short" ? "aboveBar" : "belowBar", color: "#ff9f1c", shape: "circle",
      text: `${o.id} ${o.verdict === "no-trade" ? "no" : "✓"}` });
  }
  for (const x of R.cases.filter(x => x.rule_says === "trade")) {
    const t = times[barAt(secs(x.entry.time))];
    m.push({ time: t + IST, position: x.side === "short" ? "aboveBar" : "belowBar", color: SIDE_COL[x.side],
      shape: x.side === "short" ? "arrowDown" : "arrowUp", text: `#${x.n} ${x.side === "short" ? "SELL" : "BUY"}` });
  }
  if (c && !whole) for (const k of c.marks) {
    const t = times[barAt(secs(k.time))];
    if (t != null) m.push({ time: t + IST, position: c.side === "short" ? "aboveBar" : "belowBar", color: k.label.startsWith("C") ? "#ffffff" : "#8a92a3", shape: "circle", text: k.label });
  }
  const seen = new Map();
  m.sort((a, b) => a.time - b.time).forEach(x => { const key = x.time + x.position; if (seen.has(key)) seen.get(key).text += " " + x.text; else seen.set(key, x); });
  candles.setMarkers([...seen.values()]);
  lines.forEach(l => candles.removePriceLine(l)); lines = [];
  const pl = (p, color, title, style) => p != null && lines.push(candles.createPriceLine({ price: +p, color, lineWidth: 1, lineStyle: style, axisLabelVisible: true, title }));
  const ex = c?.exits || c?.if_entered?.exits;
  if (c && !whole && ex) {
    pl(c.entry?.price ?? c.if_entered.price, "#4c8dff", c.entry ? "entry" : "entry (if)", 0);
    pl(ex.A.stop, "#e5534b", "A stop", 2); pl(ex.A.target, "#2fbf71", "A target", 2);
    if ($("showB").checked) { pl(ex.B.stop, "#ff8c69", "B stop", 3); pl(ex.B.target, "#7fe0a8", "B target", 3); }
  }
  if (whole || !c) chart.timeScale().setVisibleRange({ from: secs(R.window.from) + IST, to: secs(R.window.to) + IST });
  else {
    const exitT = ex ? Math.max(secs(ex.A.exit_time || c.focus.to), secs(ex.B.exit_time || c.focus.to)) : secs(c.focus.to);
    const from = barAt(secs(c.focus.from)), to = Math.min(barAt(Math.min(exitT, secs(c.focus.to) + 3600)) + 4, times.length - 1);
    chart.timeScale().setVisibleLogicalRange({ from, to: Math.max(to, from + 30) });
  }
}

function exitBox(name, x, entry, side) {
  if (!x) return "";
  return `<div><b>Exit ${name}</b> ${exitWord(x)}<dl>
    <dt>Stop / target</dt><dd>${num(x.stop)} / ${num(x.target)}</dd>${x.risk != null ? `<dt>Risk</dt><dd>${num(x.risk)} pts</dd>` : ""}
    ${x.exit_time ? `<dt>Exit</dt><dd>${hm(x.exit_time)} · ${num(x.exit)}</dd><dt>Time in trade</dt><dd>${x.minutes} min</dd>
    <dt>Result</dt><dd>${signed(x.pts)} pts (net ${signed(x.net_pts)})</dd><dt>Net $ (0.40 lots)</dt><dd>${signed(x.net_usd)}</dd>` : `<dt>Exit</dt><dd>still open</dd>`}
    <dt>Best before exit</dt><dd>${num(x.best)} pts</dd><dt>Worst before exit</dt><dd>${num(x.worst)} pts</dd></dl></div>`;
}

function detail(c) {
  const o = c.owner, ex = c.exits, ie = c.if_entered;
  const steps = c.steps.map(s => `<tr><td>${s.ok ? "✓" : "<span class='neg'>✗</span>"} <b>${esc(s.candle)}</b> <span class="dim">${esc(s.time || "")}</span></td>
    <td>${esc(s.rule)}<br><span class="dim">${esc(s.values)}</span>${s.margin != null ? ` <span class="${s.margin < 0 ? "neg" : "dim"}">(margin ${signed(s.margin)})</span>` : ""}</td></tr>`).join("");
  const why = c.agree === false ? (o.verdict.startsWith("trade")
      ? `You traded this; the rule stops at: <b>${esc(c.reason)}</b>.`
      : `You said no trade; every rule step passes. What do you see that the rule does not?`)
    : c.agree === null && c.rule_says === "trade" ? "The rule trades this; you did not mark it. Would you take it?" : "";
  const mv = (ex || ie?.exits)?.move60;
  $("detail").innerHTML = `<h3>Setup #${c.n}: ${c.side === "short" ? "SELL" : "BUY"} ${tagFor(c)} <span class="meta">${esc(c.summary)}</span></h3>
    <div class="cmp"><div><div class="k">You see</div>${o ? `<b>${esc(o.id)}</b> at ${esc(o.time.slice(11))}: “${esc(o.label)}”<br>${ownerWord(o)}` : "not marked"}</div>
    <div><div class="k">The rule sees</div><b>${c.rule_says === "trade" ? "TRADE" : "NO TRADE"}</b>${c.reason ? `<br><span class="neg">${esc(c.reason)}</span>` : ""}
     ${c.entry ? `<br>${c.side === "short" ? "sell" : "buy"} ${hm(c.entry.time)} @ ${num(c.entry.price)}` : ""}</div></div>
    ${why ? `<div class="banner warn">${why}</div>` : ""}
    <h3>Rule check, candle by candle</h3><table class="steps"><tbody>${steps}</tbody></table>
    ${ex ? `<h3>Exits</h3><div class="exits">${exitBox("A · 10 / 10", ex.A)}${exitBox("B · setup stop, 2R", ex.B)}</div>` : ""}
    ${c.early ? `<h3>Entry timing: rule (C7 open) vs one candle earlier (C6 open)</h3><table class="timing"><thead><tr><th>Entry</th><th>Price</th><th>Exit A</th><th>Exit B</th><th>Best 60 min</th></tr></thead><tbody>
       <tr><td>Rule: C7 open ${hm(c.entry.time)}</td><td>${num(c.entry.price)}</td><td>${exitWord(ex.A)} ${signed(ex.A.pts)}</td><td>${exitWord(ex.B)} ${signed(ex.B.pts)}</td><td>${num(ex.move60?.best)}</td></tr>
       <tr><td>Earlier: C6 open ${hm(c.early.time)}</td><td>${num(c.early.price)}</td><td>${exitWord(c.early.exits.A)} ${signed(c.early.exits.A.pts)}</td><td>${exitWord(c.early.exits.B)} ${signed(c.early.exits.B.pts)}</td><td>${num(c.early.exits.move60?.best)}</td></tr>
       </tbody></table><div class="meta">Earlier = selling on C5's close without waiting for C6 to confirm.</div>` : ""}
    ${ie ? `<h3>If entered anyway</h3><div class="meta">${esc(ie.note)}: ${hm(ie.time)} @ ${num(ie.price)}</div>
       <div class="exits">${exitBox("A · 10 / 10", ie.exits.A)}${exitBox("B · setup stop, 2R", ie.exits.B)}</div>` : ""}
    ${mv ? `<div class="meta" style="margin-top:6px">First ${mv.minutes} min after entry: best ${num(mv.best)} pts in favour, worst ${num(mv.worst)} pts against.</div>` : ""}`;
}

$("prev").onclick = () => select(cur - 1);
$("next").onclick = () => select(cur + 1);
$("whole").onclick = () => draw(R.cases[cur], true);
$("showB").onchange = () => draw(R.cases[cur]);
document.addEventListener("keydown", e => {
  if (e.key === "ArrowLeft") select(cur - 1); else if (e.key === "ArrowRight") select(cur + 1);
});
