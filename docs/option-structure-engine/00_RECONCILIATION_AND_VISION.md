# 00 · Reconciliation & Vision

## 1 · Declare Price Structure V1 complete

The Price Structure Engine is done end-to-end: deterministic detection (Swing → Structure → Imbalance
→ Order Flow), the Validation Lab, the family-driven Strategy Builder, fact-based Backtest, and
Forward Test with a test-enforced Backtest≡Forward parity guarantee. Everything downstream of a fact
already works. That is the platform this engine reuses.

## 2 · The strategic reason to build Option Structure next (not Automation)

Automation is an execution concern; the architecture already makes it a contained integration. The
*differentiating* capability is **cross-engine strategies** — Price Structure **and** Option Structure
in one deterministic query. No retail platform does this. Automation only matters once we can express
what to automate; cross-engine expression is the milestone. So: Option Structure now, Automation after.

## 3 · What already exists (and how it maps)

| Existing MSC asset | Role in this engine |
|---|---|
| `OptionChainCapture` (+ daily baseline) + capture pipeline | The **raw input** — the "candles" of this engine (one capture per cadence tick) |
| `PrimitiveBuilder` → `PrimitiveSet` (walls, band, concentration, spot-pos, gap, gap-trend, defend/cover intent, DTE, max-pain, PCR) | **Layer-1/2 detection, already written** — becomes the fact emitters |
| `MK-1_PRIMITIVE_LAYER_V2` | The frozen definitions the Layer-1 facts adopt |
| `MK-1_ARCHETYPE_ENGINE` / `ARCHETYPE_VALIDATION` | **Layer-3 classifier** — the archetype (regime) fact |
| `MK-1_SALIENCE_ENGINE` | Interpretation (a Lens concern) — which facts *surface*, not a new fact type |
| `OptionGreeksCalculator` | Enrichment for future greek-based facts |
| `MSC-0_*` (capture supervision) | **Gate 0** — continuous capture; the clock for everything here |

**Key reframe:** the existing `PrimitiveSet` is a bag of computed values recomputed on read. This
engine **stores each as an immutable, versioned, as-of-T fact** on the shared substrate — so it is
queryable by UTQL, joinable with price facts, backtestable, and reproducible as detectors evolve.
Nothing about the *math* changes; the *packaging* becomes facts.

## 4 · Inheritance from the Price Structure kernel (do not re-invent)

This engine adopts the frozen kernel (`docs/smc-engine-clasic/`) verbatim:

- **Fact envelope** (`03`) — same universal record, `option.*` namespace.
- **Two clocks** — `formed_at` (the capture) / `confirmed_at` (knowable-at), so no look-ahead.
- **Event sourcing** (`05`) — a wall breaking or an archetype flipping is a *new* fact; state is a
  projection. No mutable flags.
- **Store + Query Engine** (`06`,`07`) — append-only log + as-of-T reads, enforced centrally.
- **Fact Substrate** (`24`) — the contract that makes this a UTQL provider.
- **UTQL** (`30`) — the federation surface; this engine registers the `Option` namespace.
- **Structure Graph** (`04`) — an archetype fact derives from wall/band/concentration facts.

The engineering novelty here is small; the *product* novelty (cross-engine strategies) is large —
precisely because the kernel already carries the weight.

## 5 · The one hard dependency

**Capture continuity (MSC-0 / Gate 0).** Price Structure had years of candles; Option Structure has
only sparse capture history so far. The detectors are re-derivable and backfillable, but they are only
as good as the captured chain. Continuous capture is the prerequisite for meaningful Option Structure
facts — and therefore for cross-engine backtests. This gates *validation*, not *design*: we design the
engine now and build against whatever capture we have, widening as capture continuity lands.

## 6 · Scope discipline (CTO)

- **Reuse `PrimitiveBuilder` math** — do not rewrite the primitives; wrap them as fact emitters.
- **Salience is a Lens, not a fact type** — it decides what surfaces; it does not detect structure.
- **No new strategy engine** — cross-engine strategies run on the *existing* fact-query backtester;
  only the fact vocabulary and a temporal-alignment rule are new.
- **Design for greeks/dealer-positioning later** — leave the fact namespace open (`option.*`); do not
  build greek-flow facts until capture + a use-case earns them.

## 7 · Reuse vs New

- **Reuse:** the entire Price Structure kernel (`§4`) and the existing MSC math + capture pipeline
  (`§3`) — the whole point of this engine is that it is assembled from proven parts.
- **New:** only the *reframe itself* — deciding the option domain is a second fact engine on the shared
  substrate, and mapping existing MSC assets onto that model. A direction, not a mechanism.
