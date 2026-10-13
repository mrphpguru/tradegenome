# TradeGenome Sentinel — Definitions `lq-0.4` (bounded `sweep_failed` observation window)

Version **`lq-0.4`**, approved by the owner on 2026-10-13. It addresses replay-review observation O-2
(`08_OBSERVER_REPLAY_REVIEW.md`): `sweep_failed` had no time limit, so failures arrived up to weeks later.

- **`lq-0.4` = `lq-0.3` plus the window below.** Everything else in `01_DEFINITIONS_LQ_0_3.md`, including the Good Friday closure, is unchanged.
- **`lq-0.2` and `lq-0.3` stay unchanged as historical records.** Their snapshots and MySQL rows are untouched, and the code still rebuilds both byte for byte.

## 1 · The rule

| Item | Rule |
|---|---|
| Failure test (unchanged) | After a `sweep`, a session 15M **close beyond `sweep_extreme`**: above it for buy-side, below it for sell-side. `sweep_extreme` is the most extreme open-market 1M price from the take minute to the sweep close. |
| Observation window (new) | The first **96 session 15M entries** after the sweep. Entry 1 is the first entry opening at or after the sweep close. Closed windows (daily break, weekend, the `lq-0.3` Good Friday closure) are not in the series, so they are never counted. |
| Failure inside the window | `sweep_failed`, stamped at that entry's close (the actual qualifying time). |
| Window ends without failure | **`sweep_unresolved`**, stamped at the 96th entry's close, with attributes `{"window_bars": 96}`. The fact's state stays **`swept`**. It is **never** a failure, and no later close changes it. |
| Invalid entry inside the window | `gap`, unchanged. |
| Data ends before entry 96 | No outcome yet (undecided), as for an undecided take. |

The name is `sweep_unresolved` rather than `expired_unresolved`, by owner choice:
- it fits the existing `VARCHAR(16)` event column, so no schema change was needed;
- it can't be confused with the level `expired` event, which means "never taken".

## 2 · Identity and versioning

- **New dataset.** The identity adds `sweep_failed_window_15m: 96` and `definition: lq-0.4`, which gives dataset **`dda7bb8865fa`**. The periods are unchanged (`ef5d6df58cda`).
- **Earlier identities are unchanged:** `1bc363b5ff5c` and `ace688d457f7`.
- **Implementation:**
  - `definition.py` (`SWEEP_FAIL_WINDOW_15M`);
  - `facts/liquidity.py` (`lifecycle`);
  - `facts/model.py` (state projection);
  - `data/gate_lq02.py` (identity);
  - the viewer: the `U` marker, the dead-fact filter, and the `app.js` state projection.
- **Tests:** `tests/test_sentinel_lq04.py`.
- **Gate:** `storage/bot-sentinel/reports/lq-0.4/stage2_2_20261013_130015/gate.json`: **PASS**.

## 3 · lq-0.3 → lq-0.4 on the gated data

Facts (2,002) and regime rows are identical. Only sweep outcomes differ:

| Outcome of 1,099 sweeps | lq-0.3 | lq-0.4 |
|---|---|---|
| `sweep_failed` | 1,044 | 867 |
| `sweep_unresolved` | — | 231 |
| No outcome yet (end of data) | 55 | 1 |

- 177 lq-0.3 failures that came after bar 96 are now unresolved. The median failure in lq-0.3 came at bar 10; the 90th percentile at bar 242, and the latest at bar 5,496.
- 54 sweeps that never failed now resolve as unresolved.
- Events total 4,894 → 4,948; no other event changed.
- An independent re-derivation from the 15M series matches every lq-0.4 outcome (0 mismatches).

This describes events only. It is not a statement about profitability or edge.
