# 14 · Versioning

## 1 · Purpose

Let detection evolve for a decade without corrupting history. Define the version axes every fact
carries, how a change coexists with old facts, and what a "derivation run" is.

## 2 · Why this exists

Detectors will improve. If improving a detector silently rewrote past facts, every backtest and every
deployed strategy would shift under our feet. Versioning makes change **additive and auditable**: new
facts under a new version coexist with the old until we deliberately cut over.

## 3 · What belongs here

- **Three version axes**, stamped on every fact (`03 §2`): `detector_version` (the rule),
  `params_version` (the tuning, e.g. swing strengths), `schema_version` (the fact-type shape). Plus
  `fact_type_version` in the Fact Registry.
- **Derivation Run** — a run of detectors over a `(symbol, timeframe, range)` at a pinned version-set,
  identified by `derivation_run_id`; the ledger records its range, versions, status and fact count.
- **Coexistence** — because ids hash the versions (`03 §4`), new-version facts have different ids and
  live *beside* old ones (A/B, migration window).
- **Active version selection** — which version-set projections and the Query Engine serve by default.

## 4 · What explicitly does NOT belong here

- The rebuild/backfill mechanics (`15`).
- Lens/Playbook/Template versioning — those are independent axes owned by their docs (`08`/`32`/`33`).
- Schema *migration* tooling of the store tables (`18`).

## 5 · MVP implementation

- All three stamps on every fact; a Derivation Run ledger; one active version-set per `(symbol,
  timeframe)`. No live A/B UI — coexistence exists in data, selection is config.

## 6 · Future evolution

- **Phase 2:** side-by-side version comparison reports (does v2 of the OB detector change outcomes?).
- **Future:** per-consumer version pinning (a strategy pins the version it was validated on) — the
  fields already exist, so addable without schema change (CTO rule → Future).

## 7 · Dependencies

`03` Fact Model · `06` Store. Consumed by `15` Rebuild, `07`/`30` (version is part of the query key).

## 8 · Risks

- **Version sprawl / storage bloat** from many coexisting versions. Mitigation: retire superseded runs
  after cutover (`15`); retention policy (`17`).
- **Silent param drift** — changing a threshold without bumping `params_version`. Mitigation: params
  are content-addressed into the version; a changed param *is* a new version by construction.

## 9 · Acceptance criteria

- Changing any detector rule or param yields facts with new ids that coexist with prior facts.
- Every fact resolves to a Derivation Run with its full version-set.
- The Query Engine returns facts for exactly one active version-set unless explicitly asked otherwise.
- Re-running a run at the same version-set is a no-op (idempotent).
