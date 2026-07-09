# 01 · Engine Contract

*What must this engine do?* The behavioural obligations every deterministic engine satisfies. The
Contract = the **Fact Substrate data contract** (`docs/smc-engine-clasic/24`) **plus** the engine-level
behaviours below. An engine that meets this Contract is, by definition, a first-class platform engine.

## 1 · The data contract (inherited from the Fact Substrate)

Every engine emits facts that satisfy the substrate:
- the **universal fact envelope** (id, type, scope, `formed_at`/`confirmed_at`, `price_ref`, direction,
  attributes, `derived_from`, versions, `derivation_run_id`, `lifecycle_of`);
- **content-hash identity** — deterministic ids including versions;
- **event-sourced immutability** — append-only; lifecycle = new facts; state = projection;
- an **as-of-T resolver** — a Query Engine over its partition; `confirmed_at ≤ as-of` only.

This part is not re-specified here — it is `24`, used verbatim.

## 2 · The engine behaviours (added by this Contract)

Beyond emitting conformant facts, an engine must:

1. **Read one input, know no consumer.** It reads only its declared `input`; it imports no strategy,
   no UI, no other engine. Detection ≠ interpretation.
2. **Be deterministic.** Same input × same versions ⇒ byte-identical facts, forever. No wall-clock, no
   randomness, no mutable shared state.
3. **Honour the two clocks.** `formed_at` (where it sits) and `confirmed_at` (when knowable) on every
   fact — the no-look-ahead guarantee at emission.
4. **Never fabricate.** A value that cannot be computed is an absent fact with a reason, never a guess.
5. **Be sibling-isolated.** It never calls another engine. Cross-engine combination happens in
   *consumers* querying facts via UTQL — never engine-to-engine.
6. **Be re-derivable, backfillable, versioned.** Facts are a cache of truth recomputable from input +
   versions; a version change appends a new run beside the old, never rewriting history.
7. **Register as a UTQL provider** from its Manifest (namespace + published conditions) — the sole way
   consumers reach it.
8. **Declare a complete Manifest** (`00`).

## 3 · What the Contract forbids

- Mutating a fact, or storing mutable state on a fact.
- Emitting a fact knowable only in the future (look-ahead at emission).
- One engine invoking another (violates sibling isolation, Rule 10).
- Emitting interpretation — "bullish", "good setup", a recommendation. Only structural facts.
- Requiring a change to a frozen kernel component to function (Rule 17).

## 4 · The parity obligation (platform-wide)

Because strategies backtest and forward-test over facts, and both drive the shared evaluator, **any
engine's facts must yield Backtest ≡ Forward** for strategies that use them. An engine that could make
a backtest and a live evaluation disagree (e.g. by leaking look-ahead through its clock) violates the
Contract. This is the platform's single most important guarantee and is test-enforced (`02` checklist).

## 5 · The Contract is the review gate

An engine's architecture is approved when its design satisfies this Contract; an engine's
implementation is accepted when it passes the Checklist (`02`) that verifies the Contract. No engine
ships otherwise.

## 6 · Reuse vs New

- **Reuse:** §1 is the Fact Substrate (`24`) unchanged; §4 is the existing Backtest≡Forward parity.
- **New:** §2's engine-level behaviours (input/consumer boundary, sibling isolation, re-derivability,
  provider registration, Manifest) — lifted from what Price Structure already does and stated once,
  generically, so every engine obeys the same rules.
