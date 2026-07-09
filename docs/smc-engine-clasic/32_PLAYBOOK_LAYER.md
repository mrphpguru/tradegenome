# 32 · Playbook Layer

The missing layer between raw facts and a deployable strategy. A **Playbook** is a *named trading
pattern* — the unit a trader actually thinks in. Not "BOS + Order Block + FVG + Liquidity Sweep,"
but **"Breaker Retest," "Judas Swing," "Power of Three," "Turtle Soup," "OB Mitigation."**

> Facts → Lens (vocabulary) → **Playbook (named pattern)** → Template (parameterized) → Strategy.
> Playbooks are what the marketplace sells and what the AI Coach teaches.

## 1 · What a Playbook is

A Playbook is a **declarative definition of a pattern**, composed from fact-conditions (Lens terms /
UTQL fragments) plus the shape of the trade:

```
Playbook: "Bullish Breaker Retest"
  lens:        SMC
  narrative:   price breaks structure up, returns to the broken level (breaker), retests, continues
  sequence:                                   # ordered, temporal — compiles to UTQL (30)
    1. Price.BOS(bull)                         confirmed
    2. Structure.Breaker(bull) forms from that BOS
    3. Price returns into the breaker zone     (retest)
    4. NOT Structure.CHoCH(bear) since (1)     (invalidation guard)
  entry_zone:  the breaker zone
  risk_model:  stop below the breaker low; target = next external swing high / R-multiple
  invalidation: CHoCH bearish, or breaker mitigated before entry
```

Three parts, always: **conditions** (what must be true, as a temporal sequence), **entry zone**
(where the trade triggers), **risk model** (stop/target/management). The conditions are pure
queries — **no candle scanning**; a Playbook is evaluated entirely over stored facts via UTQL.

## 2 · Playbook vs Lens vs Strategy (precise boundaries)

| | Owns | Analogy |
|---|---|---|
| **Lens** (`08`) | the *vocabulary* — atomic named conditions over one methodology's facts | words |
| **Playbook** (this) | a *named pattern* — a reusable composition of conditions + entry + risk | a sentence / recipe |
| **Template** (`33`) | a Playbook + *bound parameters* (instrument, TF, style, risk sizing) | a recipe with quantities |
| **Strategy** | a *deployed, user-owned instance* that runs and is backtested/forward-tested | the cooked dish |

A Playbook is methodology-anchored but can be **multi-Lens / multi-engine**: a confluence playbook may
require `Price.OrderBlock(live)` **and** `Option.CallWallBuilding()` — expressible because conditions
compile to UTQL (`30`), which federates engines.

## 3 · The Playbook registry

Playbooks are registered, versioned definitions (code-as-config, like every other registry in the
product). A **house catalog** of canonical playbooks ships first (Breaker Retest, OB Mitigation,
Liquidity Grab, Trend Continuation, Power of Three, AMD, Judas Swing, Turtle Soup, SMT Reversal,
Unicorn…). Each is a data definition, not bespoke code — adding a playbook is authoring a definition,
not writing an engine.

`playbook_version` is independent of detector and Lens versions: refining a playbook's rules is a
playbook bump; it never rebuilds facts.

## 4 · Why this is where the value concentrates

- **It matches trader cognition.** Users browse and reason in named patterns; primitives are an
  implementation detail they never see.
- **It is the marketplace unit.** "Bullish Breaker · 145 strategies · 58% win · 2.4 RR · ★★★★★"
  (`34`) is a Playbook with computed stats.
- **It is the teaching unit.** A Playbook auto-assembles its explanation from the Knowledge (`31`) of
  the facts it composes.
- **It de-risks strategy building.** Users don't assemble primitives correctly by hand; they start
  from a proven, named pattern.

## 5 · How Strategy Factory consumes a Playbook

The existing sequential-process state machine already evaluates ordered, guarded conditions. A
Playbook's `sequence` maps directly onto it: each step is a UTQL predicate; the machine walks them
as-of each bar; the entry zone + risk model become the position plan. **The Strategy Factory gains a
new source — Playbooks — without a new execution engine** (`20`). Deploying a Playbook = binding a
Template (`33`) and cloning it into the existing lab→backtest→forward→deploy spine.

## 6 · Backtest honesty inherited

A Playbook scans no candles and holds no look-ahead of its own — it is UTQL all the way down, so it
inherits as-of-T honesty from the query layer (`07`, `30`). A playbook's historical performance is
therefore computed exactly like a strategy's, which is what makes marketplace stats trustworthy.

## 7 · Determinism & versioning

A Playbook evaluated over a fixed store at fixed provider/playbook versions yields identical results
forever. Its performance stats are reproducible and provenance-stamped (`34`). Refinements create a
new `playbook_version`; deployed strategies pin the version they were built on.
