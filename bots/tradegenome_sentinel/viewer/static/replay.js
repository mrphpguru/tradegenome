// Pure replay-clock helpers for the Sentinel viewer, shared by app.js and the Node tests (tests/test_sentinel_live.py).
// Times are epoch seconds (UTC). A candle is {t: open, ct: close, ...}; `forming: true` marks an unfinished candle.
const Replay = {
  // Candles a reader at `asOf` may see: closed at or before it. Forming candles are never part of a replay.
  visible(bars, asOf) { return bars.filter((b) => !b.forming && b.ct <= asOf); },
  nextClose(bars, asOf) {
    let n = null;
    for (const b of bars) if (!b.forming && b.ct > asOf && (n === null || b.ct < n)) n = b.ct;
    return n;
  },
  prevClose(bars, asOf) {
    let p = null;
    for (const b of bars) if (!b.forming && b.ct < asOf && (p === null || b.ct > p)) p = b.ct;
    return p;
  },
  dayOf(sec) { return new Date(sec * 1000).toISOString().slice(0, 10); },
  shiftDay(d, n) { return new Date(Date.parse(d + "T00:00:00Z") + n * 86400000).toISOString().slice(0, 10); },
  // Which store serves a UTC day: the gated snapshot for days inside it, the live source after it.
  sourceFor(d, gatedLastDay, liveEnabled) { return d <= gatedLastDay ? "gated" : liveEnabled ? "live" : "none"; },
  candleAt(bars, chartTime, shift) { return bars.find((b) => b.t + shift === chartTime) || null; },
  // Where "Replay from here" puts the clock: at the selected candle's close, on the UTC day the candle opened.
  replayStart(bar) {
    if (!bar) return { ok: false, reason: "Select a candle on the chart first." };
    if (bar.forming) return { ok: false, reason: "This candle is still forming (or settling); replay starts only from a completed candle." };
    return { ok: true, asOf: bar.ct, day: Replay.dayOf(bar.t) };
  },
  // Live: the spot-market session state beside the feed freshness (11_LIVE_VIEWER.md §3). Uses the server's `session`
  // block; a server started before it existed is read from its status and bars instead (completed bars are session
  // bars, except the 4H bucket that straddles the Friday close, which is left out). `state` is the feed state, with a
  // fresh feed during a closed window reported as LIVE_OFF_SESSION.
  liveSession(view) {
    const st = view.status || {}, s = view.session, f1 = (view.forming || {})["1M"];
    let out;
    if (s) {
      out = { open: s.open, window: s.window, lastSessionClose: s.last_session_bar_close, price: s.latest_price,
        priceAt: s.latest_price_at, provisional: !!s.latest_price_provisional };
    } else {
      let last = null;
      for (const [tf, rows] of Object.entries(view.bars || {})) {
        if (tf !== "4H" && rows.length) last = Math.max(last === null ? 0 : last, rows[rows.length - 1].ct);
      }
      out = { open: !st.market_window, window: st.market_window || null, lastSessionClose: last,
        price: f1 ? f1.c : null, priceAt: f1 ? f1.t : null, provisional: !!f1 };
    }
    out.state = st.state === "LIVE" && !out.open ? "LIVE_OFF_SESSION" : st.state;
    return out;
  },
  // Index of the first drawn candle at or after the last session close (the off-session observation), or -1. The
  // session-break marker goes between it and the candle before; at index 0 there is no session candle to separate.
  breakIndex(drawn, lastSessionClose) {
    if (!lastSessionClose) return -1;
    return drawn.findIndex((b) => b.t >= lastSessionClose);
  },
};
if (typeof module !== "undefined") module.exports = Replay;
