# 20 · Strategy Factory Integration

## 1 · Purpose

Connect the platform to the existing Strategy Factory so users build and deploy structure strategies
that **query facts, scan no candles**, via the `structure_smc` execution family.

## 2 · Why this exists

The Strategy Factory already has the deploy spine (clone → lab → backtest → forward → deploy) and the
`ExecutionFamily::StructureSmc` id with no provider. This platform is what fills that gap — the payoff
that justifies the whole engine.

## 3 · What belongs here

- **`structure_smc` capability provider + cloner** — the two registrations that promote structure
  strategies to Deployable in the Library (same seam as `systematic_single` / `sequential_process`).
- **Strategy = bound UTQL/Playbook query** — a structure strategy's conditions compile to the query
  contract (`19`)/UTQL (`30`); the existing **sequential-process state machine** evaluates them
  as-of each bar (WaitFor/Mark/EnterWhen already match "condition sequence").
- **Fact vocabulary in the builder** — structure conditions (BOS, unmitigated OB, sweep, FVG) as
  first-class operands/terms, sourced from the Lens/Playbook layer.
- **Backtest via stored facts** (`23`) reusing the existing `LabBacktestService`.

## 4 · What explicitly does NOT belong here

- Detection (the engine) or the query contract itself (`19`).
- The Playbook/Template models (`32`/`33`) — this doc *consumes* them.
- New execution engine — there is none; the sequential-process machine is reused.

## 5 · MVP implementation

- Register `structure_smc` provider + cloner. Expose a **small set of MVP conditions** (BOS, trend,
  unmitigated OB, FVG, sweep) as builder terms. Deploy a couple of house Playbook-backed strategies
  end-to-end on the candle warehouse. Reuse clone→lab→backtest→forward unchanged.

## 6 · Future evolution

- **Phase 2:** Playbook- and Template-driven creation (pick a pattern, bind params, deploy — `32`/`33`).
- **Future:** cross-engine strategies (structure + option + behavior) once UTQL federates (`30`).

## 7 · Dependencies

`07`/`19` Query · `08` Lens · `32` Playbook · existing Strategy Factory (capability/cloner registries,
sequential-process machine, LabBacktestService). Gated on Layers 1–2 (+ enough of 3–5 for a setup).

## 8 · Risks

- **Condition vocabulary too raw** — users still assemble primitives. Mitigation: lead with Playbooks
  (`32`), not raw facts.
- **State-machine mismatch** for some patterns. Mitigation: the machine already supports anchors +
  guards; validate against 2–3 real Playbooks before broad exposure.

## 9 · Acceptance criteria

- A `structure_smc` strategy backtests over the warehouse with **zero candle scanning** (only fact
  queries).
- `structure_smc` clones and deploys through the existing spine unchanged.
- The Library tier resolves `structure_smc` entries to Deployable once data + provider exist.
- Backtests are reproducible and no-look-ahead (inherited from `07`).
