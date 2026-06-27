# Phase 3A — Thesis vs Reality (design only, no code)

> **Status: design only.** The bridge between **Strategy Lab** (which proves a
> *strategy*) and the **Trader Journal** (which learns about the *trader*). In
> Phase 2 the trader signed a hypothesis — the locked Strategy Thesis. Phase 3A
> is the single artifact where that signed hypothesis meets the evidence and is
> graded, line by line. No code, no migrations, no implementation — the review
> artifact only.

## Why this exists

The whole product is a pre-registration machine: declare *why / where / when-it-
fails / how-much*, declare *what I expect*, declare *how confident I am* — all
before the data can flatter me. That declaration is worthless unless something
later **confronts it with reality and tells me where I was right or wrong.**

That confrontation is this artifact. It does two jobs at once:

- **For the strategy:** is the hypothesis supported? → a capital decision.
- **For the trader:** was my *judgement* any good? → behavioral learning that
  compounds across studies (Pillar 1).

A strategy verdict is a trade. A trader verdict, repeated 100 times, is
self-knowledge. Phase 3A produces both from one screen.

## The iron rule (carried forward)

Every "Actual" comes from an output the engine **already produces** — no new
analytics invented. Backtest actuals come from `BacktestSummary` /
`SimulationReport` (win rate, PF, expectancy, net return, max DD, trade count,
avg holding); forward actuals come from the FT-1 snapshot ledger. The *only*
near-term engine extension this design assumes is **PF-by-regime** (wiring the
existing `RegimeClassifier` into the backtest) — called out explicitly in §2.5.

---

## 1. The artifact — the "Thesis vs Reality" review

Pinned on the strategy (its own section / the Detail "Verdict" tab), rendered
once real evidence exists. Until then it shows **"Not yet — run a backtest"** (no
fabricated rows).

```
┌ EMA Triple Trend — Thesis vs Reality ────────────────────────  [Backtest ✓ · Forward 14d] ┐
│                                                                                            │
│  WHAT I SIGNED                         WHAT HAPPENED                       VERDICT          │
│  ───────────────────────────────────────────────────────────────────────────────────────  │
│  CLAIMED   win rate 80–90%             actual 36%                          ✗ Not supported   │
│  EXPECTED  win rate 80%                actual 36%                          ✗ −44 pp           │
│            profit factor 1.5           actual 1.13                         ✗ short            │
│            drawdown 10%                actual 25.8%                        ✗ 2.6× worse        │
│            trades / month 120          actual ~360                         ⚠ 3× more (costs!) │
│            holding hours               actual ~8 min                       ✗ ran as a scalp   │
│  EDGE      trend persistence           trend edges net +18% for you         ✓ good category   │
│  REGIME    works trend / avoid range   PF 1.4 trend · 0.5 range            ✓ read correct     │
│  KILL-SW   DD<15% · net>FD             DD 25.8% ✗ · net −25% ✗             ✗ 2 breached        │
│  CONFIDENCE before 7/10                reality 2/10                        ✗ overconfident     │
│                                                                                            │
│  OVERALL:  DO NOT DEPLOY — 2 kill-switches breached, net below FD.                          │
│  The edge category and your regime read were right; THIS build is over-traded and          │
│  runs as a scalp, not the swing you intended. Fix: trend-filter + widen the hold.          │
│  📓 Journal note: you blamed "trend disappeared"; reality = costs. (3rd time this quarter.) │
└────────────────────────────────────────────────────────────────────────────────────────────┘
```

Three columns — **What I signed · What happened · Verdict** — make it read as a
graded exam of the hypothesis, not a metrics dump. The headline is the
**OVERALL** capital decision; the footer is the **Journal note** (the bridge).

---

## 2. The six comparisons (the spec)

Each row: what's declared (Phase 2 thesis), what's actual (engine), and the
verdict it drives.

### 2.1 Expected vs Actual
- **Declared:** `ThesisExpectations` — win rate, profit factor, drawdown,
  monthly trades; plus `holding_expectation`.
- **Actual:** `BacktestSummary` (win rate, PF), `SimulationReport`
  (net max drawdown), trade count ÷ window-months (frequency),
  `EvaluationReport` avg holding bars → time.
- **Verdict per line:** met / missed, with the signed delta. Frequency and
  holding mismatches are flagged as *behavioral drift* (the over-trading and
  scalp-vs-swing tells), not just numbers.

