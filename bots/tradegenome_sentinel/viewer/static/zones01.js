// zone-0.1 overlay for the Sentinel viewer (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md; viewer/zones01_overlay.py), shared by
// app.js and the Node tests (tests/test_sentinel_viewer_zones01.py). Display only: it reads the rows the server sends
// and never detects a zone. A row (zone or event) is shown at time t only when its market instant and its `known_at`
// are both at or before t (R5-X1 Option A); the state is projected from the visible events alone, exactly as
// facts/zones01.py `state_at`. Times are epoch seconds (the page clock) or the payload's milliseconds where named _ms.
// This layer is never mixed with the lq-0.5 POI facts (fvg / ob): it is drawn and listed under its own name.
const Z01 = {
  VERSION: "zone-0.1",
  TFS: ["5M", "15M", "30M", "1H"],
  TF_SEC: { "5M": 300, "15M": 900, "30M": 1800, "1H": 3600 },
  // §6.3 precedence (zones01.state_at): the first kind present among the visible events decides.
  PRECEDENCE: [["z_invalid", "INVALIDATED"], ["z_expired", "EXPIRED"], ["z_gap", "UNKNOWN"],
    ["z_mit_full", "FULLY_MITIGATED"], ["z_mit_partial", "PARTIALLY_MITIGATED"], ["z_touch", "TOUCHED"]],
  TERMINAL: ["z_invalid", "z_expired", "z_gap"],
  ENDED: ["INVALIDATED", "EXPIRED", "UNKNOWN"],
  NO_OVERLAP: ["pending", "INVALIDATED", "EXPIRED", "UNKNOWN"],  // zones01.overlaps: §9 needs both zones live
  EVENT_TEXT: { z_touch: "touch", z_mit_partial: "50% mitigated", z_mit_full: "fully mitigated", z_invalid: "invalidated",
    z_expired: "expired", z_gap: "unknown (missing minute)" },
  EVENT_MARK: { z_touch: "t", z_mit_partial: "½", z_mit_full: "F", z_invalid: "I", z_expired: "X", z_gap: "?" },
  MINUTE_MS: 60000,

  // R5-X1 Option A: a row exists for a reader at t only when at <= t and known_at <= t.
  visible(z, t) {
    const T = t * 1000;
    return z.confirmed_ms <= T && z.known_ms <= T;
  },

  events(z, t) {
    const T = t * 1000;
    return z.events.filter((e) => e[1] <= T && e[2] <= T);
  },

  // zsu-0.1 assessments (setups/zone_setup.py) visible at t, oldest first: one per rejection whose inputs covered it.
  setups(z, t) {
    const T = t * 1000;
    return (z.setups || []).filter((a) => a.at_ms <= T && a.known_ms <= T);
  },

  // The zone's setup status at t, from what is visible at t only:
  //   ended (INVALIDATED / EXPIRED / UNKNOWN) · ACTIONABLE / BLOCKED (the latest assessment) · REJECTED (a rejection
  //   whose assessment is still waiting for its inputs) · IN_ZONE (touched, no rejection yet) · WATCHING.
  setupStatus(r, t) {
    if (r.ended) return { status: r.state, latest: null };
    const a = Z01.setups(r.z, t);
    if (a.length) return { status: a[a.length - 1].status, latest: a[a.length - 1] };
    if (r.rej.length) return { status: "REJECTED", latest: null };
    if (r.state !== "ACTIVE") return { status: "IN_ZONE", latest: null };
    return { status: "WATCHING", latest: null };
  },

  // rej-0.1 confirmations (facts/zones01_reject.py) visible at t: [at_ms, known_ms, open, high, low, close].
  rejections(z, t) {
    const T = t * 1000;
    return (z.rejections || []).filter((r) => r[0] <= T && r[1] <= T);
  },

  stateAt(z, evs, t) {
    if (t * 1000 < z.confirmed_ms) return "pending";
    const kinds = new Set(evs.filter((e) => e[1] <= t * 1000).map((e) => e[0]));
    for (const [kind, state] of Z01.PRECEDENCE) if (kinds.has(kind)) return state;
    return "ACTIVE";
  },

  // A minute is absent at T when it never arrived, arrived after T, or arrived after its deadline (never applied).
  absent(h, T) {
    return h[1] === null || h[1] > T || h[1] > h[2];
  },

  // §8.3.1: the lifecycle is paused at T when the first minute it would read next (opening at or after the zone's
  // confirmation, closed by T) is absent and its deadline has not passed. `holes` are [minute_ms, available_ms|null,
  // deadline_ms], oldest first.
  paused(z, holes, evs, t) {
    const T = t * 1000, term = evs.find((e) => Z01.TERMINAL.includes(e[0]));
    for (const h of holes || []) {
      if (h[0] < z.confirmed_ms) continue;
      if (h[0] + Z01.MINUTE_MS > T) break;
      if (term && term[1] < h[0] + Z01.MINUTE_MS) break;
      if (!Z01.absent(h, T)) continue;
      return T < h[2] ? { minute_ms: h[0], deadline_ms: h[2] } : null;
    }
    return null;
  },

  // The first minute closed by t that is still unresolved (absent, deadline not reached): rows depending on it are
  // withheld (A-3).
  unresolved(holes, t) {
    const T = t * 1000;
    for (const h of holes || []) {
      if (h[0] + Z01.MINUTE_MS > T) break;
      if (Z01.absent(h, T) && T < h[2]) return { minute_ms: h[0], deadline_ms: h[2] };
    }
    return null;
  },

  // Every zone of the chosen timeframes visible at t, with its visible events, state and paused flag.
  // opts: { tfs: [...], ended: bool (include INVALIDATED / EXPIRED / UNKNOWN), rejected: bool (only zones with a
  // visible rej-0.1 rejection), actionable: bool (only zones whose latest zsu-0.1 assessment is ACTIONABLE) }.
  at(payload, t, opts = {}) {
    if (!payload || payload.status !== "ready") return [];
    const tfs = opts.tfs || Z01.TFS, out = [];
    for (const tf of tfs) {
      for (const z of (payload.zones || {})[tf] || []) {
        if (!Z01.visible(z, t)) continue;
        const evs = Z01.events(z, t), state = Z01.stateAt(z, evs, t);
        const ended = Z01.ENDED.includes(state);
        if (ended && !opts.ended) continue;
        const term = evs.find((e) => Z01.TERMINAL.includes(e[0]));
        const rej = Z01.rejections(z, t);
        if (opts.rejected && !rej.length) continue;
        const r = { z, evs, rej, state, ended, endMs: term ? term[1] : null, paused: Z01.paused(z, payload.holes, evs, t) };
        r.setup = Z01.setupStatus(r, t);
        if (opts.actionable && r.setup.status !== "ACTIONABLE") continue;
        out.push(r);
      }
    }
    return out;
  },

  // §9 (zones01.overlaps), computed as of t over the visible events, never stored: both zones live at t and their
  // price intervals intersecting with a positive height. Shares are the intersection's share of each zone's height.
  overlap(a, b, t) {
    for (const z of [a, b]) if (!Z01.visible(z, t) || Z01.NO_OVERLAP.includes(Z01.stateAt(z, Z01.events(z, t), t))) return null;
    const lo = Math.max(+a.bottom, +b.bottom), hi = Math.min(+a.top, +b.top);
    if (!(lo < hi)) return null;
    return { bottom: lo, top: hi, share_a: (hi - lo) / (+a.top - +a.bottom), share_b: (hi - lo) / (+b.top - +b.bottom) };
  },

  overlapsOf(z, rows, t) {
    return rows.filter((r) => r.z.key !== z.key).map((r) => ({ r, o: Z01.overlap(z, r.z, t) })).filter((x) => x.o);
  },

  // The lq-0.5 POI fact with the same anchor (kind, timeframe, side and formed time), if the loaded facts hold one:
  // the two layers are different definitions, so a twin is named, never merged.
  twin(z, facts) {
    const f = (facts || []).find((x) => x.kind === z.kind && x.tf === z.tf && x.side === z.side &&
      Date.parse(x.formed_at) === z.formed_ms);
    if (!f) return null;
    const a = f.attributes || {};
    return { id: f.id, sameBounds: +a.top === +z.top && +a.bottom === +z.bottom, top: a.top, bottom: a.bottom };
  },

  tag(z) {
    return `${z.tf} ${z.kind.toUpperCase()} ${z.side === "bull" ? "▲" : "▼"}`;
  },

  // Signed distance from a reference price to the zone's nearest edge (0 inside), for sorting by proximity only.
  distance(z, px) {
    if (px === null || px === undefined) return null;
    const p = +px;
    return p > +z.top ? +z.top - p : p < +z.bottom ? +z.bottom - p : 0;
  },
};
if (typeof module !== "undefined") module.exports = Z01;
