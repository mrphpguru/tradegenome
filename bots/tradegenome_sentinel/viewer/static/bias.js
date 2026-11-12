// Stage A directional bias bias-0.1 for the regime panel, shared by app.js and the Node tests
// (tests/test_sentinel_stage_a_bias.py, parity with setups/stage_a_bias.py). Display only: it reads the panel's own
// regime-0.3 rows (MTF.row: status + label at the replay instant, so nothing after it) and classifies nothing itself.
// A timeframe votes only when its row is closed, verified and trending (trending_up bullish, trending_down bearish);
// ranging, transition, unknown, stale, unverified, missing, pending and uncovered timeframes do not vote but stay in
// the denominator. ALL: every selected timeframe votes the same way. MAJORITY: strictly more than half of all selected
// timeframes. Otherwise WAIT.
const Bias = {
  VERSION: "bias-0.1",
  REGIME_VERSION: "regime-0.3",
  // 1D / 3M / 1M (regime-0.4 extras, doc 72) can be ticked; the default and the setup chain's bias-0.1 are unchanged
  TFS: ["1D", "4H", "1H", "30M", "15M", "5M", "3M", "1M"],
  MODES: ["ALL", "MAJORITY"],
  MIN_TFS: 2,
  DEFAULT: { tfs: ["4H", "1H", "30M", "15M"], mode: "MAJORITY" },
  VOTES: { trending_up: "bull", trending_down: "bear" },

  // { ok, config (display order), error }
  validate(cfg) {
    const tfs = (cfg && cfg.tfs) || [];
    const bad = tfs.filter((tf) => !Bias.TFS.includes(tf));
    if (bad.length) return { ok: false, error: `timeframes not selectable for bias: ${bad.join(", ")}` };
    if (new Set(tfs).size !== tfs.length) return { ok: false, error: "a timeframe is selected twice" };
    if (tfs.length < Bias.MIN_TFS) return { ok: false, error: `select at least ${Bias.MIN_TFS} timeframes` };
    if (!Bias.MODES.includes(cfg.mode)) return { ok: false, error: `agreement mode must be one of ${Bias.MODES.join(", ")}` };
    return { ok: true, config: { tfs: Bias.TFS.filter((tf) => tfs.includes(tf)), mode: cfg.mode } };
  },

  vote(s) {
    if (!s || s.status !== "closed" || s.unverified) return null;
    return Bias.VOTES[s.label] || null;
  },

  why(tf, s) {
    if (s.status === "closed" && s.unverified) return `${tf} unverified`;
    if (s.status === "closed") return `${tf} ${(s.label || "unknown").replaceAll("_", " ")}`;
    return `${tf} ` + ({ stale: "stale", missing: "no closed bar", pending: "pending", unavailable: "not covered" }[s.status] || s.status);
  },

  // states: { tf: { status, label, unverified } } (e.g. MTF.row rows); a selected timeframe without one is "unavailable"
  decide(cfg, states) {
    const v = Bias.validate(cfg);
    if (!v.ok) return { version: Bias.VERSION, direction: "WAIT", invalid: true, reason: `WAIT: ${v.error}.`, votes: [] };
    const config = v.config;
    const votes = config.tfs.map((tf) => {
      const s = states[tf] || { status: "unavailable", label: null };
      return { tf, status: s.status, label: s.label === undefined ? null : s.label, unverified: !!s.unverified, vote: Bias.vote(s) };
    });
    const n = votes.length;
    const bull = votes.filter((x) => x.vote === "bull").length, bear = votes.filter((x) => x.vote === "bear").length;
    const none = votes.filter((x) => x.vote === null);
    const direction = config.mode === "ALL" ? (bull === n ? "long" : bear === n ? "short" : "WAIT")
      : (2 * bull > n ? "long" : 2 * bear > n ? "short" : "WAIT");
    let tally = `${bull} bullish, ${bear} bearish, ${none.length} without a vote`;
    if (none.length) tally += " (" + none.map((x) => Bias.why(x.tf, x)).join(", ") + ")";
    let reason;
    if (direction !== "WAIT") {
      const word = direction === "long" ? "Bullish" : "Bearish", k = direction === "long" ? bull : bear;
      reason = config.mode === "ALL" ? `${word}: all ${n} selected timeframes.` : `${word} majority: ${k} of ${n} selected timeframes.`;
    } else if (config.mode === "ALL") {
      reason = `WAIT: not all ${n} selected timeframes agree — ${tally}.`;
    } else {
      reason = `WAIT: no strict majority — ${tally}; ${Math.floor(n / 2) + 1} of ${n} needed.`;
    }
    return { version: Bias.VERSION, config: { version: Bias.VERSION, regime_version: Bias.REGIME_VERSION, tfs: config.tfs, mode: config.mode },
      direction, bull, bear, n, reason, votes };
  },
};
if (typeof module !== "undefined") module.exports = Bias;
