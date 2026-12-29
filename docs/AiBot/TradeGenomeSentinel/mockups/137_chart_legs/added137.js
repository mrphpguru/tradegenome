// mockup 137: money and each leg of the picked trade under the candles, on the chart's own time scale. Drawn from the trade's
// stored prices; the page around it is Sentinel's own.
const CASES = {
  straddle: { id: "v69", name: "NIFTY straddle, version 5", kind: "Options only · 35 minutes", src: "Paper trade of 28 December", inr: -2143 },
  hybrid: { id: "hyb", name: "Future with a put", kind: "Hybrid · 8 trading days", src: "Example, not your trade: real NIFTY prices, option prices calculated", inr: 19061 },
  months: { id: "m173", name: "RSI 52/32, sold put", kind: "Options · 8 weeks, insurance replaced", src: "Tested trade, 9 October to 4 December", inr: 9777 },
  rsi: { id: "rsi", name: "RSI 52/32, sold call", kind: "Options · open now, day 7", src: "Paper trade", inr: 3147 },
};
const LEGS = {
  P: null, tab: 0, off: false, hover: null,
  M: MULTI,
  t() { return LEGS.hover != null ? LEGS.hover : S.mode === "live" ? Date.now() : S.asOf * 1000; },
  async load() {
    const d = await window.DATA, live = S.mode === "live";
    let k = null; try { k = live ? sessionStorage.getItem("m137.trade") : null; } catch { /* fine */ }
    k = k || (live ? "rsi" : window.STORY_ID);
    LEGS.m1 = d.m1.length ? d.m1 : d.h1.map((h) => [h[0] + 36e5 - 1, ...h.slice(1)]); LEGS.key = k; LEGS.all = d.stories; LEGS.s = d.stories[k]; LEGS.P = LEGS.s && LEGS.s.position; LEGS.html();
  },
  und(ms) { const m = LEGS.m1 || [], s = ms / 1000; let lo = 0, hi = m.length; while (lo < hi) { const k = (lo + hi) >> 1; m[k][0] / 1000 <= s ? (lo = k + 1) : (hi = k); } return lo ? m[lo - 1][4] : null; },
  sec() { return (TFS.find(([n]) => n === S.tf) || [])[1] || 60; },
  // a long trade: the piece of it to look at; the candle size follows by itself and stays free to change
  spans() { const P = LEGS.P, d = ((P.end_ms || Date.now()) - P.start_ms) / 864e5; return d > 25 ? [["Whole trade", 0, "1D"], ["Month", 30, "4H"], ["Week", 7, "1H"]] : d > 3 ? [["Whole trade", 0, "1H"], ["Week", 7, "1H"], ["Day", 1, "5M"]] : []; },
  span(i) {
    const P = LEGS.P, [, n, tf] = LEGS.spans()[i]; LEGS.sp = i; if (S.tf !== tf) selectTfFromPanel(tf);
    const hold = document.getElementById('chartwrap') || ctx.canvas.parentElement;
    hold && hold.classList.add('lgon');
    const go = () => { hold && hold.dispatchEvent(new KeyboardEvent('keydown'));  /* the story stops pulling the chart back to step 1 */ const D = S.drawn, now = LEGS.t0() / 1000, a = n ? Math.max(P.start_ms / 1000 - 86400, now - n * 86400) : P.start_ms / 1000 - 2 * 86400; const i0 = Math.max(0, D.findIndex((b) => b.t >= a)); candles.priceScale().applyOptions({ autoScale: true }); chart.timeScale().setVisibleLogicalRange({ from: i0 - 0.5, to: Math.max(D.length + 1, i0 + 14) }); scheduleSessions(); };
    for (const w of [60, 300, 700, 1500, 2500]) setTimeout(() => LEGS.sp === i && S.tf === tf && !LEGS.moved && go(), w); LEGS.moved = 0; LEGS.html();
  },
  t0() { return S.mode === "live" ? Date.now() : S.asOf * 1000; },
  lanes() { return MULTI.lanes(LEGS.P); },
  html() {
    const el = document.getElementById("legs"), P = LEGS.P, show = P && S.view !== "analysis" && !LEGS.off, narrow = innerWidth <= 760;
    if (!P || S.view === "analysis") { el.hidden = true; el.innerHTML = ""; return LEGS.fit(); }
    el.hidden = false; el.className = narrow ? "one" : "";
    const L = LEGS.lanes(), nm = (ls) => `${ls[0].role === "sold" ? "Sold" : "Bought"} ${ls[0].name}`;  // the builder Story's own words (story-player.js deal)
    el.innerHTML = `<div class="lgbar"><button type="button" class="pick" aria-haspopup="true"></button>${LEGS.spans().length ? `<span class="lgspan" role="group" aria-label="How much of the trade to show">${LEGS.spans().map(([w], i) => `<button type="button" data-i="${i}" class="${i === LEGS.sp ? "on" : ""}">${w}</button>`).join("")}</span>` : ""}<span class="st"></span><b class="tot"></b>${narrow ? "" : '<button type="button" class="mv" title="The market, each leg and the money, a chart each">⊞ Multi view</button>'}<button type="button" class="hide" aria-label="${LEGS.off ? "Show" : "Hide"} the legs">${LEGS.off ? "▴" : "▾"}</button></div>` +
      (!show ? "" : (narrow ? `<div class="lgtabs"><button type="button" data-k="0">Your money<b></b></button>${L.map((ls, i) => `<button type="button" data-k="${i + 1}">${MULTI.nm(ls[0])}<b></b></button>`).join("")}</div>` : "") +
      [...L.map((ls, i) => `<div class="lgrow${ls[0].cp === "future" ? " fut" : ""}" data-r="${i + 1}"><div class="h"><b class="n">${nm(ls)}</b><b class="v"></b><span></span></div><canvas></canvas></div>`),
        `<div class="lgrow money" data-r="0"><div class="h"><b class="n">Your money</b><b class="v"></b><span></span></div><canvas></canvas></div>`].filter((_, i) => !narrow || (i + 1) % (L.length + 1) === LEGS.tab).join("")) +
      `<div id="lgpop" hidden></div>`;
    el.querySelectorAll(".lgspan button").forEach((b) => { b.onclick = () => LEGS.span(+b.dataset.i); });
    el.querySelector(".hide").onclick = () => { LEGS.off = !LEGS.off; LEGS.html(); };
    el.querySelectorAll(".lgtabs button").forEach((b) => { b.classList.toggle("on", +b.dataset.k === LEGS.tab); b.onclick = () => { LEGS.tab = +b.dataset.k; LEGS.html(); }; });
    const mv = el.querySelector(".mv"); if (mv) mv.onclick = () => { try { sessionStorage.setItem("m137.trade", LEGS.key); } catch { /* fine */ } location.href = "multi.html"; };
    const pop = el.querySelector("#lgpop"); const was = document.querySelector("body > #lgpop"), stay = was && !was.hidden; if (was) was.remove(); document.body.append(pop);  // on the page itself: no box can cut the list
    pop.innerHTML = Object.entries(CASES).map(([k, c]) => `<button type="button" data-t="${k}" aria-current="${c.id === LEGS.key}"><b>${c.name}</b><b class="v ${mCls(c.inr)}">${mInr(c.inr)}</b><small>${c.kind}<br>${c.src}</small></button>`).join("");
    if (0) pop.innerHTML = Object.entries(LEGS.all).map(([k, s]) => { const p = s.position, now = Date.now(), over = p.end_ms != null && now >= p.end_ms, v = over ? p.net_inr : (k === "rsi" && MULTI.net(s)) || MULTI.sum(p, now).t;
      return `<button type="button" data-t="${k}" aria-current="${k === LEGS.key}"><b>${k === "rsi" ? "RSI 52/32" : "Straddle, version 5"}</b><b class="v ${mCls(v)}">${mInr(v)}</b><small>${over ? "Over today" : `${p.legs.filter((l) => l.close_ms == null).length} legs open, day 7`} · paper</small></button>`; }).join("");
    el.querySelector(".pick").onclick = (e) => { e.stopPropagation(); pop.hidden = !pop.hidden; if (pop.hidden) return; const r = e.currentTarget.getBoundingClientRect(); pop.style.left = `${Math.max(12, r.left)}px`; pop.style.top = `${Math.max(12, r.top - pop.offsetHeight - 6)}px`; };
    if (stay) { pop.hidden = false; pop.style.left = was.style.left; pop.style.top = was.style.top; }  // a redraw never closes the list under the finger
    LEGS.shut = LEGS.shut || (document.addEventListener("click", (e) => { const q = $("lgpop"); if (e.isTrusted && q && !q.contains(e.target)) q.hidden = true; }), 1);
    pop.onclick = (e) => { const b = e.target.closest("[data-t]"); if (!b) return; e.stopPropagation();
      goTo(b.dataset.t, "story"); };
    LEGS.tabTo = 1;
    LEGS.fit();
  },
  fit() { setTimeout(LEGS.fit1, 80); LEGS.fit1(); },
  fit1() { chart.applyOptions({ width: $("chart").clientWidth, height: $("chart").clientHeight }); scheduleSessions(); },
  draw() {
    const el = document.getElementById("legs"), P = LEGS.P;
    if (LEGS.view !== S.view + S.mode && S.day) { LEGS.view = S.view + S.mode; return void LEGS.load(); }
    if (!P || el.hidden || !S.drawn || !S.drawn.length) return LEGS.over(null);
    const T = LEGS.t(), M = MULTI, over = P.end_ms != null && T >= P.end_ms, tsc = chart.timeScale(), sec = (TFS.find(([n]) => n === S.tf) || [])[1] || 60;
    const X = (ms) => Sessions.timeToX(ms / 1000, S.drawn, sec, (i) => tsc.logicalToCoordinate(i)), paneW = tsc.width(), clock = LEGS.hover != null ? (S.mode === "live" ? Date.now() : S.asOf * 1000) : T;
    const sum = M.sum(P, T), live = LEGS.hover == null && S.mode === "live" && LEGS.key === "rsi" && MULTI.net(LEGS.s), tot = over ? P.net_inr : live || sum.t, open = P.legs.filter((l) => l.open_ms <= T && !M.shut(l, T)).length, before = T < P.start_ms;
    el.querySelector(".pick").textContent = `${(Object.values(CASES).find((c) => c.id === LEGS.key) || { name: "" }).name} ▾`;
    el.querySelector(".st").textContent = `${before ? "Not open yet" : over ? "Trade over, after charges" : `${open} leg${open === 1 ? "" : "s"} open${live ? ", after charges" : ""}`}${LEGS.hover != null ? ` · at ${M.dn(M.day(T)).slice(0, 10)}, ${M.T(T).slice(11, 16)}` : ""}`;
    const tt = el.querySelector(".tot"); tt.textContent = before ? "" : mInr(tot); tt.className = "tot " + mCls(tot);
    const lanes = LEGS.lanes(), val = (ls) => ls.reduce((a, l) => a + M.pl(l, T), 0);
    el.querySelectorAll(".lgtabs button").forEach((b) => { const v = +b.dataset.k ? val(lanes[+b.dataset.k - 1]) : tot, q = b.querySelector("b"); q.textContent = before ? "" : mInr(v); q.className = mCls(v); });
    if (LEGS.tabTo) { LEGS.tabTo = 0; const tb = el.querySelector(".lgtabs"), on = tb && tb.querySelector(".on"); if (on) tb.scrollLeft = on.offsetLeft - 60; }
    const ink = PAL.k("ink"), ink2 = PAL.k("ink-2"), ink3 = PAL.k("ink-3"), go = PAL.k("go"), stop = PAL.k("stop");
    const open_ = (cv) => { const W = cv.clientWidth, H = cv.clientHeight, r = devicePixelRatio || 1; cv.width = W * r; cv.height = H * r; const g = cv.getContext("2d"); g.setTransform(r, 0, 0, r, 0, 0); g.font = '500 11px "Geist Mono", ui-monospace, monospace'; g.textBaseline = "middle"; return [g, W, H]; };
    const line = (g, pts, c, w, dash = []) => { if (!pts.length) return; g.strokeStyle = c; g.lineWidth = w; g.setLineDash(dash); g.beginPath(); pts.forEach((p, i) => (i ? g.lineTo(...p) : g.moveTo(...p))); g.stroke(); g.setLineDash([]); };
    const band = (g, H, pts, y0, above, below) => { for (const [c, a, h] of [[above, 0, y0], [below, y0, H - y0]]) { g.save(); g.beginPath(); g.rect(0, a, paneW, h); g.clip(); g.globalAlpha = 0.24; g.fillStyle = c; g.beginPath(); g.moveTo(pts[0][0], y0); pts.forEach((p) => g.lineTo(...p)); g.lineTo(pts[pts.length - 1][0], y0); g.fill(); g.restore(); } };
    const tag = (g, y, H, s, c, f) => { y = Math.max(8, Math.min(H - 8, y)); if (f) { g.fillStyle = c; g.beginPath(); g.roundRect(paneW + 2, y - 8, g.measureText(s).width + 8, 16, 3); g.fill(); } g.fillStyle = f ? PAL.k("s1") : c; g.fillText(s, paneW + 6, y + 0.5); };
    const steps = (LEGS.s.steps || []).filter((x) => (x.at || x.ms) <= clock && x.step !== "Held" && x.step !== "Signal");
    const clip = (g, H) => { g.save(); g.beginPath(); g.rect(0, 0, paneW, H); g.clip(); for (const s of steps) { const x = Math.round(X(s.at || s.ms)) + 0.5; line(g, [[x, 0], [x, H]], PAL.k("rule-2"), 1); } };
    const cross = (g, H) => { if (LEGS.hover != null) { const x = Math.round(X(LEGS.hover)) + 0.5; line(g, [[x, 0], [x, H]], ink2, 1, [3, 3]); } };
    const steppy = (rows) => { const o = []; let v = null; for (const [ms, y] of rows) { const x = X(ms); if (v != null) o.push([x, v]); o.push([x, y]); v = y; } return o; };
    el.querySelectorAll(".lgrow").forEach((row) => {
      const [g, W, H] = open_(row.querySelector("canvas")), k = +row.dataset.r, v = row.querySelector(".v"), sm = row.querySelector(".h span");
      clip(g, H);
      if (!k) {
        const ts = [...new Set(P.legs.flatMap((l) => [l.open_ms, ...l.prices.map((p) => p[0]), ...(l.close_ms != null ? [l.close_ms] : [])]))].sort((a, b) => a - b), all = ts.map((x) => M.sum(P, x).t), Q = P.limits || {};
        const lo = Math.min(0, ...all, Q.loss ? -Q.loss : 0), hi = Math.max(0, ...all, Q.profit || 0), pad = (hi - lo) * 0.08 || 1, Y = (q) => 3 + ((hi + pad - q) / (hi - lo + 2 * pad)) * (H - 6);
        const flat = (q, c, d) => line(g, [[Math.max(0, X(P.start_ms)), Y(q)], [Math.min(paneW, X(Math.min(clock, P.end_ms || clock))), Y(q)]], c, 1.2, d);
        line(g, [[0, Y(0)], [paneW, Y(0)]], ink3, 1);
        if (Q.profit) flat(Q.profit, go, [5, 3]); if (Q.loss) flat(-Q.loss, stop, [5, 3]);
        const pts = steppy(ts.filter((x) => x <= clock).map((x) => [x, Y(M.sum(P, x).t)]));
        if (pts.length) { if (P.end_ms == null) pts.push([X(clock), pts[pts.length - 1][1]]); band(g, H, pts, Y(0), go, stop); line(g, pts, ink, 1.8); }
        cross(g, H); g.restore();
        if (Q.profit) tag(g, Y(Q.profit), H, `+${Q.profit}`, go); if (Q.loss) tag(g, Y(-Q.loss), H, `−${Q.loss}`, stop); if (!Q.loss) tag(g, Y(0), H, "₹0", ink2);
        v.textContent = before ? "" : mInr(tot); v.className = "v " + mCls(tot); sm.textContent = before ? "" : over ? `${mInr(sum.t)} from the legs, −₹${Math.round(P.charges)} charges` : `Closed legs ${mInr(sum.c)}, open legs ${mInr(sum.o)}${live ? ", less charges" : ""}`;
        return;
      }
      const ls = lanes[k - 1], vals = ls.flatMap((l) => [l.open_px, ...l.prices.map((p) => p[1]), ...(l.stop || []).map((p) => p[1])]), lo = Math.min(...vals), hi = Math.max(...vals), pad = (hi - lo) * 0.08 || 0.5, Y = (q) => 3 + ((hi + pad - q) / (hi - lo + 2 * pad)) * (H - 6), tags = [];
      for (const l of ls) {
        if (l.open_ms > clock) continue;
        const e = Math.min(clock, l.close_ms != null ? l.close_ms : clock), sh = M.shut(l, clock), sold = l.role === "sold", y0 = Y(l.open_px);
        const pts = steppy(l.prices.filter((p) => p[0] <= e).map((p) => [p[0], Y(p[1])])); pts.push([X(e), Y(M.px(l, e))]);
        band(g, H, pts, y0, sold ? stop : go, sold ? go : stop); line(g, [[X(l.open_ms), y0], [X(e), y0]], ink2, 1);
        const st = (l.stop || []).filter((p) => p[0] <= e).flatMap((p, i, a) => [[X(p[0]), Y(p[1])], [X(i + 1 < a.length ? a[i + 1][0] : e), Y(p[1])]]); line(g, st, stop, 1.3, [5, 3]);
        line(g, pts, sh ? ink2 : ink, 1.8);
        const [cx, cy] = pts[pts.length - 1], win = M.pl(l, e) >= 0;
        if (sh) { const c = win ? go : stop; line(g, [[cx - 4, cy - 4], [cx + 4, cy + 4]], c, 2.4); line(g, [[cx + 4, cy - 4], [cx - 4, cy + 4]], c, 2.4); }
        else { g.fillStyle = ink; g.beginPath(); g.arc(cx, cy, 3.5, 0, 7); g.fill(); tags.push([Y(M.px(l, e)), M.px(l, e).toFixed(1), win ? go : stop, 1]); const sp = (l.stop || []).filter((p) => p[0] <= e).pop(); if (sp) tags.push([Y(sp[1]), "stop", stop]); tags.push([y0, sold ? "sold" : "bought", ink2]); }
      }
      cross(g, H); g.restore(); { const kept = []; for (const t of tags) if (kept.every((q) => Math.abs(q[0] - t[0]) >= 14)) kept.push(t); kept.forEach(([y, s, c, f]) => tag(g, y, H, s, c, f)); }
      const seen = ls.filter((l) => l.open_ms <= T), c = seen[seen.length - 1], q = val(ls); v.textContent = c ? mInr(q) : ""; v.className = "v " + mCls(q);
      const st = c && (c.stop || []).filter((p) => p[0] <= T).pop();
      const swap = ls.length > 1 && ls[0].name !== ls[1].name, p2 = (q) => "₹" + q.toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 }), nxt = ls.find((l) => l.open_ms > T), shut = c && M.shut(c, T);
      const aw = (q) => { const d = (M.k0(c) - q) * (/put/.test(c.name) ? -1 : 1); return `${Math.abs(d).toLocaleString("en-IN", { maximumFractionDigits: 0 })} ${d >= 0 ? "away" : "past"}`; }, u0 = c && LEGS.und(c.open_ms), u1 = c && (live && !shut ? window.MARKETS.find((m) => m.key === "nifty").price : LEGS.und(shut ? c.close_ms : T));
      row.querySelector(".n").textContent = `${ls[0].role === "sold" ? "Sold" : "Bought"} ${(c || ls[0]).name}${seen.length > 1 && !swap ? ", a second time" : ""}`;
      sm.textContent = !c ? "Not open yet" : c.cp === "future" ? `Entry ${p2(c.open_px)}, ${shut ? "exit" : "now"} ${p2(M.px(c, T))}. Its picture is the candles above: the shaded part` : `${swap && seen.length > 1 ? `replaced ${seen.length - 1} time${seen.length > 2 ? "s" : ""} · ` : ""}Entry ${p2(c.open_px)}, ${shut ? `exit ${p2(M.px(c, T))}${nxt && !swap ? `, again at ${p2(nxt.open_px)}` : ""}` : `now ${p2(M.px(c, T))}${st ? `, stop ${p2(st[1])}` : ""}`}${u0 && u1 ? ` · From strike: ${aw(u0)} at start, ${aw(u1)} ${shut ? "at close" : "now"}` : ""}`;
    });
    LEGS.over({ X, paneW, clock, line, ink2 });
  },
  over(o) {  // on the candles: a strike is a segment from the leg's entry to its close (doc 102), named once at its right end
    const cv = document.getElementById("legfg"), wrap = document.getElementById("chartwrap"), r = devicePixelRatio || 1, W = wrap.clientWidth, H = wrap.clientHeight;
    cv.width = W * r; cv.height = H * r; cv.style.width = W + "px"; cv.style.height = H + "px";
    if (!o || LEGS.off) return;
    const g = cv.getContext("2d"); g.setTransform(r, 0, 0, r, 0, 0); g.save(); g.beginPath(); g.rect(0, 0, o.paneW, H - chart.timeScale().height()); g.clip(); g.font = '600 11.5px Geist, system-ui, sans-serif';
    LEGS.n = 0; if (S.view === "story" && LEGS.s.strategy === "rsi5232") return void g.restore(); for (const l of LEGS.P.legs) if (l.cp === "future" && l.open_ms <= o.clock) {  // a future is the market itself: green above your price, red below, on the candles
      const e0 = LEGS.und(l.open_ms), y0 = e0 && candles.priceToCoordinate(e0); if (y0 == null) continue;
      const end = Math.min(o.clock, l.close_ms ?? o.clock) / 1000, pts = S.drawn.map((b) => b.t).filter((t) => t * 1000 >= l.open_ms - 36e5 && t <= end).map((t) => { const u = LEGS.und(Math.min(end, t + LEGS.sec()) * 1000 - 1); return [o.X((t + LEGS.sec() / 2) * 1000), candles.priceToCoordinate(u)]; }).filter((q) => q[1] != null);
      if (pts.length > 1) for (const [c, a, h] of [[PAL.k("go"), 0, y0], [PAL.k("stop"), y0, H]]) { g.save(); g.beginPath(); g.rect(0, a, o.paneW, h); g.clip(); g.globalAlpha = 0.2; g.fillStyle = c; g.beginPath(); g.moveTo(pts[0][0], y0); pts.forEach((q) => g.lineTo(...q)); g.lineTo(pts[pts.length - 1][0], y0); g.fill(); g.restore(); }
    }
    const by = new Map(); for (const l of LEGS.P.legs) if (l.cp !== "future" && l.open_ms <= o.clock) { const k = MULTI.k0(l), q = by.get(k) || []; q.push(l); by.set(k, q); }
    for (const [k, ls] of by) {
      const y = candles.priceToCoordinate(k), on = ls.filter((l) => !MULTI.shut(l, o.clock)), a = Math.min(...ls.map((l) => l.open_ms)), z = on.length ? o.clock : Math.max(...ls.map((l) => l.close_ms)), c = on.length ? PAL.k("accent") : o.ink2;
      const ph = H - chart.timeScale().height();
      if (y == null || y < 4 || y > ph - 4) { const up = k > (candles.coordinateToPrice(ph / 2) || 0), t = `${up ? "↑" : "↓"} ${k.toLocaleString("en-IN")} strike`, w = g.measureText(t).width, n = LEGS.n = (LEGS.n || 0) + 1, cy = up ? 6 + (n - 1) * 22 : ph - 28 - (n - 1) * 22;
        g.fillStyle = PAL.k("s1"); g.strokeStyle = c; g.lineWidth = 1; g.beginPath(); g.roundRect(o.paneW - w - 20, cy, w + 12, 19, 5); g.fill(); g.stroke(); g.fillStyle = c; g.fillText(t, o.paneW - w - 14, cy + 13.5); continue; }
      const x1 = o.X(a), x2 = o.X(z); o.line(g, [[x1, y], [x2, y]], c, 1.6, [6, 4]);
      const t = `${k.toLocaleString("en-IN")} strike`, w = g.measureText(t).width, tx = Math.max(6, Math.min(o.paneW - w - 8, x2 - w - 4)); g.fillStyle = PAL.k("s1"); g.globalAlpha = 0.85; g.fillRect(tx - 3, y + 4, w + 6, 16); g.globalAlpha = 1; g.fillStyle = c; g.fillText(t, tx, y + 16);
    }
    g.restore();
  },
};
{
  const wrap = document.getElementById("chartwrap"), el = document.createElement("div"); el.id = "legs"; el.hidden = true; wrap.after(el);
  const cv = document.createElement("canvas"); cv.id = "legfg"; wrap.append(cv);
  // on 4H and 1D a day is one to three candles: its session bands and day names only cover them, so weeks (4H) or months (1D) are marked instead
  const exch = drawExchSessions; drawExchSessions = function (bg, fg, clock, o) {
    if (el.hidden || LEGS.sec() < 14400) return exch(bg, fg, clock, o);
    const tsc = chart.timeScale(), W = tsc.width(), H = $("chart").clientHeight - tsc.height(), sec = LEGS.sec(), D = S.drawn; let was = null, px = -99;
    bg.save(); bg.beginPath(); bg.rect(0, 0, W, H); bg.clip(); bg.font = "10px Inter, Segoe UI, sans-serif";
    D.forEach((b, i) => { const d = new Date(b.t * 1000 + 19800000), k = sec >= 86400 ? d.getUTCMonth() : Math.floor((d / 864e5 + 3) / 7); if (was != null && k !== was) { const x = Math.round((tsc.logicalToCoordinate(i - 1) + tsc.logicalToCoordinate(i)) / 2) + 0.5; bg.strokeStyle = PAL.a("ink", 0.35); bg.beginPath(); bg.moveTo(x, 0); bg.lineTo(x, H); bg.stroke(); if (x - px > 70) { bg.fillStyle = PAL.a("ink", 0.7); bg.fillText(sec >= 86400 ? d.toLocaleString("en-GB", { month: "long", timeZone: "UTC" }) : `Week of ${d.getUTCDate()} ${d.toLocaleString("en-GB", { month: "short", timeZone: "UTC" })}`, x + 4, H - 6); px = x; } } was = k; });
    bg.restore();
  };
  const was = drawSessions; drawSessions = function () { was(); try { LEGS.draw(); } catch (e) { console.error(e); } };
  chart.subscribeCrosshairMove((p) => { const b = p && p.logical != null && p.point ? S.drawn[Math.round(p.logical)] : null, h = b ? Math.min((b.t + ((TFS.find(([n]) => n === S.tf) || [])[1] || 60)) * 1000 - 1, S.mode === "live" ? Date.now() : S.asOf * 1000) : null; if (h !== LEGS.hover) { LEGS.hover = h; LEGS.draw(); } });
  new ResizeObserver(() => LEGS.fit()).observe(el);
  for (const n of ['wheel', 'pointerdown']) wrap.addEventListener(n, () => { LEGS.moved = 1; });  // your own zoom wins
  if (/^(hybrid|months)$/.test(window.PICK)) setTimeout(() => LEGS.P && LEGS.spans().length && LEGS.span(0), 2400);  // a long trade opens as a whole
  setInterval(() => { if (LEGS.view !== S.view + S.mode || (S.mode !== "live" && LEGS.at !== S.asOf)) { LEGS.at = S.asOf; scheduleSessions(); } }, 200);
}

