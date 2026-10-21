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
  PALETTE: ["#f59e0b", "#a78bfa", "#22d3ee", "#f472b6", "#84cc16", "#fb7185"],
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
};
if (typeof module !== "undefined") module.exports = Ind;
