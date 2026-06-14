# Pillar 1 — The Trader Learning Ledger (design only, no code)

> **Status: design only.** Pillar 1 (Journal & Learning). This is where
> TradeGenome stops being about strategies and becomes about the **trader**. The
> Strategy Lab (Pillar 3) proves whether a *strategy* deserves capital; the
> Thesis-vs-Reality verdict (Phase 3A) grades a *signed hypothesis*. The Learning
> Ledger accumulates those graded hypotheses across a trader's whole career and
> answers the only question that compounds: **"Is my judgement getting better,
> and what do I actually know about how I make and lose money?"**
>
> No code, no migrations, no implementation — the design artifact only.

## The premise (15 years in one sentence)

The strategy is rarely the edge. **The trader is the edge — or the leak.** Two
traders run the same EMA system; one compounds, one blows up, because of sizing,
discipline, regime selection, and the lies they tell themselves about why they
lost. A strategy backtest can't see any of that. The Learning Ledger can, because
every study the trader runs was **pre-registered** (thesis) and then **graded
against reality** (verdict). The gap between the two — repeated hundreds of times
— *is* the trader, made auditable.

A strategy verdict is a trade. **A thousand graded verdicts is a trader's
operating manual, written by their own evidence instead of their ego.**

---

## 1. What data enters the ledger

The ledger does not capture trades. It captures **graded hypotheses** — one
immutable record per locked study, written when its Thesis-vs-Reality verdict
exists. Each record is the *declared* thesis joined to the *realized* outcome:

```
LEDGER RECORD  (one per study, append-only, immutable)
 ── what I declared (from the locked Strategy Thesis) ──
   intent · edge thesis · regime works/avoid · frequency · holding
   failure criteria · capital plan · confidence (before)
   expectations: win rate / PF / drawdown / monthly trades
   predicted failure (the fingerprint)
 ── what happened (from Phase 3A, backtest + forward) ──
   actual: win rate / PF / drawdown / net return / trades / holding / by-regime PF
   claim supported?  ·  each kill-switch breached?  ·  confidence (reality)
   actual failure cause (when it failed)  ·  capital actually deployed & result
 ── the deltas (the learning) ──
   every expected−actual · confidence gap · regime read hit/miss · blame vs cause
```

Two hard rules carried from the rest of the product:
- **Nothing here is invented.** Declared fields come from the immutable thesis;
  actuals come from existing engine outputs (backtest/forward). The ledger only
  *joins and counts*.
- **Append-only and immutable.** A graded record is never edited — otherwise the
  trader edits their own history and learns nothing. (Same discipline as the
  locked thesis.)

---

## 2. How studies become lessons

A single record is an anecdote. A **lesson** is a pattern that survives across
records, with the sample size shown. The pipeline:

```
   many immutable records
        │  group by dimension (edge / regime / instrument / intent / confidence band)
        ▼
   descriptive aggregates  (net by edge, calibration gap, blame-vs-cause, …)
        │  gate on sample size (a pattern on n=4 is a rumour; on n=30 it's a lesson)
        ▼
   surfaced LESSONS  →  the trader's operating manual (§8)
```

A lesson is always: **a number, a sample size, and a consequence.** Never a vibe.
*"On mean-reversion studies (n=14) your net is −7% and you were over-confident by
3.1 points — stop testing these"* is a lesson. *"Mean-reversion is bad"* is not.
Below the sample threshold the ledger says **"not enough studies yet (n=X, need
Y)"** — never a fabricated insight. (Same gate the analytics layer already
enforces.)

The six learning dimensions (§§3–7 + capital) are just standing aggregates over
the records. None is predictive or causal — they are descriptive mirrors.

---

## 3. Confidence calibration

The most valuable mirror, because over-confidence is the #1 account-killer.

