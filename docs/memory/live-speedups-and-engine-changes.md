---
name: live-speedups-and-engine-changes
description: "Before changing a facts / regime / zone / setup RULE: the live speed-ups (doc 96 B1-B3) and which ones hold a second copy that must change too; all checked live every 15 builds"
metadata:
  type: reference
---

doc 96 speed-ups in the live viewer (3 Dec 2026). Answers never change; each is checked against the full calculation.

| Speed-up | Where | Holds a 2nd copy of a rule? | On a rule change |
|---|---|---|---|
| B1a zone series reuse | `facts/zones01_stream.py` SeriesReuse | no (same functions, less data) | follows automatically; relies on every zone / 3M bucket fitting a 4H bucket |
| B1c rejections reuse | `facts/zones01_reject.py` _Resolver(reuse=) | no | follows automatically |
| B1d setups target lookup | `setups/zone_setup.py` Targets | ordering only (shares is_candidate / beyond / fact_state with nearest_target) | change P23 in `nearest_target` (+ `target_key`); if the choice is no longer "nearest, ties by id", update Targets too |
| B3a closed / trading_day cache | `data/sessions.py` | no | auto-off if session times stop being whole hours; CME calendar only (another active calendar, doc 103, answers before the cache) |
| B3c finished liquidity lifecycles | `facts/liquidity.py` LifecycleMemo (+ live/source.py _facts) | no (same lifecycle(); keeps only TERMINAL outcomes) | follows automatically; if a NEW terminal event kind is added, add it to `TERMINAL`; if a lifecycle starts reading data after its last event, the memo is wrong (the live check catches it) |
| B3b regime-0.2 step by step | `state/resumable.py` TfScanner (+ live/source.py _regimes) | YES: a step-by-step mirror of facts/regime.py | change BOTH; only used while regime_version() == regime-0.2 |

MTF resumable store (regime-0.3 / struct parts): first build checks every part, then one part every `MTF_VERIFY_EVERY` (3) rebuilds; regime-0.4 extras one part every `observer_mtf.X_VERIFY_EVERY` (15, was 5) (owner 10 Dec 2026: the checks were most of a viewer's CPU).

Safety net: `live/source.py` compares zones, rejections, setups, liquidity facts and regime-0.2 with the full path on the first and
every 15th build (`Z01_CHECK_EVERY`); a mismatch or an error switches that speed-up off for the process and serves the
full answer in the same build (`/api/live/build` timings: zones01_reuse, setups_fast, liquidity_memo, regime02_resumable). The nightly
slow tests (04:40 IST) compare the scanners with the batch on full real history and message the ops bot on failure.
Related: [[deploy-procedure]], [[nifty-into-sentinel]].

All of them are proven exact under the NSE calendar too (doc 103 step 3, tests/test_sentinel_nse_reuse.py). Any new
process-wide cache of a calendar-dependent answer must carry `calendars.current().key` in its key (zones01 does).
