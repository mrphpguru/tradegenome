# 08 · Determinism & Invariants

OSE-1 Rules 7 (determinism) and 8 (immutability). The guarantees the engine must uphold — the same
ones Price Structure upholds, restated for the option domain and made test-guardable.

## 1 · Determinism

> Same captures × same versions = same facts. Forever.

- No wall-clock, no randomness, no mutable shared state in detection.
- `PrimitiveBuilder` is already pure and deterministic (documented in its Universal Contract); the
  fact emitters add no non-determinism.
- Fixed iteration order over strikes; bcmath/round discipline where the platform already uses it.
- The archetype cascade is a deterministic ordered classification (MK-1) — no learned weights, no
  probabilistic sampling.

## 2 · Immutability & event sourcing

- Facts are append-only; no `option.*` fact is ever updated or deleted in normal operation.
- **No mutable state field.** A wall does not carry a `broken` boolean; "is this wall broken as of
  capture T?" is a projection over `option.wall_broken` lifecycle facts (`01 §5`, `05`). An archetype
  transition is a new fact, not a mutation of the prior one.
- History never changes meaning. A version rebuild appends a new run's facts beside the old; it does
  not rewrite the old.

## 3 · No look-ahead (the cross-engine-critical invariant)

- Primary facts: `formed_at = confirmed_at = capture`. Derived/dynamics facts: `confirmed_at` = the
  later capture that made them knowable.
- The Query Engine returns only facts with `confirmed_at ≤ as-of`. A cross-engine strategy at price bar
  T sees only option facts from captures knowable by T (`04 §4`). This is what preserves **Backtest ≡
  Forward** across engines.

## 4 · Null over fabrication (Rule 15 corollary)

`PrimitiveSet` already returns nulls with reason codes when a primitive cannot be computed (missing
spot, zero band OI, no baseline). Those become **absent facts with a reason**, never fabricated values.
A missing wall never becomes a guessed wall; the classifier reads the absence honestly (an honest
`diffuse`, never a wrong archetype).

## 5 · The invariants (test-guardable)

1. Identical captures + versions ⇒ byte-identical `fact_id`s (golden captures assert this).
2. No `option.*` fact carries a mutable state field; state is a projection.
3. No emitted fact has `confirmed_at` beyond the capture that revealed it (no look-ahead at emission).
4. No query returns a fact with `confirmed_at > as-of` (no look-ahead at read — inherited from the
   Query Engine).
5. A rebuild at a new version leaves prior-version facts untouched (immutability under evolution).
6. A detector namespace importing a consumer namespace fails CI (detection≠interpretation boundary).
7. Backtest ≡ Forward holds for any cross-engine strategy over the same facts (inherited parity test,
   extended to option conditions).

## 5b · Layering rules (Rules 20 & 21 — permanent)

**Rule 20 · Derived Facts Only.** A Dynamics detector (Layer 2) computes *only* from immutable Primary
Facts (Layer 1) — never from the raw option chain, never from `PrimitiveBuilder` directly. Likewise the
Archetype classifier (Layer 3) reads Dynamics + Primary facts, never `PrimitiveBuilder`. This makes the
platform layered instead of tangled: every future engine consumes the same facts.

**Rule 21 · No layer may skip another.** The chain is `Capture → PrimitiveBuilder → Primary Facts →
Dynamics → Archetypes → Conditions → UTQL`. No shortcuts: UTQL cannot read `PrimitiveBuilder`; the
classifier cannot inspect raw captures; Dynamics cannot inspect the chain; Conditions cannot inspect
captures. *Verify:* a Layer-N detector importing a below-N-1 source (raw capture / PrimitiveBuilder)
fails CI — the same detection-boundary guard, applied per layer.

**Rule 22 · Classifiers Never Invent Facts.** An archetype is a deterministic *classification over
existing facts*, not a new calculation. The classifier may classify / label / bucket / explain; it may
never calculate a primitive, inspect the raw chain or `PrimitiveBuilder`, hold hidden intermediate
state, or perform side calculations. If a classifier needs new information, that information becomes a
Dynamics or Primary fact *first*. In practice the option classifier's input `PrimitiveSet` is
reconstructed from the Primary Facts (equivalent by Snapshot Parity), so the MK-1 cascade is reused
unchanged while depending only on facts. *Verify:* the archetype detector imports the classifier + the
fact store, never `PrimitiveBuilder`/`OptionChainCapture`, and duplicates no cascade math.

**Frozen dependency graph (after Phase 3).** `L0 Capture → L1 PrimitiveBuilder → L2 Primary Facts →
L3 Dynamics → L4 Classifier → L5 Archetype Facts → L6 Condition Evaluators → L7 UTQL → Strategies`. The
facts are the centre, not the classifier.

## 6 · Reuse vs New

- **Reuse:** every invariant and its enforcement mechanism (content-hash ids, event-sourced state,
  central as-of-T filter, boundary CI guards, the parity test) — from the frozen kernel.
- **New:** only the *option-specific fixtures* (golden captures) that exercise these invariants for the
  option pipeline. The guarantees themselves are inherited, not re-invented.
