// ez-0.1 entry / exit zones for the execution refinement panel (facts/entry_zones.py; viewer/entry_overlay.py), shared
// by app.js and the Node tests (tests/test_sentinel_entry_zones.py). Display only: it reads the rows the server sends
// and never detects a zone. A row is shown at t only when its market instant and its known_ms are both at or before t
// (R5-X1 Option A); the state comes from the visible events alone (facts/zones01.py state_at). No orders.
const EZ = {
  VERSION: "ez-0.1",
  // ez-0.2 rejection-quality verdicts in words (facts/rejection_quality.py codes), for the chart's rejection tips
  QUALITY_TEXT: {
    NO_DEPARTURE: "price had not left the zone since it formed (the move that created it, or chop inside it)",
    REPEAT: "a later candle of the same return; only the return's first rejection counts",
    SHAPE: "no rejection shape: needs a rejection wick or a reclaim body closing in the trade direction",
  },
  qualityReason(q) {
    if (!q) return "no ez-0.2 verdict for this rejection";
    const [code, ret, depth, shape] = q;
    const pct = depth == null ? null : Math.floor(Math.round(+depth * 1000) / 10);
    if (code === "VALID") return `valid rejection: first return after price left the zone, wick ${pct}% into it, ${shape === "wick" ? "rejection wick" : "reclaim body"}`;
    if (code === "LATER_RETURN") return `return ${ret} to the zone; only the first return counts`;
    if (code === "SHALLOW") return `the wick reached only ${pct}% into the zone (needs 25%)`;
    return EZ.QUALITY_TEXT[code] || code;
  },
  KINDS: ["FVG", "OB"],
  PRECEDENCE: [["z_invalid", "INVALIDATED"], ["z_expired", "EXPIRED"], ["z_gap", "UNKNOWN"],
    ["z_mit_full", "FULLY_MITIGATED"], ["z_mit_partial", "PARTIALLY_MITIGATED"], ["z_touch", "TOUCHED"]],
  ENDED: ["INVALIDATED", "EXPIRED", "UNKNOWN"],

  visible(z, t) {
    const T = t * 1000;
    return z.confirmed_ms <= T && z.known_ms <= T;
  },

  events(z, t) {
    const T = t * 1000;
    return z.events.filter((e) => e[1] <= T && e[2] <= T);
  },

  // [at_ms, known_ms, side, entry, stop, risk] visible at t, oldest first
  entries(z, t) {
    const T = t * 1000;
    return (z.entries || []).filter((x) => x[0] <= T && x[1] <= T);
  },

  state(z, t) {
    const kinds = new Set(EZ.events(z, t).map((e) => e[0]));
    for (const [kind, st] of EZ.PRECEDENCE) if (kinds.has(kind)) return st;
    return "ACTIVE";
  },

  // The structure break whose move created the zone: an OB's own break label; for an FVG, the label of a visible OB
  // that used it as its displacement FVG. null when none is visible at t.
  moveLabel(z, rows, t) {
    if (z.kind === "ob") return (z.attributes || {}).break_label || null;
    const ob = rows.find((o) => o.kind === "ob" && (o.derived_from || []).includes(z.key) && EZ.visible(o, t));
    return ob ? (ob.attributes || {}).break_label || null : null;
  },

  // The panel's items for one timeframe at t, newest first: each visible zone (at its confirmation), its first visible
  // touch, and each visible rejection with its trade levels. `kinds` filters FVG / OB.
  items(payload, tf, t, kinds) {
    if (!payload || payload.status !== "ready") return [];
    const rows = ((payload.zones || {})[tf] || []).filter((z) => EZ.visible(z, t));
    const keep = new Set((kinds || []).map((k) => k.toLowerCase()));
    const out = [];
    for (const z of rows) {
      if (!keep.has(z.kind)) continue;
      const base = { z, state: EZ.state(z, t), move: EZ.moveLabel(z, rows, t) };
      out.push({ ...base, type: "zone", at_ms: z.confirmed_ms });
      const touch = EZ.events(z, t).find((e) => e[0] === "z_touch");
      if (touch) out.push({ ...base, type: "touch", at_ms: touch[1] });
      for (const x of EZ.entries(z, t)) out.push({ ...base, type: "rejected", at_ms: x[0], entry: x });
    }
    const rank = { rejected: 0, touch: 1, zone: 2 };
    return out.sort((a, b) => b.at_ms - a.at_ms || rank[a.type] - rank[b.type]);
  },

  tag(z) {
    return `${z.kind === "fvg" ? "FVG" : "OB"}${z.side === "bull" ? "↑" : "↓"}`;
  },
};
if (typeof module !== "undefined") module.exports = EZ;
