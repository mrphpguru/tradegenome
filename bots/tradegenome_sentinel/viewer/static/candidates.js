// P5 candidate overlay: pure functions of the P4 ledger records (served by /api/candidates/day) and the replay time
// `asOf` (epoch seconds, UTC). Shared by app.js and the Node tests (tests/test_sentinel_viewer_candidates.py).
// A record is visible only once its time `t` <= asOf; nothing here reconstructs a state the ledger does not hold.
const Candidates = {
  VERSION: "p5-overlay-0.1",
  STYLE: {
    sweep_reclaim: PAL.live({ tag: "sr", color: "@chart-pink", shape: "square" }),
    breakout_retest: PAL.live({ tag: "bo", color: "@chart-sky", shape: "circle" }),
  },
  TERMINAL: ["INVALIDATED", "EXPIRED", "UNEVALUABLE", "CLOSED", "CANCELLED"],
  KINDS: ["seed", "transition", "stay", "held"],
  PHASE_TAG: { take: "TK", context_confirmed: "CX", htf_confirmed: "HT", ltf_break: "LB", zone_set: "ZS",
    zone_retest: "ZR", break: "BK", run_confirmed: "RC", retest: "RT", hold: "HD" },
  END_TAG: { INVALIDATED: "✕", EXPIRED: "⌛", UNEVALUABLE: "?", CLOSED: "■", CANCELLED: "⊘" },

  // null when the payload is usable, otherwise why it is not (the page shows the reason and draws nothing).
  validate(day) {
    if (!day || typeof day !== "object") return "no candidate data";
    if (day.error) return String(day.error);
    if (!Array.isArray(day.candidates) || !Array.isArray(day.assessments)) return "unsupported candidate payload";
    for (const c of day.candidates) {
      if (!c || !Candidates.STYLE[c.module_id]) return `unsupported module ${c && c.module_id}`;
      if (typeof c.id !== "string" || !Array.isArray(c.history) || !c.history.length) return `candidate ${c.id}: no records`;
      let last = -Infinity;
      for (const h of c.history) {
        if (!Candidates.KINDS.includes(h.kind) || typeof h.t !== "number" || h.t < last) return `candidate ${c.id}: unsupported record`;
        last = h.t;
      }
      if (c.history[0].kind !== "seed") return `candidate ${c.id}: first record is not its detection`;
    }
    return null;
  },

  // The candidate as the ledger recorded it at asOf: its last record with t <= asOf (null before detection).
  at(c, asOf) {
    const seen = c.history.filter((h) => h.t <= asOf);
    if (!seen.length) return null;
    const cur = seen[seen.length - 1];
    let levels = null, levelsAt = null;
    for (const h of seen) if (h.levels) { levels = h.levels; levelsAt = h.t; }
    return { id: c.id, module_id: c.module_id, version: c.version, params_hash: c.params_hash, direction: c.direction,
      anchors: c.anchors, secondary_anchors: c.secondary_anchors, detected: c.detected, state: cur.state,
      phase: cur.phase, reason: cur.reason, engine_reason: !!cur.engine_reason, kind: cur.kind,
      terminal: Candidates.TERMINAL.includes(cur.state), since: cur.t, levels, levelsAt, evidence: cur.evidence || [],
      seen };
  },

  // filter: {sr, bo, ended} booleans.
  visible(list, asOf, filter) {
    const f = filter || { sr: true, bo: true, ended: true };
    return list.map((c) => Candidates.at(c, asOf)).filter((v) => v && f[Candidates.STYLE[v.module_id].tag] !== false
      && (f.ended !== false || !v.terminal));
  },

  // One marker per detection and per transition already recorded at asOf; stays are not drawn.
  markers(list, asOf, filter) {
    const out = [];
    for (const v of Candidates.visible(list, asOf, filter)) {
      const st = Candidates.STYLE[v.module_id];
      for (const h of v.seen) {
        if (h.kind !== "seed" && h.kind !== "transition") continue;
        const end = Candidates.TERMINAL.includes(h.state);
        out.push({ t: h.t, id: v.id, module_id: v.module_id, color: st.color, shape: st.shape,
          position: v.direction === "short" ? "aboveBar" : "belowBar",
          text: `${st.tag} ${end ? Candidates.END_TAG[h.state] : Candidates.PHASE_TAG[h.phase] || h.phase}${h.state === "ACTIONABLE" ? "★" : ""}` });
      }
    }
    return out;
  },

  // The engine's assessment at asOf: the latest with t <= asOf.
  assessmentAt(list, asOf) {
    let a = null;
    for (const x of list) if (x.t <= asOf && (!a || x.t >= a.t)) a = x;
    return a;
  },

  // Detection and transition instants (navigation only: moving the clock is the reviewer's own choice).
  eventTimes(list, filter) {
    const f = filter || { sr: true, bo: true };
    const ts = new Set();
    for (const c of list) {
      if (f[Candidates.STYLE[c.module_id].tag] === false) continue;
      for (const h of c.history) if (h.kind === "seed" || h.kind === "transition") ts.add(h.t);
    }
    return [...ts].sort((a, b) => a - b);
  },
  next(times, asOf) { return times.find((t) => t > asOf) ?? null; },
  prev(times, asOf) { let p = null; for (const t of times) if (t < asOf) p = t; return p; },

  // Fact markers are passed through untouched; candidate markers are added. Sorted by time, stable.
  merge(factMarks, candMarks) {
    return [...factMarks, ...candMarks].map((m, i) => [m, i]).sort((a, b) => a[0].time - b[0].time || a[1] - b[1]).map(([m]) => m);
  },
};
if (typeof module !== "undefined") module.exports = Candidates;
