# TradeGenome Sentinel — Stage 2.2: Data-Quality Gate under `lq-0.2`

Generated 2026-10-13 · spec `01_DEFINITIONS_LQ_0_2.md` · machine report
`storage/bot-sentinel/reports/lq-0.2/stage2_2_20261013_075216/gate.json`
(sha256 `0dc7ce9ce525d27baa6961bbdf1605c1e41faf55d02816f00fec7d713ef65356`).

The `lq-0.1` reports (`02_…`, `02_1_…`) and their machine outputs are preserved unchanged.

## Verdict: **BLOCKED — DQ-7 fails in development (12.50%)**

Every other check passes.

**The one cause:** the history cut leaves too little warm-up for the **4H fact set** to be complete before development
begins.
- Under lq-0.2 a 4H level, pool or POI can be active for 120 session bars, and needs 15 + 2 bars to qualify.
- So decisions cannot know their full 4H context until 137 session 4H bars after the cut: **2026-02-18 16:00 UTC**.
- Development opens on 2026-02-01 (IST).

No threshold was relaxed and no period was moved. That choice is the owner's (§4).

---

## 1 · Check status

| DQ | Status | Evidence |
|---|---|---|
| DQ-1 Identity | **Passed** | §2 |
| DQ-2 1M integrity | **Passed** | After the cut: 380,140 valid 1M bars and 0 missing open-market minutes. The 4 missing minutes are all in the weekend closure (04-12 18:38, 06-20 22:15, 07-11 20:52, 07-11 21:51 UTC), so they are not inputs. 38 exact duplicates were dropped; 0 rows excluded. |
| DQ-3 15M mismatches | **Passed** | All 26 open-signature mismatches are before the cut. The 27 March outage (explained: native-side) is the only remaining input. |
| DQ-4 Native parity | **Passed** | Same. 136 open-signature rows (all timeframes) are before the cut. One non-material 5M row (2026-01-19 22:35) is in a daily-break bucket, so not an input. The 5 outage rows are explained. **Unexplained material inputs: 0.** No native 3M exists (HTTP 400), recorded. |
| DQ-5 Session series | **Passed** | §3. Every entry is at/after the cut; 0 invalid entries on any timeframe; 227 mixed 4H entries (all opening 20:00 UTC) |
| DQ-6 Volume | **Passed (reported)** | Unchanged from Stage 2; volume unused |
| DQ-7 Exclusion ≤ 2% | **Failed** | Development 12.50% of open-market decisions (8.54% of all). Validation 0.00%. §4. |
| DQ-8 Closed windows | **Passed** | Adopted by the owner. After-cut evidence (median 1M range): EST open 2.73 / weekend 0.52 / daily break 1.02; EDT open 1.62 / weekend **0.01** / daily break 0.21 |
| DQ-9 Never fabricate | **Passed** | Coach cache sha256 unchanged; every session entry is the identical aggregation object (no bar created) |

---

## 2 · Dataset identity (with the cut)

| Field | Value |
|---|---|
| **lq02_dataset_id** | **`1bc363b5ff5c`** |
| definition | `lq-0.2` |
| source_dataset_id | `fc03190649f0` |
| `xau_usdt_1m.json` | 43,534,706 B · `58fa3a120a90eb09876dad650e83352fad5292c40372b86e55e39547dad59670` |
| `xau_usdt_15m.json` | 2,931,729 B · `3ed70e26ec12fe0948b055a59a4bbb415e653e9729dd7b0e968e4aa434d5ba9b` |
| history_start_utc | `2026-01-19T12:00:00+00:00` (owner decision; reason recorded in `gate.json`) |
| session calendar | America/New_York · `tzdata 2026.5` · weekend Fri 17:00 → Sun 18:00 · daily break Mon–Thu 17:00 → 18:00 |

---

## 3 · Session series (from the cut to the data end, 2026-10-10 11:44 UTC)

