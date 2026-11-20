// The trader's journal trades on the chart (33_JOURNAL_TRADE_REVIEW.md), shared by app.js and the Node tests
// (tests/test_sentinel_journal_view.py). Display only: it reads what /api/journal returns (viewer/journal.py, read-only)
// and the chart's own candles; nothing here is written or fed to a rule. Times are ms (UTC); a fill is shown at t only
// once it has happened (at_ms <= t), like every other row of the replay.
const JN = {
  VERSION: "jn-0.1",
  BEFORE_MIN: 30,  // "Before entry" jumps this many minutes ahead of the entry fill
  KIND: { entry: "Entry", scale_in: "Add", partial_exit: "Partial exit", exit: "Exit", target: "Target", stop: "Stop" },

  long(t) { return t.direction === "long"; },

  // Money with enough decimals for small amounts (natural gas P&L is often below 1 USDT).
  money(x) { const v = +x; return (v > 0 ? "+" : "") + v.toFixed(Math.abs(v) < 1 ? 4 : 2); },

  // Position at t: fills done, open quantity, average entry, realized P&L (price units x quantity, fees deducted).
  position(t, atMs) {
    const legs = t.legs.filter((l) => l.at_ms <= atMs);
    let open = 0, cost = 0, realized = 0, fees = 0;
    const sign = JN.long(t) ? 1 : -1;
    for (const l of legs) {
      const q = +l.quantity, p = +l.price, opening = (l.side === "buy") === JN.long(t);
      fees += +(l.fees || 0);
      if (opening) { cost += q * p; open += q; continue; }
      const avg = open ? cost / open : 0;
      realized += sign * (p - avg) * q;
      cost -= avg * q; open -= q;
    }
    return { legs, open: JN.round(open), avg: open ? cost / open : null, realized: realized - fees, fees };
  },

  round(x) { return Math.round(x * 1e8) / 1e8; },

  // Per-unit risk from the stop recorded with the trade (null without a stop).
  risk(t) {
    const e = t.legs.find((l) => l.kind === "entry");
    return t.stop == null || !e ? null : Math.abs(+e.price - +t.stop);
  },

  // Open P&L at a price, and best / worst move since entry from the closed candles ({h, l, ct} s) up to t (or the
  // final exit): points per unit and R (per-unit risk from the stop).
  excursion(t, bars, atMs) {
    const e = t.legs.find((l) => l.kind === "entry");
    if (!e || e.at_ms > atMs) return null;
    const end = Math.min(atMs, t.closed_ms || Infinity), from = e.at_ms;
    let best = 0, worst = 0;
    for (const b of bars) {
      if (b.ct * 1000 <= from || b.ct * 1000 > end) continue;
      const up = +b.h - +e.price, dn = +b.l - +e.price;
      if (JN.long(t)) { best = Math.max(best, up); worst = Math.min(worst, dn); }
      else { best = Math.max(best, -dn); worst = Math.min(worst, -up); }
    }
    const r = JN.risk(t);
    return { best, worst, best_r: r ? best / r : null, worst_r: r ? worst / r : null };
  },

  // Replay jumps: before entry, the entry, every exit (the last one "Final exit" once the trade is flat).
  jumps(t) {
    const out = [];
    const e = t.legs.find((l) => l.kind === "entry");
    if (!e) return out;
    out.push({ label: `Before entry (−${JN.BEFORE_MIN} min)`, at_ms: e.at_ms - JN.BEFORE_MIN * 60000 });
    out.push({ label: "Entry", at_ms: e.at_ms });
    const exits = t.legs.filter((l) => l !== e && (l.side === "buy") !== JN.long(t));
    exits.forEach((l, i) => out.push({ label: i === exits.length - 1 && t.closed_ms ? "Final exit" : `${JN.KIND[l.kind] || "Exit"} ${i + 1}`, at_ms: l.at_ms }));
    return out;
  },

  // A fill's chart marker: below the bar for a buy, above for a sell; the tip says what it was.
  marker(t, l, dp) {
    const buy = l.side === "buy";
    return { position: buy ? "belowBar" : "aboveBar", shape: buy ? "arrowUp" : "arrowDown", color: buy ? PAL.k("chart-sky") : PAL.k("chart-purple"),
      text: `You ${buy ? "BUY" : "SELL"} ${+l.quantity} @ ${(+l.price).toFixed(dp)}`,
      tip: `Journal trade #${t.id} (${t.strategy}): ${JN.KIND[l.kind] || l.kind} · ${buy ? "buy" : "sell"} ${+l.quantity} @ ${(+l.price).toFixed(dp)}` +
        ` · fee ${l.fees_pending ? "pending" : l.fees == null ? "not recorded" : `${+l.fees} ${t.currency}`}` };
  },

  // The portal's "Log a completed trade" form, prefilled from a chart candle (the trader still checks and adds fills).
  logUrl(logBase, symbol, candle, side, stop) {
    const q = new URLSearchParams({ symbol, market: "crypto", currency: "USDT", side, at: String(candle.ct), price: String(+candle.c) });
    if (stop != null && stop !== "") q.set("stop", String(stop));
    return `${logBase}?${q.toString()}`;
  },
};
if (typeof module !== "undefined") module.exports = JN;
