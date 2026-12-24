// Trend lines on the chart (TODO PA-8): the Mark Library's lines as sentinel@chart-lines stored them (marks/lines_job.py).
// Pure functions shared by app.js and the Node test (tests/test_sentinel_chart_lines.py); display only, nothing is worked
// out here. At a replay time only what was known then is drawn: a line once its second touch was confirmed, a touch once
// its swing was, a break once its candle had closed.
const TrendLines = {
  VERSION: "tl-0.1",
  TFS: ["5m", "15m", "1h", "4h"],
  BROKEN_DAYS: 5,
  // one colour a line (owner 24 Dec 2026: "if more than one trend line, must be diff color"): design tokens by timeframe,
  // [over the highs, under the lows]
  COLORS: { "15m": ["dn", "up"], "1h": ["chart-orange", "chart-sky"], "5m": ["chart-pink", "chart-teal"], "4h": ["chart-violet", "ink"] },

  load(raw) {
    const r = raw && typeof raw === "object" ? raw : {}, tfs = Array.isArray(r.tfs) ? TrendLines.TFS.filter((t) => r.tfs.includes(t)) : ["15m"];
    return { on: r.on === true, broken: r.broken === true, tfs: tfs.length ? tfs : ["15m"] };
  },

  // the line as it stood at asOf (ms): { side, on, touches: [[ms, price]], path: [[ms, price]] } or null when not to be drawn
  at(line, asOf, broken) {
    if (line.known_ms > asOf) return null;
    const on = line.end_ms === null || line.end_ms > asOf;
    if (!on && (!broken || line.ended !== "broken" || asOf - line.end_ms > TrendLines.BROKEN_DAYS * 86400000)) return null;
    const path = line.path.filter(([ms]) => ms <= asOf), next = line.path[path.length], last = path[path.length - 1];
    if (next) path.push([asOf, last[1] + (next[1] - last[1]) * (asOf - last[0]) / (next[0] - last[0])]);
    return { side: line.side, on, path, touches: line.touches.filter((t) => t[2] <= asOf).map(([ms, p]) => [ms, p]) };
  },

  // the token of each line shown ([{ tf, side, on }]): a line in force always has its timeframe's own; a broken one takes
  // the next that no shown line has, and only when all are taken shares one with another line
  colors(shown) {
    const all = Object.values(TrendLines.COLORS).flat(), own = (x) => TrendLines.COLORS[x.tf][x.side === 1 ? 0 : 1], out = shown.map((x) => (x.on ? own(x) : null));
    let n = 0;
    shown.forEach((x, i) => { if (!out[i]) out[i] = all.find((c) => !out.includes(c)) || all[n++ % all.length]; });
    return out;
  },

  // the drawn line's height at x (its first / last stretch goes on beyond the ends); pts = [[x, y]] left to right
  yAt(pts, x) {
    let i = pts.findIndex(([px]) => px >= x);
    i = i < 1 ? (i === 0 ? 1 : pts.length - 1) : i;
    const [ax, ay] = pts[i - 1], [bx, by] = pts[i];
    return bx === ax ? by : ay + (by - ay) * (x - ax) / (bx - ax);
  },

  label(tf, shape) { return `${tf.toUpperCase()} line · ${shape.touches.length} touches`; },
};
if (typeof module !== "undefined") module.exports = TrendLines;
