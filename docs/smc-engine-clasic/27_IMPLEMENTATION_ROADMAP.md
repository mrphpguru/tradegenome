# 27 · Implementation Roadmap

## 1 · Purpose

The phased build order once the documentation package is frozen. What gets built, in what sequence,
and what gates what — translating the design into an execution plan.

## 2 · Why this exists

The architecture is designed for 10 years but must be *built for Year 1*. This doc is the bridge:
the minimum path to a deployable `structure_smc` strategy, then the deliberate expansion.

## 3 · What belongs here

The dependency-ordered build sequence, with gates.

**Phase 0 · Kernel foundations (no user surface)**
1. Fact envelope + store schema (`03`,`18`) → `structure_facts`, edges, runs, registry.
2. Query Engine as-of-T + no-look-ahead (`07`,`19`); versioning stamps (`14`).
3. Testing harness: golden fixtures + boundary guards (`25`).
*Gate:* deterministic write + as-of-T read proven on a fixture.

**Phase 1 · Structure MVP (the first real value)**
4. Layer 1 Swing (`09`) → persist → backfill on the warehouse (`15`).
5. Layer 2 Structure: BOS/CHoCH/Trend (`10`).
6. Minimal Layer 4 FVG + Layer 5 OB (+ mitigation) — the two facts most setups need (`12`,`13`).
*Gate:* facts backfilled + queryable for ≥1 instrument/timeframe; chart overlay MVP renders them (`22`).

**Phase 2 · Strategy Factory integration (the payoff)**
7. `structure_smc` provider + cloner; MVP condition vocabulary (`20`).
8. Backtest structure strategies on stored facts (`23`).
9. First house Playbooks (Breaker Retest, OB Mitigation, Liquidity Grab) (`32`).
*Gate:* a Playbook-backed strategy deploys through the existing spine and backtests, zero candle scan.

**Phase 3 · Depth & ecosystem**
10. Remaining layer fact types (Liquidity full, Imbalance full, Order-Flow breakers) (`11`,`12`,`13`).
11. Templates onto the Library (`33`); Knowledge Layer definitions + AI Coach explanations (`31`,`21`).
12. UTQL v1 façade over `07` (`30`); then MSC as provider #2 (`24`,`30`).

**Future**
13. Forward-stat capture → Community/Marketplace (`34`); Automation via Execution engine; more Lenses.

## 4 · What does NOT belong here

Design rationale (owning docs) or detailed schemas (`18`).

## 5 · MVP implementation

Phases 0–2 are the MVP: from empty store to a deployed, backtested `structure_smc` Playbook strategy.

## 6 · Future evolution

Phase 3+ deepens facts, adds Templates/Knowledge/UTQL federation, then the community and automation.

## 7 · Dependencies

Every doc; gated on the candle warehouse (present) and the frozen doc package.

## 8 · Risks

- **Scope creep into Phase 3 early.** Mitigation: Phase gates; MVP is Phases 0–2 only.
- **Building UTQL/substrate before a 2nd engine.** Mitigation: UTQL v1 is a thin façade; federation
  waits for MSC (`24 §8`, ADR-010).
- **Determinism regressions during rapid layer builds.** Mitigation: golden fixtures gate every layer.

## 9 · Acceptance criteria

- Each phase has an explicit gate that must pass before the next starts.
- MVP (Phases 0–2) yields a deployed, backtested, no-look-ahead structure strategy with zero candle
  scanning.
- No production code begins until this package is frozen (todo.md rule).
