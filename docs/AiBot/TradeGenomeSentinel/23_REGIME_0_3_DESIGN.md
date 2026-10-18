# 23 · regime-0.3 design — regime coverage for 1D, 30M and 5M (Phase B, design only)

**Status:** DESIGN + REGRESSION PINS ONLY (2026-10-16). Nothing in this document is implemented. `facts/regime.py`,
snapshots, the DB, the live source and the viewer are unchanged. The owner approved Phase B *design and test
preparation*; the implementation needs a separate approval after the blockers in §8 are settled.

**Context:** the viewer's multi-timeframe panel (Phase A, `viewer/static/mtf.js`) shows eight timeframes but only
4H / 1H / 15M carry regime data, because `regime-0.2` labels only those. This note proposes `regime-0.3`: the
**unchanged** `regime-0.2` rules applied to three more timeframes, for display context only.

Throughout: **[verified]** = read in the code or measured on 2026-10-16; **[proposed]** = not built, not validated.

---

## 1 · Scope and exclusions

**[proposed] In scope**
- `regime-0.3` = the `regime-0.2` classifier (`facts/regime.py::regime(series, REGIME_02)`), byte-for-byte the same
  rules and constants (`RANGE_BARS=20`, `VOL_LOOKBACK=100`, `LOW_PCT=0.20`, `HIGH_PCT=0.80`, `TWO_WAY_ATR=1.5`,
  ATR 14), evaluated over **1D, 4H, 1H, 30M, 15M, 5M**.
- For 4H / 1H / 15M, `regime-0.3` rows must be **identical** to `regime-0.2` rows (test T-3).
- Consumer: the viewer panel only.

**Explicit exclusions**
- **3M and 1M stay chart-only.** No regime is computed for them in regime-0.3 (with `RANGE_BARS=20` a 1M label covers
  20 minutes; measured cost in §6). They remain "not available" rows in the panel.
- No rule, threshold or constant change. A different rule is a different version, not regime-0.3.
- The opportunity engine (eng-0.2), P4 modules (`modules/common.py::regime_labels` reads **15M and 1H** only), the
  P4/P5/P6 ledgers and evidence, the simulator, the oracle and the sr-0.3 work keep reading `regime-0.2`. Nothing
  outside the viewer reads regime-0.3.
- The 4H + 1H + 15M alignment summary does not change (§5).

## 2 · Candle aggregation and boundaries

**[verified] Today**
- `data/bars.py::Timeframe` has M1, M3, M5, M15, H1, H4 only. **There is no M30 and no D1.** `Timeframe.label` would
  render 1440 minutes as `24H`, not `1D`.
- Buckets are **epoch-aligned UTC** (`bars.py::bucket_open`). `data/aggregate.py::aggregate` builds a bucket **only if
  every 1M minute is present**; otherwise it records it as `Incomplete` (LEADING / TRAILING / MISSING) and no bar exists.
- `data/session_series.py::build` omits buckets wholly inside a closed window (`data/sessions.py::bar_closed`) and
  keeps every other bucket as an entry: a valid bar, or an INVALID marker (never filled or bridged). `mixed` marks a
  bucket holding open and closed minutes.
- `bar_closed`'s docstring relies on **"a bucket of at most 4 h"**: checking only the first and last minute is exact
  for buckets ≤ 4 h. A 24 h bucket is outside that proof.
- Two different "day" conventions already exist:
  - the **analysis day**, 05:30 IST → 05:30 IST (= the UTC day), used by the viewer's sessions overlay
    (`viewer/static/sessions.js` `ANALYSIS_DAY`) and identical to an epoch-aligned 1440-minute bucket;
  - the **trading day**, 18:00 → 17:00 New York (DST-aware), used by PDH/PDL facts
    (`facts/liquidity.py::previous_day_levels`, `data/sessions.py::trading_day`).

**[proposed]**
- **30M:** add `Timeframe.M30` (30 minutes, epoch-aligned). Closed windows start and end on whole hours, so a 30M
  bucket is never mixed; the ≤ 4 h proof holds. Low risk.
