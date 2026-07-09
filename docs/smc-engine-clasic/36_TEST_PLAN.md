# 36 · Test Plan (MVP)

## 1 · Purpose

The concrete test matrix and golden-fixture catalog for the MVP. `25` owns the testing *strategy*
(what properties matter); this owns the *cases* (the specific fixtures and assertions a build team
writes). It exists to make the platform's guarantees executable on day one.

## 2 · Fixture format

A fixture is a tiny, hand-built candle series for one `(symbol, timeframe)` with known structure, plus
the exact facts expected. Fixtures are checked into the repo as data; a detector's output is asserted
**byte-identical, ids included**. Keep them small enough to reason about by hand (≤ ~20 bars).

## 3 · Golden fixtures (per MVP fact type)

| Fixture | Asserts |
|---|---|
| `swing_basic` | one swing high + one swing low at known indices/prices; `confirmed_at = formed_at + k` |
| `swing_plateau` | equal highs → **no** pivot (strictness) |
| `swing_internal_external` | major pivot = External, minor = Internal (two-strength rule) |
| `swing_edge` | a peak within `k` of the series end is **not** emitted (no look-ahead) |
| `structure_uptrend` | HH/HL series + `bos(up)`; trend projects `up`; no CHoCH |
| `structure_choch` | injecting a lower low yields exactly one `choch(down)`; trend flips |
| `fvg_bull` / `fvg_bear` | FVG emits iff `bar[i-1].high < bar[i+1].low` (mirror); `confirmed_at = i+1` |
| `fvg_fill` | first fill bar emits `imbalance.fill`; FVG projects `mitigated` after, `live` before |
| `fvg_subsize` | sub-min-size gap → nothing |
| `ob_basic` | bullish OB emits only when a displacement leg produced `bos(up)`; zone + anchors correct |
| `ob_mitigation` | first re-entry emits `mitigation`; OB projects `live`→`mitigated` as-of-T |
| `ob_invalidation` | CHoCH against the OB → `invalidation`; projects `invalidated` |

## 4 · Property tests (cross-cutting)

- **Determinism** — every fixture asserts byte-identical `fact_id`s across runs (`03 §4`, `25`).
- **No-look-ahead (emission)** — no fact has `confirmed_at` beyond the series it was detected on.
- **No-look-ahead (query)** — an as-of-T query never returns `confirmed_at > T`; parametrized over T.
- **State purity** — `StateResolver` output is a pure function of `(log, T)`; same T → same state.
- **Graph integrity** — every `derived_from` resolves; acyclic; lifecycle targets valid (`04`, `05 §7`).
- **Rebuild idempotency** — backfilling a fixture twice yields identical facts (`15`).
- **MTF alignment** (Phase 2) — a confluence query rejects an HTF fact unaligned to the LTF anchor (`16`).

## 5 · Boundary guards (CI, fail-the-build)

Mirrors the product's existing forbidden-vocabulary/namespace guards:

- A class under `Structure/Detectors` importing any consumer namespace (Strategy Factory, AI, Chart)
  → fail.
- A consumer importing a candle model or `BarNormalizer` → fail (consumers read facts only).
- A `StructureFact` write path issuing `UPDATE`/`DELETE` outside a version rebuild → fail.

## 6 · Integration tests (Phase 2)

- A house Playbook strategy backtests over a seeded fixture warehouse using **only** fact queries
  (assert zero candle-table reads in the strategy path).
- Backtest(T) decision == forward(T) decision from identical facts (parity, `23`).

## 7 · MVP vs Future

- **MVP:** all §3 fixtures + §4 property tests for the MVP fact types + §5 guards + §6 Phase-2 pair.
- **Phase 2:** fixtures for Liquidity (sweep), inverse FVG, breakers; MTF alignment.
- **Future:** property-based fuzzing for determinism; a shared conformance suite for Fact-Substrate
  engines (`24`, `25 §6`).

## 8 · Dependencies

`25` Testing Strategy · `35` Blueprint (the classes under test) · `09`–`13` (rules) · `18` (store).

## 9 · Risks

- **Fixtures that encode a bug as "golden."** Mitigation: fixtures are hand-verified against the layer
  doc's rules, reviewed, and cite the doc section they prove.
- **Flaky determinism from environment.** Mitigation: fixed iteration order + bcmath/round; ids catch
  drift immediately.

## 10 · Acceptance criteria

- Every MVP fact type has ≥1 golden fixture asserting exact ids.
- No-look-ahead is asserted at both emission and query layers.
- CI fails on any detection⁄interpretation boundary violation.
- The Phase-2 integration pair (zero-candle-scan backtest; backtest==forward parity) passes.