| TF | Entries | Omitted closed buckets | Mixed | Invalid |
|---|---|---|---|---|
| 1M | 261,420 | 118,724 | 0 | 0 |
| 3M | 87,140 | 39,574 | 0 | 0 |
| 5M | 52,284 | 23,744 | 0 | 0 |
| 15M | 17,428 | 7,914 | 0 | 0 |
| 1H | 4,357 | 1,978 | 0 | 0 |
| 4H | 1,174 | 409 | 227 (20:00 UTC) | 0 |

The four missing minutes sit in omitted buckets, so lq-0.2 has **no resets** after the history start.

---

## 4 · DQ-7: evaluability (data, indicator and history-dependent, counted together)

Decision instants are every 3M close. Closed-window instants are WAIT by rule: they are counted in the "all"
denominator only, never as unevaluable.

| Period | All instants | Open-market | Unevaluable | % of open-market | % of all | ≤ 2%? | Reasons |
|---|---|---|---|---|---|---|---|
| Warm-up (cut → 02-01 IST) | 5,890 | 4,339 | 4,339 | 100.00 | 73.67 | (not gated) | Every requirement in turn (below) |
| **Development** | 68,640 | 46,871 | **5,860** | **12.50** | **8.54** | **No** | `HTF_FACTS_INCOMPLETE_4H` only, 5,860 |
| **Validation** | 25,920 | 17,529 | **0** | **0.00** | **0.00** | Yes | — |
| Holdout (quality only) | 26,264 | 18,400 | 0 | 0.00 | 0.00 | — | — |

**Development runs:** 13 daily runs of open-market instants, from the first session after development opens
(**2026-02-01 23:00 UTC**) through **2026-02-18 15:57 UTC**. After that instant, every development and validation
decision is evaluable. The exact instants are in `gate.json` → `DQ-7.periods.development.instants_utc`.

### 4.1 Measured initialisation milestones

These are measured, not assumed.

| Requirement | Ready at (UTC) | Session bars after the cut |
|---|---|---|
| ATR warm-up 3M | 2026-01-19 12:48 | 16 |
| ATR warm-up 5M | 2026-01-19 13:20 | 16 |
| EMA5 warm-up 15M | 2026-01-20 01:30 | 50 |
| Previous complete trading day | first decisions of trading day 2026-01-21 | — |
| **4H structure state known** | **2026-01-23 20:00** | First up-break 01-22 20:00 → `{BULLISH, TRANSITION_UP}`; second up-break 01-23 20:00 → `{BULLISH}` |
| 1H fact set complete | 2026-01-27 11:00 | 137 |
| **4H fact set complete** | **2026-02-18 16:00** | 137 |

The "about 73 4H bars" from Stage 2.1 was **not** sufficient: the 4H fact set needs 137 session 4H bars, and the cut
gives 73 before development. The 4H state alone would have been ready in time (2026-01-23).

### 4.2 What would resolve it (owner decision; nothing activated)

| Option | Effect | Nature |
|---|---|---|
| **A. Start development at or after 2026-02-18 16:00 UTC**, e.g. 2026-02-19 00:00 IST | Development 0% unevaluable on the current measurements; it shortens by about 18 days (≈ 12%). Validation and holdout unchanged. | Period change (P32 was a provisional default). Thresholds and strategy unchanged. |
| B. Shorten the 4H maximum age (P5) or POI age | Earlier completeness | **Strategy parameter change.** It would need its own version and justification, not a data fix. |
| C. Treat the incomplete fact set as WAIT instead of unevaluable | 0% | **Relaxes the evaluability rule.** Not recommended. |

**Recommendation: Option A.** It is the only one that changes neither the strategy nor the gate's strictness.

---

## 5 · Implementation summary

**New:**