- **5M:** already exists and is aggregated; it only needs adding to the regime coverage.
- **1D:** needs `Timeframe.D1` **and an owner decision (blocker B-1)** on the bucket:
  - *Option A, analysis day (05:30 IST = UTC day):* epoch-aligned, so the existing aggregation works unchanged. But
    with the current calendar, the Sunday UTC day is ~22 h of weekend plus ~2 h of session (a stub bar, `mixed`), and
    Friday ends at the weekly close. Daily bars would not match PDH/PDL days. `bar_closed` must be re-proved or
    generalised for 24 h buckets.
  - *Option B, trading day (18:00 → 17:00 New York):* matches PDH/PDL and the conventional gold daily candle; no
    weekend stub bars. Not epoch-aligned and shifts with US DST, so it needs a new, calendar-driven aggregation path
    (built from session minutes, like `previous_day_levels`) instead of `aggregate()`.
  - Recommendation: **Option B**, because it agrees with the existing 1D facts. The owner brief mentioned the
    05:30 IST boundary; that is the *display* day today, and this choice is the owner's.

## 3 · Closed-candle-only semantics

**[verified]** A regime row is emitted per valid session entry at the bar's **close** (`RegimeRow.at = closes_at`)
and uses only data up to that close. Regime-0.2 output is truncation-invariant
(`tests/test_sentinel_lq05.py::test_zone_facts_and_regime_02_are_truncation_invariant`). Unfinished live candles are
display-only and never fact inputs (`live/source.py`, viewer `unfinished()`). The viewer reads only rows with
`at <= replay time` (`mtf.js::known`).

**[proposed]** Unchanged for every new timeframe. A forming 1D / 30M / 5M bucket produces no row until it closes;
the panel keeps showing the last closed row with its "next close" time.

## 4 · Warm-up, missing data, stale data, unknown volatility

**[verified]** Runs are split at **every invalid entry** (`state/indicators.py::segments`). Within a run, ATR needs 14
true ranges (15 bars); volatility needs **100 prior ATR values of the same run**, otherwise `unknown`. Structure
needs confirmed swings (`SWING_K=2`), otherwise label `unknown`. History starts 2026-01-19 12:00 UTC
(`session_series.py::HISTORY_START`).

**[proposed / expected consequences, not measured on real data]**
- **5M / 30M:** one missing 1M minute invalidates the bucket and restarts the run. The run lengths available on real
  data are **not measured yet** (blocker B-2).
- **1D:** a daily bucket is invalid if **any** of its ~1,380 open minutes is missing, and each invalid day restarts
  ATR (15 days) and volatility (100 days). Since history starts 2026-01-19, daily volatility can be known only after
  ~100 consecutive valid daily bars; it may stay `unknown` for most or all of the history. That is shown honestly as
  "vol unknown", never estimated.
- **Stale:** the panel's existing rules apply unchanged: a newer closed bar without a label, or a degraded Live
  feed, marks the row stale (`mtf.js::row`).

**[measured 2026-10-16, B-2]** Read-only count on the gated 1M cache (`storage/bot-backtest/xau_usdt_1m.json`,
394,644 minutes, data to 2026-10-10 11:43 UTC, history start 2026-01-19 12:00 UTC, lq-0.5 calendar). The cache
reproduces the snapshot's entry counts exactly (15M 17,336 · 1H 4,334 · 4H 1,168), so it is the evidence data.
"Vol known" = bars after the first 115 (ATR 15 + 100 prior values) of each valid run.

| Timeframe | Entries | Invalid | Runs | Longest run | Bars with vol known |
|---|---|---|---|---|---|
| 5M (production `build()`) | 52,008 | 0 | 1 | 52,008 | 51,893 |
| 30M (epoch, script) | 8,668 | 0 (0 mixed) | 1 | 8,668 | 8,553 |
| 1D option A, UTC day = 05:30 IST | 225 | 1 | 2 | 155 | 40 |
| 1D option B, trading day 18:00–17:00 NY | 188 | 0 | 1 | 188 | 73 (the last ~73 trading days, i.e. from about late June) |
| 15M / 1H / 4H (reference) | 17,336 / 4,334 / 1,168 | 0 | 1 | all | all but 115 |

