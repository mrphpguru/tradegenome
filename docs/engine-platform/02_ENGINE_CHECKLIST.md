# 02 · Engine Checklist

*Does this engine conform?* The gate every engine passes before it ships. Each item states what is
checked and how it is verified. An engine that fails any item is not a platform engine yet.

## Declaration
- [ ] **Manifest complete** — all twelve fields declared (`00`). *Verify:* review.

## Facts
- [ ] **Envelope conformance** — every fact carries all universal envelope fields. *Verify:* schema/test.
- [ ] **Deterministic ids** — identical input × versions ⇒ byte-identical `fact_id`s. *Verify:* golden-
  fixture test asserting ids.
- [ ] **Immutable** — no fact is updated/deleted in normal operation; no mutable state field. *Verify:*
  write-path test; a fact `UPDATE`/`DELETE` outside a version rebuild fails CI.
- [ ] **Event-sourced lifecycle** — transitions are new facts; state is a projection. *Verify:* state
  resolver is a pure function of (log, as-of).

## Time
- [ ] **Two clocks** — `formed_at` + `confirmed_at` on every fact. *Verify:* schema.
- [ ] **No look-ahead at emission** — no fact confirmed before it is knowable. *Verify:* fixture test.
- [ ] **No look-ahead at read** — query returns only `confirmed_at ≤ as-of`. *Verify:* inherited Query-
  Engine test.

## Versioning
- [ ] **All version axes stamped** — the engine's declared axes on every fact. *Verify:* schema/test.
- [ ] **Coexistence** — a version change yields new ids beside old; history untouched. *Verify:* test.

## Boundaries
- [ ] **Reads one input, knows no consumer** — no consumer import. *Verify:* namespace-import CI guard.
- [ ] **Sibling isolation** — no import of, or call to, another engine. *Verify:* CI guard.
- [ ] **Null over fabrication** — uncomputable ⇒ absent fact with reason. *Verify:* fixture test.

## Platform integration
- [ ] **UTQL provider registered** — namespace + published conditions resolve. *Verify:* provider test.
- [ ] **Validation Lab works** — facts inspectable/reviewable/comparable (the Lab is fact-id-keyed and
  engine-agnostic). *Verify:* open the Lab on the engine's facts.
- [ ] **Backtest ≡ Forward preserved** — strategies using this engine's facts pass the parity test.
  *Verify:* parity test extended to the engine's conditions.

## Platform integrity (Rule 17)
- [ ] **No kernel change** — the engine is additive; every existing engine's tests still pass; the
  store is additive; parity still holds for existing strategies. *Verify:* full suite + boundary test.

## How to use this Checklist
- At **architecture review**: confirm the *design* can satisfy every item.
- At **implementation acceptance**: confirm the *code* passes every item's verification.
- The Checklist is versioned with the platform; adding an item is a platform decision that re-gates all
  engines.

## Reuse vs New
- **Reuse:** almost every verification is an existing test/guard from the Price Structure build (golden
  fixtures, boundary CI guards, the parity test, the Validation Lab).
- **New:** assembling them into one uniform, engine-agnostic gate — so conformance is a checklist, not
  tribal knowledge.
