// A trade of several legs on the chart (drawing 137, doc 116 item 116-1): under the candles one row for each leg and one for
// the money, on the chart's own time scale and clock; the strikes on the candles; the Story's POSITION box in money. It draws
// what /api/story sends as `position` (RSI 52/32: alerts/rsi5232.py; builder rules: viewer/legs_rows.py) and works out no
// strategy. Only the chart page loads it: story.js on the builder's page and the public lab goes on without it.
const Legs = (() => {
  // ---- money: pure, the same input gives the same output (tests/test_sentinel_legs_rows.py)
  const IST_MS = 19800000, DAY = 86400000;
  const iso = (ms) => new Date(ms + IST_MS).toISOString(), day = (ms) => iso(ms).slice(0, 10), clock = (ms) => iso(ms).slice(11, 16);
  const dn = (d) => new Date(d + "T12:00:00Z").toUTCString().slice(0, 11).replace(",", ""), week = (d) => Math.floor((Date.parse(d) / DAY + 3) / 7);
  const dayEnd = (d) => Date.parse(d + "T00:00:00Z") + DAY - IST_MS - 1;
  const inr = (v) => { const r = Math.round(v); return `${r < 0 ? "−" : r > 0 ? "+" : ""}₹${Math.abs(r).toLocaleString("en-IN")}`; };
  const cls = (v) => (Math.round(v) < 0 ? "dn" : Math.round(v) > 0 ? "up" : ""), b = (v) => `<b class="${cls(v)}">${inr(v)}</b>`;
  const rs = (v) => "₹" + v.toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const known = new WeakMap();
  // RSI 52/32 sends points for one lot, a builder rule rupees and its own quantities: one shape for both
  function norm(p) {
    if (!p || !p.legs || !p.legs.length) return null;
    if (known.has(p)) return known.get(p);
    const legs = p.legs.map((l) => {
      const qty = l.qty != null ? l.qty : p.lot, cp = l.cp || (/ put\b/.test(l.name) ? "put" : / call\b/.test(l.name) ? "call" : "future");
      return { ...l, qty, cp, strike: l.strike != null ? l.strike : cp === "future" ? null : +l.name.split(" ")[0].replace(/,/g, ""), prices: l.prices.slice(), stop: l.stop || [],
        parts: l.parts && l.parts.length ? l.parts : l.close_ms != null && l.close_px != null ? [[l.close_ms, l.close_px, qty, l.why || null]] : [] };
    });
    const P = { ...p, legs, und: p.und || "NIFTY", under: p.under || p.nifty || [], limits: p.limits || {}, marked: p.legs.some((l) => l.prices.some((x) => typeof x[2] === "string")) };
    if (P.net_inr == null && p.net != null) P.net_inr = p.net * p.lot;
    if (P.charges == null && P.net_inr != null && P.end_ms != null) P.charges = sum(P, P.end_ms).t - P.net_inr;
    known.set(p, P);
    return P;
  }
  const last = (rows, t) => { let lo = 0, hi = rows.length; while (lo < hi) { const k = (lo + hi) >> 1; if (rows[k][0] <= t) lo = k + 1; else hi = k; } return lo ? rows[lo - 1] : null; };
  const shut = (l, t) => l.close_ms != null && t >= l.close_ms;
  const px = (l, t) => { if (shut(l, t) && l.close_px != null) return l.close_px; const r = last(l.prices, t); return r ? r[1] : l.open_px; };
  // an open leg nobody could price yet: its money is unknown, never ₹0
  const blind = (l, t) => l.open_ms <= t && !shut(l, t) && !last(l.prices, t);
  function pl(l, t) {  // rupees before charges: what was closed at its own price, the rest at the latest stored one
    if (t < l.open_ms) return 0;
    const sg = l.role === "sold" ? 1 : -1;
    let left = l.qty, v = 0;
    for (const [ms, p, q] of l.parts) if (ms <= t) { v += sg * (l.open_px - p) * q; left -= q; }
    return left > 0 ? v + sg * (l.open_px - px(l, t)) * left : v;
  }
  const sum = (P, t) => P.legs.reduce((a, l) => { const v = pl(l, t); a[shut(l, t) ? "c" : "o"] += v; a.t += v; return a; }, { c: 0, o: 0, t: 0 });
  // the whole trade at every stored moment. Live captures of one option beside an hours-old price of another would show a
  // swing that never happened: such a moment is left out (as story.js totalSeries)
  function series(P) {
    if (P.ser && P.ser.v === P.v) return P.ser.rows;
    const ts = [...new Set(P.legs.flatMap((l) => [l.open_ms, ...l.prices.map((p) => p[0]), ...l.parts.map((p) => p[0])]))].sort((x, y) => x - y);
    const fits = (t) => !P.marked || P.legs.every((l) => t < l.open_ms || shut(l, t) || t - (last(l.prices, t) || [0])[0] <= 600000);
    const rows = ts.filter(fits).map((t) => [t, sum(P, t).t]);
    P.ser = { v: P.v, rows };
    return rows;
  }
  const lanes = (P) => { const m = new Map(); for (const l of P.legs) { const k = l.n != null ? `n${l.n}` : `${l.role}|${l.cp}`; if (m.has(k)) m.get(k).push(l); else m.set(k, [l]); } return [...m.values()]; };
  const short = (l) => (l.cp === "future" ? "future" : l.name.split(" · ")[0]);
  const verb = (l) => (l.role === "sold" ? "Sold" : "Bought"), waits = (ls, t) => { const l = ls.filter((x) => x.open_ms <= t).pop(); return l && shut(l, t) && l.wait && t < l.wait.to_ms ? l.wait : null; };
  // the market's own price at a moment: the chart's candles first (the smallest that reach back that far), else what the trade brought
  function under(P, t) {
    const D = typeof S !== "undefined" && S.day && S.day.bars, s = t / 1000;
    for (const tf of D ? ["1M", "5M", "15M", "1H", "4H"] : []) {
      const bs = D[tf]; if (!bs || !bs.length || bs[0].ct > s) continue;
      let lo = 0, hi = bs.length; while (lo < hi) { const k = (lo + hi) >> 1; if (bs[k].ct <= s + 1) lo = k + 1; else hi = k; }
      if (lo && s - bs[lo - 1].ct < 4 * DAY / 1000) return +bs[lo - 1].c;
    }
    const r = last(P.under, t); return r ? r[1] : null;
  }
  const num = (v) => (Math.abs(v) >= 100 ? Math.round(v) : +v.toFixed(1)).toLocaleString("en-IN");
  const WHY = { leg_stop: "hit its stop", leg_trail: "hit its stop", leg_target: "reached its target", at_cost: "came back to its start price and closed" };

  // the coach's sentence at a moment: only what is known at that moment
  function say(P, t) {
    if (P.end_ms != null && t >= P.end_ms) return [`<b>The trade is over.</b> Every leg is closed.${P.net_inr == null ? "" : ` Result ${b(P.net_inr)}${P.charges ? ` after ₹${Math.round(P.charges).toLocaleString("en-IN")} charges` : " after charges"}.`}`, 1];
    const up = P.legs.filter((l) => l.open_ms <= t), o = up.filter((l) => !shut(l, t)), gone = up.filter((l) => shut(l, t)).sort((x, y) => x.close_ms - y.close_ms).pop();
    let s = "", act = 0;
    if (gone && day(gone.close_ms) === day(t)) { s = `The ${short(gone)} ${WHY[gone.why] || "closed"}: ${b(pl(gone, t))}. <b>The trade is not over.</b> `; act = 1; }
    const fu = o.find((l) => l.cp === "future"), hd = o.find((l) => l.role === "hedge");
    if (fu && hd) {
      const fv = pl(fu, t), hv = pl(hd, t), way = (fu.role === "sold") === (fv >= 0) ? "below" : "above";
      s += `The future is at ${b(fv)}: ${P.und} is ${way} your price. The ${short(hd)} is at ${b(hv)}: ${hv < 0 ? "that is the price of protection" : "it pays part of a loss back"}. `;
    }
    const u = under(P, t), sold = o.filter((l) => l.role === "sold" && l.strike != null);
    if (sold.length && u != null) {
      const one = sold.length > 1 && sold.every((l) => l.strike === sold[0].strike), far = (l) => `<b>${num(Math.abs(u - l.strike))} ${u < l.strike ? "below" : "above"}</b>`;
      s += one ? `${P.und} is ${far(sold[0])} ${sold[0].strike.toLocaleString("en-IN")}, the strike of the sold legs. ` : `${P.und} is ${sold.map((l) => `${far(l)} your ${short(l)}`).join(" and ")}. `;
    }
    const w = lanes(P).filter((ls) => waits(ls, t));
    if (w.length) { const x = waits(w[0], t), l = w[0][0]; s += `The ${short(l)} is ${l.role === "sold" ? "sold" : "bought"} again ${x.price != null ? `if its price comes back to ${rs(x.price)}` : "when its rule allows it"}. `; }
    return [s + "Nothing for you to do.", act];
  }

  // day by day with each week's total; a trade of more than 25 days: month by month, week by week
  function days(P, t, open, esc) {
    const seen = new Map(), stop = Math.min(t, P.end_ms != null ? P.end_ms : t);
    for (const [ms] of [...P.under, ...series(P)]) if (ms >= P.start_ms && ms <= stop) seen.set(day(ms), Math.max(seen.get(day(ms)) || 0, ms));
    const ds = [...seen.keys()].sort();  // nothing later than the clock is told
    if (ds.length < 2) return "";
    const fin = (d) => P.end_ms != null && t >= P.end_ms && d === ds[ds.length - 1], worth = (d) => (fin(d) && P.net_inr != null ? P.net_inr : sum(P, Math.min(t, dayEnd(d))).t);
    const long = ds.length > 25, end = (same) => ds.filter(same).pop();
    let out = "", before = 0, wk = null, mo = null, mv = 0;
    for (const d of ds) {
      const m = d.slice(0, 7);
      if (long && m !== mo) {
        mo = m;
        if (wk != null) out += "</details>";
        wk = null;
        const v = worth(end((x) => x.startsWith(m)));
        out += `<div class="stmo"><span>${new Date(d + "T12:00:00Z").toLocaleString("en-GB", { month: "long", timeZone: "UTC" })}</span>${b(v - mv)}</div>`; mv = v;
      }
      if (week(d) !== wk) {
        const was = wk; wk = week(d);
        const we = end((x) => week(x) === wk && (!long || x.startsWith(m))), v = worth(we);
        out += long ? `${was != null ? "</details>" : ""}<details class="stwd"><summary><span>Week of ${esc(dn(d).slice(4))}</span>${b(v - before)}</summary>`
          : `<div class="stwk"><span>Week of ${esc(dn(d).slice(4))}</span><span>trade ${we === ds[ds.length - 1] && !fin(we) ? "now" : "at the end"} ${b(v)}</span></div>`;
      }
      const ev = P.legs.flatMap((l) => [...(day(l.open_ms) === d ? [`${esc(short(l))} ${l.role === "sold" ? "sold" : "bought"}${l.again ? " again" : ""}`] : []),
        ...(l.close_ms != null && l.close_ms <= t && day(l.close_ms) === d ? [`${esc(short(l))} closed ${b(pl(l, l.close_ms))}`] : [])]);
      const v = worth(d);
      out += `<button type="button" class="stdayr" data-hms="${seen.get(d)}"><span class="t">${esc(dn(d))}</span><span>${ev.length ? ev.join(", ") + (fin(d) ? ". <b>Trade over</b>" : "") : "No leg changed"}</span><span class="n ${cls(v - before)}">${inr(v - before)}</span></button>`;
      before = v;
    }
    if (long) out += "</details>";
    return `<details class="stdays"${open ? " open" : ""}><summary>${long ? "Month by month, week by week" : "Day by day, with each week's total"}</summary>${out}</details>`;
  }

  // the Story's POSITION box. `net`: the live total after charges the rest of the page shows; `words`: the coach's own live sentence
  function box(p, t, o = {}) {
    const P = norm(p), esc = o.esc || ((x) => String(x)), at = `${dn(day(t))}, ${clock(t)}`, wrap = (h, x) => `<div class="stpos" id="stpos"><div class="stposh">POSITION · ${h}</div>${x}</div>`;
    if (t < P.start_ms) return wrap(`at ${at}`, `<p class="stfoot">Not in the trade yet: it opens ${dn(day(P.start_ms))}, ${clock(P.start_ms)}.</p>`);
    const over = P.end_ms != null && t >= P.end_ms, m = sum(P, t), n = P.legs.filter((l) => l.open_ms <= t && !shut(l, t)).length, live = !over && o.net != null, total = over && P.net_inr != null ? P.net_inr : live ? o.net : m.t;
    const [words, act] = o.words && !over ? [esc(o.words), 0] : say(P, t);
    const rows = lanes(P).map((ls) => {
      const seen = ls.filter((l) => l.open_ms <= t), c = seen[seen.length - 1];
      if (!c) return "";
      const sh = shut(c, t), v = seen.reduce((q, l) => q + pl(l, t), 0), st = last(c.stop, t), swap = seen.length > 1 && seen.some((l) => l.name !== seen[0].name), size = c.lots ? `${c.lots} lot${c.lots === 1 ? "" : "s"} (${c.qty})` : `1 lot (${c.qty})`;
      const how = seen.length < 2 ? "" : ` <small>· ${swap ? `replaced ${seen.length - 1} time${seen.length > 2 ? "s" : ""}` : `entered ${seen.length} times`}</small>`;
      return `<div class="stposr${sh ? " shut" : ""}"><span class="sttag ${c.role === "sold" ? "sell" : "buy"}">${c.role === "sold" ? "SOLD" : c.role === "hedge" ? "INSURANCE" : "BOUGHT"}</span><b>${esc(c.name)}${how}<span class="stv ${cls(v)}">${inr(v)}</span></b>` +
        `<span class="m">${size} · in ${c.open_px.toFixed(2)} → ${sh ? "out" : "now"} <b>${px(c, t).toFixed(2)}</b>${!sh && st ? ` · stop ${st[1].toFixed(2)}` : ""}${waits(ls, t) ? " · waits to enter again" : ""}</span></div>`;
    }).join("");
    const bare = P.legs.some((l) => l.role === "hedge") ? P.legs.filter((l) => l.role !== "hedge").reduce((a, l) => a + pl(l, t), 0) : null;
    const ends = new Map(); for (const [ms, v] of series(P)) if (ms <= t) ends.set(day(ms), v);
    const ev = [...ends.values()], x = [bare == null ? "" : `<span>Without the insurance <b class="${cls(bare)}">${inr(bare)}</b> <small>before charges</small></span>`,
      ev.length > 1 ? `<span>Best day-end so far <b class="${cls(Math.max(...ev))}">${inr(Math.max(...ev))}</b></span><span>Worst day-end so far <b class="${cls(Math.min(...ev))}">${inr(Math.min(...ev))}</b></span>` : ""].join("");
    return wrap(`${o.live ? "now" : `at ${at}`} · ${over ? "TRADE OVER" : `${n} leg${n === 1 ? "" : "s"} open`}${o.closed && !over ? " · market closed, last prices" : ""}`,
      `<div class="stcoach${act ? " act" : ""}"><b>THE COACH</b>${words}</div>` +
      `<div class="stpost first"><span>${over ? "Result, after charges" : live ? "Whole trade now, after charges" : "Whole trade now, before charges"}</span><b class="${cls(total)}">${inr(total)}</b><small>closed legs ${inr(m.c)} · open legs ${inr(m.o)}${live || over ? ", before charges" : ""}</small></div>` +
      rows + (x ? `<div class="stposx">${x}</div>` : "") + days(P, t, o.daysOpen, esc) +
      `<p class="stfoot">${P.last_day && !over ? `Last day: ${esc(P.last_day)}. ` : ""}Each option's latest stored real price at this moment, never filled in. Before charges until the close. The picture of each leg is under the candles.</p>`);
  }

  // ---- the rows on the chart page
  const u = { cur: null, tab: 0, off: false, hover: null, sp: null, moved: false, mine: null, mem: new Map(), want: null, chose: false, busy: 0, el: null, cv: null, act: "false|null", sig: "", hot: null };
  const now = () => (S.mode === "live" ? Date.now() : Math.min(S.asOf * 1000, Date.now())), sec = () => (TFS.find(([n]) => n === S.tf) || [])[1] || 60;
  const idOf = (t) => { const m = t && t.url && /[?&]story=([^&]+)/.exec(t.url); return m ? decodeURIComponent(m[1]) : t && /^v\d+\|[^|]+\|\d+$/.test(t.id) ? `irpaper|${t.id.split("|")[0]}|${t.id.split("|")[2]}` : null; };
  const list = () => (S.trades || []).filter((t) => t.market === CMD.key && (t.legs || []).length && t.state !== "waiting" && idOf(t));
  const mineOf = (id) => (S.trades || []).find((t) => idOf(t) === id) || null, opens = () => list().filter((t) => t.state === "open"), // a phone's Trading view: the running trades, then today's finished ones (owner 31 Dec 2026: "today and running trade"); older ones stand in Story
    open_ = () => { const o = phone() ? [...opens(), ...list().filter((t) => t.state === "over")] : opens(); return o.find((t) => idOf(t) === u.want && (t.state === "open" || u.chose)) || o[0] || null; };
  // no trade today: what this market's several-leg strategies wait for. A market with a coach setup or a one-leg trade keeps its own view
  const waiting = () => (S.trades || []).filter((t) => t.market === CMD.key && t.state === "waiting" && /^(v\d+|rsi5232)\|/.test(t.id));
  const idle = () => phone() && !u.off && S.view === "trading" && S.mode === "live" && !telling() && !u.cur && !S.posNow && waiting().length > 0 && !(S.trades || []).some((t) => t.market === CMD.key && t.state !== "waiting") && !((S.coach || {}).cards || []).length;
  // several open trades of this market in Live: one tap each, in Trading and in Story (doc 116-3)
  const many = () => { const o = S.mode === "live" ? opens() : []; return o.length > 1 && u.cur && o.some((t) => idOf(t) === u.cur.id) ? o : []; };
  function choose(id) {  // Trading: the rows, strikes and header line of that trade; Story: its story
    if (typeof Story !== "undefined" && Story.on()) { if (Story.id !== id) Story.open(id); return; }
    if (u.cur && u.cur.id === id) return;
    u.want = id; u.chose = true; u.tab = 0; u.hover = null;
    try { keepSet("tg.trade", id); } catch { /* this visit only */ }
    scheduleSessions(); render();
  }
  const paperOf = (id) => (S.paper ? S.paper.versions.find((v) => v.story === id && v.status === "open") : null) || null;
  // the live total after charges: the paper card's own (RSI 52/32), else the coach's, so one trade shows one number
  function liveNet(id) { if (S.mode !== "live") return null; const v = paperOf(id), t = mineOf(id); return v ? v.net_inr : t && t.state === "open" ? t.inr : null; }
  function quote(P, id) {  // an open leg's live price, as the paper card / the coach has it, after the last stored one
    if (S.mode !== "live" || P.end_ms != null) return;
    const v = paperOf(id), t = mineOf(id);
    for (const l of P.legs) {
      if (l.close_ms != null) continue;
      const q = v ? v.legs.find((x) => x.role === l.role && x.name === l.name) : t && t.state === "open" ? (t.legs || []).find((x) => x.open && x.side === (l.role === "sold" ? "sold" : "bought") && x.name.replace(/,/g, "").replace(/ again$/, "") === l.name.replace(/,/g, "")) : null;
      const p = q ? (v ? q.price : q.px) : null, at = q && q.at_ms ? q.at_ms : Date.now(), e = l.prices[l.prices.length - 1];
      if (p != null && e && at > e[0] && +p !== e[1]) { l.prices.push([at, +p]); P.v = (P.v || 0) + 1; }
    }
  }
  // what to show: the open Story's trade; in Live's Trading view this market's open trade; Analysis is the market only
  function pick() {
    if (typeof Story !== "undefined" && Story.on()) { const s = Story.story; if (mineOf(Story.id)) { u.want = Story.id; u.chose = false; } return s.position && s.position.legs ? { id: Story.id, s } : null; }
    if (S.view !== "trading" || S.mode !== "live") return null;
    const t = open_(); if (!t) return null;
    const id = idOf(t); if (!u.mem.has(id)) u.mem.set(id, { id, s: null, at: 0 });
    u.mine = u.mem.get(id);  // a trade seen before shows at once, then its newest prices
    if (Date.now() - u.mine.at > (u.mine.s || u.mine.why ? 60000 : 2500) && !document.hidden) load(u.mine);
    return u.mine;
  }
  async function load(m) {
    m.at = Date.now();
    try { const r = await fetch(`/api/story?id=${encodeURIComponent(m.id)}`), d = await r.json(); if (r.ok && d.story) m.s = d.story; else if (!m.s) m.why = r.status === 202 ? null : d.error; } catch { /* the next try */ }
    scheduleSessions();
    if (!m.s && !m.why) setTimeout(scheduleSessions, 2600);
  }
  const spans = (P) => { const d = ((P.end_ms || Date.now()) - P.start_ms) / DAY; return d > 25 ? [["Whole trade", 0, "1D"], ["Month", 30, "4H"], ["Week", 7, "1H"]] : d > 3 ? [["Whole trade", 0, "1H"], ["Week", 7, "1H"], ["Day", 1, "5M"]] : []; };
  function span(i) {  // one tap: the piece of a long trade, with the candle size that fits it
    const P = u.P, [, n, tf] = spans(P)[i];
    u.sp = i; u.moved = false;
    if (typeof Story !== "undefined" && Story.on()) Story.free();
    if (S.tf !== tf) selectTfFromPanel(tf);
    const go = () => {
      if (u.sp !== i || S.tf !== tf || u.moved || !S.drawn || !S.drawn.length) return;
      const D = S.drawn, z = Math.min(now(), P.end_ms != null ? P.end_ms + DAY : Infinity) / 1000, a = n ? Math.max(P.start_ms / 1000 - 86400, z - n * 86400) : P.start_ms / 1000 - 2 * 86400;
      const from = Math.max(0, D.findIndex((x) => x.t >= a)), e = D.findIndex((x) => x.t > z), to = e < 0 ? D.length : e;
      candles.priceScale().applyOptions({ autoScale: true });
      chart.timeScale().setVisibleLogicalRange({ from: from - 0.5, to: Math.max(to + 1, from + 14) });
    };
    for (const w of [60, 300, 700, 1500]) setTimeout(go, w);  // the page moves the chart itself for a moment after a new candle size
    build();
  }
  const shutAny = (P, t) => P.legs.some((l) => shut(l, t));
  const slim = (P) => innerWidth <= 760 || innerHeight < 640 || lanes(P).length > 4;  // no room for every row: one row, picked by its tab
  const phone = () => innerWidth <= 760;  // the bar is one line there: the span and Hide live in the All list, so the candles keep the height
  const chips = (o) => `<span class="lgopen" role="group" aria-label="Open trades">${o.map((t) => `<button type="button" data-id="${COACH.esc(idOf(t))}" class="${idOf(t) === u.cur.id ? "on" : ""}" aria-pressed="${idOf(t) === u.cur.id}" title="${COACH.esc(t.name)}"><span>${COACH.esc(brief(t.name))}</span><b></b></button>`).join("")}</span>`;
  const brief = (n) => n.replace(/, version (\S+)$/, " v$1").replace(/^NIFTY( 50)? (?=\S+ )/, "");
  const wire = () => { u.el.querySelectorAll(".lgopen button").forEach((x) => { x.onclick = () => choose(x.dataset.id); }); const on = u.el.querySelector(".lgopen .on"); if (on) on.parentElement.scrollLeft = on.offsetLeft - on.parentElement.offsetLeft - 40; };
  const title = () => { const t = mineOf(u.cur.id); return t ? t.name : String((u.cur.s && u.cur.s.name) || "").replace(/ · paper$/, ""); };
  function fit() { const f = () => { const c = $("chart"); chart.applyOptions({ width: c.clientWidth, height: c.clientHeight }); }; f(); requestAnimationFrame(f); }  // a row that wraps must not cover the time axis

  function build() {
    const el = u.el, P = u.P;
    if (!u.cur) { if (!el.hidden) { el.hidden = true; el.innerHTML = ""; closeList(); fit(); } return; }
    el.hidden = false;
    const o = many();
    if (!P) { el.className = ""; el.innerHTML = `<div class="lgbar">${o.length ? chips(o) : ""}<span class="st">${COACH.esc(u.cur.why || "Loading the legs…")}</span></div>`; wire(); return fit(); }
    const one = slim(P), L = lanes(P), sp = spans(P), nm = (ls) => `${verb(ls[0])} ${COACH.esc(ls[0].name)}`;
    if (u.tab > L.length) u.tab = 0;
    el.className = one ? "one" : "";
    if (phone()) el.className += " ph";
    if (phone()) return buildPhone(L);
    const row = (k, n) => `<div class="lgrow${k ? (L[k - 1][0].cp === "future" ? " fut" : "") : " money"}" data-r="${k}"><div class="h"><b class="n">${n}</b><b class="v"></b><span></span></div><canvas></canvas></div>`;
    const href = document.getElementById("multibtn");
    el.innerHTML = `<div class="lgbar">${o.length ? chips(o) : ""}<button type="button" class="pick${o.length ? " more" : ""}" aria-haspopup="true" aria-label="All trades" title="${o.length ? "Every trade, also the closed ones" : "Pick another trade"}"></button>` +
      (sp.length && !phone() ? `<span class="lgspan" role="group" aria-label="How much of the trade to show">${sp.map(([w], i) => `<button type="button" data-i="${i}" class="${i === u.sp ? "on" : ""}">${w}</button>`).join("")}</span>` : "") +
      `<span class="st"></span>${o.length ? "" : '<b class="tot"></b>'}${href && href.href && innerWidth > 760 ? `<a class="mv" href="${COACH.esc(href.href)}" title="Several charts on one screen">⊞ Multi view</a>` : ""}` +
      (phone() ? "" : `<button type="button" class="hide" aria-label="${u.off ? "Show" : "Hide"} the legs" title="${u.off ? "Show" : "Hide"} the legs">${u.off ? "▴" : "▾"}</button>`) + "</div>" +
      (u.off ? "" : one ? `<div class="lgtabs"><button type="button" data-k="0">Your money<b></b></button>${L.map((ls, i) => `<button type="button" data-k="${i + 1}">${COACH.esc(short(ls[0]))}<b></b></button>`).join("")}</div>${row(u.tab, u.tab ? nm(L[u.tab - 1]) : "Your money")}`
        : L.map((ls, i) => row(i + 1, nm(ls))).join("") + row(0, "Your money"));
    wire();
    el.querySelectorAll(".lgspan button").forEach((x) => { x.onclick = () => span(+x.dataset.i); });
    el.querySelectorAll(".lgtabs button").forEach((x) => { x.classList.toggle("on", +x.dataset.k === u.tab); x.onclick = () => { u.tab = +x.dataset.k; build(); }; });
    const hd = el.querySelector(".hide"); if (hd) hd.onclick = hide;
    el.querySelector(".pick").onclick = (e) => { e.stopPropagation(); if (u.pop && !u.pop.hidden) closeList(); else openList(e.currentTarget); };
    const on = el.querySelector(".lgtabs .on"); if (on) on.parentElement.scrollLeft = on.offsetLeft - 60;
    fit(); scheduleSessions();
  }

  // a phone's Trading view (drawing 140): one strategy button, its money now, every option in view
  const telling = () => typeof Story !== "undefined" && Story.on();
  function buildPhone(L) {
    const el = u.el, past = telling();
    el.className = `ph act${past ? " tell" : ""}`;
    el.innerHTML = `<div class="lgbar"><button type="button" class="pick" aria-haspopup="true" title="Pick another trade"></button>${u.off ? "" : `<button type="button" class="lgview" aria-pressed="${!!u.graph}">${u.graph ? "Table" : "Graph"}</button>`}<small class="at"></small><b class="tot"></b></div>` +
      (u.off || !past ? "" : '<div class="lgstep"><button type="button" data-d="prev" aria-label="The step before">‹</button><div><b></b><p></p></div><button type="button" data-d="next" aria-label="The next step">›</button></div>') +
      (u.off ? ""
        : u.graph ? `<div class="lggraph">${L.map((ls, i) => `<div class="lgrow${ls[0].cp === "future" ? " fut" : ""}" data-r="${i + 1}"><div class="h"><b class="n"></b><span></span><b class="v"></b></div><canvas></canvas></div>`).join("")}</div>`
        : L.map((ls, i) => `<div class="lgleg" data-l="${i}"><div><b class="n"></b><small></small></div><span></span><b class="v"></b></div>`).join(""));
    el.querySelector(".pick").onclick = (e) => { e.stopPropagation(); if (u.pop && !u.pop.hidden) closeList(); else openList(e.currentTarget); };
    // the options as a table or as graphs under the candles, on the same clock: one tap on them turns one into the other (owner 31 Dec 2026)
    el.querySelectorAll(".lgview, .lgleg, .lggraph").forEach((q) => { q.onclick = () => { u.graph = !u.graph; try { keepSet("tg.leggraph", u.graph ? "on" : "off"); } catch { /* this visit only */ } build(); }; });
    el.querySelectorAll(".lgstep button").forEach((q) => { q.onclick = () => { const n = stepAt(), i = n.k + (q.dataset.d === "next" ? 1 : -1); const more = q.dataset.d === "next" && !n.all[i] ? Story.ahead() : null; if (more != null) { u.hover = null; Story.focus(more).then(scheduleSessions); return; } if (!n.all[i]) return; u.hover = null; if (n.all[i].isNow) { Story.newest(); atTrade(u.P); } else Story.focus(n.all[i].i); scheduleSessions(); }; });
    fit(); scheduleSessions();
  }
  // Story on a phone: the steps that have happened, and the one told now: the moment under the finger, the step picked, else the last one
  function stepAt(T) {
    const all = Story.told(), sel = Story.sel, T0 = now(), end = all[all.length - 1];
    // the last stop is now, or the result: its money is today's, while every step shows the money of its own moment
    if (end && end.phase !== "ended" && T0 - end.ms > 60000) all.push({ i: null, isNow: true, ms: T0, step: u.P.end_ms != null && T0 >= u.P.end_ms ? "Trade over" : S.mode === "live" ? "Now" : "So far" });
    let k = T == null ? sel == null ? -1 : all.findIndex((x) => x.i === sel) : all.filter((x) => x.ms <= T).length - 1;
    if (T == null && k < 0) k = all.length - 1;
    return { all, k, x: all[k] || null, of: Story.story.steps.filter((x) => x.n && !twin(Story.story.steps, x)).length };
  }
  const twin = (steps, x) => /^Now\b/.test(x.step) || x.step === "At a time" && steps.some((y) => y !== x && (y.at || y.ms) === (x.at || x.ms));  // "the clock reached 09:40" and "sold at 09:40" are one moment; an open trade's last stored "Now" gives way to the live one
  const NAMES = { "In the trade": "Opened", "Leg stop": "Stop hit", "Leg entered again": "In again", Held: "Day end" };
  const near_ = (x, ms) => ms != null && Math.abs(ms - x.ms) < 60000, over_ = (P, x) => x.phase === "ended" && near_(x, P.end_ms);
  // a step's short name, from what the options did then: a builder rule's own title is a whole sentence
  function head(P, x) {
    if (x.isNow || NAMES[x.step]) return NAMES[x.step] || x.step;
    if (over_(P, x)) return "Trade over";
    const cut = P.legs.filter((l) => near_(x, l.close_ms)), got = P.legs.filter((l) => near_(x, l.open_ms));
    if (x.step.length <= 18) return x.step;
    if (cut.length) return cut.some((l) => l.why === "leg_stop" || l.why === "leg_trail") ? "Stop hit" : cut.some((l) => l.why === "leg_target") ? "Target reached" : "Closed";
    return got.length ? got.every((l) => l.again) ? "In again" : "Opened" : / is not (sold|bought) again$/.test(x.step) ? "Stays closed" : "Before the trade";
  }
  // what happened at a step, in whole short sentences. The options' own prices stand in the rows under it; every word is in the sheet
  function tell(P, x) {
    const near = (ms) => near_(x, ms), cut = P.legs.filter((l) => near(l.close_ms)), got = P.legs.filter((l) => near(l.open_ms)), the = (l) => short(l), out = [];
    if (over_(P, x)) return `${x.step.split(" ").length > 3 ? x.step : "Every option is closed"}.${P.net_inr == null ? "" : ` Result ${inr(P.net_inr)} after charges.`}`;
    if (x.isNow) {
      if (P.end_ms != null && x.ms >= P.end_ms) return `Every option is closed.${P.net_inr == null ? "" : ` Result ${inr(P.net_inr)} after charges.`}`;
      const q = under(P, x.ms), by = [...new Set(P.legs.filter((l) => l.role === "sold" && l.strike != null && l.open_ms <= x.ms && !shut(l, x.ms)).map((l) => l.strike))];
      return `Still open, since ${day(P.start_ms) === day(x.ms) ? clock(P.start_ms) : dn(day(P.start_ms))}.${q == null || !by.length ? "" : ` ${P.und} is ${by.map((k) => `${num(Math.abs(q - k))} ${q < k ? "below" : "above"} the ${k.toLocaleString("en-IN")} you sold`).join(" and ")}.`}`;
    }
    for (const l of cut) out.push(`The ${the(l)} ${WHY[l.why] || "closed"} at ${num2(l.close_px)}: ${inr(pl(l, x.ms + 60000))}.`);
    if (got.length) out.push(`${got.map((l, i) => `${i ? l.role === got[0].role ? "" : `${verb(l).toLowerCase()} ` : `${verb(l)} `}the ${the(l)}${l.again ? " again" : ""}${l.role === "hedge" ? " as insurance" : ""}`).join(" and ")}.`);
    if (cut.length && !got.length) { const left = P.legs.filter((l) => l.open_ms <= x.ms && !shut(l, x.ms + 60000)); if (left.length) out.push(`The ${left.map(the).join(" and the ")} ${left.length > 1 ? "stay" : "stays"} open.`); }
    if (out.length) return out.join(" ");
    if (/ is not (sold|bought) again$/.test(x.step)) return `${x.step}: ${x.text.charAt(0).toLowerCase()}${x.text.slice(1).split(/(?<=[.!?]) /)[0]}`;
    let s = "";  // the story's own words, without what stands in brackets, as many whole sentences as three lines hold
    for (const q of String(x.text || x.now || "").replace(/ \([^)]*\)/g, "").replace(/The rule reads this as [^.:]*: we bet/, "The rule bets").replace(/opened [^.:]* than the day before and /, "").split(/(?<=[.!?]) (?=[A-Z])/)) { if (s && (s + q).length > 105) break; s += (s ? " " : "") + q; }
    return s.charAt(0).toUpperCase() + s.slice(1);
  }
  const when24 = (w) => w.replace(/ · (\d+):(\d+) ([AP])M/, (_, h, m, a) => `, ${String((+h % 12) + (a === "P" ? 12 : 0)).padStart(2, "0")}:${m}`);  // one clock on the screen
  function drawStep(P, T) {
    const box_ = u.el.querySelector(".lgstep"); if (!box_) return;
    const n = stepAt(u.hover != null ? T : null), x = n.x, one = day(P.start_ms) === day(P.end_ms || now());
    const h = x ? `${x.isNow ? "" : `${n.k + 1} of ${n.of} · `}${COACH.esc(head(P, x))} <small>${x.when ? when24(x.when) : one ? clock(x.ms) : `${dn(day(x.ms))}, ${clock(x.ms)}`}</small>` : "Not begun yet";
    const t = x ? tell(P, x).replace(/−₹/g, "−\u2060₹") : `The trade opens ${dn(day(P.start_ms))}, ${clock(P.start_ms)}. Tap › for its first step.`, k = h + t;
    if (box_.k !== k) { box_.k = k; box_.querySelector("b").innerHTML = h; box_.querySelector("p").textContent = t; }
    const [a, z] = box_.querySelectorAll("button"); a.disabled = n.k < 1; z.disabled = n.k >= n.all.length - 1 && Story.ahead() == null;
  }
  function drawPhone(P, L, T, before, put) {
    drawStep(P, T);
    const live = u.cur && liveNet(u.cur.id), then = T < now() - 2000 && !(P.end_ms != null && T >= P.end_ms), gross = then && !before && (P.charges || (live != null && Math.abs(live - sum(P, now()).t) >= 1));  // the money now has the charges in it, a moment before the end has not: said
    put(u.el.querySelector(".at"), [u.hover == null ? "" : `at ${day(T) === day(now()) ? "" : `${dn(day(T)).slice(4)}, `}${clock(T)}`, gross ? "before charges" : ""].filter(Boolean).join("\n"));
    u.el.querySelectorAll(".lgleg").forEach((r) => {
      const ls = L[+r.dataset.l], seen = ls.filter((l) => l.open_ms <= T), c = seen[seen.length - 1] || ls[0], sh = shut(c, T), v = seen.reduce((a, l) => a + pl(l, T), 0);
      const q = c.strike != null && seen.length && !sh ? under(P, T) : null, stop = seen.length && !sh ? last(c.stop, T) : null;
      const lost = seen.length > 1 ? seen.slice(0, -1).reduce((a, l) => a + pl(l, T), 0) : 0;  // the row's money holds the earlier tries too: said, or the prices do not add up
      put(r.querySelector(".n"), `${verb(c)} ${short(c)}`);
      put(r.querySelector("small"), sh ? `${seen.length > 1 ? `${seen.length} tries, ` : ""}closed at ${clock(c.close_ms)}${waits(ls, T) ? ", waits to enter again" : ""}` : c.role === "hedge" ? "your insurance" : stop ? `${seen.length > 1 ? `in again after ${inr(lost)}, ` : ""}stop at ${num2(stop[1])}` : q == null ? "" : `${P.und} is ${Math.round(Math.abs(q - c.strike)).toLocaleString("en-IN")} ${q < c.strike ? "below" : "above"}`);
      put(r.querySelector("span"), !seen.length ? "not open yet" : blind(c, T) ? `in at ${num2(c.open_px)}` : `${num2(c.open_px)} → ${num2(px(c, T))}`);
      put(r.querySelector(".v"), !seen.length ? "" : blind(c, T) ? "–" : inr(v), "v " + cls(v));
    });
  }
  const num2 = (v) => v.toLocaleString("en-IN", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

  function hide() { u.off = !u.off; try { keepSet("tg.legs", u.off ? "off" : "on"); } catch { /* this visit only */ } build(); scheduleSessions(); }

  // the trades of this market with several legs. The list stands on the page itself: no box can cut it, no redraw closes it
  function openList(btn) {
    if (!u.pop) {
      u.pop = document.createElement("div"); u.pop.id = "lgpop"; document.body.append(u.pop);
      document.addEventListener("click", (e) => { if (e.isTrusted && !u.pop.contains(e.target) && !u.el.contains(e.target)) closeList(); });
      document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeList(); });
      u.pop.onclick = (e) => {
        if (e.target.closest("[data-old]")) { closeList(); Story.close(); S.view = "analysis"; S.stab = "stories"; applySideTab(); render(); loadCoach(); showInPanel($("storiesout")); return; }
        const a = e.target.closest("[data-i], [data-hide]");
        if (a) { closeList(); if (a.dataset.i != null) span(+a.dataset.i); else hide(); return; }
        const x = e.target.closest("[data-id]"); if (!x) return;
        closeList(); u.sp = null;
        const t = mineOf(x.dataset.id);
        if (x.dataset.id === (u.cur && u.cur.id) && Story.on()) return;
        if (t && (t.state === "open" || (phone() && t.state === "over" && !telling())) && S.mode === "live") choose(x.dataset.id); else Story.openReplay(x.dataset.id);
      };
    }
    const draw = () => {
      const rows = list().map((t) => ({ id: idOf(t), name: t.name, v: t.inr, what: `${t.state === "over" ? (phone() ? "Finished today" : "Trade over") : `${t.legs.filter((l) => l.open).length} legs open`} · ${t.tag}` }));
      if (u.cur && !rows.some((r) => r.id === u.cur.id)) rows.unshift({ id: u.cur.id, name: title(), v: u.P && u.P.end_ms != null && now() >= u.P.end_ms ? u.P.net_inr : null, what: u.cur.s.head || "" });
      const old = phone() && telling() ? '<button type="button" class="lghide" data-old="1">Older trades</button>' : "";
      u.pop.innerHTML = rows.map((r) => `<button type="button" data-id="${COACH.esc(r.id)}" aria-current="${!!u.cur && r.id === u.cur.id}"><b>${COACH.esc(r.name)}</b>${r.v == null ? "" : `<b class="v ${cls(r.v)}">${inr(r.v)}</b>`}<small>${COACH.esc(r.what)}</small></button>`).join("");
      if (phone()) u.pop.innerHTML += old + waiting().map((t) => `<div class="lgwait"><b>${COACH.esc(t.name)}</b><small>${COACH.esc(t.say)}</small></div>`).join("");
      if (phone() && u.P) {
        const sp = spans(u.P);
        u.pop.innerHTML += (sp.length && !u.off ? `<div class="lgspan" role="group" aria-label="How much of the trade to show">${sp.map(([w], i) => `<button type="button" data-i="${i}" class="${i === u.sp ? "on" : ""}">${w}</button>`).join("")}</div>` : "") + `<button type="button" class="lghide" data-hide="1">${u.off ? "Show" : "Hide"} the legs under the chart</button>`;
      }
      const q = btn.getBoundingClientRect();
      u.pop.style.left = `${Math.max(12, Math.min(q.left, innerWidth - u.pop.offsetWidth - 12))}px`; u.pop.style.top = `${Math.max(12, q.top - u.pop.offsetHeight - 6)}px`;
    };
    u.pop.hidden = false; draw();
    if (!(S.trades || []).length && COOK) fetch("/api/coach/trades").then((r) => r.json()).then((d) => { if (d.trades) S.trades = d.trades; if (!u.pop.hidden && btn.isConnected) draw(); }).catch(() => {});
  }
  function closeList() { if (u.pop) u.pop.hidden = true; }

  // a trade finished today: its own candles in view, not the newest ones (31 Dec: closed at 10:46, the chart stood at 15:00)
  function atTrade(P) {
    const D = S.drawn || [], a = D.findIndex((d) => (d.t + sec()) * 1000 > P.start_ms), z = P.end_ms == null ? -1 : D.findIndex((d) => (d.t + sec()) * 1000 > P.end_ms);
    if (a < 0) return;
    const e = z < 0 ? D.length - 1 : z, n = Math.max(15, e - a + 5), mid = (a + e) / 2;
    if (tell_() && n > 36) { chart.timeScale().setVisibleLogicalRange({ from: e - 33, to: e + 3 }); return; }  // a long day: its newest part at a readable size, ‹ goes back
    chart.timeScale().setVisibleLogicalRange({ from: mid - n / 2, to: mid + n / 2 });
  }
  // a phone in Trading: a trade that began today on small candles opens on 5M, once, so his own later pick stays; leaving it gives his size back
  function size_(c, P) {
    day_ = clean() && c && c.s && c.s.tf !== "1H" && c.s.tf !== "4H" && c.s.tf !== "1D" && day(P.start_ms) === day(now());
    if (u.back && !day_) { const [was, set] = u.back; u.back = null; if (S.tf === set) { selectTfFromPanel(was); requestAnimationFrame(recentView); } return; }
    if (day_ && (tell_() ? sec() !== 300 : !u.back && sec() > 300)) { u.back = u.back || [S.tf, "5M"]; selectTfFromPanel("5M"); requestAnimationFrame(recentView); }  // full-size candles, not the time span of the size before
  }

  function drawIdle() {  // one line for each strategy that waits: its name and its next start
    const el = u.el, ws = waiting(), k = ws.map((t) => `${t.id}${t.say}`).join();
    if (el.hidden || el.k !== k) {
      el.hidden = false; el.k = k; el.className = "ph act idle";
      el.innerHTML = `<div class="lgbar"><b>No trade today</b></div>` + ws.map((t) => `<div class="lgleg"><div><b class="n">${COACH.esc(brief(t.name))}</b><small>${COACH.esc(t.say)}</small></div></div>`).join("");
      fit();
    }
  }

  function draw() {
    if (!u.el || !S.day) return;
    const c = pick(), P = c && c.s ? norm(c.s.position) : null, sig = c ? `${c.id}|${P ? P.legs.length + "|" + (P.end_ms || 0) : c.why || "wait"}|${P ? `${slim(P)}|${u.off}|${phone()}|${telling()}` : ""}|${many().map((t) => idOf(t)).join()}` : "";
    const fresh = c && (!u.cur || u.cur.id !== c.id || !u.P);
    u.cur = c; u.P = P;
    const rowsOn = !!P && !u.off;
    if (rowsOn !== document.body.classList.contains("haslegs")) { document.body.classList.toggle("haslegs", rowsOn); renderCoach(); }  // the paper card moves to the side panel, back when the rows go
    const act = `${now_()}|${tell_()}|${c && c.id}`; if (act !== u.act) { u.act = act; document.body.classList.toggle("acting", clean()); layoutVolume(); render(); size_(c, P); if (tell_()) setTimeout(() => { if (tell_() && Story.sel == null && u.sp == null) atTrade(u.P); }, 500); if (now_()) setTimeout(() => { if (now_()) { $("navlatest").click(); if (u.P && u.P.end_ms != null) atTrade(u.P); } }, 120); }
    if (clean() && S.drawn) { const r = chart.timeScale().getVisibleLogicalRange(); document.body.classList.toggle("behind", !!r && r.to < S.drawn.length - 1); }  // ≫ shows only when the newest candle is out of view
    if (idle()) {
      u.sig = "idle"; drawIdle(); over(null);
      if (S.paper && S.rsiOn) {  // the two levels the next RSI signal needs, named
        const w = document.getElementById("chartwrap"), g = sizeCanvas(u.cv, w.clientWidth, w.clientHeight), x = chart.timeScale().width(); g.font = "600 11.5px Geist, system-ui, sans-serif"; g.fillStyle = PAL.k("ink-2");
        for (const [v, dy] of [[S.paper.upper, -4], [S.paper.lower, 12]]) { const y = rsiSeries.priceToCoordinate(v), t = `RSI ${v}`; if (y != null) g.fillText(t, x - g.measureText(t).width - 6, y + dy); }
      }
      return;
    }
    if (sig !== u.sig) { if (fresh) u.sp = null; u.sig = sig; u.el.k = null; build(); }
    if (!P || !S.drawn || !S.drawn.length) return over(null);
    quote(P, c.id);
    // a long trade that is read back or runs now opens as a whole, once; at a Replay's first step the story's own start stays
    if (fresh && c.s === (Story.on() && Story.story) && spans(P).length && now() > P.start_ms + 2 * DAY) return span(0);
    const T0 = now(), told = tell_() ? stepAt() : null, past = !!told && told.k < told.all.length - 1, T = u.hover != null ? Math.min(u.hover, T0) : past ? Math.min(told.x.ms + 999, T0) : T0, tsc = chart.timeScale(), sc = sec(), W0 = tsc.width(), X = (ms) => Sessions.timeToX(ms / 1000, S.drawn, sc, (i) => tsc.logicalToCoordinate(i));
    const before = T < P.start_ms, done = P.end_ms != null && T >= P.end_ms, m = sum(P, T), net = u.hover == null && !past ? liveNet(c.id) : null, tot = done && P.net_inr != null ? P.net_inr : net != null && !done ? net : m.t;
    const n = P.legs.filter((l) => l.open_ms <= T && !shut(l, T)).length, L = lanes(P), val = (ls) => ls.reduce((a, l) => a + pl(l, T), 0), el = u.el, put = (q, x, k) => { if (q && q.textContent !== x) q.textContent = x; if (q && k != null) q.className = k; };
    const after = done || net != null;
    const o = many();
    const small = phone();
    put(el.querySelector(".pick"), o.length && !small ? "All ▾" : `${small ? brief(title()) : title()} ▾`);
    if (small) drawPhone(P, L, T, before, put);
    for (const t of o) { const q = [...el.querySelectorAll(".lgopen button")].find((x) => x.dataset.id === idOf(t)), v = idOf(t) === c.id && u.hover == null ? tot : liveNet(idOf(t)); if (q) put(q.querySelector("b"), v == null ? `${t.legs.filter((l) => l.open).length} legs open` : inr(v), v == null ? "na" : cls(v)); }
    put(el.querySelector(".st"), `${before ? "Not open yet" : done ? "Trade over, after charges" : `${n} leg${n === 1 ? "" : "s"} open, ${after ? "after" : "before"} charges`}${u.hover != null ? ` · at ${dn(day(T))}, ${clock(T)}` : ""}`);
    const dark = small && !done && net == null && P.legs.some((l) => blind(l, T));
    put(el.querySelector(".tot"), before ? "" : dark ? "no price yet" : inr(tot), "tot " + (dark ? "na" : cls(tot)));
    el.querySelectorAll(".lgtabs button").forEach((x) => { const v = +x.dataset.k ? val(L[+x.dataset.k - 1]) : tot; put(x.querySelector("b"), before || (!+x.dataset.k && phone()) ? "" : inr(v), cls(v)); });  // on a phone the total stands once, in the bar
    if (u.off) return over(null);
    const C = { ink: PAL.k("ink"), ink2: PAL.k("ink-2"), ink3: PAL.k("ink-3"), go: PAL.k("go"), stop: PAL.k("stop") };
    const line = (g, pts, col, w, dash = []) => { if (pts.length < 2) return; g.strokeStyle = col; g.lineWidth = w; g.setLineDash(dash); g.beginPath(); pts.forEach((p, i) => (i ? g.lineTo(...p) : g.moveTo(...p))); g.stroke(); g.setLineDash([]); };
    const steppy = (rows) => { const out = []; let v = null; for (const [ms, y] of rows) { const x = X(ms); if (x == null) continue; if (v != null) out.push([x, v]); out.push([x, y]); v = y; } return out; };
    const band = (g, H, pts, y0, above, below) => { if (pts.length < 2) return; for (const [col, a, h] of [[above, 0, y0], [below, y0, H - y0]]) { g.save(); g.beginPath(); g.rect(0, a, W0, h); g.clip(); g.globalAlpha = 0.24; g.fillStyle = col; g.beginPath(); g.moveTo(pts[0][0], y0); pts.forEach((p) => g.lineTo(...p)); g.lineTo(pts[pts.length - 1][0], y0); g.fill(); g.restore(); } };
    const tags = (g, H, ts) => { const kept = []; for (const q of ts) { q[0] = Math.max(8, Math.min(H - 8, q[0]));
      const hit = small && kept.find((k) => Math.abs(k[0] - q[0]) < 14);  // a small graph: two names too near stand one under the other
      if (hit) { const y = hit[0] + (q[0] <= hit[0] ? -14 : 14); q[0] = y >= 8 && y <= H - 8 ? y : hit[0] + (q[0] <= hit[0] ? 14 : -14); } if (kept.every((k) => Math.abs(k[0] - q[0]) >= 14)) kept.push(q); }
      for (const [y, s, col, full] of kept) { if (full) { g.fillStyle = col; g.beginPath(); g.roundRect(W0 + 2, y - 8, g.measureText(s).width + 8, 16, 3); g.fill(); } g.fillStyle = full ? PAL.k("s1") : col; g.fillText(s, W0 + 6, y + 0.5); } };
    const marks = [...new Set(P.legs.flatMap((l) => [l.open_ms, l.close_ms]))].filter((x) => x != null && x <= T0).map(X).filter((x) => x != null).map((x) => Math.round(x) + 0.5);
    el.querySelectorAll(".lgrow").forEach((row) => {
      const cv = row.querySelector("canvas"), W = cv.clientWidth, H = cv.clientHeight, k = +row.dataset.r, V = row.querySelector(".v"), sm = row.querySelector(".h span"), pic = W > 0 && H > 0, g = pic ? sizeCanvas(cv, W, H) : null;
      const start = () => { g.font = '500 11px "Geist Mono", ui-monospace, monospace'; g.textBaseline = "middle"; g.save(); g.beginPath(); g.rect(0, 0, W0, H); g.clip(); for (const x of marks) line(g, [[x, 0], [x, H]], PAL.k("rule-2"), 1); };
      const stop = () => { const x = u.hover != null || past ? X(T) : null; if (x != null) line(g, [[Math.round(x) + 0.5, 0], [Math.round(x) + 0.5, H]], C.ink2, 1, [3, 3]); g.restore(); };
      const scale = (vs) => { const lo = Math.min(...vs), hi = Math.max(...vs), pad = (hi - lo) * 0.08 || 0.5; return (q) => 3 + ((hi + pad - q) / (hi - lo + 2 * pad)) * (H - 6); };
      if (!k) {
        put(V, before ? "" : inr(tot), "v " + cls(tot));
        put(sm, before ? "" : done ? `${inr(m.t)} from the legs${P.charges ? `, −₹${Math.round(P.charges).toLocaleString("en-IN")} charges` : ""}` : phone() ? `${m.c || shutAny(P, T) ? `Closed ${inr(m.c)} · open` : "Open legs"} ${inr(m.o)}${after ? ", less charges" : ""}` : `Closed legs ${inr(m.c)}, open legs ${inr(m.o)}${after ? ", less charges" : ""}`);
        if (!pic) return;
        start();
        const all = series(P).filter((x) => x[0] <= T0), Q = P.limits, Y = scale([0, ...all.map((x) => x[1]), ...(Q.loss ? [-Q.loss] : []), ...(Q.profit ? [Q.profit] : [])]), z = Math.min(T0, P.end_ms != null ? P.end_ms : T0);
        line(g, [[0, Y(0)], [W0, Y(0)]], C.ink3, 1);
        if (T0 >= P.start_ms) for (const [q, col] of [[Q.profit, C.go], [Q.loss ? -Q.loss : null, C.stop]]) if (q) line(g, [[Math.max(0, X(P.start_ms)), Y(q)], [Math.min(W0, X(z)), Y(q)]], col, 1.2, [5, 3]);
        const pts = steppy(all.map((x) => [x[0], Y(x[1])]));
        if (pts.length) { pts.push([X(z), pts[pts.length - 1][1]]); band(g, H, pts, Y(0), C.go, C.stop); line(g, pts, C.ink, 1.8); }
        stop();
        tags(g, H, [...(Q.profit ? [[Y(Q.profit), `+${Math.round(Q.profit)}`, C.go]] : []), ...(Q.loss ? [[Y(-Q.loss), `−${Math.round(Q.loss)}`, C.stop]] : []), [Y(0), "₹0", C.ink2]]);
        return;
      }
      const ls = L[k - 1], seen = ls.filter((l) => l.open_ms <= T), cur = seen[seen.length - 1], sh = cur && shut(cur, T), st = cur && last(cur.stop, T), v = val(ls), swap = seen.some((l) => l.name !== seen[0].name), w = waits(ls, T);
      const uAt = (t) => { const q = under(P, t); return q; }, u0 = cur && cur.strike != null ? uAt(cur.open_ms) : null, u1 = cur && cur.strike != null ? uAt(sh ? cur.close_ms : T) : null;
      const away = (q) => { const d = (cur.strike - q) * (cur.cp === "put" ? -1 : 1); return `${num(Math.abs(d))} ${d >= 0 ? "away" : "past"}`; };
      if (small) { put(row.querySelector(".n"), `${verb(ls[0])} ${short(cur || ls[0])}`); put(V, !cur ? "" : blind(cur, T) ? "–" : inr(v), "v " + cls(v)); put(sm, !cur ? "not open yet" : sh ? w ? "closed, waits to enter again" : "closed" : blind(cur, T) ? "no price yet" : seen.length > 1 ? `in again after ${inr(v - pl(cur, T))}` : ""); }
      else {
      put(row.querySelector(".n"), `${verb(ls[0])} ${(cur || ls[0]).name}${seen.length > 1 && !swap ? (seen.length === 2 ? ", a second time" : `, ${seen.length} times`) : ""}`);
      put(V, cur ? inr(v) : "", "v " + cls(v));
      put(sm, !cur ? "Not open yet" : cur.cp === "future" ? `Entry ${rs(cur.open_px)}, ${sh ? "exit" : "now"} ${rs(px(cur, T))}. Its picture is the candles above: the shaded part`
        : `${swap ? `replaced ${seen.length - 1} time${seen.length > 2 ? "s" : ""} · ` : ""}${phone() && !sh ? `${rs(cur.open_px)} → ` : `Entry ${rs(cur.open_px)}, `}${sh ? `exit ${rs(px(cur, T))}${w ? w.price != null ? `, again at ${rs(w.price)}` : ", waits to enter again" : ""}` : `${phone() ? "" : "now "}${rs(px(cur, T))}${st ? `, stop ${rs(st[1])}` : ""}`}${u0 != null && u1 != null ? phone() ? ` · ${away(u1)}${sh ? " at close" : ""}` : ` · From strike: ${away(u0)} at start, ${away(u1)} ${sh ? "at close" : "now"}` : ""}`);
      }
      if (!pic) return;
      start();
      const G = past && u.hover == null ? T : T0, shown = ls.filter((l) => l.open_ms <= G), tg = [];
      if (shown.length) {
        const cut = (rows, e) => rows.filter((p) => p[0] <= e), Y = scale(shown.flatMap((l) => [l.open_px, ...cut(l.prices, G).map((p) => p[1]), ...cut(l.stop, G).map((p) => p[1])]));
        for (const l of shown) {
          const gone = shut(l, G), e = gone ? l.close_ms : G, sold = l.role === "sold", y0 = Y(l.open_px), xe = X(e);
          if (xe == null) continue;
          const pts = steppy(cut(l.prices, e).map((p) => [p[0], Y(p[1])])); pts.push([xe, Y(px(l, e))]);
          band(g, H, pts, y0, sold ? C.stop : C.go, sold ? C.go : C.stop); line(g, [[X(l.open_ms), y0], [xe, y0]], C.ink2, 1);
          const sp = steppy(cut(l.stop, e).map((p) => [p[0], Y(p[1])])); if (sp.length) sp.push([xe, sp[sp.length - 1][1]]); line(g, sp, C.stop, 1.3, [5, 3]);
          line(g, pts, gone ? C.ink2 : C.ink, 1.8);
          const [cx, cy] = pts[pts.length - 1], col = pl(l, e) >= 0 ? C.go : C.stop;
          if (gone) { line(g, [[cx - 4, cy - 4], [cx + 4, cy + 4]], col, 2.4); line(g, [[cx + 4, cy - 4], [cx - 4, cy + 4]], col, 2.4); }
          else { g.fillStyle = C.ink; g.beginPath(); g.arc(cx, cy, 3.5, 0, 7); g.fill(); tg.push([cy, small ? num2(px(l, e)) : px(l, e).toFixed(1), col, 1]); const q = last(l.stop, e); if (q) tg.push([Y(q[1]), small ? `stop ${num2(q[1])}` : "stop", C.stop]); if (!small || !q || q[1] !== l.open_px) tg.push([y0, small ? `in ${num2(l.open_px)}` : sold ? "sold" : "bought", C.ink2]); }
        }
      }
      stop(); tags(g, H, tg);
    });
    over({ P, X, T0, W0, line, C });
    if (chart.options().height !== $("chart").clientHeight) { fit(); requestAnimationFrame(scheduleSessions); }  // measured again with the words in: a fuller row must never cover the time axis
  }

  // the heights the strike names take by the price axis: the day's level names (app.js) keep clear of them
  function busy(ph) {
    if (!u.P || u.off) return [];
    let ups = 0, downs = 0;
    return [...new Set(u.P.legs.filter((l) => l.strike != null && l.open_ms <= now()).map((l) => l.strike))].map((k) => {
      const y = candles.priceToCoordinate(k);
      if (y == null || y < 4 || y > ph - 4) return k > (candles.coordinateToPrice(ph / 2) || 0) ? 15.5 + ups++ * 22 : ph - 18.5 - downs++ * 22;
      return Math.max(10, Math.min(ph - 24, y));
    });
  }

  // on the candles: a strike from its leg's entry to its close, named once; a future's gain and loss shaded on the candles
  function over(o) {
    const wrap = document.getElementById("chartwrap"), H = wrap.clientHeight, g = sizeCanvas(u.cv, wrap.clientWidth, H);
    if (!o) return;
    const { P, X, T0, W0, line, C } = o, ph = H - chart.timeScale().height();
    if (telling() && !tell_() && Story.story.strategy === "rsi5232") return;  // that story draws its own strikes
    g.save(); g.beginPath(); g.rect(0, 0, W0, ph); g.clip(); g.font = "600 11.5px Geist, system-ui, sans-serif"; g.textBaseline = "alphabetic";
    for (const l of P.legs) {
      if (l.cp !== "future" || l.open_ms > T0) continue;
      const from = under(P, l.open_ms), y0 = from == null ? null : candles.priceToCoordinate(from), end = Math.min(T0, l.close_ms != null ? l.close_ms : T0) / 1000;
      const pts = y0 == null ? [] : S.drawn.filter((d) => d.t + sec() > l.open_ms / 1000 && d.t <= end && d.c != null).map((d) => [X((d.t + sec() / 2) * 1000), candles.priceToCoordinate(d.c)]).filter((q) => q[0] != null && q[1] != null);
      if (pts.length > 1) for (const [col, a, h] of [[l.role === "sold" ? C.stop : C.go, 0, y0], [l.role === "sold" ? C.go : C.stop, y0, ph]]) { g.save(); g.beginPath(); g.rect(0, a, W0, Math.max(0, h)); g.clip(); g.globalAlpha = 0.2; g.fillStyle = col; g.beginPath(); g.moveTo(pts[0][0], y0); pts.forEach((q) => g.lineTo(...q)); g.lineTo(pts[pts.length - 1][0], y0); g.fill(); g.restore(); }
    }
    const ends_ = clean() && S.paper && S.rsiOn && u.cur.id.startsWith("rsi5232|");
    if (ends_) {  // the one line that ends this trade, in words
      const sold = P.legs.find((l) => l.role === "sold" && !shut(l, T0)), up = sold && sold.cp === "call", v = up ? S.paper.upper : S.paper.lower, y = sold ? rsiSeries.priceToCoordinate(v) : null;
      if (y != null) { const s = `trade ends ${up ? "above" : "below"} ${v}`, w = g.measureText(s).width; line(g, [[0, y], [W0, y]], C.stop, 1.3, [5, 3]); g.fillStyle = C.stop; g.fillText(s, W0 - w - 8, up ? y - 6 : y + 14); }
    }
    const by = new Map(), kept = []; let ups = 0, downs = 0;
    for (const l of P.legs) if (l.strike != null && l.open_ms <= T0) by.set(l.strike, [...(by.get(l.strike) || []), l]);
    for (const [k, ls] of by) {
      const on = ls.some((l) => !shut(l, T0)), y = candles.priceToCoordinate(k), col = on ? PAL.k("accent") : C.ink2, t = clean() ? `${verb(ls[0])} ${new Set(ls.map((l) => l.cp)).size > 1 ? "both " : ""}${k.toLocaleString("en-IN")}` : `${k.toLocaleString("en-IN")} strike`;
      if (ends_ && y != null && y > ph * 0.78 - 8) continue;  // the RSI strip is there: the option's own row says how far it is
      if (y == null || y < 4 || y > ph - 4) {  // off the chart: its price at that edge, the price axis is never widened for it
        if (clean()) continue;  // the option's own row under the candles names it
        const up = k > (candles.coordinateToPrice(ph / 2) || 0), s = `${up ? "↑" : "↓"} ${t}`, w = g.measureText(s).width, cy = up ? 6 + ups++ * 22 : ph - 28 - downs++ * 22;
        g.fillStyle = PAL.k("s1"); g.strokeStyle = col; g.lineWidth = 1; g.beginPath(); g.roundRect(W0 - w - 20, cy, w + 12, 19, 5); g.fill(); g.stroke(); g.fillStyle = col; g.fillText(s, W0 - w - 14, cy + 13.5);
        continue;
      }
      const x1 = X(Math.min(...ls.map((l) => l.open_ms))), x2 = X(on ? T0 : Math.max(...ls.map((l) => l.close_ms)));
      if (x1 == null || x2 == null || x2 < 0 || x1 > W0) continue;
      line(g, [[x1, y], [x2, y]], col, 1.6, [6, 4]);
      const w = g.measureText(t).width, x = W0 - w - 14, ty = Math.max(10, Math.min(ph - 24, y));  // its name by the price axis, never on the candles
      if (x2 < x) line(g, [[x2, y], [x, y]], col, 1, [2, 4]);
      g.fillStyle = PAL.k("s1"); g.strokeStyle = col; g.lineWidth = 1; g.beginPath(); g.roundRect(x - 6, ty - 9.5, w + 12, 19, 5); g.fill(); g.stroke(); g.fillStyle = col; g.fillText(t, x, ty + 4); kept.push([x - 6, ty - 10, x + w + 6, ty + 10]);
    }
    if (tell_()) {  // each step's number on its candle, the one told now in full colour with its time marked through the rows below
      const n = stepAt(u.hover != null ? Math.min(u.hover, T0) : null); g.textAlign = "center";
      n.all.forEach((x, i) => {
        if (x.isNow) return;
        const d = [...S.drawn].reverse().find((q) => q.t * 1000 <= x.ms && q.h != null); if (!d) return;
        const cx = X((d.t + sec() / 2) * 1000), y = candles.priceToCoordinate(d.h), on = i === n.k; if (cx == null || y == null || cx < -10 || cx > W0 + 10) return;
        if (on && i < n.all.length - 1) { g.globalAlpha = 0.14; g.fillStyle = PAL.k("accent"); g.fillRect(cx - 7, 0, 14, ph); g.globalAlpha = 1; }
        const yl = candles.priceToCoordinate(d.l), free = (v) => v > 11 && v < ph - 11 && !kept.some((q) => cx + 11 > q[0] && cx - 11 < q[2] && v + 11 > q[1] && v - 11 < q[3]);  // clear of the strike's name and of the other numbers, over its candle or under it
        const cy = [16, 38, 60].flatMap((v) => [y - v, yl + v]).sort((p, q) => Math.min(Math.abs(p - y), Math.abs(p - yl)) - Math.min(Math.abs(q - y), Math.abs(q - yl))).find(free) || Math.max(12, y - 16); kept.push([cx - 10, cy - 10, cx + 10, cy + 10]);
        g.beginPath(); g.arc(cx, cy, 9.5, 0, 7); g.fillStyle = on ? PAL.k("accent") : C.ink2; g.fill(); g.strokeStyle = PAL.k("s1"); g.lineWidth = 2; g.stroke(); g.fillStyle = PAL.k("s1"); g.fillText(String(i + 1), cx, cy + 4);
      });
      g.textAlign = "left";
    }
    g.restore();
  }

  function init() {
    if (document.documentElement.classList.contains("pane")) return;  // the multi-chart page's own leg panes are 116-8
    const wrap = document.getElementById("chartwrap");
    u.el = document.createElement("div"); u.el.id = "legs"; u.el.hidden = true; wrap.after(u.el);
    u.cv = document.createElement("canvas"); u.cv.id = "legfg"; wrap.append(u.cv);
    try { u.off = keepGet("tg.legs") === "off"; u.want = keepGet("tg.trade"); u.graph = keepGet("tg.leggraph") === "on"; } catch { /* shown */ }
    chart.subscribeCrosshairMove((p) => {
      if (!u.P) return;
      const d = p && p.point && p.logical != null ? S.drawn[Math.round(p.logical)] : null, h = d ? (d.t + sec()) * 1000 - 1 : null;  // the bar's own time: the event's is the chart's shifted one
      if (h !== u.hover) { u.hover = h; scheduleSessions(); }
    });
    for (const n of ["wheel", "pointerdown"]) wrap.addEventListener(n, () => { u.moved = true; }, { passive: true });  // the trader's own zoom wins
    addEventListener("resize", () => scheduleSessions());
    setInterval(() => { if (!document.hidden && S.mode === "live" && (u.cur || (S.view === "trading" && open_()))) scheduleSessions(); }, 5000);
  }
  // the trade Trading shows now; chosen(): only when the trader picked it there, so the Story button opens that one
  const shown = () => (S.mode !== "live" ? null : typeof Story !== "undefined" && Story.on() ? (opens().some((t) => idOf(t) === Story.id) ? Story.id : null) : S.view === "trading" ? idOf(open_()) : null);
  // a phone's Trading view with a trade: only what matters to that trade now, so the day's levels stay in Analysis
  const now_ = () => (phone() && !!u.P && !u.off && S.view === "trading" && S.mode === "live") || idle();
  // a phone's Story of such a trade: the same clean candles, with the numbered steps on them (drawing 140)
  const tell_ = () => phone() && !!u.P && !u.off && telling(), clean = () => now_() || tell_();
  const chosen = () => ((u.chose || now_()) && S.view === "trading" ? shown() : null);
  return { idle, shown, chosen, busy, acting: clean, telling: tell_, tell, head, get cur() { return u.cur && u.cur.id; }, twin, norm, px, pl, sum, series, lanes, say, box, idOf, liveNet, mineOf, quote, now, draw, init, on: () => !!u.P, long: () => !!u.P && sec() >= 14400, inr, cls };
})();
if (typeof module !== "undefined") module.exports = Legs;