Findings:
- 5M and 30M have no invalid bucket on this data, so warm-up is the only `unknown` period.
- Under option A all 225 UTC days are `mixed`, and 37 of them are Sunday stubs (e.g. 2026-03-01 has 60 open minutes,
  2026-03-08 has 120). A's single invalid day (2026-04-12) is caused by one minute missing **inside the weekend
  closed window** (18:38 UTC), which invalidates a whole daily bar and restarts its warm-up.
- Option B has 188 complete trading days and no invalid day.
- The script's 5M rule matches production `build()` exactly (cross-check passed).

Script and full JSON report: session scratchpad `b2_count.py` / `b2_report.json`. Read-only: no write to the repo,
snapshots or the DB.

## 5 · Alignment rule (unchanged)

**[verified]** `mtf.js::alignment` uses **4H, 1H and 15M only** (`MTF.REQUIRED`). Any of them missing, stale or
unknown → "Insufficient data". Ranging is neutral, never bearish. The summary names the timeframes used.

**[proposed]** Unchanged. 1D / 30M / 5M rows become informational. The "not covered" list shrinks to 3M and 1M.
Proved today: `test_alignment_summary_ignores_the_proposed_timeframes` gives identical state, title, detail and
used set when 1D / 30M / 5M carry opposing labels.

## 6 · Live performance

**[verified]** `live/source.py::LiveSource.rebuild` re-runs the **whole** pipeline from the history start on every
rebuild: merge 1M, aggregate every timeframe, build every series, all facts, and regime for each `REGIME_TFS`.
`request_rebuild` coalesces requests (one build at a time, one queued).

**[measured 2026-10-16, synthetic 46-day market, this machine]** `regime()` cost is roughly linear at ~68 µs per
entry: 4H 9 ms (204), 1H 48 ms (760), 15M 204 ms (3,040), 5M 621 ms (9,120), 3M 1,019 ms (15,200),
1M 3,109 ms (45,600).

**[estimate, not measured on real data]** The live history (2026-01-19 → now, ~270 days) is ~6× that window:
regime alone ≈ 15M 1.2 s, **5M ≈ 3.7 s**, 30M ≈ 0.6 s, 1D negligible (1M would be ≈ 18 s, one reason it stays
excluded). Adding 5M + 30M + 1D adds ≈ 4–5 s to every live rebuild, on top of today's cost.

**[proposed] Mitigation (in the implementation, measured before and after):**
1. **Recompute per timeframe only when that timeframe closes a bar:** 5M every 5 minutes, 30M every 30, 1D once a
   day, and reuse the previous rows otherwise. This is valid because regime output is truncation-invariant (§3).
2. **Bounded live window for display:** compute the new timeframes over a fixed trailing window (e.g. 30 days, or
   enough for the 100-bar volatility warm-up plus the viewer window). The display rows would then differ from a
   full-history computation only in warm-up, so the window must be stated in the row metadata.
3. A true incremental classifier (carrying structure, swings and ATR state forward) is **not** proposed. It would
   be a second implementation of the rules.

## 7 · Version isolation and reproducibility of regime-0.2

**[verified]**
- `definition.py::REGIME_VERSION` maps the liquidity definition to a regime version (lq-0.5 → `regime-0.2`).
- The snapshot is content-addressed by **facts** only: `observer.py::write` names it
  `snapshot_<definition>_<regime_version>_<facts_sha256>.json` and never overwrites an existing file.
- `sentinel_regime_labels` keys rows by `(dataset_id, version, tf, opened_at_ms)` (DDL 0010), so several versions can
  coexist. `tf` is `VARCHAR(8)`.
- The engine reads regime through `context/market_context.py` from the regime-0.2 snapshot.

**[proposed]**
- Add `REGIME_03 = "regime-0.3"` and `REGIME_03_TFS` in `facts/regime.py`. `regime(series, REGIME_03)` runs the
  regime-0.2 branch. `REGIME_TFS` and `REGIME_VERSION` stay unchanged, so every engine and evidence path keeps
  regime-0.2 by construction.