- **Per study:** confidence *before* (declared 1–10) vs confidence *reality*
  (Phase 3A's after-evidence score).
- **Accumulated:** the calibration curve — *declared vs realized across all
  studies*, and the running bias.

```
   Calibration (n=63):  avg declared 7.4  →  avg reality 4.1   bias +3.3  ⚠ OVER-CONFIDENT
   Trend (n=22):        7.1 → 6.4   well calibrated
   Mean-reversion (n=14): 7.8 → 2.9  badly over-confident — you don't know this regime
   Trending DOWN to MEDIUM over the last 20 studies  ↘ (you're learning)
```

Consequence the ledger draws: *if you are systematically over-confident by N
points, your "₹1 lakh" first allocations should start smaller until reality and
belief converge.* Calibration directly governs sizing.

---

## 4. Edge profile accumulation

Which **inefficiencies actually pay this trader** — the question that changes
what they even bother to test.

```
   Net by edge thesis (after costs, n in brackets):
     OI migration / short covering ...... +26%  (18)   ← your real money
     Trend persistence .................. +18%  (22)
     Volatility breakout ................  +3%  (7)    (thin sample)
     Mean reversion ..................... − 7%  (14)   ← you are bad at these
     Liquidity imbalance ................ not enough studies yet (n=3)
```

Each cell traces to the `edge_thesis` declared and the net result realized. The
lesson is allocation: **concentrate capital where the trader's own evidence pays
(OI, trend); stop spending capital and attention where it doesn't (MR).** Across
instruments it splits further — OI edges may pay on BANKNIFTY but not NatGas.

---

## 5. Regime-read accuracy

Did the trader's **market read** hold? Declared `regime works/avoid` vs the
realized PF-by-regime (Phase 3A §2.5).

```
   Regime read accuracy (n=41 studies with regime evidence):
     NIFTY    you called the right regime 78% of the time   ✓ trust your read
     NatGas   you called it 41% of the time                  ✗ you misread this market
     "avoid range" calls were correct 85% of the time (good instinct to sit out)
```

The lesson is meta: *trust your structural read where your hit-rate is high
(NIFTY trend), and demand far more evidence — or sit out — where it's a
coin-flip (NatGas).* This is how a trader learns which markets they actually
understand versus where they're gambling.

---

## 6. Failure-pattern tracking

The deepest mirror: **how the trader explains failure vs why it actually
happened** (predicted-failure fingerprint vs actual cause).

```
   Blame vs cause (failed studies, n=37):
     You BLAMED "regime changed" ....... 58%
       …it was actually costs .......... 44%   ← your blind spot, in numbers
     You BLAMED "execution" ............  5%;  actually 16%   (you under-rate slippage)
     Recurring REAL cause: over-trading / costs (in 1 of every 2 failures)
```

And the recurring *real* failure modes regardless of blame — *"half your losers
die to costs and over-trading."* The lesson writes itself: **trade less, size the
costs honestly, stop blaming the market.** A trader who can't diagnose their own
failures repeats them forever; this makes the misattribution measurable, so it
can shrink.

---

## 7. Capital-allocation learning

Did the trader's **capital plans match outcomes** — and did they size like a pro
or like a gambler?

- **Plan vs reality:** strategies they planned to fund at ₹5L that breached
  kill-switches; strategies that proved out but they never scaled.
- **The classic leak:** *over-sizing fresh/unproven edges; under-sizing the ones
  that actually paid.* The ledger counts both.
- **Ladder discipline:** did capital climb observe → paper → small → scale on
  evidence, or jump straight to size on excitement?
- **Opportunity cost:** capital parked in sub-FD strategies (real risk for less
  than risk-free).

```
   Sizing discipline (n=63):
     Edges that paid AND you scaled ........ 6
     Edges that paid but you never scaled .. 9   ← you leave money on the table
     Fresh edges you over-sized (≥₹1L day-1) 11  ← you size on excitement
     Capital-months in sub-FD strategies ... 14  ← opportunity-cost leak
```

The lesson: **let the ladder, not the dopamine, set your size** — and the
ledger shows, in rupees, what ignoring it has cost.

---

## 8. The trader's personal operating manual

The synthesis — the emergent, living document Pillar 1 exists to produce. Not
generic advice; **the trader's own rules, derived only from their own graded
evidence,** updated as the ledger grows. It reads like a desk SOP a senior trader
would write for themselves:

```
┌ YOUR OPERATING MANUAL — built from 63 graded studies ─────────────────────┐
│ WHAT YOU'RE GOOD AT                                                        │
│  • OI migration & trend on NIFTY/BANKNIFTY pay you (+26% / +18%).          │
│  • Your "avoid range" instinct is correct 85% of the time — trust it.     │
│                                                                           │
│ WHAT TO STOP DOING                                                        │
│  • Mean-reversion: −7% over 14 studies, badly over-confident. Stop.       │
│  • NatGas regime calls are a coin-flip (41%). Don't trade your read there.│
│                                                                           │
│ HOW TO SIZE                                                               │
│  • You're over-confident by +3.3 pts → start every new edge at HALF size. │
│  • You under-scale proven winners (9 left on the table) → follow the ladder.│
│                                                                           │
│ YOUR BLIND SPOT                                                           │
│  • You blame the market; 44% of your losses are costs/over-trading.       │
│    Before deploying, ask: "Will this survive my costs at my frequency?"   │
└───────────────────────────────────────────────────────────────────────────┘
```

This manual is the compounding asset. A strategy decays; a *calibrated trader who
knows their edges, their blind spots, and how to size* gets better every quarter.
The manual is rebuilt from the ledger on demand, always traceable to the studies
behind each line — the trader can click any rule and see the records that earned
it.

---

## Honest constraints & boundaries

- **Descriptive, never causal or prescriptive-by-AI.** The ledger counts and
  mirrors; it does not predict or auto-trade. Lessons are the trader's own numbers
  reflected back, with sample sizes — not advice from a black box.
- **Sample-size gated everywhere.** Every aggregate shows `n`; below threshold it
  says "not enough studies yet," never a fabricated pattern.
- **Append-only and auditable.** Records are immutable; every line in the manual
  traces to the studies that produced it. The trader can always answer *"why does
  TradeGenome say I'm over-confident?"* with the evidence.
- **Fed entirely by existing surfaces.** Inputs are the locked Strategy Thesis
  (Phase 2) + the Thesis-vs-Reality verdict (Phase 3A). No new analytics, no new
  market data — Pillar 1 is an aggregation layer, not a new engine.
- **It learns from honesty, so it must protect it.** The pre-registration
  discipline (declare before you peek; immutable thesis; immutable record) is what
  makes the ledger truthful. Any feature that lets a trader rewrite a declaration
  after the fact destroys the entire value.

---

*Design only — the artifact. No code, no migrations, no implementation. Pillar 1
is the destination the whole pre-registration machine was built to reach.*
