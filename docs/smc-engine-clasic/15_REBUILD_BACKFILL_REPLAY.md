# 15 · Rebuild, Backfill & Replay

## 1 · Purpose

Define how facts are (re)produced over history: backfilling a new instrument/timeframe, rebuilding
after a detector version change, and replaying the fact timeline for audit/analysis.

## 2 · Why this exists

Facts are a *cache of truth* recomputable from candles (`06 §4`). That is only valuable if
recomputation is well-defined, incremental, and cascade-correct. This doc makes "rebuild" a routine,
safe operation rather than a scary one.

## 3 · What belongs here

- **Backfill** — batch detection over historical candles for a `(symbol, timeframe)`, layer by layer
  (1→5), producing a Derivation Run (`14`). Idempotent (content-hash ids).
- **Incremental detection** — on new closed bars, run only the newly-confirmable facts up the chain;
  the steady-state path.
- **Rebuild** — recompute under a new version-set; write the new run beside the old; recompute
  projections for the active version; retire the superseded run after cutover.
- **Cascade** — when a lower layer is rebuilt, use the Structure Graph (`04`) to recompute exactly the
  higher facts that derived from changed facts — nothing more.
- **Replay** — walk the fact log by `confirmed_at` up to any T to reconstruct historical state (audit,
  research, AI narration).

## 4 · What explicitly does NOT belong here

- Version *semantics* (`14`).
- Storage layout / partitioning (`18`) or performance tuning (`17`).
- Live streaming ingestion of candles (ingestion plane, out of scope for this platform doc).

## 5 · MVP implementation

- A `structure:build {symbol} {timeframe} [--from --to]` batch backfill (layers in order) and an
  incremental hook on bar close. Full rebuild = backfill under a new version-set + projection
  recompute. Cascade = simple "rebuild dependents by graph" (correctness over cleverness).

## 6 · Future evolution

- **Phase 2:** partial-range rebuilds; parallel per-`(symbol,timeframe)` backfill workers (`17`).
- **Future:** delta rebuilds that recompute only changed graph subtrees at scale — addable later
  without changing fact shape (CTO rule → Future).

## 7 · Dependencies

Candles · `04` Graph (cascade) · `06` Store · `14` Versioning. Enables honest backtests (`23`).

## 8 · Risks

- **Backfill cost** on 1.8M-candle history × instruments. Mitigation: bounded ranges, per-partition
  jobs, incremental steady state (`17`).
- **Partial rebuild inconsistency** — a half-rebuilt layer. Mitigation: runs are atomic at the
  `(symbol,timeframe,layer)` grain; consumers read the active completed run only.
- **Determinism drift across environments** (float/order). Mitigation: fixed iteration order, bcmath/
  round discipline; golden-fact fixtures assert byte-identical ids (`25`).

## 9 · Acceptance criteria

- Backfilling the same range twice produces identical facts (idempotent).
- A detector version change rebuilds only affected facts (verified via graph) and leaves unrelated
  facts untouched.
- Replaying the log to T reproduces the same state a live consumer saw at T.
- A rebuild never exposes a partially-written run to consumers.
