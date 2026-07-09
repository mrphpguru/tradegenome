# 08 · Lens Framework — methodologies as interpreters

This is the seam that turns an SMC engine into a **price-structure platform**. Detection produces
methodology-neutral facts; a **Lens** is a registered methodology that *interprets* those facts.
SMC is Lens #1. ICT, Wyckoff, Dow, Price Action, Breakout, Support/Resistance and Trend-Following
are future Lenses over the **same** facts, added without touching detection.

## 1 · Why methodologies must be interpreters, not detectors

The methodologies disagree — deliberately. SMC's "order block" and a supply/demand trader's "demand
zone" and Wyckoff's "spring" are *different readings of overlapping facts*. If each baked its own
detection, we would have N incompatible truths and no shared backtest. Instead:

- **One detection layer** emits neutral facts (a bullish order block *is* a zone born of a
  displacement leg after a BOS — a geometric fact, not an opinion).
- **Each Lens** decides what that fact *means* in its vocabulary, which facts it cares about, how it
  names them, and what it considers a valid setup.

A Lens is therefore a **projection of the fact vocabulary into a methodology's language + rules**.

## 2 · What a Lens owns (and does not)

| A Lens owns | A Lens must NOT do |
|---|---|
| A **vocabulary map**: fact types → methodology terms (e.g. `orderflow.order_block(bull)` → SMC "Bullish OB", or S/R "Demand Zone") | Detect anything. It never sees candles. |
| A **setup grammar**: named, composable conditions over facts ("bullish BOS then unmitigated bullish OB then price enters it") | Store facts or mutate them |
| **Relevance rules**: which facts to surface, and when, for this methodology | Encode look-ahead — it queries as-of-T like everyone else |
| **Naming, copy, and teaching content** for its terms | Bypass the Query Engine |

Everything a Lens does is expressed as **queries over facts** (`07`) composed into named conditions.
No candle scanning, ever.

## 3 · The Lens Registry

A registry (same code-as-config pattern as the Strategy Factory's `CapabilityProviderRegistry` /
`ClonerRegistry` and the MSC archetype registry) declares the available Lenses. Registering a Lens
makes its vocabulary and setup grammar available to every consumer — Strategy Factory pickers, the
AI Coach's explanations, chart-overlay labels. Adding a methodology is **one registration**; no
detector, fact type, store or query changes.

```
LensRegistry
 ├─ SmcLens        (Lens #1 — this program)
 ├─ IctLens        (future)
 ├─ WyckoffLens    (future)
 ├─ PriceActionLens, DowLens, BreakoutLens, SupportResistanceLens, TrendFollowingLens (future)
```

## 4 · The setup grammar (how a Lens exposes strategies)

A Lens publishes a set of **named conditions** — pure, composable predicates over the fact store,
each a temporal query. SMC's, for example:

```
bullish_bos            := ∃ structure.bos(bull) confirmed ≤ T
unmitigated_bull_ob    := ∃ orderflow.order_block(bull) with state(as_of T) = live
price_in_ob(ob)        := bar[T].low ≤ ob.top AND bar[T].high ≥ ob.bottom      (via price_ref, not scan)
no_sweep_above_since(x):= ¬∃ liquidity.sweep(above) confirmed in (x.confirmed_at, T]
```

The user's target strategy —

```
WHEN bullish BOS AND untouched bullish Order Block AND price enters OB AND no liquidity sweep above
THEN buy
```

— is exactly a composition of these named conditions. The Strategy Factory (`20`) binds them into
the existing sequential-process state machine. **The strategy scans no candles; it asks the store
questions.** Two Lenses can offer overlapping conditions with different names over the same facts —
that is the point.

## 5 · Multi-Lens confluence

Because all Lenses read the same facts, cross-methodology confluence is trivial and honest:
"SMC bullish OB **and** a classical support level **and** Wyckoff accumulation" is an `AND` of three
Lenses' conditions over one fact set — no re-detection, no disagreement about the underlying
structure. This is a headline product capability the platform unlocks essentially for free.

## 6 · Versioning a Lens

A Lens carries its own `lens_version` (independent of detector versions). Improving SMC's setup
grammar is a Lens version bump; it never triggers a fact rebuild (facts are unchanged — only their
interpretation moved). Conversely a detector-version rebuild changes facts but not Lens code. The two
axes are orthogonal, which is what lets methodology and detection evolve independently for a decade.

## 7 · Why this is the platform's core bet

- **Reusability is now structural, not aspirational** — a new methodology is additive and cheap.
- **Backtest integrity is shared** — every Lens inherits no-look-ahead from the Query Engine.
- **The moat compounds** — each new fact type instantly enriches every Lens; each new Lens instantly
  reuses every fact. Detection and interpretation improve on independent clocks and multiply.
