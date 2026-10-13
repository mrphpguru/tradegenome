# 09 · Observer 10-day replay review — lq-0.4

Date: 2026-10-13 · Reviewer: Claude (automated evidence pass) · Method: `08_OBSERVER_REPLAY_REVIEW.md` §1, same 10 dates, plus 2026-04-06.

**Facts describe the market. Nothing here is a signal, a candidate or an edge claim.**

| | |
|---|---|
| Definition / dataset | `lq-0.4` / **`dda7bb8865fa`** (MySQL `sentinel_datasets.id` 4) |
| Snapshot | `storage/bot-sentinel/observer/dda7bb8865fa/snapshot_lq-0.4_regime-0.1_9ed2bf2206df.json` |
| Snapshot file SHA-256 | `ff5ef945219b659c71386a1d393d6ddf209566dd7671283257ba09dfa98fe568` |
| facts_sha256 / snapshot_key | `9ed2bf2206df…` / `30b4b750dc699e96` |
| Gate | `storage/bot-sentinel/reports/lq-0.4/stage2_2_20261013_130015/gate.json`: PASS |
| Tests | 176 passed (`bots/tradegenome_sentinel/tests`) |

## 1 · What was and was not done

| Evidence | Status |
|---|---|
| **Independent candle audit:** all 2,002 facts re-derived from the CoinDCX XAU-USDT candles. Checks: k = 2 pivots and confirmation timing; first-1M takes; sweep/run on 3 judging 15M closes; sweep extreme; pool membership, price and tolerance; and the 96-entry `sweep_failed` window with `sweep_unresolved`, re-implemented independently. | ✅ **0 mismatches** |
| **Replay-boundary checks,** run through the live viewer API with the page's own `app.js` `stateAt`. Each fact checked 1 s before and at its confirmation, and each event 1 s before and at its time; `sweep_unresolved` must never change the state or produce `sweep_failed`; nothing may be served after the day's end. Covers the 10 days and 04-06. | ✅ 119 facts, 291 events, 11 unresolved: **0 failures** |
| **Browser visual inspection** of the charts and the fact/event table | ❌ **Not done.** The Chrome extension was disconnected on every attempt. No visual verdict is claimed. |

## 2 · The 96-bar window on real data

- **Outcomes:** 1,099 sweeps → 867 `sweep_failed`, 231 `sweep_unresolved`, 1 open.
- **Failure before bar 96:** the latest real failure is at **bar 95**. Bars 90 to 95 have 7 failures, all recorded as `sweep_failed` at the qualifying close.
- **Failure at bar 96, or at bar 97 (the first bar after expiry):** no real sweep has either. Both cases are covered by synthetic boundary tests (`test_sentinel_lq04.py`).
- **`sweep_unresolved`:** always stamped at bar 96's close, and no fact has both outcomes.
  - A level already pooled before its window ended stays `pooled` (existing rule). This was seen on 03-09 for 3 levels from the reopen spike.
- **Gap inside the window:** none occur in the data (0 invalid open-market minutes after the cut). Covered by a synthetic test.
- **Data ending before the window completes:** 1 sweep has only 8 bars of data after it, so it is correctly left open.

## 3 · lq-0.3 → lq-0.4

- Facts (2,002) and regime rows are **identical**.
- **Expected changes only:**
  - 177 sweeps that lq-0.3 failed after bar 96 → `sweep_unresolved` at bar 96;
  - 54 sweeps that never failed → `sweep_unresolved`.
- **Unexpected changes: none.** No other event on any fact differs, every failure at or before bar 96 is identical, and every outcome matches the independent re-derivation.
- lq-0.2, lq-0.3 and their DB rows are unchanged; the row fingerprints were compared before and after the load.

## 4 · Day by day (automated evidence; visual sign-off pending)

| Day | Verdict (evidence) | Findings | Owner decision? |
|---|---|---|---|
| 02-19 | match | 1 sweep fails at bar 56, unchanged. | no |
| 02-20 | match | 9 sweeps fail at bars 1–18. The 3 that failed about 23–24 days later in lq-0.3 (1H 4989.24, 5008.40, 5011.16) are now unresolved at bar 96. | no |
| 03-03 | match | 12 sweeps fail at bars 1–13, identical. | no |
| 03-09 | match | 3 sweeps fail at bars 1–10. 6 unresolved outcomes from the reopen-spike sweeps land here; 3 of those levels are pooled and stay `pooled`. | no |
| 03-23 | match | 1 sweep fails at bar 1. | no |
| 03-27 | match | 2 sweeps fail at bar 76, inside the window. | no |
| 04-03 | match | **Closed (lq-0.3 calendar):** 0 open minutes, no facts formed, no sweeps. One 4H Thursday-pivot level confirms at 00:00 UTC, the close of the ordinary mixed Thursday 20:00 4H bucket. | no |
| 04-06 (extra) | match | Thursday's PDH/PDL (4794.47 / 4557.60) are the prior-day reference: untaken, and they expire at 21:00. 3 sweeps fail at bars 1–10. | no |
| 04-13 | match | 2 sweeps that failed about 8 days later (bars 565/577) are now unresolved at bar 96. | no |
| 04-16 | match | 3 late failures (bars 123–141) are now unresolved. 1H ranging in 13 of 23 bars, as before. | regime (O-3) |
| 06-09 | match | 11 sweeps fail at bars 1–59. 7 late failures (bars 398–562) are now unresolved. The 4366.58 spike is a real print. | no |

## 5 · Review records

- **Saved this pass:** ten new files, `storage/bot-sentinel/reviews/<date>_20261013T130955*.json`. They were saved through the viewer's own `/api/review` endpoint. Each records `snapshot_lq-0.4_…9ed2bf2206df.json`, the `facts_sha256` and `snapshot_key`, and a notes prefix naming the definition, the dataset and **"AUTOMATED EVIDENCE ONLY"**.
- **Preserved unchanged** (SHA-256 verified):
  - the 10 lq-0.2 records (`…T113623*`);
  - one record saved from the viewer under lq-0.3, `2026-06-09_20261013T125950565972.json`. It has an empty verdict and no notes, so **it is not a sign-off**.
- **Viewer limitation (not changed):** the "✓ reviewed" marks in the day list don't distinguish versions, so they now reflect any saved record.

## 6 · Issues affecting causal correctness or candidate readiness

- **Causal correctness:** none found.
- **Readiness:**
  1. **No owner visual approval yet.** The Phase 1 exit requires it, and this pass had no browser access at all.
  2. **O-3, regime-0.1 "ranging" is rare by rule** and is still open. Accept it as descriptive, or define regime-0.2.
  3. **Master plan item 1.6, FVG/order-block facts, is not built.** The lq candidate contexts use POIs (`CTX_POI`, confluence), so candidate research that needs them is not possible yet. The owner may defer 1.6 or require it for the Phase 1 exit.

## 7 · Verdict

**Observer Phase 1 exit: BLOCKED.** The facts are tested, time-correct and reproducible, but they are **not yet visually approved by the owner**. Items 2 and 3 above also need an owner decision.
