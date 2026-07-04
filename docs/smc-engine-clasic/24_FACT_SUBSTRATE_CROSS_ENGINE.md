# 24 · Shared Fact Substrate (cross-engine)

## 1 · Purpose

Define the **one contract** every deterministic engine in TradeGenome implements — Price Structure,
Option Structure (MSC), Behavior, Market State, Execution, Opportunity, Macro — so that a single
query language (UTQL, `30`) can federate them and consumers never learn an engine's internals.

## 2 · Why this exists

Without a shared substrate, each engine invents its own fact shape, versioning and as-of-T rules,
and every consumer re-integrates each engine separately — re-implementing look-ahead safety N times.
The substrate makes "add an engine" additive and "query across engines" trivial and honest.

## 3 · What belongs here

The **minimum common contract** an engine must satisfy to be a UTQL provider:

- **Fact envelope** — the universal fields of `03 §2` (id, type, symbol, timeframe, `formed_at`,
  `confirmed_at`, `price_ref`, direction, attributes, `derived_from`, versions, run id).
- **Deterministic identity** — content-hash ids (`03 §4`); same input → same fact.
- **Immutability + event sourcing** — no mutable state; lifecycle = new facts (`05`).
- **As-of-T resolver** — a temporal, no-look-ahead read: `confirmed_at ≤ anchor` only (`07`).
- **Version stamps** — detector/params/schema versions on every fact (`14`).
- **Namespace + fact catalog** — the engine's UTQL namespace (`Price`, `Option`, …) and the fact
  types/conditions it publishes.

## 4 · What explicitly does NOT belong here

- Detection *logic* — that is each engine's own concern (this is a contract, not a base engine).
- A shared database or shared tables — engines own their storage; the substrate is an interface.
- Interpretation — Lenses/Playbooks live above the substrate, per engine or cross-engine.
- Any engine-specific field — the envelope's `attributes` carries specifics; the substrate stays thin.

## 5 · MVP implementation

- Write the contract as a **specification** (this doc) plus a thin interface the Price Structure
  engine implements. **One engine, one implementation** — do not build a framework for engines that
  don't exist yet.
- Price Structure is the reference implementation; its Query Engine (`07`) is the reference resolver.

## 6 · Future evolution

- **Phase 2:** Option Structure (MSC) retrofits to the contract → the *second* provider, which is what
  actually validates the abstraction (two implementations, not one).
- **Future:** Behavior, Market State, Execution, Opportunity, Macro adopt it as they mature. A future
  cross-engine fact bus / streaming layer is possible **without changing this contract** — so it is
  documented here as Future only (CTO rule).

## 7 · Dependencies

`03` Fact Model · `05` Event Sourcing · `07` Query Engine · `14` Versioning. Consumed by `30` UTQL.

## 8 · Risks

- **Premature generalization** — building the substrate as a heavy shared framework before a second
  engine exists. Mitigation: MVP is a spec + one implementation; generalize only when MSC adopts it.
- **Contract drift** — an engine bends the envelope. Mitigation: the envelope is versioned and
  conformance-tested; non-conforming facts are rejected at the UTQL boundary.
- **Over-coupling** — a shared table would couple engines. Mitigation: interface-only, storage-owned.

## 9 · Acceptance criteria

- The contract is expressible as an interface the Price Structure engine satisfies unchanged.
- A conformance test suite validates: deterministic ids, immutability, as-of-T no-look-ahead, version
  stamps, namespace/catalog exposure.
- UTQL (`30`) can treat Price Structure as a provider using only this contract — no Price-specific code
  in UTQL.
- A written retrofit note shows MSC *could* implement it without changing this doc.