- Do **not** create a new liquidity definition (lq-0.6) for this: facts do not change.
- Produce regime-0.3 as a **separate content-addressed artifact** next to the snapshot (e.g.
  `regime_regime-0.3_<rows_sha256>.json` under the dataset folder), loaded into `sentinel_regime_labels` with
  `version='regime-0.3'`. The existing lq-0.5 snapshot file and its 22,838 regime-0.2 rows are not rewritten
  (pinned by `test_loaded_snapshot_primary_rows_are_pinned`).
- The viewer reads regime-0.3 when present, for all six timeframes, else regime-0.2 for three. Live computes both.

## 8 · Test plan, acceptance criteria, blockers

**Added now** (`bots/tradegenome_sentinel/tests/test_sentinel_regime03_prep.py`, no production change):

| ID | Test | Today |
|---|---|---|
| T-1 | `test_regime_02_primary_rows_are_pinned`: regime-0.2 4H/1H/15M on a fixed deterministic market (2026-03-02 → 04-17, lq-0.5), SHA-256 over every field incl. exact ATR string: 204 / 760 / 3,040 rows | **PASS** |
| T-2 | `test_loaded_snapshot_primary_rows_are_pinned`: the lq-0.5 snapshot's 4H/1H/15M rows (1,168 / 4,334 / 17,336 = 22,838) and only those three timeframes | **PASS** (skips if absent) |
| T-5 | `test_evaluating_an_extra_timeframe_…` and `…_first_gives_the_same_…`: regime-0.2 on 5M, before or after, leaves the 4H/1H/15M rows equal to T-1 and the input series unmutated | **PASS** |
| T-6 | `test_coverage_today_is_15m_1h_4h_…`: `REGIME_TFS == (15M, 1H, 4H)`, lq-0.5 → regime-0.2, earlier → regime-0.1; 3M/1M/5M not covered | **PASS** |
| T-7 | `test_alignment_summary_ignores_the_proposed_timeframes`: summary unchanged with opposing 1D/30M/5M rows; 3M/1M stay unavailable | **PASS** |
| T-3 | `test_pending_regime_03_reproduces_regime_02_primary_rows`: regime-0.3 4H/1H/15M == T-1 pins | **PENDING** (skip) |
| T-4 | `test_pending_regime_03_coverage_excludes_3m_and_1m`: `REGIME_03_TFS` == 1D/4H/1H/30M/15M/5M | **PENDING** (skip) |
| T-8 | `test_pending_daily_and_30m_timeframes_and_boundaries`: M30/D1 exist, labels, boundaries (asserts Option A; rewrite if B-1 picks B) | **PENDING** (skip) |

The T-1 pins were checked for sensitivity on 2026-10-16. Changing `RANGE_BARS`, `VOL_LOOKBACK` or `TWO_WAY_ATR` in
memory broke all three pins; restoring them matched again.

**Still to write with the implementation:**
- T-9: real-data equality: regime-0.3 4H/1H/15M rebuilt from the gated cache == T-2 pins (a snapshot build, so it
  needs owner approval at that time).
- T-10: closed-bar causality and truncation invariance for 1D/30M/5M (as the lq-0.5 test does for 15M/1H).
- T-11: 1D bucket boundaries across US DST changes and around the weekend / Good Friday (per B-1).
- T-12: live rebuild timing before/after, and the per-timeframe recompute cadence.
- T-13: viewer: `MTF.COVERED` from the server's regime version, and the 3M/1M rows still unavailable. The Phase A test
  asserting `notCovered == [1D, 30M, 5M, 3M, 1M]` will need its expected list changed to `[3M, 1M]`.

**Acceptance criteria**
1. T-1…T-13 pass. T-3 and T-9 show regime-0.3 4H/1H/15M rows identical to regime-0.2, every field, exact ATR.
2. The lq-0.5 snapshot and its DB rows are unchanged (T-2). The engine and P4–P6 tests are unchanged and pass.
3. Live rebuild time with regime-0.3 stays within an owner-set budget (proposal: no worse than +1 s per rebuild
   after the §6 mitigation).
4. The panel shows 1D/30M/5M rows with honest `unknown` where warm-up is not met. The summary is unchanged.

