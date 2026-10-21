// Stage A rule chain stagea-0.1 for the page, shared by app.js and the Node tests (tests/test_sentinel_stage_a_chain.py,
// parity with setups/stage_a_chain.py). Display only. For one ez-0.1 rejection (close C) every step is evaluated at C:
// bias (bias-0.1 long / short), zone_side (rejection side = bias), liquidity (lqtaken-0.1 opposite side within the
// window before C), structure (the zone was created by a struct-0.1 break in the trade direction that closed at or after
// a qualifying liquidity event), first_rejection (n = 1). It passes only when every step passes. Needs liquidity.js.
const Chain = {
  VERSION: "stagea-0.1",
  STEPS: ["bias", "zone_side", "liquidity", "structure", "first_rejection"],
  // rule "valid" (stagea-0.2, the page's rule): the last step is valid_rejection, the ez-0.2 verdict (entry[7])
  VERSIONS: { first: "stagea-0.1", valid: "stagea-0.2" },
  STEPS_BY_RULE: { first: ["bias", "zone_side", "liquidity", "structure", "first_rejection"],
    valid: ["bias", "zone_side", "liquidity", "structure", "valid_rejection"] },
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
    return Chain.QUALITY_TEXT[code] || code;
  },
  IST_MS: 19800000,
  ARROW: { long: "↑", short: "↓" },

  hm(t) { return new Date(t + Chain.IST_MS).toISOString().slice(11, 16); },
  tag(z) { return `${z.kind === "fvg" ? "FVG" : "OB"}${z.side === "bull" ? "↑" : "↓"}`; },

  moveOb(z, rows, t) {
    if (z.kind === "ob") return z;
    const obs = rows.filter((o) => o.kind === "ob" && (o.derived_from || []).includes(z.key) && o.confirmed_ms <= t && o.known_ms <= t);
    obs.sort((a, b) => a.confirmed_ms - b.confirmed_ms || (a.key < b.key ? -1 : a.key > b.key ? 1 : 0));
    return obs.length ? obs[0] : null;
  },

  // entry: [at_ms (C), known_ms, side, entry, stop, risk, n]; bias: bias-0.1 result at C; liqCfg: a validated
  // lqtaken-0.1 config; liqCands: Liq.candidates(liqCfg, facts)
  evaluate(z, entry, rows, bias, liqCfg, liqCands, rule = "first") {
    const C = entry[0], side = entry[2], n = entry[6], direction = bias.direction;
    const steps = [];
    const add = (step, ok, reason) => steps.push({ step, pass: !!ok, reason });
    add("bias", direction === "long" || direction === "short", bias.reason);
    add("zone_side", side === direction, `${Chain.tag(z)} rejection is ${side}; bias is ${direction}` + (side === direction ? "" : " — sides differ"));
    const liqSide = Liq.SIDE_FOR[side];
    const s = Liq.sideAt(liqCfg, liqCands, liqSide, C);
    add("liquidity", s.ok, Liq.describe(liqCfg, side, s));
    const ob = Chain.moveOb(z, rows, C);
    if (!ob) {
      add("structure", false, `No BOS / CHoCH / MSS created this ${Chain.tag(z)} (no visible order block built on it)`);
    } else {
      const label = (ob.attributes || {}).break_label || "break";
      const brkDir = ob.side === "bull" ? "long" : "short", brk = ob.confirmed_ms;
      const lo = C - liqCfg.window_min * Liq.MINUTE_MS;
      const before = liqCands.filter((c) => c.side === liqSide && lo <= c.at_ms && c.at_ms <= brk && c.known_ms <= C);
      const what = `${label}${Chain.ARROW[brkDir]} ${ob.tf} closed ${Chain.hm(brk)} IST`;
      const sideTxt = liqSide.replace("_", "-");
      if (brkDir !== side) add("structure", false, `${what} is against the ${side} rejection`);
      else if (!before.length) add("structure", false, `${what} with no qualifying ${sideTxt} liquidity event before it in the window`);
      else {
        const x = before[before.length - 1];
        add("structure", true, `${what} after ${sideTxt} liquidity ${x.event === "sweep" ? "swept" : "taken"} ${Chain.hm(x.at_ms)} IST — created this ${Chain.tag(z)}`);
      }
    }
    if (rule === "valid") {
      const q = entry.length > 7 ? entry[7] : null;
      add("valid_rejection", !!q && q[0] === "VALID", Chain.qualityReason(q));
    } else add("first_rejection", n === 1, n === 1 ? "first rejection of the zone" : `rejection ${n} of the zone; only the first counts`);
    const f = steps.find((x) => !x.pass);
    return { version: Chain.VERSIONS[rule], key: z.key, tf: z.tf, at_ms: C, side, n, pass: !f, failed: f ? f.step : null, steps };
  },
};
if (typeof module !== "undefined") module.exports = Chain;
