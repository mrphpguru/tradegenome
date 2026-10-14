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
};
if (typeof module !== "undefined") module.exports = Replay;