| Path | What |
|---|---|
| `bots/tradegenome_sentinel/data/session_series.py` | Session series per timeframe: history cut, closed-bucket omission, mixed flag, invalid entries; `upto(t)` |
| `bots/tradegenome_sentinel/state/indicators.py` | ATR (Wilder 14, as of the previous entry) and EMA5 over session series, restarting at invalid entries |
| `bots/tradegenome_sentinel/state/swings.py` | k = 2 swing confirmation over session series, `confirmed_at` = close of i + k |
| `bots/tradegenome_sentinel/state/structure.py` | Set-valued structure state, references from the current run, reset and ambiguous events |
| `bots/tradegenome_sentinel/state/lifecycle.py` | Lifecycle timing for a given level or zone: taken / touched / invalidated / age / open-market minutes, with `gap` outcomes |
| `bots/tradegenome_sentinel/data/gate_lq02.py` | lq-0.2 identity, DQ-1 … DQ-9, evaluability per decision, exact-ratio 2% test |
| `__main__.py` | `gate-lq02` command |

**Scope boundary:** the `state/` package implements the history rules the owner required to be explicit and tested.
It selects **no** levels, pools, FVGs, OBs, POIs, contexts or setups, and computes no outcomes. Those remain Stage 3.

**Unchanged:**
- `01_DEFINITIONS.md` and all lq-0.1 reports and code paths (`gate.py`, `propagation.py`, `resolution.py`).
- The coach and its cache.
- All raw and native data.
- No new dependency. `tzdata 2026.5` was already installed in Stage 2.1.

### Tests

Command: `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`
→ **101 passed**. That is 82 earlier, plus 19 new in `test_sentinel_lq02.py`.

| Requirement | Test(s) |
|---|---|
| Indicator continuity across scheduled closures | `test_indicators_continue_across_a_scheduled_closure_and_ignore_weekend_prices` |
| Strict invalidation after an open-market missing bar | `test_open_market_missing_minute_invalidates_and_restarts_everything`, `test_structure_resets_at_an_invalid_entry` |
| Mixed open/closed buckets | `test_mixed_4h_bucket_is_an_ordinary_input_built_from_all_its_minutes`, `test_a_missing_minute_in_the_closed_part_of_a_mixed_bucket_invalidates_it` |
| Levels crossed during closures; first-open-minute taken; both sides of each boundary | `test_level_crossed_during_a_closure_is_taken_at_the_first_open_minute_still_beyond` (×2), `test_take_boundaries_at_the_friday_close_and_sunday_reopen` |
| POI touch, invalidation, expiry/age, window across closures | `test_poi_touch_invalidation_age_and_window_across_a_closure` |
| Structure-state and swing-confirmation causality | `test_swing_confirmed_only_at_the_close_of_bar_i_plus_k`, `test_plateau_gives_one_pivot_at_its_rightmost_bar`, `test_state_is_a_set_until_two_breaks_agree`, `test_up_then_down_stays_ambiguous_then_resolves`, `test_structure_and_indicators_are_truncation_invariant` |
| January history-cut isolation | `test_history_cut_isolation` (tampered pre-cut data → identical series, ATR, structure) |
| No future data, no synthetic prices | `test_upto_exposes_only_closed_entries_and_bars_are_the_aggregation_objects` |
| DST transitions and exact session boundaries | `test_closed_buckets_are_omitted_and_open_ones_kept_including_dst_boundaries` + 24 tests in `test_sentinel_sessions.py` |
| Exclusion counts, denominators, the 2% gate (exact ratio) | `test_exclusion_counts_denominators_and_the_two_percent_gate`, `test_evaluability_counts_the_htf_fact_set_and_state_requirements` |

**Reproduce** (about 80 s):

```
bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'E:/laragon/www/tradegenome'); from bots.tradegenome_sentinel.data.__main__ import main; main(['gate-lq02'])"
```

---

## 6 · Remaining uncertainties

- **US exchange holidays and early closes** are not in the calendar. The history-start day itself (2026-01-19) was
  Martin Luther King Jr. Day.
- **Mixed 4H buckets** carry closed-minute prices by rule.
- **The fact-set completeness bound (137 bars)** is conservative: it assumes any earlier fact *could* still be active.
  Stage 3 can measure how often a missing fact would actually have mattered, but only as a report, not as a reason to
  relax this gate.
- **The January open discrepancy** remains unexplained. It is isolated by the cut, not resolved.

**Stopped here. Stage 3 awaits explicit owner approval.**
