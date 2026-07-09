# 00 · Product Vision — The Price Structure Platform

## 1 · The bet

Every price-action methodology — SMC, ICT, Wyckoff, Dow, classical support/resistance, breakout,
trend-following — is a different **interpretation of the same underlying market structure**. They
all argue about swings, trends, breaks, liquidity, imbalance and supply/demand. Today each is
re-implemented from scratch, as a repainting indicator bolted onto a chart, with no shared truth and
no way to backtest honestly.

TradeGenome's bet: **build the structure once, as a deterministic database of facts; let every
methodology be a thin interpreter on top.** Detect a "break of structure" exactly once, store it as
an immutable fact, and SMC, ICT, a backtest, the AI Coach and a chart overlay all read the *same*
break. They can never disagree about what happened; they can only disagree about what it *means* —
and meaning is where methodologies are allowed to differ.

## 2 · What it is (and is not)

**It is** a Price Structure Platform: a detection engine + a fact store + a query engine. The
detection engine turns candles into typed, immutable, versioned **structure facts**. The store keeps
them as an append-only, event-sourced timeline. The query engine answers *temporal* questions
("what structure existed as of 11:15 on this day?") with no look-ahead.

**It is not** an indicator, a chart drawing tool, or a TradingView clone. Those are *consumers* of
the platform, not the platform. If we ever draw a BOS on a chart, we draw a stored fact — we do not
re-detect it in the browser.

## 3 · Why this is a product-level asset, not a feature

The same facts power the whole trading OS:

- **Strategy Factory** — users build strategies as *queries over facts* ("bullish BOS AND untouched
  bullish order block AND price entered it AND no sweep above → buy") with zero candle scanning.
- **Backtesting / Forward-testing / Automation** — all consume the same as-of-T facts, so a
  backtested edge and a live signal are computed from identical structure.
- **AI Coach** — explains a trade in the trader's own methodology by reading the facts around it.
- **Research** — "how often does a bullish order block after a CHoCH hold?" is a query, not a
  re-scan.
- **Chart overlay** — renders stored facts; the picture and the backtest are guaranteed consistent.

Because the facts are methodology-neutral, **adding a methodology is additive** (a new Lens over
existing facts), and **adding a fact type is additive** (a new detector feeding new consumers). The
platform compounds.

## 4 · Design horizon: 10+ years

The architecture is built to evolve for a decade. Concretely that means:

- **Immutability + versioning** so a detector can be improved without corrupting history — old facts
  stay reproducible; new facts are recomputed under a new version and can coexist for A/B.
- **Methodology-neutral facts** so a methodology we haven't heard of yet plugs in without touching
  detection.
- **A shared fact substrate** (`24_…`) so the next engines — Option Structure (MSC, already live),
  Behavior, Execution, AI — inherit the same philosophy, envelope, versioning and query contract
  rather than reinventing them.

## 5 · Non-negotiable product principles

1. **Detection ≠ interpretation.** The engine owns *what happened*; consumers own *what it means*.
2. **Facts are immutable.** History is never rewritten; new information creates new facts.
3. **Backtest-honest by construction.** No repainting, no look-ahead — enforced by the store and the
   query engine, not left to each consumer's discipline.
4. **Null over fabrication.** A structure that cannot be computed is absent (with a reason), never
   guessed.
5. **Deterministic and reproducible.** Same candles + same versions → identical facts, forever.

## 6 · Positioning within TradeGenome

This is the second deterministic fact engine after MSC's Option Structure engine, and the template
for the rest. Its north star is the same one the whole product runs on: *TradeGenome understands
both the market and how YOU behave inside it.* Price structure is half of "the market"; the Option
Structure engine is the other half; the Behavior and Execution stores are the "you." This platform
makes the price-structure half a durable, queryable, honest asset.
