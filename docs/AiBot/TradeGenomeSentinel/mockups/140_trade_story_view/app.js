"use strict";
if (!window.DATA) document.getElementById("screen").textContent = "The prices are private and not in this copy.";
else {
const $ = (q, r = document) => r.querySelector(q), css = (v) => getComputedStyle($(".phone")).getPropertyValue(`--${v}`).trim();
const inr = (v) => `${v < 0 ? "−" : "+"}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`, n0 = (v) => Math.round(v).toLocaleString("en-IN"), cls = (v) => (v < 0 ? "bad" : "good");
const D = window.DATA, IST = 19800000, hm = (ms) => { const d = new Date(ms + IST), h = d.getUTCHours(); return `${h % 12 || 12}:${String(d.getUTCMinutes()).padStart(2, "0")}`; };
const day = (ms) => new Date(ms + IST).toUTCString().slice(5, 11).trim();
let cur = "rsi", open = "", view = "trading", tip = "", step = 99;
let timer = 0;
for (const t of Object.values(D)) t.story_n = (k) => (t.story[Math.min(k, t.story.length - 1)] || {}).c || t.candles.length;
const last = (rows, t) => { let r = rows[0]; for (const x of rows) if (x[0] <= t) r = x; return r; };

function svg(T, W, H) {
  const an = view === "analysis", st = view === "story", tr = view === "trading", rw = 58, w = W - rw, sh = tr ? 78 : 0, ch = H - sh - 18, C = st ? T.candles.slice(0, Math.max(3, T.story_n(step))) : T.candles, N = T.candles.length, bw = (w - 34) / N, x = (i) => 6 + bw * (i + 0.5);
  const at = (ms) => { let i = 0; while (i < N - 1 && C[i + 1][0] <= ms) i++; return x(i); };
  const near = T.strikes.filter((s) => s.main), inview = st ? [T.spot0] : an ? T.levels.map((l) => l[0]) : [];
  let lo = Math.min(...C.map((c) => c[3]), ...inview), hi = Math.max(...C.map((c) => c[2]), ...inview); const pad = (hi - lo) * 0.09; lo -= pad; hi += pad;
  const top = st ? 24 : 0, spot = C[C.length - 1][4], y = (p) => top + 4 + ((hi - p) / (hi - lo)) * (ch - top - 8), xs = Math.max(0, at(T.start));
  let o = "";
  const gap = [10, 20, 25, 50, 100, 200].find((s) => (hi - lo) / s < 7);
  for (let p = Math.ceil(lo / gap) * gap; p < hi; p += gap) o += `<line x1="0" x2="${w}" y1="${y(p)}" y2="${y(p)}" class="grid"/>${Math.abs(y(p) - y(spot)) > 15 && !(an && T.levels.some((l) => Math.abs(y(p) - y(l[0])) < 17)) && !(st && Math.abs(y(p) - y(T.spot0)) < 15) ? `<text x="${w + 6}" y="${y(p) + 4}" class="ax">${n0(p)}</text>` : ""}`;
  // from the start of the trade to now: the side NIFTY has moved to is shaded in the colour of what it does to this trade
  if (st && T.kind === "dir") {
    const pts = C.map((c, i) => [x(i), y(c[4]), c[0]]).filter((q) => q[2] >= T.start - T.tf + 1), y0 = y(T.spot0), path = `M${xs},${y0} ${pts.map((q) => `L${q[0]},${q[1]}`).join(" ")} L${pts[pts.length - 1][0]},${y0}Z`;
    o += `<clipPath id="up"><rect x="0" y="0" width="${w}" height="${y0}"/></clipPath><clipPath id="dn"><rect x="0" y="${y0}" width="${w}" height="${ch - y0}"/></clipPath><path d="${path}" clip-path="url(#up)" class="${T.up ? "fgo" : "fst"}"/><path d="${path}" clip-path="url(#dn)" class="${T.up ? "fst" : "fgo"}"/>`;
  }
  o += C.map((c, i) => { const u = c[4] >= c[1], a = y(Math.max(c[1], c[4])), b = y(Math.min(c[1], c[4])); return `<g class="${u ? "u" : "d"}${st && c[0] < T.start - T.tf + 1 ? " old" : ""}"><line x1="${x(i)}" x2="${x(i)}" y1="${y(c[2])}" y2="${y(c[3])}"/><rect x="${x(i) - bw * 0.34}" width="${bw * 0.68}" y="${a}" height="${Math.max(1, b - a)}"/></g>`; }).join("");
  if (st) o += `<line x1="${xs}" x2="${xs}" y1="${top}" y2="${ch + sh}" class="v"/>`;
  let ly = -99;
  let ty = -99;
  if (an) for (const [p] of T.levels) if (p > lo && p < hi && (ty = Math.max(y(p), ty + 19))) o += `<line x1="0" x2="${w}" y1="${y(p)}" y2="${y(p)}" class="lev"/><rect x="${w + 2}" y="${ty - 9}" width="${rw - 4}" height="18" rx="4" class="lvb"/><text x="${w + rw / 2}" y="${ty + 4}" text-anchor="middle" class="lvt">${n0(p)}</text>`;
  // the one line that matters for the money: where NIFTY stood when the trade began
  if (st) o += `<line x1="${xs}" x2="${w}" y1="${y(T.spot0)}" y2="${y(T.spot0)}" class="st0"/><g data-tip="start"><rect x="${w + 1}" y="${y(T.spot0) - 9}" width="${rw - 2}" height="18" rx="4" class="p0"/><text x="${w + 6}" y="${y(T.spot0) + 4}" class="pt">${n0(T.spot0)}</text></g>`;
  const yn = st && Math.abs(y(spot) - y(T.spot0)) < 19 ? y(T.spot0) + (spot < T.spot0 ? 19 : -19) : y(spot);
  o += `<line x1="0" x2="${w}" y1="${y(spot)}" y2="${y(spot)}" class="now"/><rect x="${w + 1}" y="${yn - 9}" width="${rw - 2}" height="18" rx="4" class="pn"/><text x="${w + 6}" y="${yn + 4}" class="pt">${n0(spot)}</text>`;
  const tag = (tx, ty, s, k, right) => { const W2 = s.length * 6.25 + 12, X = right ? Math.min(tx, w - 4) - W2 : Math.max(4, Math.min(tx, w - W2 - 4)); return `<g data-tip="${k}"><rect x="${X}" y="${ty - 10}" width="${W2}" height="20" rx="5" class="tag"/><text x="${X + 6}" y="${ty + 4}" class="tagt">${s}</text></g>`; };
  if (st) o += `<g data-tip="start"><rect x="0" y="0" width="${W}" height="${top}" class="cap"/><line x1="8" x2="26" y1="12" y2="12" class="st0"/><text x="32" y="16" class="tagt">Trade began here · ${T.kind === "dir" ? (T.up ? "above is good, below is bad" : "below is good, above is bad") : "near it is good, far is bad"}</text></g>`;
  if (tr) for (const s of near) if (s.strike > lo && s.strike < hi && Math.abs(s.strike - T.spot0) > 1) o += `<line x1="${xs}" x2="${w}" y1="${y(s.strike)}" y2="${y(s.strike)}" class="str"/>${tag(w - 4, y(s.strike) + (y(s.strike) > ch - 28 ? -13 : 14), s.say, "strike", 1)}`;
  if (st) T.marks.filter((m) => m.ms <= C[C.length - 1][0] + T.tf).forEach((m) => { const X = at(m.ms), c = C[Math.round((X - 6) / bw - 0.5)] || C[N - 1]; o += `<g data-tip="${m.tip}"><circle cx="${X}" cy="${Math.min(ch - 12, y(c[3]) + 14)}" r="9" class="mk ${m.k}"/><text x="${X}" y="${Math.min(ch - 12, y(c[3]) + 14) + 4}" class="mkt">${m.n}</text></g>`; });
  // the strip: what ends this trade, on the same clock
  if (tr) {
  const S = T.end, b0 = ch + 4, bh = sh - 4, Y = (v) => b0 + 17 + ((S.hi - v) / (S.hi - S.lo)) * (bh - 24);
  o += `<rect x="0" y="${b0}" width="${W}" height="${bh}" class="strip"/>`;
  for (const [v, s, k] of S.lines) o += `<line x1="0" x2="${w}" y1="${Y(v)}" y2="${Y(v)}" class="lim ${k}"/><text x="${w + 6}" y="${Y(v) + 4}" class="ax ${k}">${s}</text>`;
  const P = S.rows.filter((r) => r[0] >= C[0][0] && r[0] <= T.now).map((r) => [at(r[0]), Y(Math.max(S.lo, Math.min(S.hi, r[1])))]); 
  if (P.length) { let p = `M${Math.max(0, P[0][0])},${P[0][1]}`; for (let i = 1; i < P.length; i++) p += S.step ? ` H${P[i][0]} V${P[i][1]}` : ` L${P[i][0]},${P[i][1]}`; p += ` H${x(N - 1)}`; o += `<path d="${p}" class="ser"/><circle cx="${x(N - 1)}" cy="${P[P.length - 1][1]}" r="3.5" class="dot"/>`; }
  o += `<text x="6" y="${b0 + 13}" class="sh">${S.title}</text>`;
  }
  const every = Math.ceil(N / 5); let pd = "";
  T.candles.forEach((c, i) => { const d = day(c[0]); if (d !== pd && (i === 0 ? N - i > 4 : true)) { o += `<text x="${Math.max(2, x(i) - 4)}" y="${H - 4}" class="ax b">${d}</text>`; pd = d; } else if (i % every === 0 && T.candles.slice(Math.max(0, i - 3), i + 4).every((q) => day(q[0]) === d)) o += `<text x="${x(i) - 12}" y="${H - 4}" class="ax">${hm(c[0])}</text>`; });
  return `<svg width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" role="img" aria-label="NIFTY candles since the trade began">${o}</svg>`;
}
const TIPS = (T) => ({
  start: T.kind === "dir" ? `NIFTY stood at ${n0(T.spot0)} when this trade began. ${T.up ? "A rise helps the trade, a fall hurts it." : "A fall helps the trade, a rise hurts it."} The shaded part shows how far it has gone.` : `NIFTY stood at ${n0(T.spot0)} when this trade began. This trade earns when NIFTY stays near that line, and loses when it runs away from it on either side.`,
  strike: "This is the strike of the option that was sold.", ...T.tips });

const legs = (T) => T.legs.map((l) => `<div class="leg"><span><b>${l.name}</b><small>${l.what}</small></span><span class="pr">${l.px}</span><b class="${cls(l.pnl)}">${inr(l.pnl)}</b></div>`).join("");
const steps = (T) => `<ol class="steps">${T.story.map((s, i) => `<li class="${s.k || ""}${i > step ? " later" : ""}${i === Math.min(step, T.story.length - 1) ? " at" : ""}"><button data-step="${i}"><time>${s.when}</time><b>${s.t}</b><span>${s.p}</span></button></li>`).join("")}</ol>`;
const lvls = (T) => `<ul class="lv">${T.levels.map(([p, s, r]) => { const d = p - T.spot; return `<li class="${d > 0 ? "a" : ""}"><b>${n0(p)}</b><span>${s}${r ? `<small>${r}</small>` : ""}</span><em>${n0(Math.abs(d))} ${d > 0 ? "above" : "below"}</em></li>`; }).join("")}</ul>`;
const list = () => `<div class="menu" id="menu"><p>Open now</p>${Object.entries(D).filter(([, t]) => t.pick).map(([k, t]) => `<button data-k="${k}" class="${k === cur ? "on" : ""}"><b>${t.name}</b><b class="${cls(t.pnl)}">${inr(t.pnl)}</b><small>${t.sub}</small></button>`).join("")}<button data-do="menu"><b>RSI 52/32, version 0.2</b><b>—</b><small>2 legs open · paper · its money shows after the chart restart</small></button><p>Closed</p><button data-k="straddle" data-v="story"><b>Straddle, version 5</b><b class="bad">−₹2,143</b><small>28 Dec · opens its story</small></button></div>`;

function draw() {
  const T = D[cur], ph = $(".phone"), sc = $("#screen");
  const btn = (id, cl, html, label) => `<button class="${cl}" data-do="${id}" aria-expanded="${open === id}"${label ? ` aria-label="${label}"` : ""}>${html}</button>`;
  const ctx = view === "analysis" ? btn("trend", "sel dn", `<span>▼ ${T.market.short}</span><i>▾</i>`) + `<span class="tfd"><i>1D ▼</i><i>4H ▼</i></span>`
    : btn("menu", "sel", `<span>${T.name}</span><i>▾</i>`) + `<b class="sum ${T.pnl == null ? "none" : cls(T.pnl)}">${T.pnl == null ? "No trade" : inr(T.pnl)}</b>`;
  const top = `<header class="h3"><div class="r1">${btn("market", "mk0", `NIFTY <b>${n0(T.spot)}</b> <i>▾</i>`)}${btn("live", "live", `● ${T.live} ▾`)}<span class="ic">${btn("bell", "ib", ico("bell") + "<em>7</em>", "Alerts")}${btn("drawer", "ib", ico("menu"), "Everything else")}</span></div>
  <div class="r2">${btn("tf", "tfb", `${T.tfn} <i>▾</i>`, "Timeframe")}<span class="vw">${["analysis", "story", "trading"].map((v) => `<button data-v="${v}" class="${v === view ? "on" : ""}">${v[0].toUpperCase() + v.slice(1)}</button>`).join("")}</span></div>
  <div class="r3">${ctx}</div></header>`;
  const say = (b, p, n) => `<div class="say"><b>${b}</b><p>${p}</p>${n ? `<p class="n"><span>Next check</span> ${n}</p>` : ""}</div>`;
  const body = view === "analysis" ? `<div class="pic" id="pic"></div>${lvls(T)}`
    : view === "story" ? `<div class="pic s" id="pic"></div><div class="play"><button data-play="-1" aria-label="Step back">‹</button><button data-play="0">▶ Play from the start</button><button data-play="1" aria-label="Step forward">›</button></div>${steps(T)}`
    : `<div class="pic" id="pic"></div>${T.legs.length ? `<div class="legs">${legs(T)}</div>` : ""}${say(T.act, T.rule, T.next)}`;
  const row = (t, d, o) => `<button data-do="none" class="${o ? "on" : ""}"><b>${t}</b>${d ? `<small>${d}</small>` : ""}</button>`;
  const POP = {
    menu: list,
    market: () => `<div class="menu mega" data-pop><p>India</p><div class="g2">${row("NIFTY", "2 trades open", 1)}</div><p>CoinDCX</p><div class="g2">${row("Gold")}${row("Silver")}${row("Natural gas")}${row("Crude oil")}</div><div class="ft">${row("All markets and strategies ›")}</div></div>`,
    tf: () => `<div class="menu tfm" data-pop><div class="g4">${["1M", "3M", "5M", "15M", "30M", "1H", "4H", "1D"].map((t) => `<button data-do="none" class="${t === T.tfn ? "on" : ""}">${t}</button>`).join("")}</div>${cur === "straddle" ? "" : "<small>This 1H candle closes in 3 minutes</small>"}</div>`,
    live: () => `<div class="menu" data-pop>${row("Live", "The chart follows the market", T.live === "LIVE")}${row("Replay a past day", "Pick a date and walk through it", T.live !== "LIVE")}</div>`,
    trend: () => `<div class="menu tr" data-pop><div class="tx"><b>${T.market.head}</b><p>${T.market.say}</p></div></div>`,
    bell: () => `<div class="menu" data-pop><div class="tx"><b>Alerts</b><p>Opens the alerts list, as today.</p></div></div>`,
    drawer: () => `<div class="veil" data-do="drawer"></div><aside class="drw" data-pop><div class="dh"><b>More</b><button data-do="drawer" aria-label="Close">✕</button></div><p>You</p>${row("Your trades", "Orders and journal")}${row("Open positions", "All markets")}<p>This chart</p>${row("Several charts", "More than one on one screen")}${row("Draw on the chart")}${row("Chart settings", "Candles, indicators, sessions")}${row("Candle closing times")}${row("What the marks mean")}<p>App</p>${row("Price feed", "Working, last checked now")}${row("Light or dark")}</aside>` };
  sc.innerHTML = top + body + `<div class="nav">${["Today", "Markets", "Journal", "Alerts", "Rules"].map((s, i) => `<span class="${i === 1 ? "on" : ""}">${ico(["sun", "bars", "book", "bell", "shield"][i])}${s}</span>`).join("")}</div>
  ${tip ? `<div class="tip" role="status">${TIPS(T)[tip]}</div>` : ""}${POP[open] ? POP[open]() : ""}`;
  const p = $("#pic"); p.innerHTML = svg(T, p.clientWidth, p.clientHeight);
  const at = $(".steps .at"); if (at) at.parentElement.scrollTop = at.offsetTop - at.parentElement.offsetTop - 8;
  document.querySelectorAll(".try button").forEach((b) => b.setAttribute("aria-pressed", b.dataset.v === view && b.dataset.k === cur));
  document.querySelectorAll(".txt [data-for]").forEach((x) => x.classList.toggle("on", x.dataset.for === view));
}
function ico(k) { const P = { book: "M5 4h12v16H5zM8 8h6", bell: "M6 17h12l-2-3V10a4 4 0 0 0-8 0v4zM10 20h4", grid: "M4 4h16v16H4zM12 4v16M4 12h16", menu: "M4 7h16M4 12h16M4 17h16", sun: "M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8M12 2v3M12 19v3M2 12h3M19 12h3", bars: "M5 20V10M10 20V5M15 20v-8M20 20V8", shield: "M12 3l7 3v6c0 5-3 7-7 9-4-2-7-4-7-9V6z" }; return `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="${P[k]}"/></svg>`; }
document.addEventListener("click", (e) => {
  const b = e.target.closest("[data-k],[data-v],[data-do],[data-tip],[data-step],[data-play]"), was = open, wt = tip; tip = "";
  if (!b) { if (was && !e.target.closest("#menu,[data-pop]")) open = ""; if (was !== open || wt) draw(); return; }
  if (b.dataset.k || b.dataset.v) { cur = b.dataset.k || cur; view = b.dataset.v || view; step = 99; clearInterval(timer); open = ""; if (D[cur].pnl == null && view !== "trading") cur = "rsi"; }
  else if (b.dataset.step) { clearInterval(timer); step = +b.dataset.step; }
  else if (b.dataset.play) { const n = D[cur].story.length - 1; clearInterval(timer); if (b.dataset.play === "0") { step = 0; timer = setInterval(() => { step++; if (step >= n) clearInterval(timer); draw(); }, 1300); } else step = Math.max(0, Math.min(n, Math.min(step, n) + +b.dataset.play)); }
  else if (b.dataset.do) open = b.dataset.do === "none" || open === b.dataset.do ? "" : b.dataset.do;
  else tip = wt === b.dataset.tip ? "" : b.dataset.tip;
  draw();
});
addEventListener("resize", draw); new MutationObserver(draw).observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
draw();
}
