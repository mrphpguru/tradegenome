// Levels on the chart (TODO LV-6): the previous week's high / low, the opens and round numbers, as sentinel@chart-lines stored
// them (marks/chart_levels.py). Pure functions shared by app.js and the Node test (tests/test_sentinel_chart_levels.py);
// display only, nothing is worked out here. At a replay time only that trading day's levels are drawn, once they were known.
const ChartLevels = {
  VERSION: "lv-0.1",
  // one colour a level (owner 24 Dec 2026: several lines on a chart each have their own); solid = a high / low, dashed = an open
  KINDS: {
    week: { menu: "Previous week high / low", token: "chart-pink", low: "chart-orange", style: 0 },
    open_day: { menu: "Today's open", name: "Day open", token: "chart-sky", style: 2 },
    open_week: { menu: "This week's open", name: "Week open", token: "chart-teal", style: 2 },
    open_month: { menu: "This month's open", name: "Month open", token: "chart-violet", style: 2 },
  },
  MAX_ROUND: 24,  // zoomed out further than this many round numbers: none, they would only stripe the chart

  load(raw) {
    const r = raw && typeof raw === "object" ? raw : {}, out = { round: r.round === true, step: Number(r.step) > 0 ? Number(r.step) : null };
    for (const k of Object.keys(ChartLevels.KINDS)) out[k] = r[k] === true;
    return out;
  },

  any(c) { return !!c && (c.round || Object.keys(ChartLevels.KINDS).some((k) => c[k])); },

  // the step in use: the picked one when this market has it, else its second largest (as the strategy builder offers first)
  step(c, rounds) { return rounds.includes(c.step) ? c.step : rounds[Math.max(0, rounds.length - 2)] || null; },

  // [{ price, name, token, style }] in force at asOf (ms) for the ticked kinds; a weekend keeps the last trading day's
  at(days, asOf, c) {
    let d = null;
    for (const x of days) if (x.from_ms <= asOf) d = x;
    if (!d) return [];
    const out = [];
    for (const [k, K] of Object.entries(ChartLevels.KINDS)) {
      const v = c[k] ? d[k] : null;
      if (!v) continue;
      if (k === "week") out.push({ price: v[0], name: "Prev week high", token: K.token, style: K.style }, { price: v[1], name: "Prev week low", token: K.low, style: K.style });
      else if (v[1] <= asOf) out.push({ price: v[0], name: K.name, token: K.token, style: K.style });
    }
    return out;
  },

  // every multiple of step between lo and hi, or none when there are too many
  rounds(step, lo, hi) {
    if (!(step > 0) || !(hi > lo) || (hi - lo) / step > ChartLevels.MAX_ROUND) return [];
    const out = [];
    for (let n = Math.ceil(lo / step - 1e-9); n * step <= hi + step * 1e-9; n++) out.push(+(n * step).toFixed(6));
    return out;
  },
};
if (typeof module !== "undefined") module.exports = ChartLevels;