**Blockers before implementation**
- **B-1** 1D bucket definition: analysis day (05:30 IST) or trading day (18:00 → 17:00 New York). Owner decision.
- ~~**B-2** Measure real-data run lengths for 5M / 30M / 1D.~~ **Measured 2026-10-16 (§4):** 5M/30M have no invalid
  bucket. 1D volatility is known for the last ~73 trading days under option B, or 40 days under option A. The
  measurement supports option B for B-1.
- **B-3** `bar_closed` / `is_mixed` must be proved or generalised for buckets longer than 4 h (only if B-1 = A).
- **B-4** Artifact and loader for regime-0.3 (§7), and approval to build and load it; this is a snapshot-class
  operation.
- **B-5** Live cost budget (§6) and approval of the recompute cadence.

### 8.1 · Status update 2026-10-18 (appended; the table, criteria and blockers above are unchanged)

**Sources.** `29_PHASE1_CLOSURE_RECONCILIATION.md` §3.2, §6, §7 and §10, and test runs of 2026-10-18 on the working
tree. Phase 1 is **not closed** by this update.

| Test | Status 2026-10-18 | Evidence |
|---|---|---|
| T-1, T-2, T-5, T-6, T-7 | **pass** | `test_sentinel_regime03_prep.py` |
| T-3 | **pass** | `test_regime_03_reproduces_regime_02_primary_rows` (no longer skipped) |
| T-4 | **pass** | `test_regime_03_coverage_is_the_approved_set`: 5M / 15M / 30M / 1H / 4H; 1D excluded by the Gate 5 scope change |
| T-8 | **pass (30M)** · **1D deferred** | `test_30m_timeframe_and_boundaries_and_aggregated_unchanged`; the 1D part stays skipped (`test_pending_daily_timeframe`) |
| T-9 | **pass** | `test_t9_regime_03_on_the_real_gated_data_equals_the_loaded_regime_02_snapshot` |
| T-10 | **pass (5M, 30M)** · 1D deferred | **E-2**, `tests/test_sentinel_regime03_truncation.py`, **18 passed**: prefix equality at 6 synthetic cut points; future candles replaced after each cut leave earlier rows unchanged; minute-by-minute over one day for 30M; 4 development-period cut points on the gated cache |
| T-11 | **deferred** | 1D only; out of Phase 1 (CTO 2026-10-18, P1-B4) |
| T-12 | **measured; no budget set** | doc 24 §K-3 (D-8). No hard budget was set by the owner |
| T-13 | **pass** | `test_sentinel_viewer_mtf.py`: `test_eight_rows_in_three_groups_and_only_covered_timeframes_carry_a_regime`, `test_only_closed_bars_count…` |

**Acceptance criteria.**
1. T-1 … T-13 pass, except T-11 and the 1D parts of T-8 / T-10, which are deferred with 1D. T-3 and T-9 show regime-0.3
   4H/1H/15M identical to regime-0.2.
2. The lq-0.5 snapshot and its DB rows are unchanged: hash and row checks in doc 29 §11.
3. **Live budget: none set** (D-8, measurement only). The criterion's proposed +1 s budget was not adopted.
4. The panel shows covered timeframes with honest missing / stale states (viewer suites pass); 1D is not shown.

**Blockers.**

| Blocker | Status |
|---|---|
| B-1 | 1D **deferred out of Phase 1** (CTO 2026-10-18); the existing skip is retained |
| B-3 | not applicable while 1D is deferred |
| B-4 | done. Artifact `mtf_regime-0.3_struct-0.1_e05527ad0a0e.json` built; migration 0019 applied and data loaded; **Gates 6D–6F accepted** (CTO 2026-10-18, doc 24 §Q) |
| B-5 | per-timeframe recompute cadence implemented (doc 24 §I-6, §M); no budget set; verification policy **(c)** (CTO 2026-10-18) |

## 9 · 3M and 1M

**3M and 1M remain chart-only.** They are not in `REGIME_03_TFS`, no regime rows are produced or stored for them, and
the panel keeps them as "not available". Revisiting them would be a separate decision with its own rules (a 20-bar
window is 60 / 20 minutes) and its own cost (§6).
