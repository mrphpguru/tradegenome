// Multi-timeframe context for the Sentinel viewer's regime panel (mtf-0.1), shared by app.js (Live and Replay) and the
// Node tests (tests/test_sentinel_viewer_mtf.py). Display only: it reads the regime rows and closed candles the server
// already sends, never recomputes or infers a regime, and nothing here is an observer input, a fact or a signal.
// Every function takes the replay instant `asOf` (epoch seconds, UTC); a regime row counts only once its bar has
// closed (`at` <= asOf), so nothing after asOf is ever read.
const MTF = {
  VERSION: "mtf-0.1",
  GROUPS: [
    { id: "context", name: "Higher-timeframe context", tfs: ["1D", "4H", "1H"] },
    { id: "intraday", name: "Intraday", tfs: ["30M", "15M"] },
    { id: "entry", name: "Entry refinement", tfs: ["5M", "3M", "1M"] },
  ],
  TF_SEC: { "1D": 86400, "4H": 14400, "1H": 3600, "30M": 1800, "15M": 900, "5M": 300, "3M": 180, "1M": 60 },
  // Timeframes with regime rows. Default = regime-0.2's REGIME_TFS (an older server); a server that serves regime-0.3
  // replaces it through setCoverage (5M / 15M / 30M / 1H / 4H). Others are shown as not implemented.
  COVERED: ["4H", "1H", "15M"],
  REQUIRED: ["4H", "1H", "15M"],
  // Live feed states (live/feed.py) under which the latest labels may lag the market.
  STALE_FEED: ["STALE", "DISCONNECTED"],
  FLIP_LOOKBACK: 4 * 3600,

  _ts: (iso) => Math.floor(Date.parse(iso) / 1000),

  direction(label) {
    return { trending_up: "up", trending_down: "down", transition_up: "turning_up", transition_down: "turning_down",
      ranging: "neutral" }[label] || "na";
  },

  // Rows of one timeframe known at asOf, oldest first.
  known(regime, tf, asOf) {
    return ((regime || {})[tf] || []).filter((r) => MTF._ts(r.at) <= asOf);
  },

  // Coverage served by the viewer (regime-0.3: 4H / 1H / 30M / 15M / 5M). REQUIRED (the primary alignment) never changes.
  setCoverage(tfs) {
    MTF.COVERED = (tfs || []).filter((tf) => tf in MTF.TF_SEC);
  },

  // The five viewer data states (24_EXECUTION_REFINEMENT_DESIGN.md §D) for a row:
  //   chart_unavailable  no chart bars for the timeframe · not_implemented  bars, but no regime for it ·
  //   pending  regime computation not served yet · invalid_source  no closed bar / stale / unknown label ·
  //   validated  a regime label from a closed, valid bar.
  dataState(r, day) {
    if (r.status === "pending") return "pending";
    if (r.status === "unavailable") return ((day.bars || {})[r.tf] || []).length ? "not_implemented" : "chart_unavailable";
    if (r.status === "closed" && r.dir !== "na") return "validated";
    return "invalid_source";
  },

  // One panel row. status: unavailable (not a regime timeframe) | pending (covered, rows not served yet) | missing (no
  // closed regime bar at asOf) | stale (a newer bar of this timeframe has closed without a label, or the Live feed is
  // degraded) | closed.
  row(tf, day, asOf, opts = {}) {
    const sec = MTF.TF_SEC[tf];
    const group = MTF.GROUPS.find((g) => g.tfs.includes(tf)).id;
    const base = { tf, sec, group, covered: MTF.COVERED.includes(tf) };
    if (!base.covered) return { ...base, status: "unavailable", dir: "na" };
    if ((opts.pendingTfs || []).includes(tf)) return { ...base, status: "pending", dir: "na" };
    const rows = MTF.known(day.regime, tf, asOf);
    if (!rows.length) return { ...base, status: "missing", dir: "na" };
    const r = rows[rows.length - 1], at = MTF._ts(r.at);
    let n = rows.length - 1;
    while (n > 0 && rows[n - 1].label === r.label) n--;
    const closedBars = ((day.bars || {})[tf] || []).filter((b) => b.ct <= asOf);
    const newestBar = closedBars.length ? closedBars[closedBars.length - 1].ct : null;
    const feedStale = opts.mode === "live" && MTF.STALE_FEED.includes(opts.feedState);
    const stale = feedStale || (newestBar !== null && newestBar > at);
    const reliableClock = !stale && (opts.mode !== "live" || opts.feedState === "LIVE");
    return { ...base, status: stale ? "stale" : "closed", staleReason: feedStale ? "feed" : stale ? "unlabelled_bar" : null,
      label: r.label, dir: MTF.direction(r.label), volatility: r.volatility, atr: r.atr, at, opened: MTF._ts(r.opened_at),
      runBars: rows.length - n, runSince: MTF._ts(rows[n].opened_at), runTruncated: n === 0,
      prev: n > 0 ? rows[n - 1].label : null, flipped: n > 0 && n === rows.length - 1,
      nextClose: reliableClock ? (Math.floor(asOf / sec) + 1) * sec : null };
  },

  rows(day, asOf, opts = {}) {
    return MTF.GROUPS.flatMap((g) => g.tfs.map((tf) => MTF.row(tf, day, asOf, opts)));
  },

  // Deterministic alignment from the REQUIRED timeframes only. Missing, stale or unknown data is never inferred and
  // ranging is neutral, never bearish.
  alignment(rows) {
    const by = Object.fromEntries(rows.map((r) => [r.tf, r]));
    const req = MTF.REQUIRED.map((tf) => by[tf]);
    const notCovered = rows.filter((r) => !r.covered).map((r) => r.tf);
    const out = { used: MTF.REQUIRED.slice(), notCovered };
    const gaps = req.filter((r) => !r || r.status !== "closed" || r.dir === "na");
    if (gaps.length) {
      return { ...out, state: "insufficient", title: "Insufficient data",
        detail: gaps.map((r) => `${r.tf} ${r.status === "closed" ? "label unknown" : r.status === "missing" ? "no closed bar" : r.status}`).join(" · ") };
    }
    const [h4, h1, m15] = req;
    const desc = (r) => `${r.tf} ${r.label.replace("_", " ")}`;
    const all = req.map(desc).join(" · ");
    if (h4.dir === "neutral") return { ...out, state: "context_ranging", title: "Context ranging", detail: all };
    if (req.every((r) => r.dir === "up")) return { ...out, state: "aligned_bullish", title: "Aligned bullish", detail: all };
    if (req.every((r) => r.dir === "down")) return { ...out, state: "aligned_bearish", title: "Aligned bearish", detail: all };
    const pausing = m15.dir === "neutral" || m15.dir.startsWith("turning");
    if (h4.dir === "up" && h1.dir === "up" && pausing) {
      return { ...out, state: "context_up_intraday_pausing", title: "Context up · 15M pausing", detail: all };
    }
    if (h4.dir === "down" && h1.dir === "down" && pausing) {
      return { ...out, state: "context_down_intraday_pausing", title: "Context down · 15M pausing", detail: all };
    }
    return { ...out, state: "mixed", title: "Mixed", detail: all };
  },

  // The alignment known at another instant (an event's own close): the same rows and rules at `asOf`. The Live feed
  // state is not passed — it describes the present, not that instant.
  alignmentAt(day, asOf, opts = {}) {
    return MTF.alignment(MTF.rows(day, asOf, { pendingTfs: opts.pendingTfs }));
  },

  // What each regime-0.2 / regime-0.3 label means (facts/regime.py; RANGE_BARS 20, TWO_WAY_ATR 1.5). Descriptive of
  // closed bars only.
  LABEL_HELP: {
    trending_up: "Structure state BULLISH on this timeframe: the latest structure break was upward and it was not a CHoCH out of a bearish state. Neither ranging rule applied on this closed bar. A classification of closed bars, not a forecast of the next candle.",
    trending_down: "Structure state BEARISH on this timeframe: the latest structure break was downward and it was not a CHoCH out of a bullish state. Neither ranging rule applied on this closed bar. A classification of closed bars, not a forecast of the next candle.",
    transition_up: "Structure state TRANSITION_UP: the latest structure break on this timeframe was an upward CHoCH out of a bearish state, and no close has broken below the run's latest confirmed swing low since. Neither ranging rule applied on this closed bar. A structural classification, not a forecast of the next candle: price can fall without changing it until a close breaks below that swing low.",
    transition_down: "Structure state TRANSITION_DOWN: the latest structure break on this timeframe was a downward CHoCH out of a bullish state, and no close has broken above the run's latest confirmed swing high since. Neither ranging rule applied on this closed bar. A structural classification, not a forecast of the next candle: price can rise without changing it until a close breaks above that swing high.",
    ranging: "Ranging: no structure break in the last 20 bars with the close inside the run's latest confirmed swing high and low, or at least one up and one down break in the last 20 bars with a net move of at most 1.5 × ATR. A classification of closed bars, not a forecast of the next candle.",
    unknown: "The structure state on this timeframe is not known yet (too few breaks since the history start or a reset).",
  },

  // Label changes of the given timeframes at or before asOf and after asOf - lookback, newest first.
  flips(regime, asOf, tfs = MTF.COVERED, lookback = MTF.FLIP_LOOKBACK) {
    const out = [];
    for (const tf of tfs) {
      const rows = MTF.known(regime, tf, asOf);
      for (let i = 1; i < rows.length; i++) {
        const at = MTF._ts(rows[i].at);
        if (rows[i].label !== rows[i - 1].label && at > asOf - lookback) out.push({ tf, at, from: rows[i - 1].label, to: rows[i].label });
      }
    }
    return out.sort((a, b) => b.at - a.at || MTF.TF_SEC[b.tf] - MTF.TF_SEC[a.tf]);
  },

  // The chart tab for a panel row: an existing tab of the same length, else a new display-only derived tab.
  chartTarget(tf, tfs) {
    const sec = MTF.TF_SEC[tf];
    const hit = tfs.find(([, s]) => s === sec);
    return hit ? { label: hit[0], sec, add: false } : { label: tf, sec, add: true };
  },

  // Visible range after a timeframe switch: same width, never fewer than `minBars` bars of the new timeframe. If the
  // previous view reached its latest drawn bar (`edge.prevLast`, chart time), the new view ends at the new latest bar
  // (`edge.newLast`) so it stays at the replay instant; otherwise it keeps the previous centre. Chart ranges are bar
  // open times, so a coarse view's centre can lie days before the replay instant — hence the edge anchor. null keeps
  // the chart's own fit (no previous range).
  keepRange(range, sec, minBars = 20, edge = null) {
    if (!range || !(range.to > range.from)) return null;
    const width = Math.max(range.to - range.from, minBars * sec);
    if (edge && edge.prevLast != null && edge.newLast != null && range.to >= edge.prevLast) {
      return { from: Math.round(edge.newLast - width), to: Math.round(edge.newLast) };
    }
    const mid = (range.from + range.to) / 2;
    return { from: Math.round(mid - width / 2), to: Math.round(mid + width / 2) };
  },

  // Chart and table name of a fact, always prefixed with the fact's own (source) timeframe.
  factTag(f) {
    if (f.kind === "fvg" || f.kind === "ob") return `${f.tf} ${f.kind.toUpperCase()} ${f.side === "bull" ? "▲" : "▼"}`;
    if (f.kind === "liq.pdh") return `${f.tf} PDH`;
    if (f.kind === "liq.pdl") return `${f.tf} PDL`;
    return `${f.tf} ${f.kind === "liq.pool" ? "EQ" : "level"}`;
  },
};
if (typeof module !== "undefined") module.exports = MTF;
