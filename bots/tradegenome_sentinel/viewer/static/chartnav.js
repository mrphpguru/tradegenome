// Chart viewport navigation for the − / + / ⟳ / ≫ controls on the chart (CoinDCX chart layout), shared by app.js and
// the Node tests (tests/test_sentinel_chart_nav.py). Viewport only: each function maps the time scale's visible
// logical range (bar indices) and the number of drawn bars to a new range. None reads or changes candle data, the
// replay clock or any other state; the latest bar is the last drawn one, which is never after the replay clock.
//   −  zoom out: the window widens by STEP, at most to all drawn bars plus padding
//   +  zoom in: the window narrows by STEP, at least MIN_BARS
//      both keep the right edge when the latest bar is in view (the chart stays on it), else keep the centre
//   ⟳  reset: the documented default viewport, fitContent() (as when a day opens or Live starts); app.js
//   ≫  scroll to the latest drawn bar, keeping the window width (CoinDCX / TradingView "scroll to the most recent bar")
const ChartNav = {
  STEP: 1.25,
  MIN_BARS: 10,
  RIGHT_PAD: 3,

  valid(range, n) {
    return !!range && Number.isFinite(range.from) && Number.isFinite(range.to) && range.to > range.from && n > 0;
  },

  // dir: +1 zoom in, -1 zoom out. null when there is nothing to zoom.
  zoom(range, n, dir) {
    if (!ChartNav.valid(range, n) || (dir !== 1 && dir !== -1)) return null;
    const w = range.to - range.from;
    const maxW = Math.max(ChartNav.MIN_BARS, n + 2 * ChartNav.RIGHT_PAD);
    const nw = Math.min(maxW, Math.max(ChartNav.MIN_BARS, dir === 1 ? w / ChartNav.STEP : w * ChartNav.STEP));
    if (Math.abs(nw - w) < 1e-9) return { from: range.from, to: range.to };
    if (range.to >= n - 1) return { from: range.to - nw, to: range.to };
    const c = (range.from + range.to) / 2;
    return { from: c - nw / 2, to: c + nw / 2 };
  },

  latest(range, n) {
    if (!ChartNav.valid(range, n)) return null;
    const to = n - 1 + ChartNav.RIGHT_PAD;
    return { from: to - (range.to - range.from), to };
  },
};
if (typeof module !== "undefined") module.exports = ChartNav;
