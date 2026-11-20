// P6 Trade Review (SIM-OW-1): pure functions of the trades served by /api/p6/trades and the replay time `asOf`
// (epoch seconds, UTC). Shared by app.js and the Node tests (tests/test_sentinel_viewer_p6review.py).
// Causal: nothing after the replay time is returned. Stop and target are known at the SETUP instant C; the P6 fill
// once the entry candle has closed; the exit (time, price, reason, result) only once the exit candle has closed.
// Every value comes from the immutable P6 run; nothing is recomputed.
const P6R = {
  VERSION: "p6-review-0.1",
  COLOR: PAL.live({ stop: "@dn", target: "@up", entry: "@chart-yellow", exit: "@chart-orange" }),

  filter(trades, q) {
    const s = String(q || "").trim().toLowerCase();
    return s ? trades.filter((t) => t.id.toLowerCase().includes(s)) : trades.slice();
  },

  // The id `dir` steps from `id` in `list` (null at either end; the first / last when `id` is not in the list).
  step(list, id, dir) {
    if (!list.length) return null;
    const i = list.findIndex((t) => t.id === id);
    if (i < 0) return dir > 0 ? list[0].id : list[list.length - 1].id;
    const j = i + dir;
    return j < 0 || j >= list.length ? null : list[j].id;
  },

  stage(t, asOf) {
    if (asOf < t.C) return "before_setup";
    if (asOf < t.entry.close) return "awaiting_entry";
    if (asOf < t.exit.known_at) return "in_trade";
    return "exited";
  },

  // What the page may show at asOf. A null field is not yet knowable at the replay time.
  view(t, asOf) {
    const st = P6R.stage(t, asOf), setup = st !== "before_setup", entered = st === "in_trade" || st === "exited",
      exited = st === "exited";
    return {
      id: t.id, book: t.book, module_id: t.module_id, direction: t.direction, day: t.day, setup_at: t.C, stage: st,
      stop: setup ? t.stop : null, target: setup ? t.target : null,
      entry_at: entered ? t.entry.at : null, entry_price: entered ? t.entry.price : null,
      exit_at: exited ? t.exit.at : null, exit_price: exited ? t.exit.price : null,
      exit_reason: exited ? t.exit.reason : null, bars_held: exited ? t.bars_held : null,
      gross_r: exited ? t.gross_r : null, net_r: exited ? t.net_r_fee1_slip010 : null,
    };
  },

  // Price lines for the chart, all labelled P6 so they are never read as the P4 setup's own levels.
  lines(t, asOf) {
    const v = P6R.view(t, asOf), c = P6R.COLOR, out = [];
    if (v.stop !== null) out.push({ price: v.stop, title: "P6 stop level", color: c.stop, style: 2, width: 1 });
    if (v.target !== null) out.push({ price: v.target, title: "P6 target", color: c.target, style: 2, width: 1 });
    if (v.entry_price !== null) out.push({ price: v.entry_price, title: "P6 fill (entry)", color: c.entry, style: 0, width: 2 });
    if (v.exit_price !== null) out.push({ price: v.exit_price, title: `P6 exit · ${v.exit_reason}`, color: c.exit, style: 0, width: 2 });
    return out;
  },

  // Markers as { at, … }: `at` is the close of the candle to mark, so the page puts each on the bar of its current
  // timeframe that contains that candle (the same rule as the fact markers).
  markers(t, asOf) {
    const v = P6R.view(t, asOf), c = P6R.COLOR, up = t.direction === "short", out = [];
    if (v.entry_price !== null) out.push({ at: t.entry.close, kind: "entry", position: up ? "aboveBar" : "belowBar",
      color: c.entry, shape: up ? "arrowDown" : "arrowUp", text: "P6 IN" });
    if (v.exit_price !== null) out.push({ at: t.exit.known_at, kind: "exit", position: up ? "belowBar" : "aboveBar",
      color: c.exit, shape: "square", text: `P6 OUT · ${v.exit_reason}` });
    return out;
  },

  dayOf(sec) { return new Date((sec - 1) * 1000).toISOString().slice(0, 10); },

  // Where a navigation action puts the replay clock: the close of the entry (or exit) candle, on its UTC day.
  jump(t, which) {
    const at = which === "exit" ? t.exit.known_at : t.entry.close;
    return { day: P6R.dayOf(at), at };
  },

  latest(reviews, id) {
    const h = reviews && reviews[id];
    return h && h.latest ? h.latest : null;
  },
};
