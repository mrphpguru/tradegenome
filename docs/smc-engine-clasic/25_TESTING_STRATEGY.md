# 25 · Testing Strategy

## 1 · Purpose

Define how the platform's guarantees — determinism, no-look-ahead, immutability, layer isolation — are
proven by tests, so they are properties of the system rather than hopes.

## 2 · Why this exists

Every promise in this package (backtest honesty, reproducibility) is worthless if not test-enforced.
The platform's value *is* its guarantees; the test suite is what makes them real and keeps them real
through a decade of change.

## 3 · What belongs here

- **Golden-fact fixtures** — small hand-built candle series with known structure; a detector's output
  is asserted byte-identical (ids included). The core determinism test.
- **No-look-ahead tests** — assert no fact is emitted before its `confirmed_at`; assert as-of-T queries
  never return later facts; assert MTF confluence rejects unaligned HTF facts (`16`).
- **Per-detector isolation** — each detector tested purely on its layer's input facts (no candles
  beyond its own), enforcing the down-only rule (`02 §3`).
- **Immutability/lifecycle tests** — no mutable state field; state projections are pure functions of
  (log, T); lifecycle facts reference valid targets (`05 §7`).
- **Graph integrity tests** — every `derived_from` resolves; acyclic (`04 §5`).
- **Boundary guards** (like the product's forbidden-vocabulary guards) — a detector namespace importing
  a consumer namespace fails CI; a consumer importing a candle model fails CI.
- **Rebuild idempotency** — backfilling twice yields identical facts (`15`).

## 4 · What explicitly does NOT belong here

- Consumer-specific tests (Strategy Factory, Chart) — those live with their integrations.
- Load/perf benchmarking (`17`), beyond "steady state touches only new facts."

## 5 · MVP implementation

- Golden fixtures + no-look-ahead + isolation + immutability tests for the MVP fact types (Layers 1–2
  and OB/FVG). Import-boundary guards from day one.

## 6 · Future evolution

- **Phase 2:** cross-version comparison tests; property-based fuzzing of detectors for determinism.
- **Future:** a shared conformance suite every Fact-Substrate engine must pass (`24`) — addable later.

## 7 · Dependencies

All detection + kernel docs. Aligns with the product's existing test rings and CI guards.

## 8 · Risks

- **Non-determinism leaks** (float, iteration order, wall-clock). Mitigation: golden ids catch any
  drift immediately; fixed ordering + bcmath/round discipline.
- **Under-tested edges** (plateaus, gaps, single-bar series). Mitigation: fixtures explicitly cover
  degenerate inputs; null-over-fabrication asserted.

## 9 · Acceptance criteria

- Golden fixtures assert byte-identical fact ids per detector.
- CI fails on any import that violates the detection⁄interpretation boundary.
- No-look-ahead is asserted at both emission and query layers.
- Backfill idempotency and graph integrity are covered.
