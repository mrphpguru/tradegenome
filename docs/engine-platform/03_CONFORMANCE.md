# 03 · Conformance

Applies the Checklist (`02`) to the two engines. Price Structure is the reference the platform was
extracted from; Option Structure is designed against the platform. This is the owner-required review:
*Price Engine conforms → Option Engine conforms → then implement Option.*

## 1 · Price Structure Engine — conforms (behaviourally complete)

| Checklist item | Status | Evidence |
|---|---|---|
| Manifest complete | ◑ implicit | Declared across its docs, not yet as one Manifest object → **platform-build item** |
| Envelope conformance | ✅ | `Fact` DTO + `structure_facts` schema |
| Deterministic ids | ✅ | `FactId` content hash; golden-fixture tests |
| Immutable / event-sourced | ✅ | `FactWriter` insert-or-ignore; `StateResolver` projection; no mutable flags |
| Two clocks / no look-ahead | ✅ | `formed_at`/`confirmed_at`; `StructureQueryEngine` as-of-T |
| Version axes / coexistence | ✅ | detector/params/schema stamps; version-diff tool |
| Reads one input, no consumer | ✅ | `BarNormalizer` sole candle reader; detectors import no consumer |
| Sibling isolation | ✅ | single engine today; no cross-engine calls |
| Null over fabrication | ✅ | detectors emit nothing when undetermined |
| UTQL provider | ◑ | fact-query strategies work; formal UTQL provider registration is the platform build |
| Validation Lab | ✅ | shipped, fact-id-keyed |
| Backtest ≡ Forward | ✅ | `BacktestForwardParityTest` |
| No kernel change | ✅ | it *is* the kernel |

**Verdict:** behaviourally conformant. The two ◑ items (a formal Manifest object + explicit UTQL
provider registration) are exactly the **platform-build work** the owner inserted — small, additive,
no behaviour change. Price Structure does not need a *redesign* to conform; it needs the shared
contract *extracted* so its conformance is explicit rather than implicit.

## 2 · Option Structure Engine — conforms by design

| Checklist item | Design evidence (`docs/option-structure-engine/`) |
|---|---|
| Manifest complete | `00_ENGINE_MANIFEST` §1 fills all twelve fields for `option` |
| Envelope / ids / immutable | `01 §5`, `08` — inherits the substrate verbatim |
| Two clocks / no look-ahead | `01 §6`, `08 §3` — capture clocks; cross-engine alignment `04 §4` |
| Version axes | `07` — the six axes (two already on `PrimitiveSet`) |
| One input, no consumer | `06` — reads only `OptionChainCapture`; siblings never called |
| Sibling isolation | `06 §3` — engines never call each other |
| Null over fabrication | `08 §4` — `PrimitiveSet` nulls become absent facts |
| UTQL provider | `09 §1` — implements the substrate contract → `Option` provider |
| Validation Lab | `05` P2 — reuse the fact-id-keyed Lab, zero change |
| Backtest ≡ Forward | `04`, `08 §5` — inherits parity; extended to option conditions |
| No kernel change | `09` — the boundary test is the guard |

**Verdict:** conformant by construction. Its whole architecture is "satisfy the Contract with option
payloads." Nothing in its design requires a platform or kernel change.

## 3 · What conformance buys

Once both conform against one Contract:
- **Engine #3 (Liquidity/Behavior/…) is a Manifest + detectors + a checklist pass** — no new shape.
- **The Strategy Factory, Validation Lab and UTQL treat every engine uniformly** — a new engine lights
  up across all consumers by registering, not by bespoke integration.
- **Reviews are mechanical** — approve a Manifest, gate on the Checklist.

## 4 · The two platform-build items (before Option implementation)

1. **Extract the Engine contract in code** — a shared interface/registration expressing `01`, so an
   engine is a first-class registered thing (not a convention). Register Price Structure against it.
2. **Formal UTQL provider registration** — make the price fact-query path a registered provider, so
   Option Structure registers the same way.

Both are additive, small, and behaviour-preserving (every Price Structure test must still pass). They
are the "platform work" that precedes — and then enables — Option Structure and every engine after.

## 5 · Reuse vs New

- **Reuse:** the conformance *evidence* is entirely existing Price Structure components + the Option
  Structure design; nothing is built to prove conformance.
- **New:** the two extraction items (§4) — turning implicit conformance into an explicit, registered
  contract. Small code, large future leverage.
