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
      if (s.session_start) { out.sessStart = s.session_start; out.sessEnd = s.session_end; }  // exchange calendars (NSE)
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

  // Real-time replay (owner 19 Nov): the clock runs in seconds and the candle forms as it would have. Inside a minute
  // only the 1M OHLC is recorded, not the ticks, so the price walks a plain path: open → the nearer extreme (low first
  // for a green minute, high first for a red one) → the other extreme → close, each leg a third of the minute. The
  // high, low and close it passes through are the minute's own; the order and timing inside it are a stand-in.
  pathAt(m, f) {
    const o = +m.o, h = +m.h, l = +m.l, c = +m.c, up = c >= o;
    const pts = [o, up ? l : h, up ? h : l, c];
    const x = Math.max(0, Math.min(1, f)) * 3, i = Math.min(2, Math.floor(x)), u = x - i;
    const seen = pts.slice(0, i + 1), now = pts[i] + (pts[i + 1] - pts[i]) * u;
    return { o, h: Math.max(...seen, now), l: Math.min(...seen, now), c: now };
  },
  // The candle of `sec` seconds forming at `asOf` from the 1M bars: the minutes closed in its bucket plus the minute in
  // progress along pathAt. null on a bucket boundary (the candle is closed and drawn as usual) or with no minute yet.
  // anchor (s): where the timeframe's candles start counting — an exchange's session open (NSE 09:15 IST: its 30M, 1H
  // and 4H candles open at :15, owner 7 Dec 2026), else the epoch (CoinDCX: whole UTC hours)
  formingAt(m1, asOf, sec, anchor = 0) {
    const k = anchor + Math.floor((asOf - anchor) / sec) * sec;
    if (asOf === k) return null;
    let o = null, h = -Infinity, l = Infinity, c = null;
    for (const b of m1) {
      if (b.t < k || b.t >= asOf || b.t >= k + sec) continue;
      const p = b.ct <= asOf ? { o: +b.o, h: +b.h, l: +b.l, c: +b.c } : Replay.pathAt(b, (asOf - b.t) / (b.ct - b.t));
      if (o === null) o = p.o;
      h = Math.max(h, p.h); l = Math.min(l, p.l); c = p.c;
    }
    return o === null ? null : { t: k, ct: k + sec, o: String(o), h: String(h), l: String(l), c: String(c), v: null, forming: true };
  },
};
if (typeof module !== "undefined") module.exports = Replay;
