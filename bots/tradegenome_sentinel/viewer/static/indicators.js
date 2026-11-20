// Chart indicators ind-0.1, shared by app.js and the Node tests (tests/test_sentinel_chart_tools.py). Display only —
// overlays of the drawn candles, never a fact, a signal or an input to any Sentinel rule.
//
// EMA(n) over closes: alpha = 2 / (n + 1); the first value is the simple mean of the first n closes (at the n-th bar),
// then ema = alpha * close + (1 - alpha) * previous. Computed from the closed candles the chart shows for its timeframe
// (the day view's window), so the first n - 1 bars have no value and early values reflect only that window. A forming
// (unfinished) Live candle is never an input.
const Ind = {
  VERSION: "ind-0.1",
  KINDS: { ema: { label: "EMA", min: 2, max: 400 } },
  PALETTE: PAL.live(["@hold", "@chart-violet", "@chart-sky", "@chart-pink", "@up", "@dn"]),
  DEFAULT: [{ kind: "ema", period: 5, on: true }],

  ema(closes, n) {
    const out = new Array(closes.length).fill(null);
    if (!Number.isInteger(n) || n < 1 || closes.length < n) return out;
    const a = 2 / (n + 1);
    let v = 0;
    for (let i = 0; i < n; i++) v += closes[i];
    v /= n;
    out[n - 1] = v;
    for (let i = n; i < closes.length; i++) { v = a * closes[i] + (1 - a) * v; out[i] = v; }
    return out;
  },

  // [{time, value}] for a line series from bars [{time, close}] (only bars with a value)
  series(cfg, bars) {
    const vals = Ind.ema(bars.map((b) => b.close), cfg.period);
    const out = [];
    bars.forEach((b, i) => { if (vals[i] !== null) out.push({ time: b.time, value: vals[i] }); });
    return out;
  },

  valid(cfg) {
    const k = cfg && Ind.KINDS[cfg.kind];
    return !!k && Number.isInteger(cfg.period) && cfg.period >= k.min && cfg.period <= k.max && typeof cfg.on === "boolean";
  },

  load(raw) {
    if (!Array.isArray(raw)) return Ind.DEFAULT.map((x) => ({ ...x }));
    return raw.filter(Ind.valid).slice(0, Ind.PALETTE.length).map((x) => ({ kind: x.kind, period: x.period, on: x.on }));
  },

  label(cfg) { return `${Ind.KINDS[cfg.kind].label} ${cfg.period}`; },

  // ---- Fixed-timeframe EMA fema-0.1 (viewer/fixed_ema.py computes it over the full history; owner 11 Nov 2026): an
  // EMA always on the chosen timeframe. Each chart candle carries the newest value whose candle closed at or before that
  // chart candle's close and the replay time: a staircase on lower timeframes, never a value early.
  FEMA: {
    TFS: ["1M", "3M", "5M", "15M", "30M", "1H", "2H", "4H", "1D"],
    SOURCES: ["close", "open", "high", "low", "hl2", "hlc3", "ohlc4"],
    WIDTHS: [1, 2, 3, 4],
    MIN: 2, MAX: 1000,
    DEFAULT: { tf: "15M", period: 200, src: "close", color: PAL.k("chart-orange"), width: 2, on: true },
  },

  femaValid(c) {
    const F = Ind.FEMA;
    return !!c && F.TFS.includes(c.tf) && Number.isInteger(c.period) && c.period >= F.MIN && c.period <= F.MAX &&
      F.SOURCES.includes(c.src) && /^#[0-9a-fA-F]{6}$/.test(c.color || "") && F.WIDTHS.includes(c.width) && typeof c.on === "boolean";
  },

  femaLoad(raw) {
    if (!Array.isArray(raw)) return [];
    return raw.filter(Ind.femaValid).map((c) => ({ tf: c.tf, period: c.period, src: c.src, color: c.color, width: c.width, on: c.on }));
  },

  femaLabel(c) { return `${c.tf} EMA ${c.period}${c.src === "close" ? "" : ` (${c.src})`}`; },

  // pts: [[closeTime, value]] oldest first; bars: [{time (epoch s, chart open), ...}]; returns [{time, value}] in the
  // bars' own time axis. `shift` = the axis offset added to epoch seconds (IST display shift).
  femaLine(pts, bars, chartSec, asOf, shift) {
    const out = [];
    if (!pts || !pts.length) return out;
    let j = -1;
    for (const b of bars) {
      const ct = Math.min(b.time - shift + chartSec, asOf);
      while (j + 1 < pts.length && pts[j + 1][0] <= ct) j++;
      if (j >= 0) out.push({ time: b.time, value: pts[j][1] });
    }
    return out;
  },
};
if (typeof module !== "undefined") module.exports = Ind;
