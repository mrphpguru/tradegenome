"use strict";
if (!window.DATA) document.getElementById("screen").textContent = "The prices are private and not in this copy.";
else {
const $ = (q, r = document) => r.querySelector(q), css = (v) => getComputedStyle($(".phone")).getPropertyValue(`--${v}`).trim();
const inr = (v) => `${v < 0 ? "−" : "+"}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`, n0 = (v) => Math.round(v).toLocaleString("en-IN"), cls = (v) => (v < 0 ? "bad" : "good");
const D = window.DATA, IST = 19800000, hm = (ms) => { const d = new Date(ms + IST), h = d.getUTCHours(); return `${h % 12 || 12}:${String(d.getUTCMinutes()).padStart(2, "0")}`; };
const day = (ms) => new Date(ms + IST).toUTCString().slice(5, 11).trim();
let cur = "rsi", open = "", levels = false, tip = "";
const last = (rows, t) => { let r = rows[0]; for (const x of rows) if (x[0] <= t) r = x; return r; };

function svg(T, W, H) {
  const rw = 58, w = W - rw, sh = 66, ch = H - sh - 18, C = T.candles, N = C.length, bw = (w - 34) / N, x = (i) => 6 + bw * (i + 0.5);
  const at = (ms) => { let i = 0; while (i < N - 1 && C[i + 1][0] <= ms) i++; return x(i); };
  const near = T.strikes.filter((s) => s.main), inview = [T.spot0, T.spot];
  let lo = Math.min(...C.map((c) => c[3]), ...inview), hi = Math.max(...C.map((c) => c[2]), ...inview); const pad = (hi - lo) * 0.09; lo -= pad; hi += pad;
  const top = 24, y = (p) => top + 4 + ((hi - p) / (hi - lo)) * (ch - top - 8), xs = Math.max(0, at(T.start));
  let o = "";
  const step = [10, 20, 25, 50, 100, 200].find((s) => (hi - lo) / s < 7);
  for (let p = Math.ceil(lo / step) * step; p < hi; p += step) o += `<line x1="0" x2="${w}" y1="${y(p)}" y2="${y(p)}" class="grid"/>${Math.abs(y(p) - y(T.spot)) > 15 && Math.abs(y(p) - y(T.spot0)) > 15 ? `<text x="${w + 6}" y="${y(p) + 4}" class="ax">${n0(p)}</text>` : ""}`;
  // from the start of the trade to now: the side NIFTY has moved to is shaded in the colour of what it does to this trade
  if (T.kind === "dir") {
    const pts = C.map((c, i) => [x(i), y(c[4]), c[0]]).filter((q) => q[2] >= T.start - T.tf + 1), y0 = y(T.spot0), path = `M${xs},${y0} ${pts.map((q) => `L${q[0]},${q[1]}`).join(" ")} L${pts[pts.length - 1][0]},${y0}Z`;
    o += `<clipPath id="up"><rect x="0" y="0" width="${w}" height="${y0}"/></clipPath><clipPath id="dn"><rect x="0" y="${y0}" width="${w}" height="${ch - y0}"/></clipPath><path d="${path}" clip-path="url(#up)" class="${T.up ? "fgo" : "fst"}"/><path d="${path}" clip-path="url(#dn)" class="${T.up ? "fst" : "fgo"}"/>`;
  }
  o += C.map((c, i) => { const u = c[4] >= c[1], a = y(Math.max(c[1], c[4])), b = y(Math.min(c[1], c[4])); return `<g class="${u ? "u" : "d"}${c[0] < T.start - T.tf + 1 ? " old" : ""}"><line x1="${x(i)}" x2="${x(i)}" y1="${y(c[2])}" y2="${y(c[3])}"/><rect x="${x(i) - bw * 0.34}" width="${bw * 0.68}" y="${a}" height="${Math.max(1, b - a)}"/></g>`; }).join("");
  o += `<line x1="${xs}" x2="${xs}" y1="${top}" y2="${ch + sh}" class="v"/>`;
  let ly = -99;
  if (levels) for (const [p, s] of T.levels) if (p > lo && p < hi && Math.abs(y(p) - ly) > 13 && (ly = y(p))) o += `<line x1="0" x2="${w}" y1="${y(p)}" y2="${y(p)}" class="lev"/><text x="6" y="${y(p) - 3}" class="levt">${s}</text>`;
  // the one line that matters for the money: where NIFTY stood when the trade began
  o += `<line x1="${xs}" x2="${w}" y1="${y(T.spot0)}" y2="${y(T.spot0)}" class="st0"/><g data-tip="start"><rect x="${w + 1}" y="${y(T.spot0) - 9}" width="${rw - 2}" height="18" rx="4" class="p0"/><text x="${w + 6}" y="${y(T.spot0) + 4}" class="pt">${n0(T.spot0)}</text></g>`;
  const yn = Math.abs(y(T.spot) - y(T.spot0)) < 19 ? y(T.spot0) + (T.spot < T.spot0 ? 19 : -19) : y(T.spot);
  o += `<line x1="0" x2="${w}" y1="${y(T.spot)}" y2="${y(T.spot)}" class="now ${T.pnl < 0 ? "bad" : "good"}"/><rect x="${w + 1}" y="${yn - 9}" width="${rw - 2}" height="18" rx="4" class="${T.pnl < 0 ? "pb" : "pg"}"/><text x="${w + 6}" y="${yn + 4}" class="pt">${n0(T.spot)}</text>`;
  const tag = (tx, ty, s, k, right) => { const W2 = s.length * 6.25 + 12, X = right ? Math.min(tx, w - 4) - W2 : Math.max(4, Math.min(tx, w - W2 - 4)); return `<g data-tip="${k}"><rect x="${X}" y="${ty - 10}" width="${W2}" height="20" rx="5" class="tag"/><text x="${X + 6}" y="${ty + 4}" class="tagt">${s}</text></g>`; };
  o += `<g data-tip="start"><rect x="0" y="0" width="${W}" height="${top}" class="cap"/><line x1="8" x2="26" y1="12" y2="12" class="st0"/><text x="32" y="16" class="tagt">Trade began here · ${T.kind === "dir" ? (T.up ? "above is good, below is bad" : "below is good, above is bad") : "near it is good, far is bad"}</text></g>`;
  for (const s of near) if (s.strike > lo && s.strike < hi && Math.abs(s.strike - T.spot0) > 1) o += `<line x1="${xs}" x2="${w}" y1="${y(s.strike)}" y2="${y(s.strike)}" class="str"/>${tag(w - 4, y(s.strike) + (y(s.strike) > ch - 28 ? -13 : 14), s.say, "strike", 1)}`;
  T.marks.forEach((m) => { const X = at(m.ms), c = C[Math.round((X - 6) / bw - 0.5)] || C[N - 1]; o += `<g data-tip="${m.tip}"><circle cx="${X}" cy="${Math.min(ch - 12, y(c[3]) + 14)}" r="9" class="mk ${m.k}"/><text x="${X}" y="${Math.min(ch - 12, y(c[3]) + 14) + 4}" class="mkt">${m.n}</text></g>`; });
  // the strip: what ends this trade, on the same clock
  const S = T.end, b0 = ch + 4, bh = sh - 4, Y = (v) => b0 + 17 + ((S.hi - v) / (S.hi - S.lo)) * (bh - 24);
  o += `<rect x="0" y="${b0}" width="${W}" height="${bh}" class="strip"/>`;
  for (const [v, s, k] of S.lines) o += `<line x1="0" x2="${w}" y1="${Y(v)}" y2="${Y(v)}" class="lim ${k}"/><text x="${w + 6}" y="${Y(v) + 4}" class="ax ${k}">${s}</text>`;
  const P = S.rows.filter((r) => r[0] >= C[0][0] && r[0] <= T.now).map((r) => [at(r[0]), Y(Math.max(S.lo, Math.min(S.hi, r[1])))]); 
  if (P.length) { let p = `M${Math.max(0, P[0][0])},${P[0][1]}`; for (let i = 1; i < P.length; i++) p += S.step ? ` H${P[i][0]} V${P[i][1]}` : ` L${P[i][0]},${P[i][1]}`; p += ` H${x(N - 1)}`; o += `<path d="${p}" class="ser"/><circle cx="${x(N - 1)}" cy="${P[P.length - 1][1]}" r="3.5" class="dot"/>`; }
  o += `<text x="6" y="${b0 + 13}" class="sh">${S.title}</text>`;
  const every = Math.ceil(N / 5); let pd = "";
  C.forEach((c, i) => { const d = day(c[0]); if (d !== pd && (i === 0 ? N - i > 4 : true)) { o += `<text x="${Math.max(2, x(i) - 4)}" y="${H - 4}" class="ax b">${d}</text>`; pd = d; } else if (i % every === 0 && C.slice(Math.max(0, i - 3), i + 4).every((q) => day(q[0]) === d)) o += `<text x="${x(i) - 12}" y="${H - 4}" class="ax">${hm(c[0])}</text>`; });
  return `<svg width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" role="img" aria-label="NIFTY candles since the trade began">${o}</svg>`;
}
const TIPS = (T) => ({
  start: T.kind === "dir" ? `NIFTY stood at ${n0(T.spot0)} when this trade began. ${T.up ? "A rise helps the trade, a fall hurts it." : "A fall helps the trade, a rise hurts it."} The shaded part shows how far it has gone.` : `NIFTY stood at ${n0(T.spot0)} when this trade began. This trade earns when NIFTY stays near that line, and loses when it runs away from it on either side.`,
  strike: "This is the strike of the option that was sold.", ...T.tips });

const legs = (T) => T.legs.map((l) => `<div class="leg"><span><b>${l.name}</b><small>${l.what}</small></span><span class="pr">${l.px}</span><b class="${cls(l.pnl)}">${inr(l.pnl)}</b></div>`).join("");
const story = (T) => `<div class="sheet" id="sheet"><button class="grab" data-do="close" aria-label="Close the story"><i></i></button><h2>The story of this trade</h2><ol>${T.story.map((s) => `<li class="${s.k || ""}"><time>${s.when}</time><b>${s.t}</b><p>${s.p}</p></li>`).join("")}</ol>${T.days ? `<h3>Your money, day by day</h3>${T.days.map((d) => `<div class="dy"><span>${d[0]}</span><i><u class="${cls(d[1])}" style="width:${Math.max(3, Math.abs(d[1]) / Math.max(...T.days.map((q) => Math.abs(q[1]))) * 100)}%"></u></i><b class="${cls(d[1])}">${inr(d[1])}</b></div>`).join("")}` : ""}</div>`;
const list = () => `<div class="menu" id="menu"><p>Open now</p>${Object.entries(D).filter(([, t]) => t.pick).map(([k, t]) => `<button data-k="${k}" class="${k === cur ? "on" : ""}"><b>${t.name}</b><b class="${cls(t.pnl)}">${inr(t.pnl)}</b><small>${t.sub}</small></button>`).join("")}<button data-do="menu"><b>RSI 52/32, version 0.2</b><b>—</b><small>2 legs open · paper · its money shows after the chart restart</small></button><p>Closed</p><button data-k="straddle"><b>Straddle, version 5</b><b class="bad">−₹2,143</b><small>28 Dec · opens its story</small></button></div>`;

function draw() {
  const T = D[cur], ph = $(".phone"), sc = $("#screen");
  sc.innerHTML = `<div class="hd"><b class="mk0">NIFTY ▾</b><span class="live">● ${T.live}</span><span class="ic">${ico("book")}${ico("bell")}${ico("grid")}${ico("menu")}</span></div>
  <div class="tf"><span>${T.tfs.map((t) => `<i class="${t === T.tfn ? "on" : ""}">${t}</i>`).join("")}</span><span class="vw"><i>Analysis</i><i>Story</i><i class="on">Trading</i></span></div>
  <div class="card"><button class="sel" data-do="menu" aria-expanded="${open === "menu"}"><span>${T.name}</span><i>▾</i></button><b class="sum ${cls(T.pnl)}">${inr(T.pnl)}</b><p>${T.say}</p></div>
  <div class="pic" id="pic"></div>
  <div class="legs">${legs(T)}</div>
  <button class="peek" data-do="story"><i></i><span><b>Story</b> ${T.peek}</span><em>▲</em></button>
  <div class="nav">${["Today", "Markets", "Journal", "Alerts", "Rules"].map((s, i) => `<span class="${i === 1 ? "on" : ""}">${ico(["sun", "bars", "book", "bell", "shield"][i])}${s}</span>`).join("")}</div>
  ${tip ? `<div class="tip" role="status">${TIPS(T)[tip]}</div>` : ""}${open === "menu" ? list() : open === "story" ? story(T) : ""}`;
  const p = $("#pic"); p.innerHTML = svg(T, p.clientWidth, p.clientHeight);
  document.querySelectorAll(".try button[data-k]").forEach((b) => b.setAttribute("aria-pressed", b.dataset.k === cur)); $("#lev").setAttribute("aria-pressed", levels);
}
function ico(k) { const P = { book: "M5 4h12v16H5zM8 8h6", bell: "M6 17h12l-2-3V10a4 4 0 0 0-8 0v4zM10 20h4", grid: "M4 4h16v16H4zM12 4v16M4 12h16", menu: "M4 7h16M4 12h16M4 17h16", sun: "M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8M12 2v3M12 19v3M2 12h3M19 12h3", bars: "M5 20V10M10 20V5M15 20v-8M20 20V8", shield: "M12 3l7 3v6c0 5-3 7-7 9-4-2-7-4-7-9V6z" }; return `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="${P[k]}"/></svg>`; }
document.addEventListener("click", (e) => {
  const b = e.target.closest("[data-k],[data-do],[data-tip],#lev"), was = open, wt = tip; tip = "";
  if (!b) { if (was === "menu" && !e.target.closest("#menu")) open = ""; if (was !== open || wt) draw(); return; }
  if (b.id === "lev") levels = !levels;
  else if (b.dataset.k) { cur = b.dataset.k; open = ""; }
  else if (b.dataset.do) open = b.dataset.do === "close" || open === b.dataset.do ? "" : b.dataset.do;
  else tip = wt === b.dataset.tip ? "" : b.dataset.tip;
  draw();
});
addEventListener("resize", draw); new MutationObserver(draw).observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
draw();
}
