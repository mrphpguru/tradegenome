// Stage A liquidity-taken lqtaken-0.1 for the page, shared by app.js and the Node tests
// (tests/test_sentinel_stage_a_liquidity.py, parity with setups/stage_a_liquidity.py). Display only: it reads the lq-0.5
// facts the page already has and detects nothing. Long is supported when sell-side liquidity (below) of the selected
// timeframes was taken / swept within the window; short when buy-side (above) was. Counted: liq.level and liq.pool of
// the selected timeframes (PDH / PDL are 1D and never count); events `taken` and `sweep` (SWEEP_OR_TAKEN) or `sweep`
// only (SWEEP_ONLY). A fact counts once confirmed; an event when t - window <= at <= t. Nothing after t is read.
const Liq = {
  VERSION: "lqtaken-0.1",
  FACTS_VERSION: "lq-0.5",
  TFS: ["1H", "4H"],
  EVENT_MODES: { SWEEP_OR_TAKEN: ["taken", "sweep"], SWEEP_ONLY: ["sweep"] },
  WINDOWS_MIN: [60, 120, 240, 480, 1440],
  KINDS: ["liq.level", "liq.pool"],
  SIDE_FOR: { long: "sell_side", short: "buy_side" },
  DEFAULT: { tfs: ["1H"], events: "SWEEP_OR_TAKEN", window_min: 240 },
  MINUTE_MS: 60000,

  validate(cfg) {
    const tfs = (cfg && cfg.tfs) || [];
    const bad = tfs.filter((tf) => !Liq.TFS.includes(tf));
    if (bad.length) return { ok: false, error: `timeframes not selectable for liquidity: ${bad.join(", ")}` };
    if (new Set(tfs).size !== tfs.length) return { ok: false, error: "a timeframe is selected twice" };
    if (!tfs.length) return { ok: false, error: "select at least 1 timeframe" };
    if (!(cfg.events in Liq.EVENT_MODES)) return { ok: false, error: `event mode must be one of ${Object.keys(Liq.EVENT_MODES).join(", ")}` };
    if (!Liq.WINDOWS_MIN.includes(cfg.window_min)) return { ok: false, error: `window must be one of ${Liq.WINDOWS_MIN.join(", ")} minutes` };
    return { ok: true, config: { tfs: Liq.TFS.filter((tf) => tfs.includes(tf)), events: cfg.events, window_min: cfg.window_min } };
  },

  configJson(c) {
    return { version: Liq.VERSION, facts_version: Liq.FACTS_VERSION, tfs: c.tfs, events: c.events, window_min: c.window_min };
  },

  age(m) { return m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m}m`; },
  windowTxt(m) { return m % 60 === 0 ? `${m / 60}h` : `${m}m`; },
  // the fact's price without trailing zeros (the database stores 6 decimals)
  priceTxt(p) { const [i, f = ""] = String(p).split("."); const t = f.replace(/0+$/, ""); return t ? `${i}.${t}` : i; },

  candidates(c, facts) {
    const kinds = Liq.EVENT_MODES[c.events];
    const out = [];
    for (const f of facts || []) {
      if (!Liq.KINDS.includes(f.kind) || !c.tfs.includes(f.tf)) continue;
      for (const e of f.events) {
        if (!kinds.includes(e.kind)) continue;
        out.push({ at_ms: e.at_ms, known_ms: Math.max(e.at_ms, e.known_at_ms === undefined ? e.at_ms : e.known_at_ms, f.confirmed_at_ms),
          side: f.side, event: e.kind, fact: { id: f.id, kind: f.kind, tf: f.tf, price: f.price } });
      }
    }
    return out.sort((a, b) => a.at_ms - b.at_ms || (a.fact.id < b.fact.id ? -1 : a.fact.id > b.fact.id ? 1 : 0)
      || (a.event < b.event ? -1 : a.event > b.event ? 1 : 0));
  },

  sideAt(c, cands, side, t) {
    const lo = t - c.window_min * Liq.MINUTE_MS;
    const hits = cands.filter((x) => x.side === side && lo <= x.at_ms && x.at_ms <= t && x.known_ms <= t);
    if (!hits.length) return { ok: false, count: 0, latest: null };
    const x = hits[hits.length - 1];
    return { ok: true, count: hits.length, latest: { ...x.fact, event: x.event, at_ms: x.at_ms, age_min: Math.floor((t - x.at_ms) / Liq.MINUTE_MS) } };
  },

  describe(c, direction, s) {
    const side = direction === "long" ? "Sell-side" : "Buy-side";
    const tfs = c.tfs.join("/");
    const what = c.events === "SWEEP_ONLY" ? "swept" : "taken or swept";
    if (!s.ok) return `No ${side.toLowerCase()} ${tfs} liquidity ${what} in the last ${Liq.windowTxt(c.window_min)} — ${direction} not supported.`;
    const x = s.latest;
    const more = s.count > 1 ? `; ${s.count} in the window` : "";
    return `${side} ${x.tf} liquidity ${x.event === "sweep" ? "swept" : "taken"} ${Liq.age(x.age_min)} ago (${x.kind} @ ${Liq.priceTxt(x.price)})${more} — supports ${direction}.`;
  },

  // t: epoch ms
  evaluate(cfg, facts, t) {
    const v = Liq.validate(cfg);
    if (!v.ok) return { version: Liq.VERSION, invalid: true, error: v.error };
    const c = v.config, cands = Liq.candidates(c, facts);
    const out = { version: Liq.VERSION, config: Liq.configJson(c) };
    for (const [direction, side] of Object.entries(Liq.SIDE_FOR)) {
      const s = Liq.sideAt(c, cands, side, t);
      out[direction] = { ...s, reason: Liq.describe(c, direction, s) };
    }
    return out;
  },

  gate(result, biasDirection) {
    if (biasDirection !== "long" && biasDirection !== "short") return { pass: false, reason: "WAIT: no bias direction, so no liquidity side to check." };
    const s = result[biasDirection];
    return { pass: s.ok, reason: s.ok ? s.reason : "WAIT: " + s.reason };
  },
};
if (typeof module !== "undefined") module.exports = Liq;
