// What this drawing adds to Sentinel's own pages. Everything else on the page is Sentinel's.
const goTo = (pick, view) => { try { if (pick) sessionStorage.setItem("m134.pick", pick); sessionStorage.setItem("m134.view", view || "story"); } catch { /* fine */ } location.href = "chart.html"; };
const mInr = (v) => `${Math.round(v) < 0 ? "−" : Math.round(v) > 0 ? "+" : ""}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`;
const mCls = (v) => (v < -0.5 ? "dn" : v > 0.5 ? "up" : "");

// ---- Today: the page stays as it is; a market's own row now also tells about its strategy trades
const LINES = (ts) => (ts || []).map((t) => `<span class="tr"><b>${t.name}</b><b class="m ${t.inr == null ? "" : t.inr >= 0 ? "go" : "stop"}">${t.inr == null ? "" : mInr(t.inr)}</b><span>${t.now}</span></span>`).join("");
const SAY = (m) => { let x = document.getElementById("m134toast"); if (!x) { x = document.createElement("div"); x.id = "m134toast"; document.body.append(x); } x.textContent = m; x.className = "on"; clearTimeout(SAY.t); SAY.t = setTimeout(() => (x.className = ""), 2600); };
document.addEventListener("click", (e) => {
  if (e.target.closest('#viewsw [data-view="story"], [data-story^="rsi"]') && S.mode === "live" && S.view !== "story") { e.stopPropagation(); return goTo("rsi", "story"); }  // 📖 opens the open trade's own story
  const a = e.target.closest("a[href]");
  if (!a) return;
  const h = decodeURIComponent(a.getAttribute("href"));
  if (h === "#" || /^#/.test(h)) return;
  e.preventDefault(); e.stopPropagation();  // the drawing has two pages: Today and the chart
  const m = h.match(/story=([a-z0-9]+)/i), k = m && { v69: "straddle", v78: "natgas", rsi: "rsi", rsi5232: "rsi" }[m[1]];
  if (k) { try { const at = h.match(/at=(\d+)/); at ? sessionStorage.setItem("m134.at", at[1]) : sessionStorage.removeItem("m134.at"); } catch { /* fine */ } return goTo(k, "story"); }
  if (/:8780|nifty/i.test(h) || /^NIFTY/.test(a.textContent.trim())) return goTo("rsi", "trading");
  const t = a.textContent.trim();
  if (/^(Today|⌂)/.test(t) || /Home/.test(t)) return void (location.href = "today.html");
  if (/^Markets/.test(t) && typeof openMarkets === "function") return openMarkets();
  if (/^Markets/.test(t)) return goTo("rsi", "trading");
  SAY(/^GOLD/.test(t) ? "This drawing has no gold candles. In Sentinel this opens the gold chart, as today." : "This part stays as it is today. It is not in the drawing.");
}, true);

// ---- the chart page: the coach's card and the switch list
window.OTHERS = [
  { label: "GOLD", port: 8766, cards: [{ name: "EMA5", state: "OPEN", side: "short", stage: "open", now: "", title: "open", reason: "" }] },
];
window.MARKETS = [
  { key: "xau", label: "GOLD", dp: 2, price: 3608.1, chg: null, score: null, port: 8766, strat: "EMA5 · trade open" },
  { key: "nifty", label: "NIFTY", dp: 2, price: 0, chg: 0, chg_pct: 0.31, score: -25, port: 8780, strat: "RSI 52/32 · 2 legs open" },
  { key: "natgas_mcx", label: "MCX · Nat gas mini", dp: 1, price: null, chg: null, score: null, port: 0, story: "v78", strat: "Version 5 · starts tomorrow 10:00" },
];
window.COACH_ANSWER = (d) => {
  const v = d.now.versions[0], r = d.now.rsi[d.now.rsi.length - 1][2];
  return { ...d.coach, none: null, cards: [{ setup: { name: "RSI 52/32", side: "short", stage: "open", phase: "entered", story: "rsi", now: "NIFTY is 1,658 points below the sold 27,000 call. The trade ends if the hourly RSI closes above 52.", legs: 2 },
    verdict: { state: "OPEN", title: "Nothing for you to do", reason: "The trade is going your way and runs by its rule." },
    beats: [{ beat: "FOCUS", status: "ok", text: "NIFTY is 1,658 points below your 27,000 call", source: "sold strike and the price now" },
      { beat: "TRUST", status: "ok", text: "Sold call +₹3,790, insurance −₹549", source: "live Kotak prices" },
      { beat: "TRIGGER", status: "ok", text: `Hourly RSI ${r.toFixed(1)}. Everything closes above 52`, source: "next hourly candle closes at 3:15 PM" }],
    plan: { name: "RSI 52/32", source: "the rule", steps: ["Hold while hourly RSI stays at 52 or below.", "18 January: the insurance is replaced by a new one. The trade goes on.", "RSI above 52: both legs close, and only then the trade is over."] }, size: null }] };
};

// ---- the Story's POSITION box for a trade of many legs: the coach's sentence, the total, each leg in money, day by day
const MULTI = {
  k: "", open: false,
  net(s) { const v = S.mode === "live" && S.paper && s.strategy === "rsi5232" ? S.paper.versions.find((x) => x.status === "open") : null; return v ? v.net_inr : null; },
  T: (ms) => new Date(ms + 19800000).toISOString(), day: (ms) => MULTI.T(ms).slice(0, 10),
  dn(d) { return new Date(d + "T12:00:00Z").toUTCString().slice(0, 11).replace(",", ""); },
  sg: (l) => (l.role === "sold" ? 1 : -1),
  px(l, t) { let v = l.open_px; if (l.close_ms != null && t >= l.close_ms) return l.close_px != null ? l.close_px : l.prices[l.prices.length - 1][1]; for (const p of l.prices) { if (p[0] > t) break; v = p[1]; } return v; },
  pl: (l, t) => (t < l.open_ms ? 0 : MULTI.sg(l) * (l.open_px - MULTI.px(l, t)) * l.qty),
  shut: (l, t) => l.close_ms != null && t >= l.close_ms,
  sum: (P, t) => P.legs.reduce((a, l) => { const v = MULTI.pl(l, t); a[MULTI.shut(l, t) ? "c" : "o"] += v; a.t += v; return a; }, { c: 0, o: 0, t: 0 }),
  k0: (l) => +l.name.split(" ")[0].replace(/,/g, ""), nm: (l) => `${l.name.split(" ")[0]} ${l.cp}`,
  lanes(P) { const m = new Map(); for (const l of P.legs) { const k = `${l.role}|${l.cp}`; m.has(k) ? m.get(k).push(l) : m.set(k, [l]); } return [...m.values()]; },
  under(P, t) { const m = (S.day && S.day.bars["1M"]) || []; let v = null; for (const b of m) { if (b.ct * 1000 > t + 1000) break; v = +b.c; } if (v == null && P.nifty) { const q = [...P.nifty].reverse().find((x) => x[0] <= t); v = q ? q[1] : null; } return v; },
  say(P, t) {
    const up = P.legs.filter((l) => l.open_ms <= t), o = up.filter((l) => !MULTI.shut(l, t)), last = up.filter((l) => MULTI.shut(l, t)).sort((a, b) => a.close_ms - b.close_ms).pop();
    const wait = MULTI.lanes(P).filter((ls) => !ls.some((l) => l.open_ms <= t && !MULTI.shut(l, t)) && ls.some((l) => l.open_ms > t) && ls.some((l) => l.open_ms <= t)).map((ls) => ls[0]);
    const W = { leg_stop: "hit its stop", leg_target: "reached its target", at_cost: "came back to its start price and closed" };
    if (P.end_ms != null && t >= P.end_ms) return [`<b>The trade is over.</b> Every leg is closed. Result ${MULTI.b(P.net_inr)} after ₹${Math.round(P.charges)} charges.`, 1];
    let s = "", act = 0;
    if (last && MULTI.day(last.close_ms) === MULTI.day(t)) { s = `The ${MULTI.nm(last)} ${W[last.why] || "closed"}: ${MULTI.b(MULTI.pl(last, t))}. <b>The trade is not over.</b> `; act = 1; }
    const fu = o.find((l) => l.cp === "future"), hd = o.find((l) => l.role === "hedge");
    if (fu && hd) { const fv = MULTI.pl(fu, t), hv = MULTI.pl(hd, t); s += fv >= 0 ? `The future earns ${MULTI.b(fv)} while NIFTY is above your price. The put costs you ${MULTI.b(hv)}, that is the price of protection. ` : `NIFTY fell, so the future is at ${MULTI.b(fv)}. The put pays back ${MULTI.b(hv)}. `; }
    const u = MULTI.under(P, t), sold = o.filter((l) => l.role === "sold");
    if (sold.length && u != null) s += sold.length > 1 && sold.every((l) => MULTI.k0(l) === MULTI.k0(sold[0])) ? `${P.und} is <b>${Math.abs(u - MULTI.k0(sold[0])).toFixed(0)} ${u < MULTI.k0(sold[0]) ? "below" : "above"}</b> ${MULTI.k0(sold[0]).toLocaleString("en-IN")}, the strike of both legs. ` : `${P.und} is ` + sold.map((l) => { const d = u - MULTI.k0(l), a = Math.abs(d); return `<b>${a >= 100 ? Math.round(a).toLocaleString("en-IN") : a.toFixed(1)} ${d < 0 ? "below" : "above"}</b> your ${MULTI.nm(l)}`; }).join(" and ") + ". ";
    if (wait.length) s += `The ${MULTI.nm(wait[0])} is sold again if its price comes back to ₹${wait[0].open_px.toFixed(2)}. `;
    return [s + "Nothing for you to do.", act];
  },
  b: (v) => `<b class="${mCls(v)}">${mInr(v)}</b>`,
  html(s) {
    const P = s.position, esc = COACH.esc, live = S.mode === "live", lp = live && S.paper ? S.paper.versions.find((v) => v.status === "open" && s.strategy === "rsi5232") : null;
    const t = live ? Date.now() : Math.min(S.asOf * 1000, Date.now()), M = MULTI, w = (ms) => `${M.dn(M.day(ms))}, ${M.T(ms).slice(11, 16)}`;
    if (t < P.start_ms) return `<div class="stpos" id="stpos"><div class="stposh">POSITION · at ${w(t)}</div><p class="stfoot">Not in the trade yet: it opens ${w(P.start_ms)}.</p></div>`;
    const over = P.end_ms != null && t >= P.end_ms, m = M.sum(P, t), [say, act] = M.say(P, t), open = P.legs.filter((l) => l.open_ms <= t && !M.shut(l, t)).length;
    // one clock for every row: trading days side by side, nights left out
    const days = [...S.dataDays].sort().filter((d) => d >= M.day(P.start_ms) && d <= M.day(P.end_ms != null ? P.end_ms : Date.now())), h0 = P.und === "NIFTY" ? 555 : 540, hN = P.und === "NIFTY" ? 375 : 870;
    const one = days.length === 1, min = (ms) => { const q = M.T(ms); return Math.max(0, Math.min(hN, +q.slice(11, 13) * 60 + +q.slice(14, 16) + +q.slice(17, 19) / 60 - h0)); };
    const u = (ms) => { let i = days.indexOf(M.day(ms)); if (i < 0) { i = days.filter((d) => d < M.day(ms)).length; return i * hN; } return i * hN + min(ms); };
    const a = one ? u(P.start_ms) - 4 : 0, z = one ? u(P.end_ms || Date.now()) + 4 : days.length * hN, Wd = 320, G = 44, pw = Wd - G, X = (ms) => ((Math.max(a, Math.min(z, u(ms))) - a) / (z - a)) * pw;
    const ts = [...new Set(P.legs.flatMap((l) => [l.open_ms, ...l.prices.map((p) => p[0]), ...(l.close_ms != null ? [l.close_ms] : [])]))].sort((x, y) => x - y), end = P.end_ms != null ? P.end_ms : ts[ts.length - 1];
    const now = `<line x1="${X(t)}" x2="${X(t)}" y1="0" y2="200" style="stroke:var(--accent);stroke-width:1.5"/>`;
    const lane = (segs, H, extra = () => "") => {  // segs: [{from, to, f(t), shut, why}] ; the scale covers the whole trade, so the picture never jumps
      let lo = 0, hi = 0; for (const q of segs) for (const x of ts) if (x >= q.from && x <= q.to) { const v = q.f(x); lo = Math.min(lo, v); hi = Math.max(hi, v); }
      const Y = (v) => 5 + ((hi - v) / (hi - lo || 1)) * (H - 10), id = `m${Math.random().toString(36).slice(2, 7)}`;
      let g = `<clipPath id="${id}u"><rect width="${Wd}" height="${Y(0)}"/></clipPath><clipPath id="${id}d"><rect y="${Y(0)}" width="${Wd}" height="${H}"/></clipPath><line x1="0" x2="${pw}" y1="${Y(0)}" y2="${Y(0)}" style="stroke:var(--rule-2)"/>`;
      for (const q of segs) {
        if (q.from > t) continue;
        const e = Math.min(t, q.to), pts = ts.filter((x) => x >= q.from && x <= e).map((x) => [X(x), Y(q.f(x))]); pts.push([X(e), Y(q.f(e))]);
        const d = pts.map((p, i) => (i ? `H${p[0].toFixed(1)}V${p[1].toFixed(1)}` : `M${p[0].toFixed(1)} ${p[1].toFixed(1)}`)).join("");
        for (const [k, c] of [["u", "go"], ["d", "stop"]]) g += `<path d="${d}V${Y(0)}H${pts[0][0]}Z" style="fill:var(--${c});opacity:.25" clip-path="url(#${id}${k})"/>`;
        g += `<path d="${d}" fill="none" style="stroke:var(--ink);stroke-width:1.8"/>`;
        const L = pts[pts.length - 1], v = q.f(e), cx = Math.max(7, Math.min(pw - 7, L[0])), cy = Math.max(7, Math.min(H - 7, L[1]));
        g += q.end && t >= q.to ? `<circle cx="${cx}" cy="${cy}" r="7" style="fill:var(--${v < 0 ? "stop" : "go"})"/><text x="${cx}" y="${cy + 3.5}" text-anchor="middle" style="fill:var(--bg);font-weight:700">${v < 0 ? "✕" : "✓"}</text>` : `<circle cx="${L[0]}" cy="${L[1]}" r="3.5" style="fill:var(--ink)"/>`;
      }
      return `<svg class="ml" viewBox="0 0 ${Wd} ${H}" aria-hidden="true">${g}${now}<text x="${pw + 5}" y="${Y(0) + 4}" style="fill:var(--ink-3)">₹0</text>${extra(Y, H)}</svg>`;
    };
    const rows = M.lanes(P).map((ls) => {
      const seen = ls.filter((l) => l.open_ms <= t), c = seen[seen.length - 1] || ls[0], sh = !seen.length || M.shut(c, t), v = seen.reduce((q, l) => q + M.pl(l, t), 0), st = c.stop && c.stop.length ? [...c.stop].reverse().find((x) => x[0] <= t) || c.stop[0] : null;
      return `<div class="mleg${sh ? " shut" : ""}"><div class="h"><span class="sttag ${c.role === "sold" ? "sell" : "buy"}">${c.role === "sold" ? "SOLD" : c.role === "hedge" ? "INSURANCE" : "BOUGHT"}</span><b>${esc(c.name)}${seen.length > 1 ? ` <small>· ${ls[0].again === 0 && ls[1] && ls[1].name !== ls[0].name ? `replaced ${seen.length - 1} time${seen.length > 2 ? "s" : ""}` : `entered ${seen.length} times`}</small>` : ""}</b><b class="v ${mCls(v)}">${seen.length ? mInr(v) : "—"}</b>` +
        `<span class="m">${seen.length ? `in ${c.open_px.toFixed(2)} → ${sh ? "out" : "now"} ${M.px(c, t).toFixed(2)}${!sh && st ? ` · stop ${st[1].toFixed(2)}` : ""}${sh && !over && ls.some((l) => l.open_ms > t) ? " · waits to enter again" : ""}` : "not open yet"}</span></div>` +
        lane(ls.map((l) => ({ from: l.open_ms, to: l.close_ms != null ? l.close_ms : end, end: l.close_ms != null, f: (x) => M.pl(l, x) })), 46) + "</div>";
    }).join("");
    const lab = one ? [w(P.start_ms).slice(-5), w(end).slice(-5)] : [M.dn(days[0]).slice(4), M.dn(days[days.length - 1]).slice(4)];
    // day by day, with the week's total
    let dd = "", pv = 0, wk = null, mo = null, mv = 0; const longT = days.length > 25;
    if (!one) days.forEach((d) => {
      if (longT && Date.parse(d + "T03:30:00Z") > t) return;  // what has not happened yet at this moment is not told
      const e = Date.parse(d + "T18:30:00Z") - 1, eod = Math.min(e, P.end_ms != null ? P.end_ms : e), fin = P.end_ms != null && eod >= P.end_ms, v = fin ? P.net_inr : M.sum(P, eod).t, W = Math.floor((Date.parse(d) / 864e5 + 3) / 7);
      if (longT && d.slice(0, 7) !== mo) { mo = d.slice(0, 7); const ld = days.filter((q) => q.startsWith(mo)).pop(), le = Math.min(t, Date.parse(ld + "T18:30:00Z") - 1), tv = P.end_ms != null && le >= P.end_ms ? P.net_inr : M.sum(P, le).t, late = Date.parse(d + "T03:30:00Z") > t; if (wk != null) dd += "</details>"; wk = null; dd += `<div class="mmo"><span>${new Date(d + "T12:00:00Z").toLocaleString("en-GB", { month: "long", timeZone: "UTC" })}</span>${late ? "<span></span>" : M.b(tv - mv)}</div>`; mv = tv; }
      if (W !== wk) { const was = wk; wk = W; const ld = days.filter((q) => Math.floor((Date.parse(q) / 864e5 + 3) / 7) === W).pop(), le = longT ? Math.min(t, Date.parse(ld + "T18:30:00Z") - 1) : Date.parse(ld + "T18:30:00Z") - 1, lf = P.end_ms != null && le >= P.end_ms; if (longT) dd += `${was != null ? "</details>" : ""}<details class="mwd"><summary><span>Week of ${M.dn(d).slice(4)}</span><span>${M.b((lf ? P.net_inr : M.sum(P, le).t) - pv)}</span></summary>`; else dd += `<div class="mwk"><span>Week of ${M.dn(d).slice(4)}</span><span>trade at the end ${M.b(lf ? P.net_inr : M.sum(P, le).t)}</span></div>`; }
      const ev = P.legs.flatMap((l) => [...(M.day(l.open_ms) === d ? [`${M.nm(l)} ${l.role === "sold" ? "sold" : "bought"}${l.again ? " again" : ""}`] : []), ...(l.close_ms != null && M.day(l.close_ms) === d ? [`${M.nm(l)} closed ${M.b(M.pl(l, l.close_ms))}`] : [])]);
      dd += `<button type="button" class="mday${Date.parse(d + "T03:30:00Z") > t ? " later" : ""}" data-d="${d}"><span class="t">${M.dn(d)}</span><span>${ev.length ? ev.join(", ") + (fin ? ". <b>Trade over</b>" : "") : "No leg changed"}</span><span class="n ${mCls(v - pv)}">${mInr(v - pv)}</span></button>`; pv = v;
    });
    const total = over ? P.net_inr : lp ? lp.net_inr : m.t;
    return `<div class="stpos" id="stpos"><div class="stposh">POSITION · ${live ? "now" : `at ${w(t)}`} · ${over ? "TRADE OVER" : `${open} LEG${open === 1 ? "" : "S"} OPEN`}</div>` +
      `<div class="mcoach${act ? " act" : ""}"><b class="k">THE COACH</b>${say}</div>` +
      `<div class="stpost" style="border:0;padding:0"><span>${over ? "Result, after charges" : lp ? "Whole trade now, after charges" : "Whole trade now, before charges"}</span><b class="${mCls(total)}">${mInr(total)}</b><small>closed legs ${mInr(m.c)} · open legs ${mInr(m.o)}</small></div>` +
      rows + `<div class="mleg"><div class="h"><span></span><b>All legs together</b><b class="v ${mCls(m.t)}">${mInr(m.t)}</b></div>` +
      lane([{ from: P.start_ms, to: end, end: false, f: (x) => M.sum(P, x).t }], 64) + `<svg class="ml" viewBox="0 0 ${Wd} 14"><text x="0" y="10" style="fill:var(--ink-3)">${lab[0]}</text><text x="${pw}" y="10" text-anchor="end" style="fill:var(--ink-3)">${lab[1]}</text></svg></div>` +
      (dd ? `<details class="mdays"${M.open ? " open" : ""}><summary>${longT ? "Month by month, week by week" : "Day by day, with each week's total"}</summary>${dd}${longT ? "</details>" : ""}</details>` : "") + "</div>";
  },
};
document.addEventListener("toggle", (e) => { if (e.target.classList && e.target.classList.contains("mdays")) MULTI.open = e.target.open; }, true);
document.addEventListener("click", (e) => { const b = e.target.closest(".mday"); if (b) loadDay(b.dataset.d, Date.parse(b.dataset.d + "T03:45:00Z") / 1000 + 3600).then(() => setTimeout(toNow, 100)); });

const toNow = () => document.getElementById("chartwrap").dispatchEvent(new Event("wheel")) && document.getElementById("navlatest").click();
// a Story opens at the moment that was tapped (else a day into the long trade), not before the trade began
(async () => {
  if (window.TODAY || !/story=/.test(window.__Q)) return;
  let at = 0; try { at = +sessionStorage.getItem("m134.at") || 0; sessionStorage.removeItem("m134.at"); } catch { /* fine */ }
  at = at || { straddle: 1798432300000, natgas: Date.parse("2026-09-28T06:30:00Z"), rsi: 0, hybrid: Date.parse("2026-10-13T06:00:00Z"), months: Date.parse("2026-11-06T10:00:00Z") }[window.PICK];
  for (let i = 0; i < 60; i++) { await new Promise((r) => setTimeout(r, 100)); if (typeof S !== "undefined" && S.day && document.getElementById("stpos")) break; }
  await new Promise((r) => setTimeout(r, 400));
  if (!at) { const b = [...document.querySelectorAll(".storypanel button")].find((x) => /Live$/.test(x.textContent.trim())); if (b) b.click(); await new Promise((r) => setTimeout(r, 1200)); for (const w of [0, 700, 1500]) setTimeout(() => toNow(), w); return; }
  const d = new Date(at + 19800000).toISOString().slice(0, 10);
  if (S.day.date !== d) await loadDay(d, at / 1000); else setAsOfSec(at / 1000);
  if (!/^(hybrid|months)$/.test(window.PICK)) for (const w of [200, 900, 1800]) setTimeout(() => toNow(), w);
})();
if (window.PICK === "natgas") document.documentElement.classList.add("nochip");
