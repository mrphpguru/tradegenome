// Entry / exit timeframe selector and structure-event evidence for the Sentinel viewer (execsel-0.1), shared by app.js
// (Live and Replay) and the Node tests (tests/test_sentinel_viewer_execsel.py). 24_EXECUTION_REFINEMENT_DESIGN.md §E.
// Display only: a selection chooses which timeframes' confirmed struct-0.1 events are LISTED as entry / exit evidence.
// It never changes regime, structure, events or replay results, chooses nothing from market data, and places no
// orders. The allowed values and the style defaults come from the server (execution_selector.py, /api/meta).
// Every read is causal: an event counts only once its bar has closed (at_ms <= asOf).
const ExecSel = {
  VERSION: "execsel-0.1",
  KEY: "sentinel.execSelector",
  BREAKS: ["BOS", "CHoCH", "MSS"],
  CONTEXT_EVENTS: ["attempt", "close_at_level", "break_failed"],
  ZONE_KINDS: ["FVG", "OB"],  // ez-0.1 entry / exit zones (entryzones.js); an empty list shows none
  // Structure-event versions (39_STRUCT_0_2_CHOCH_SPEC.md). struct-0.1 is the accepted default; struct-0.2 is proposed
  // and served beside it (`events_v2`) for review only. Regime / state rows always come from struct-0.1's state machine.
  V1: "struct-0.1",
  V2: "struct-0.2",
  INTERNAL: "internal",
  cfg: null,

  init(meta) {
    ExecSel.cfg = meta;
  },

  defaults(style) {
    const c = ExecSel.cfg, s = c.styles.includes(style) ? style : c.default_style, d = c.defaults[s];
    return { style: s, entry: d.entry, exit: d.exit, confirmations: c.default_confirmations.slice(), context: true,
      zones: ExecSel.ZONE_KINDS.slice(), struct: c.default_struct || ExecSel.V1 };
  },

  // A stored or edited selection, made valid against the served config (invalid fields fall back to the style default).
  validate(sel) {
    const c = ExecSel.cfg, base = ExecSel.defaults(sel && sel.style);
    const out = { ...base };
    if (sel && c.entry_tfs.includes(sel.entry)) out.entry = sel.entry;
    if (sel && c.exit_tfs.includes(sel.exit)) out.exit = sel.exit;
    const conf = ((sel && sel.confirmations) || []).filter((x) => c.confirmations.includes(x));
    if (conf.length) out.confirmations = conf;
    if (sel && typeof sel.context === "boolean") out.context = sel.context;
    if (sel && Array.isArray(sel.zones)) out.zones = sel.zones.filter((x) => ExecSel.ZONE_KINDS.includes(x));
    if (sel && (c.struct_versions || [ExecSel.V1]).includes(sel.struct)) out.struct = sel.struct;
    return out;
  },

  warnings(sel) {
    const m = { "1M": 1, "3M": 3, "5M": 5, "15M": 15 };
    return m[sel.exit] < m[sel.entry] ? ["exit timeframe finer than entry timeframe"] : [];
  },

  load(storage) {
    try { return ExecSel.validate(JSON.parse(storage.getItem(ExecSel.KEY) || "null")); }
    catch { return ExecSel.defaults(); }
  },

  save(storage, sel) {
    try { storage.setItem(ExecSel.KEY, JSON.stringify(sel)); } catch { /* per-viewer convenience only */ }
  },

  // Events of `tf` confirmed at or before asOf (epoch seconds), newest first, filtered by the selection. struct-0.2
  // also lists every internal break (minor ones included: evidence list only, owner decision O-3).
  events(mtf, tf, asOf, sel) {
    if (!mtf || mtf.status !== "ready") return [];
    const v2 = ExecSel.isV2(sel);
    const keep = new Set([...sel.confirmations, ...(sel.context ? ExecSel.CONTEXT_EVENTS : []), ...(v2 ? [ExecSel.INTERNAL] : [])]);
    return ExecSel.rows(mtf, tf, sel).filter((e) => e.at_ms <= asOf * 1000 && keep.has(e.label)).reverse();
  },

  isV2(sel) {
    return !!sel && sel.struct === ExecSel.V2;
  },

  // The served rows of the selected version; struct-0.2 rows are absent (empty) when the server predates them.
  rows(mtf, tf, sel) {
    return ((ExecSel.isV2(sel) ? mtf.events_v2 : mtf.events) || {})[tf] || [];
  },

  // The verification part of a timeframe's structure rows in the selected version: struct:<tf> or struct2:<tf>.
  structPart(tf, sel) {
    return (ExecSel.isV2(sel) ? "struct2:" : "struct:") + tf;
  },

  // "struct-0.1" or "struct-0.2 (proposed, not accepted)": the version label every structure display carries.
  versionLabel(sel) {
    return ExecSel.isV2(sel) ? `${ExecSel.V2} (proposed, not accepted)` : ExecSel.V1;
  },

  // Context direction of the primary 4H + 1H + 15M summary (mtf.js alignment state); null when it has none.
  contextDirection(state) {
    return { aligned_bullish: "up", context_up_intraday_pausing: "up", aligned_bearish: "down",
      context_down_intraday_pausing: "down" }[state] || null;
  },

  // A break's relation to the primary context: agrees | opposes (directional context) | ranging (4H ranging: neutral) |
  // mixed (the timeframes conflict) | unavailable (insufficient data). Other events: null (not directional). The caller
  // passes the context state known at the event's own close (MTF.alignmentAt), not at the viewing instant.
  relation(e, alignmentState) {
    if (!ExecSel.BREAKS.includes(e.label)) return null;
    const ctx = ExecSel.contextDirection(alignmentState);
    if (ctx !== null) return ctx === e.direction ? "agrees" : "opposes";
    return { context_ranging: "ranging", mixed: "mixed" }[alignmentState] || "unavailable";
  },

  RELATION_TEXT: { agrees: "with context", opposes: "against context", ranging: "context ranging",
    mixed: "context mixed", unavailable: "context unavailable" },

  // Verification of a served row (24_… §O). Output of a full recomputation is the reference itself. A resumable row is
  // verified only if it is confirmed at or before the data time its part was last found equal to a fresh full
  // recomputation (`verified_asof_ms`); anything newer is resumable output not yet checked.
  // A struct-0.2 row (row.version) is checked against its own part, struct2:<tf>, in `parts_v2`.
  verified(mtf, part, row) {
    // regime-0.4 extras (1M / 3M / 1D, doc 72) carry their own check (verification_x); 1D is a full recomputation
    const x = !!(mtf && mtf.regime_x_tfs && part.startsWith("regime:") && mtf.regime_x_tfs.includes(part.slice(7)));
    const v = mtf && (x ? mtf.verification_x : mtf.verification);
    if (!v || v.mode !== "resumable") return true;
    if (x && !((v.parts || {})[part])) return true;
    const name = row && row.version === ExecSel.V2 ? part.replace(/^struct:/, "struct2:") : part;
    const p = (v.parts || {})[name] || (v.parts_v2 || {})[name];
    return !!(p && p.verified_asof_ms !== null && row.at_ms <= p.verified_asof_ms);
  },

  // A regime row (or label change) at `atSec` of `tf`. Timeframes in `fullTfs` come from the full regime-0.2 build and
  // are the reference; the others are regime-0.3 rows, checked like any resumable part ("regime:<tf>").
  regimeVerified(mtf, tf, atSec, fullTfs) {
    return (fullTfs || []).includes(tf) || ExecSel.verified(mtf, "regime:" + tf, { at_ms: atSec * 1000 });
  },

  // One line for a part: "full recomputation" or "resumable · checked this rebuild / N rebuilds ago, to <time>".
  partStatus(mtf, part) {
    const v = mtf && mtf.verification;
    if (!v || v.mode !== "resumable") return { full: true, text: "full recomputation" };
    const p = (v.parts || {})[part] || (v.parts_v2 || {})[part];
    if (!p || p.verified_asof_ms === null) return { full: false, text: "resumable · not yet checked", asof: null };
    return { full: false, asof: p.verified_asof_ms, current: p.state === "verified_now",
      text: p.state === "verified_now" ? "resumable · checked this rebuild" : `resumable · checked ${p.rebuilds_ago} rebuild${p.rebuilds_ago === 1 ? "" : "s"} ago` };
  },

  // Chart marker text: CH for CHoCH, ✕ for a failed break, i for an ATR-qualified internal break (struct-0.2), else the
  // label; "?" appended when unverified. An internal break that is not significant has no marker (null).
  markerText(e, ok) {
    if (e.label === ExecSel.INTERNAL) return e.significance === "significant" ? "i" + (ok ? "" : "?") : null;
    return (e.label === "break_failed" ? "✕" : e.label === "CHoCH" ? "CH" : e.label) + (ok ? "" : "?");
  },

  // Chart marker look for an internal break: a small slate-blue square, never an arrow and never a break colour.
  INTERNAL_MARK: PAL.live({ shape: "square", color: "@chart-violet" }),

  // Legend for every marker text above, from the struct-0.1 definitions (state/structure_events.py, 01_… §1.3).
  MARKER_LEGEND: [
    ["BOS", "break of structure: a close beyond a confirmed swing of the run that is not a CHoCH or MSS (continuation, failed CHoCH or initial break) · ↑ green below the bar, ↓ red above"],
    ["CH", "CHoCH, change of character: the first close beyond a confirmed swing against a trending state; the state becomes transition (amber)"],
    ["MSS", "market structure shift: a break in the CHoCH's direction while the state is still transition, which confirms the transition into a trend (magenta)"],
    ["✕", "failed break: the first close back across a broken level within the next 3 completed bars of the same run; the structure state is unchanged (grey circle, above the bar for a failed up break, below for a failed down break)"],
    ["?", "suffix on a grey marker: Live resumable output newer than the last check of that timeframe's events (unverified)"],
  ],

  // Extra legend lines when struct-0.2 markers are shown (39_STRUCT_0_2_CHOCH_SPEC.md §2.5, §2.9, §2.10).
  MARKER_LEGEND_V2: [
    ["i", "struct-0.2 internal break: a close beyond a minor swing inside a transition range whose leg is at least m × ATR " +
      "(same timeframe, ATR as of the break bar's open); it does not change the structure state (slate-blue square). " +
      "Smaller internal breaks are listed in the evidence panel only"],
  ],

  // The latest confirmed break of `tf` at asOf (any of BOS / CHoCH / MSS), for the 1M / 3M rows of the context panel,
  // in the selected structure version (struct-0.1 when no selection is given). Internal breaks are never counted.
  latestBreak(mtf, tf, asOf, sel) {
    if (!mtf || mtf.status !== "ready") return null;
    const rows = ExecSel.rows(mtf, tf, sel).filter((e) => e.at_ms <= asOf * 1000 && ExecSel.BREAKS.includes(e.label));
    return rows.length ? rows[rows.length - 1] : null;
  },
};
if (typeof module !== "undefined") module.exports = ExecSel;