### 2.2 Claimed vs Actual
- **Declared:** `metadata_json.claim` (the source's win-rate claim).
- **Actual:** realized win rate.
- **Verdict:** Supported / Not Supported (this already exists in the Backtest
  workspace; here it sits beside the trader's *own* expectation so the trader can
  see "the influencer was wrong AND so was I").

### 2.3 Confidence vs Reality
- **Declared:** `confidence` (1–10, before evidence).
- **Actual:** a derived **Confidence After Evidence** (§4) — how well the whole
  hypothesis held up.
- **Verdict:** calibrated / over- / under-confident. The single most valuable
  line for the trader, not the strategy.

### 2.4 Edge Thesis vs Reality
- **Declared:** `edge_thesis` (the named inefficiency).
- **Actual (this study):** did the strategy make money net-of-cost, and beat FD?
- **Actual (across studies):** the trader's **edge profile** — net by edge type
  ("OI +26%, trend +18%, mean-reversion −7%"). One study answers "did this edge
  pay here"; the aggregate answers "which edges pay *me*."
- **Verdict:** edge confirmed / failed here · and the standing edge-profile rank.

### 2.5 Regime Expectation vs Reality
- **Declared:** `regime_expectation.works` / `.avoid`.
- **Actual:** **PF-by-regime** — the one new engine surface this needs: tag each
  backtest trade with the `RegimeClassifier`'s regime at entry, then report PF per
  regime. (Mode-A trades currently carry no regime; this is the wiring step.)
- **Verdict:** read correct / wrong, *and* an allocation instruction — "deploy
  trend-only" when PF is strong in the declared regime and weak elsewhere.

### 2.6 Failure Criteria vs Reality
- **Declared:** `FailureCriteria` kill-switches (max DD, min win, min PF, beat-FD,
  max forward deviation).
- **Actual:** each checked against the realized backtest/forward numbers.
- **Verdict:** per-switch breach flags → **any hard breach overrides to "do not
  deploy / kill,"** regardless of how green the rest looks.

---

## 3. Confidence After Evidence (the calibration the CTO asked for)

Phase 2 captured *confidence before evidence*. Phase 3A computes a **reality
score** on the same 1–10 scale, descriptively, from how the hypothesis held up —
e.g. a simple, transparent tally:

```
   start neutral, then per outcome:
     claim supported ................. + / −
     each expectation met / missed ... + / −
     each kill-switch clear / breached + / −  (breach weighted hardest)
     regime read correct / wrong ..... + / −
   → mapped to a 1–10 "reality" figure beside the declared confidence
```

The point is not a precise number; it's the **gap**: declared 7, reality 2 →
*overconfident on this one.* Tracked across studies, the running
confidence-vs-reality curve is the trader's calibration — the thing that turns a
gambler into a professional. (Exact weighting is an implementation detail;
the design only fixes that it is transparent, descriptive, and breach-dominated.)

---

## 4. The bridge to the Trader Journal (Pillar 1)

Every completed verdict emits a small, durable **behavioral record** — this is
the bridge:

| Signal | Becomes (in the Journal / Pillar 1) |
|---|---|
| Confidence before → reality | the **calibration** series (am I over/under-confident, and trending which way?) |
| Predicted failure (fingerprint) → actual cause | **blame-vs-cause** (do I misattribute my failures? — "blamed regime, was costs, 3rd time") |
| Edge thesis → net result | my **edge profile** (which inefficiencies pay me) |
| Regime belief → PF-by-regime | my **market-read accuracy** |
| Expected vs actual frequency/holding | my tendency to **over-trade / mis-size holding** |

The Strategy Lab asks *"does this strategy deserve capital?"* The Journal asks
*"is this trader's judgement improving?"* Phase 3A is the hinge: the moment a
signed hypothesis is graded, it answers the first question and feeds the second.
Without it, the Lab is a calculator; with it, TradeGenome is an evidence engine
that makes the trader better, not just the strategy.

---

## 5. Honest constraints & open items

- **No new analytics.** Every Actual is an existing engine output; the lone
  extension is per-regime PF (existing `RegimeClassifier`, just tagged onto
  trades). If that isn't wired yet, the Regime row shows "regime breakdown
  pending" rather than a fake value.
- **Descriptive, sample-size-gated.** Early forward evidence (n small) is a story,
  not proof — every verdict shows `n` and a low-sample caveat; it recommends,
  never auto-acts.
- **Cross-study aggregates need ≥ ~10–20 studies** to mean anything (edge
  profile, calibration curve). Until then the per-study comparison stands alone
  and the aggregates read "not enough studies yet (n=X)".
- **The artifact is read-only and auditable** — every line traces to a backtest
  run or a forward snapshot, so the trader can always answer *"why did
  TradeGenome say this?"*

---

*Phase 3A is design only — the review artifact. No code, no migrations, no
implementation. Implement after approval.*
