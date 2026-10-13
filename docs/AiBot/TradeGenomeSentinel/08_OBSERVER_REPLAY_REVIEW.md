# 08 · Observer 10-day replay review — evidence

Date: 2026-10-13 · Reviewer: Claude (evidence pass) · **Owner sign-off is still required** (master plan Phase 1 exit
condition: the owner agrees the facts match the charts).

Inputs reviewed:
- Snapshot `snapshot_lq-0.2_regime-0.1_1a0025365383.json`, loaded in MySQL: dataset `1bc363b5ff5c`, snapshot key `abeb1305ee15360c`, `lq-0.2` / `regime-0.1`.
- Candles: CoinDCX XAU-USDT only.

Review records were saved through the viewer's own **Save review** path. They are the ten
`storage/bot-sentinel/reviews/<date>_20261013T113623*.json` files, each prefixed "[Reviewer: Claude …]".

Facts describe the market. Nothing here is a signal, a candidate or an edge claim.

## 1 · Method

1. **Candle-level evidence check, independent of the fact code:**
   - every 1H/4H level is a k = 2 pivot, at the pivot extreme, confirmed at the close of pivot + 2;
   - every take falls on the first open-market 1M bar ≥ 1 tick beyond;
   - sweep vs run follow the 3 judging 15M closes;
   - `sweep_extreme` is the 1M extreme from take to sweep;
   - `sweep_failed` falls on the first later 15M close beyond that extreme;
   - every pool's price is its extreme member, its confirmation is the newest member's, and every member lies within T of the newest;
   - no event falls before its fact's confirmation.

   Scope: **all 2,013 facts and 4,923 events, 1,103 sweeps re-derived. Result: 0 mismatches.**
2. **Visual inspection** of all 10 days in the viewer, at 15M (04-16 at 1H), with the replay time at the end of each day.
3. **Replay-boundary test in the running page:**
   - Each fact confirmed on the day was selected, with the replay time set 1 s before its confirmation and then at it.
   - Each of its events was checked at 1 s before and at its event time.
   - Scope: 121 facts and 124 events across the 10 days, **0 failures**. Nothing is visible early, and everything is visible on time.
4. **Data quality** per day: open minutes, invalid minutes, flat bars, the largest 1M ranges, and a raw-print check of suspicious spikes, including volume.

## 2 · Day by day

| Day (UTC) | Inspected | Verdict saved | Findings |
|---|---|---|---|
| 2026-02-19 | ✅ visual + evidence | match | Levels on pivots; pools 4962.30 / 5024.54 plausible. |
| 2026-02-20 | ✅ | match | One-way day. All 12 sweeps later failed: 7 within 150–270 min, 3 only after 23–24 days (O-2). |
| 2026-03-03 | ✅ | match | Buy-side levels on swing highs; PDL = day low. |
| 2026-03-09 | ✅ | match | DST handled: reopen at 22:00 UTC, PDH/PDL confirm at 21:00. Reopen minute traded 4,761 units up to 5193.82 (a real print) and pools with the 03-05 highs (O-4). |
| 2026-03-23 | ✅ | match | Swing low 4124.10 = day low. Large 1M bars consistent with the move. |
| 2026-03-27 | ✅ | match | Outage day: 0 invalid minutes; Friday close respected. |
| 2026-04-03 | ✅ | **minor** (levels, pools, PDH/PDL, regime ticked) | **D-1**: Good Friday treated as a full trading day. |
| 2026-04-13 | ✅ | match | 0 invalid minutes after the weekend gap; T/S/F markers match the 15M closes. |
| 2026-04-16 | ✅ | match | 1H ranging in 13 of 23 bars, matching the visible box. |
| 2026-06-09 | ✅ | match | 18 sweeps: 9 failed within 30 min, 9 after 405 min to about 8 days. PDH spike 4366.58 is a real 4-minute move (2.4–2.9k volume per minute). |

## 3 · Confirmed defect

**D-1 · Good Friday (2026-04-03) is treated as a normal trading day. Severity: material, but limited to one day in the dataset.**
- **Layer:** session calendar → fact generation (PDH/PDL, swings, pools) and regime.
- **Expected:** a session with almost no price discovery does not replace the previous real day's PDH/PDL, and does not produce structural swing levels.
- **Observed:**
  - The day's range is 11.38, or 11% of the 100.91 median. It is the only day after the cut below 35% of the median range; Presidents' Day, Memorial Day, Juneteenth and Labor Day all moved normally.
  - Thursday 04-02's real PDH/PDL, 4794.47 and 4557.60 (facts `4b0e312bd4be3949` and `6910ac63a8a1827e`), expired at 04-03 21:00 UTC. They were replaced by 4678.57 and 4667.19 (`1fc828e74d24622d` and `00dd640cbe71a4cc`).
  - The new PDL was taken at **04-05 22:01 UTC, the first minute after the reopen**, and ran. The PDH was taken at 04-06 07:53 and ran.
  - The flat tape also produced:
    - five 1H levels and two 4H levels;
    - two 1H pools (`c7634ce27cf90540` and `39d60d89458136c4`);
    - sweeps on 3–5 point moves;
    - trending/transition regime labels, with 15M ATR at 1.25.
