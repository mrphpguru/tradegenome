// Trader decision view tv-0.1 (32_TRADER_DECISION_VIEW.md), shared by app.js and the Node tests
// (tests/test_sentinel_trade_view.py). Display only: it reads what the server and the other page modules already
// computed and never detects a fact, a zone or a rejection. Trading view shows the Stage A entry zones,
// the valid setups and one decision; Analysis view (the default) shows every fact with names, plain words and merged markers.
const TV = {
  VERSION: "tv-0.1",
  VIEWS: ["trading", "analysis"],
  DEFAULT_VIEW: "analysis",
  NEAR_ATR: 3,  // Trading view: objects farther than 3 x ATR(15M) from the reference price are hidden
  RGB: { bull: "56,189,248", bear: "244,114,182", spent: "148,163,184", setup: "253,224,71" },
  LIQ_COLOR: { buy_side: "#fb923c", sell_side: "#2dd4bf", pd: "#c084fc" },
  // fact events: one plain word on the chart, one plain sentence on hover
  EVENT_WORD: { taken: "Taken", sweep: "Swept", run: "Run", sweep_failed: "Sweep failed", sweep_unresolved: "Sweep open",
    touch: "Touched", invalid: "Invalidated", mitigated: "Mitigated", pooled: "Pooled", expired: "Expired", gap: "Gap",
    ce: "CE", fill: "Filled" },
  EVENT_TIP: {
    taken: "price traded beyond this liquidity level (the stops resting there were taken)",
    sweep: "price traded beyond the level and closed back inside: a sweep",
    run: "price closed beyond the level and kept going: a run",
    sweep_failed: "a sweep that failed: price later closed beyond the level",
    sweep_unresolved: "a sweep not yet resolved (lq-0.4: no failure within 96 15M bars)",
    touch: "price first traded into this zone",
    invalid: "a close through the zone: it is no longer valid",
    mitigated: "the zone is used up (fully mitigated)",
    pooled: "this level joined an equal highs / lows pool",
    expired: "the level expired unused",
    gap: "data gap: the state after it is unknown",
  },

  view(stored) { return TV.VIEWS.includes(stored) ? stored : TV.DEFAULT_VIEW; },

  // Simple mean true range of the last n closed bars ({h, l, c} strings or numbers); null with fewer than n.
  // Position size (doc 73 step 4): the quantity whose loss at `stop` is at most `risk`, rounded DOWN to the lot step,
  // checked against CoinDCX's minimums (min_quantity, min_notional USDT, and 612 INR seen enforced on 07-11-2026).
  // Prices in USDT; `rate` = INR per USDT (null: the INR checks and figures are skipped). Display only.
  size({ entry, stop, risk, riskCur = "INR", rate = null, step, minQty = 0, minNotional = 0, minInr = 612 }) {
    const out = { ok: false, warn: [] };
    if (!(entry > 0) || !(stop > 0) || !(risk > 0) || !(step > 0)) { out.warn.push("enter the entry, stop and risk"); return out; }
    const dist = Math.abs(entry - stop);
    if (!(dist > 0)) { out.warn.push("the stop equals the entry"); return out; }
    if (riskCur === "INR" && !(rate > 0)) { out.warn.push("no INR rate yet: set the risk in USDT"); return out; }
    const dp = Math.max(0, -Math.floor(Math.log10(step) + 1e-9));
    const fl = (q) => +(Math.floor(q / step + 1e-9) * step).toFixed(dp), ce = (q) => +(Math.ceil(q / step - 1e-9) * step).toFixed(dp);
    const riskUsdt = riskCur === "INR" ? risk / rate : risk;
    const qty = fl(riskUsdt / dist);
    const need = Math.max(minQty || 0, minNotional ? ce(minNotional / entry) : 0, rate > 0 && minInr ? ce(minInr / rate / entry) : 0);
    const side = stop < entry ? "long" : "short", sgn = side === "long" ? 1 : -1;
    Object.assign(out, { ok: qty > 0 && qty >= need, side, dist, dp, qty, minQty: +need.toFixed(dp),
      notional: qty * entry, notionalInr: rate > 0 ? qty * entry * rate : null, riskUsdt: qty * dist, riskInr: rate > 0 ? qty * dist * rate : null,
      minRiskUsdt: need * dist, minRiskInr: rate > 0 ? need * dist * rate : null,
      targets: [1, 2, 3].map((r) => entry + sgn * r * dist) });
    if (qty < need) out.warn.push(`below CoinDCX's minimum: the smallest order is ${need.toFixed(dp)}`);
    return out;
  },

  atr(bars, n = 14) {
    if (!bars || bars.length < n + 1) return null;
    const xs = bars.slice(-(n + 1));
    let s = 0;
    for (let i = 1; i < xs.length; i++) {
      const h = +xs[i].h, l = +xs[i].l, pc = +xs[i - 1].c;
      s += Math.max(h - l, Math.abs(h - pc), Math.abs(l - pc));
    }
    return s / n;
  },

  // Distance of a price or a [bottom, top] band from the reference (0 inside); unknown reference / ATR keeps it.
  near(lo, hi, ref, atr, k = TV.NEAR_ATR) {
    if (ref == null || atr == null) return true;
    const d = ref > hi ? ref - hi : ref < lo ? lo - ref : 0;
    return d <= k * atr;
  },

  // An ez zone's drawn life at t: the box starts at candle 1 of an FVG (one candle before its middle candle) or at the
  // OB candle; it ends at the first visible terminal / full-mitigation event, else at t. `events` = EZ.events(z, t).
  life(z, events, tfSec) {
    const start = z.kind === "fvg" ? z.formed_ms - tfSec * 1000 : z.formed_ms;
    const end = events.find((e) => ["z_invalid", "z_expired", "z_gap", "z_mit_full"].includes(e[0]));
    return { start, end: end ? end[1] : null, origin: z.formed_ms, valid_ms: z.confirmed_ms };
  },

  // Trading view liquidity: the nearest `k` active levels above and below the reference (targets and stops, however
  // far), every active one within NEAR_ATR, and the ones taken / swept inside the Stage A liquidity window (what the
  // chain reads). `rows`: [{f, st, price, taken_at}] with taken_at = the newest taken / sweep time (s) or null.
  liquidity(rows, ref, atr, clock, windowSec, k = 2) {
    const keep = new Set();
    const act = rows.filter((r) => r.st === "active");
    if (ref != null) {
      act.filter((r) => r.price > ref).sort((a, b) => a.price - b.price).slice(0, k).forEach((r) => keep.add(r));
      act.filter((r) => r.price <= ref).sort((a, b) => b.price - a.price).slice(0, k).forEach((r) => keep.add(r));
    }
    act.filter((r) => TV.near(r.price, r.price, ref, atr)).forEach((r) => keep.add(r));
    rows.filter((r) => r.taken_at != null && r.taken_at >= clock - windowSec && r.taken_at <= clock).forEach((r) => keep.add(r));
    return rows.filter((r) => keep.has(r));
  },

  zoneLabel(z, dp, hm) {
    return `${z.tf} ${z.kind === "fvg" ? "FVG" : "OB"} ${z.side === "bull" ? "▲" : "▼"} ${(+z.bottom).toFixed(dp)}–${(+z.top).toFixed(dp)} · ${hm(z.formed_ms)}`;
  },

  // A probe entry for the Stage A steps of a zone at T (ms) before any rejection: the first four chain steps (bias,
  // zone side, liquidity, structure) tell whether the zone is the Stage A entry zone now (doc 32 §3 V3).
  probe(z, T) { return [T, T, z.side === "bull" ? "long" : "short", z.top, z.bottom, "0", 1, null]; },
  isEntryZone(chainResult) { return !!chainResult && chainResult.steps.slice(0, 4).every((s) => s.pass); },

  // The next opposite-side liquidity beyond the entry (the first target a trader looks at): for a long the lowest
  // active buy-side level / pool / PDH above the entry; for a short the highest sell-side one below. `levels`:
  // [{price, side, label}] active at t.
  target(side, entry, levels) {
    const e = +entry;
    const xs = levels.filter((l) => (side === "long" ? l.side === "buy_side" && +l.price > e : l.side === "sell_side" && +l.price < e));
    if (!xs.length) return null;
    xs.sort((a, b) => (side === "long" ? +a.price - +b.price : +b.price - +a.price));
    return xs[0];
  },

  // One decision from the Stage A state at the clock. `setup`: the newest stagea-0.2 pass of the entry timeframe
  // today {it, c} or null; `fresh`: it closed on the newest closed entry candle; `zones`: Stage A entry zones now;
  // `why`: the first failing step at the clock when there is no entry zone ({step, reason}).
  decision({ setup, fresh, zones, why, tf }) {
    if (setup && fresh) {
      const side = setup.it.entry[2];
      return { state: "ENTER", side, title: `${side === "long" ? "▲ LONG" : "▼ SHORT"} setup on the last closed ${tf} candle`,
        note: "Every Stage A step passes at its close. Check the levels against your own fill." };
    }
    if (zones.length) {
      const z = zones[0];
      return { state: "WAIT", title: `Wait for a rejection candle at ${zones.length} entry zone${zones.length > 1 ? "s" : ""}`,
        note: `Price must come back to the ${z.tf} ${z.kind === "fvg" ? "FVG" : "OB"} ${z.side === "bull" ? "▲" : "▼"} and print a valid rejection (wick into it, close out on the ${z.side === "bull" ? "long" : "short"} side).` };
    }
    const step = why ? why.step.replace("_", " ") : "bias";
    return { state: "NONE", title: "Nothing to do", note: why ? `No Stage A entry zone: ${step} — ${why.reason}` : "No Stage A entry zone." };
  },

  // Markers on the same candle and side become one chip: texts joined, tips kept.
  mergeMarkers(marks) {
    const out = new Map();
    for (const m of marks) {
      const k = `${m.time}|${m.position}`;
      const tip = m.tip || m.text;
      if (!out.has(k)) { out.set(k, { ...m, tips: [tip] }); continue; }
      const o = out.get(k);
      if (!o.text.split(" · ").includes(m.text)) o.text = `${o.text} · ${m.text}`;
      if (!o.tips.includes(tip)) o.tips.push(tip);
    }
    return [...out.values()].sort((a, b) => a.time - b.time);
  },

  // Hover hits at chart point (x, y): boxes containing it and lines within 4 px, newest drawn first.
  hit(boxes, lines, x, y) {
    const out = [];
    for (const b of [...boxes].reverse()) if (x >= b.x && x <= b.x + b.w && y >= b.y - 2 && y <= b.y + b.h + 2) out.push(b.tip);
    for (const l of lines) if (Math.abs(l.y - y) <= 4) out.push(l.tip);
    return [...new Set(out)];
  },
};
if (typeof module !== "undefined") module.exports = TV;