- **Reproduce:** in the viewer, open 2026-04-03 at 15M and select the PDL 4667.19 row. Then open 2026-04-06 and step from the open.
- **Fix path (not done; it is a definition change that needs the owner):** an `lq-0.3` calendar amendment marking Good Friday as a closed or thin session, then a re-run.
  - *Correction 2026-10-13:* this line first pointed to the `lq-0.1` `thin_market` flag in `01_DEFINITIONS.md` §1.11. That flag only covers anchors inside closed windows, and `lq-0.2` §1.1 **retired** it in favour of omitting closed windows from the series.
  - So no existing rule covers a thin open-market day. The options are set out in the lq-0.3 stop report.

## 4 · Observations (evidence, not defects)

- **O-1 · Pools.**
  - 137 pools have 2 members, 7 have 3 and 1 has 4.
  - Every member lies within T of the newest member, as the spec requires. But in multi-member pools the members can differ from each other by up to 1.46 T, because T is measured only against the newest member.
  - Member spans: median 9 h, maximum 628 h (a 4H pool).
  - None of the pools seen on the 10 days looked misleading.
- **O-2 · `sweep_failed` has no time limit** (spec §1.5, marked F).
  - 1,048 of 1,103 sweeps (95%) eventually fail. The median time to fail is 2.5 h, but 121 failures came more than 72 h later, and some 23 days later.
  - A "failed sweep" weeks later is just price exceeding an old extreme.
  - The timing is correct per the spec. The meaning is weak for a fact-level state; the candidate layer's 8-bar context window bounds it there.
  - Decide whether the fact-level event needs a horizon in `lq-0.3`.
- **O-3 · Regime-0.1 "ranging" is rare** (15M 3.6%, 1H 5.0%, 4H 2.5%).
  - The cause is the rule, not a bug. The close sits inside the latest swing high/low on about 63% of bars, but a structure break occurs every 9–10 bars (median), so a 20-bar window with no break exists only about 4–9% of the time.
  - In sideways markets the label alternates between transition_up and transition_down instead of reading as ranging.
  - Together with the holiday labels in D-1, `regime-0.1` should not be used as a research input until `regime-0.2`.
- **O-4 · Weekend-reopen and news spikes are real prints** (03-09 22:00 UTC, 06-09 13:49 UTC; high volume, multi-minute) and are correctly used as levels. No source-data defects were found on the 10 days: 0 invalid open-market minutes and at most 1 flat bar per day.

## 5 · Readiness

- **Liquidity facts (`lq-0.2`):** mechanically correct and point-in-time safe. They are **not yet ready** for candidate research, for two reasons:
  - D-1 must be decided, because candidates consume PDH/PDL and sweeps, and 04-06 is affected;
  - the owner must sign off the review, which is the Phase 1 exit condition.
- **Regime (`regime-0.1`):** not ready as an input (O-3, D-1).

**Next action:** the owner reviews D-1 and O-2 in the viewer and decides the `lq-0.3` amendment (Good Friday as a closed or thin session, plus an optional horizon on `sweep_failed`). The facts are then re-run and re-loaded.

## 6 · Resolution of D-1 (2026-10-13)

The owner approved option A. `lq-0.3` (`01_DEFINITIONS_LQ_0_3.md`) closes the Good Friday trading day and classifies it `thin_market`.

**Data:**
- New snapshot `storage/bot-sentinel/observer/ace688d457f7/snapshot_lq-0.3_regime-0.1_39860e65c187.json`, loaded as dataset `ace688d457f7` alongside `lq-0.2` (`1bc363b5ff5c`, unchanged).
- Monday 04-06 now uses Thursday's PDH/PDL 4794.47 / 4557.60. Neither was taken; both expired at Monday's close.

**Content diff, lq-0.2 → lq-0.3:**
- 2,013 → 2,002 facts. 13 were removed:
  - 10 anchored on or confirmed inside the closure, including the 04-03 PDH/PDL;
  - 3 pools built from those.
- 2 were added:
  - a Thursday 1H pivot (4677.39) now confirmed after the reopen;
  - a 4H pool (4612.13), which forms because ATR without the flat Good Friday bars raises T from 5.29 to 6.19 against a member gap of 6.01.
- 23 facts have changed events:
  - expiries move later because closed bars no longer age facts;
  - Thursday's PDH/PDL expire at 04-06 21:00;
  - 2 levels are now pooled.
- 47 pools have changed ATR/tolerance values.
- Regime: 121 rows removed (92 15M, 23 1H, 6 4H) and only later rows differ.

**Point in time:** nothing before the closure start (04-02 21:00 UTC) changed. That covers facts, events and regime.
