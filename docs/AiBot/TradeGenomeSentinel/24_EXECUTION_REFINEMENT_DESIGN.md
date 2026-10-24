# 24 · Execution refinement — multi-timeframe context, structure events and the entry/exit timeframe selector

**Status:** GATES 1–4 (discovery, design, test preparation, evidence), 2026-10-16. **No production code, DB, snapshot,
live or viewer change.** Gate 5 (owner approval) is required before any implementation. Builds on
`23_REGIME_0_3_DESIGN.md` (regime-0.3) and the Phase A viewer panel (`viewer/static/mtf.js`).

Tags: **[verified]** read in code or executed · **[measured]** run on real data, read-only · **[proposed]** not built.

---

## A · Architecture and design note

### A.1 Verified architecture (Gate 1)

| Layer | Files / functions | Verified behaviour |
|---|---|---|
| 1M load and hygiene | `data/loader.py::parse_rows`, `load_cache` | Duplicate rows are kept once. Conflicting, misaligned, inconsistent, unfinished (closing after download) and negative-volume rows are excluded and logged as `Issue`s. |
| Aggregation | `data/aggregate.py::aggregate` | Epoch-aligned UTC buckets for 3M/5M/15M/1H/4H. A bucket is built **only** if every 1M minute is present, otherwise `Incomplete`. |
| Session series | `data/session_series.py::build`, `data/sessions.py` | Buckets wholly in a closed window (weekend, daily break 17–18 NY, listed closed days) are omitted. Others are valid or **INVALID** entries (never filled). `mixed` flag. History start 2026-01-19 12:00 UTC. |
| Swings | `state/swings.py::swings` (k = 2) | Pivot `i`: high ≥ the 2 before and > the 2 after (mirror for lows). All 5 valid in one run. **Confirmed at the close of `i+2`.** |
| Structure | `state/structure.py::structure` | §1.3 state machine over strict-close breaks of the most recent confirmed swing per side. A reference is consumed on break. An invalid entry → RESET. Both sides at once → AMBIGUOUS. The state is a *set* until known. |
| Regime | `facts/regime.py::regime` | regime-0.2 over 15M/1H/4H (`REGIME_TFS`); uses `structure()` and ATR. |
| Liquidity / zones | `facts/liquidity.py`, `facts/zones.py` | Take/sweep/run/sweep_failed on 1H/4H levels + PDH/PDL (wick events live **here**, not in structure). |
| Engine | `modules/common.py`, `context/market_context.py` | Reads regime-0.2 15M + 1H labels and structure states. Untouched by this work. |
| Live | `live/source.py::LiveSource.merged_m1`, `rebuild`; `live/feed.py` | Merge precedence: gated cache > MySQL archive > live feed, never overwriting (conflicts counted, not applied). Live minutes become final 20 s after close (`SETTLE_SECONDS`). **Every rebuild recomputes the whole pipeline from the history start** for 1M/3M/5M/15M/1H/4H series. |
| Viewer | `viewer/server.py`, `viewer/static/app.js`, `mtf.js` | 6 native chart timeframes plus display-only derived ones (30M default). Regime panel with Phase A states. |
| Definitions | `docs/…/01_DEFINITIONS.md` §1.1–1.3, `definition.py` | **Swings, BOS and CHoCH are already defined** (§1.3 table). MSS, wick attempts as structure events, failed breaks and provisional swings are **not defined**. |

Separate system, not used here: the Laravel `app/Domain/MarketData/Structure` PHP engine (its own BOS/CHoCH).
Sentinel's §1.3 was derived from it (`00_STAGE0_ARCHITECTURE_AUDIT.md`).

### A.2 Confirmed limitations

1. Structure events (BOS/CHoCH) exist only implicitly as state transitions. There is no labelled event stream and no
   per-timeframe output for 1M/3M/5M; they are not stored or served.
2. There is no MSS, no wick-attempt structure event, no failed-break event and no provisional swing.
3. regime covers only 15M/1H/4H. 30M has no `Timeframe`. 1D is deferred (B-1).
4. Live recomputes everything every rebuild (cost §G/§J).
5. **Spec vs code nuance [verified]:** §1.3's "UNKNOWN" row is implemented as a *set* of possible states (lq-0.2 §1.3
   history rules), so the first break after a start or reset is not labelled by the table. The classifier must say
   how such breaks are named (§C.3).

### A.3 Proposed architecture (responsibilities)

```
1M cache/archive/feed ─▶ loader hygiene ─▶ aggregate (3M,5M,15M,30M*,1H,4H) ─▶ session series
                                                                     │
          ┌──────────────────────────────────────────────────────────┼──────────────────────┐
          ▼                                                          ▼                      ▼
  regime-0.3 (display)                                  structure (existing, unchanged)   regime-0.2 (frozen,
  4H/1H/30M/15M/5M = regime-0.2 rules                    ─▶ structure_events (NEW, pure)    engine + evidence)
  [23_ doc]                                                 BOS/CHoCH/MSS/attempt/failed
          │                                                 on 1M/3M/5M/15M
          ▼                                                          ▼
  viewer context panel (primary = 4H+1H+15M, unchanged)   execution panel: entry/exit TF selector
                                                           (display-only filter, no orders)
```

- **Regime engine:** directional *context* (labels per bar). No change for 4H/1H/15M. Adds 30M/5M (regime-0.3).
- **Structure-event classifier (new, pure):** names the breaks that `structure()` already produces, and adds wick
  attempts and failed breaks. It never changes `structure()` or its states.
- **Selector (new, viewer):** chooses which timeframes' events are *shown* for entry and exit refinement. It never
  changes calculations or history.
- **Replay and live** use the same pure functions on the same completed-candle series. The execution side stays
  display-only.

## B · Timeframe responsibility matrix

| TF | Role | Regime | Structure events | Status / source |
|---|---|---|---|---|
| 1D | Context (deferred) | — | — | Deferred: B-1 day boundary |
| 4H | Primary context | regime-0.2 (frozen) | not shown in execution panel | existing |
| 1H | Primary context | regime-0.2 (frozen) | — | existing |
| 30M | Intermediate context | **regime-0.3** | — | needs `Timeframe.M30` |
| 15M | Primary context + setup | regime-0.2 (frozen) | BOS/CHoCH/MSS (exit option) | regime existing; events new |
| 5M | Setup / entry refinement | **regime-0.3** | BOS/CHoCH/MSS/attempt/failed | events new |
| 3M | Short-term structure | — (no regime) | BOS/CHoCH/MSS/attempt/failed | events new |
| 1M | Short-term structure | — (no regime) | BOS/CHoCH/MSS/attempt/failed | events new |

The primary alignment stays **4H + 1H + 15M** (`mtf.js::REQUIRED`). Other timeframes are reported **beside** it,
including disagreement (§E.4). A short-term event never changes a higher-timeframe label.

## C · Market-structure event specification

### C.1 Swings [verified, unchanged] and provisional swings [proposed]
- **Swing high** at entry `i`: `high_i ≥ high` of the 2 entries before and `>` the 2 after (low mirrored). All 5 entries
  are valid, in one run. **Confirmed** at the close of `i+2`. `formed_at` = pivot open; `confirmed_at` = `i+2` close.
- **Provisional swing [proposed, D-5]:** a pivot candidate with fewer than 2 bars after it (it satisfies the left
  side and is the extreme so far). Status `provisional`. It is **never** a reference, never an event and never stored
  as confirmed. It disappears or becomes confirmed. It is a viewer hint only.

### C.2 HH / HL / LH / LL [proposed, derived]
Each confirmed swing high compared with the previous confirmed swing high **in the same run**: higher → HH, lower or
equal → LH (lows: HL / LL, equal → HL). These are descriptive labels on swings, not breaks or trend inputs.

### C.3 Breaks: BOS, CHoCH, MSS [§1.3 verified + proposed naming]
- **Break [verified]:** a completed bar closes **strictly beyond** the current reference (`close > H` / `close < L`).
  `confirmed_at` = that close. The reference is consumed; the next confirmed swing on that side becomes the new one.
- **Labels from the §1.3 table,** using the state set before the break:

| Before | Up break | Down break |
|---|---|---|
| BULLISH | BOS↑ | CHoCH↓ |
| BEARISH | CHoCH↑ | BOS↓ |
| TRANSITION_UP | BOS↑ `transition_confirmed` | BOS↓ `failed_choch` |
| TRANSITION_DOWN | BOS↑ `failed_choch` | BOS↓ `transition_confirmed` |
| not yet known (set) | the label is assigned if every member of the set gives the same base label (BOS/CHoCH); the qualifier only if the set has one member; otherwise `BOS (initial)`. After a reset → `initial`. | same |

- **MSS [proposed, owner decision D-2]**. The options:
  - (a) **Recommended:** MSS = the `transition_confirmed` BOS, i.e. the CHoCH was followed by a break in the same
    direction, so the reversal is established on that timeframe. Measured 1M frequency is about half the CHoCH count
    (§K).
  - (b) MSS = CHoCH whose break bar meets the existing displacement rule (01_DEFINITIONS §1.6 P14: range ≥ 1.0 × ATR
    and body ≥ 0.5 × range).
  - (c) MSS as a synonym of CHoCH (not recommended: adds a name, no information).

  Under (a) the worked example's 08:25 break is MSS↓ (§C.6).
- **AMBIGUOUS [verified]:** one bar closes beyond both references. No label; state resets to unknown.
- **Bullish / bearish structure:** the known state BULLISH / BEARISH. TRANSITION_* = "changing". A set of more than one
  member = "not yet known".

### C.4 Wick penetration [proposed]
- **attempt:** a completed bar trades beyond the active reference (`high > H`) but does **not** close strictly
  beyond it (`close ≤ H`). The reference is **not** consumed; there is no state change. It is recorded at most **once
  per reference per bar**. A close exactly at the level is an attempt, not a break.

### C.5 False breakout [proposed, D-4]
- **break_failed:** after a break of reference `R` at bar `b`, a completed bar within the next `N` bars of that
  timeframe closes back on the other side of `R` (`close < R` after BOS↑). It is recorded once per break; the state
  is unchanged (the state machine stays §1.3). Proposal: `N = 3`.

### C.6 Worked example (1M, 2026-04-14, verified on the production detector)
Pivots of closes 100→110→105→115→108→118→104→112→100→109→103→113→99, 3 bars per leg, wicks 0.1:

| Close | Break of | Raw (production) | State after | Proposed label |
|---|---|---|---|---|
| 08:09 | swing high 110.1 (08:04) | up | {BULLISH, TRANSITION_UP} | BOS↑ initial |
| 08:16 | 115.1 (08:10) | up | BULLISH | BOS↑ |
| 08:19 | swing low 107.9 (08:13) | down | TRANSITION_DOWN | CHoCH↓ |
| 08:25 | 103.9 (08:19) | down | BEARISH | **MSS↓** (BOS↓ transition_confirmed) |
| 08:33 | 109.1 (08:28) | up | TRANSITION_UP | CHoCH↑ |
| 08:37 | 102.9 (08:31) | down | BEARISH | BOS↓ failed_choch |

A wick/close-at-level path (`WICK_PATH` in the tests): swing high 105 confirmed 08:05. The 08:06 wick to 106 →
attempt. The 08:07 close at exactly 105 → attempt. The 08:08 close at 105.01 → BOS. If the 08:09 bar closes back
at 103.5 → break_failed.

### C.7 Invalidation, reset, duplicates, timestamps
- **Reset [verified]:** an invalid entry (missing or rejected 1M data, or an incomplete bucket) clears references
  and state. A RESET event is stamped at its close. No break can use a reference from before the reset.
- **Duplicate suppression [verified + proposed]:** a reference breaks once (consumed). An attempt happens at most once
  per reference per bar. break_failed happens at most once per break. Event identity =
  `(tf, kind, reference pivot opened_at, confirmed_at)`, so it is idempotent across rebuilds.
- **Timestamps:** `formed_at` = bar open (break bar / pivot). `confirmed_at` = the close at which it became knowable.
  The viewer shows `confirmed_at` and draws at the bar containing it. All times are UTC internally; IST is display only.

## D · Data-source and candle-aggregation specification

- **Source [verified]:** 1M only (gated cache → archive → settled live feed). Precedence never overwrites; conflicts
  are counted.
- **3M / 5M / 30M [verified for 3M/5M; proposed for 30M]:** epoch-aligned buckets from **complete** 1M minutes
  (`aggregate`). An incomplete bucket gives no bar, so the entry is INVALID and structure resets. No partial bars,
  no fills.
- **Sessions [verified]:** buckets wholly in a closed window are omitted. A 30M bucket can never be mixed (closed
  windows are whole hours). Measured 2026-10-16: 0 invalid and 0 mixed 30M buckets (`23_…` §4).
- **Completed-candle rule:** confirmed regime and structure use completed, settled candles only. The forming candle
  is display-only and may produce **provisional** swings or "forming" hints, never confirmed events.
- **Time:** UTC epoch internally. Bars carry open time; events carry `confirmed_at` = a bar close. Sessions follow
  `America/New_York` with DST.
- **Live/replay parity:** both call the same `build()`/`structure()` on the same merged minutes. Proved on synthetic
  data (truncation invariance tests) and on real data (2,787 live regime rows recomputed = viewer, 0 differences,
  2026-10-16).
- **Viewer data states (required):**

| State | Meaning | Today |
|---|---|---|
| chart_unavailable | no bars for the TF in the window | not distinguished (empty chart) |
| not_implemented | bars exist, no regime/structure for this TF | `unavailable` |
| pending | computation running or not yet served | not distinguished |
| invalid_source | the TF's latest bucket is INVALID or warm-up is not met | partly (`missing`, `stale`, `unknown`) |
| validated | output from a closed, valid bar | `closed` |

## E · Entry / exit timeframe selector specification

### E.1 Settings (viewer, per viewer, persisted locally)
| Setting | Values | Default (proposed, needs approval D-3) |
|---|---|---|
| Trading style | scalping · intraday · swing | intraday |
| Entry signal TF | 1M · 3M · 5M · 15M (15M since 2026-10-24, D-3a) | style default |
| Exit signal TF | 1M · 3M · 5M · 15M | style default |
| Required confirmation | BOS · CHoCH · MSS (any subset) | MSS + BOS |
| Show attempts / failed breaks | on/off | on |
| Risk constraint display | max distance to invalidation in ATR(entry TF) | 1.5 × ATR (display only) |

Proposed style defaults (**for approval, not automatic rules**): scalping 1M / 1M · intraday 3M / 5M · swing 5M / 15M.
Changing the style fills in its defaults. The user can then override each field. Nothing is chosen automatically
from the market.

### E.2 Behaviour
- The entry TF selects which timeframe's confirmed events are listed as *entry refinement evidence*. The exit TF does
  the same for exit evidence.
- Selections only filter **display**. They never change regime, structure, events, stored records or replay results.
- Each listed event shows: TF, label, direction, reference level, `confirmed_at`, and its relation to the primary
  context (agrees / opposes / context unknown).
- **No orders, no alerts that trade, no automatic execution.**

### E.3 Validation
- An entry TF outside {1M, 3M, 5M} or an exit TF outside {1M, 3M, 5M, 15M} is rejected. Unknown style → rejected.
- Exit TF finer than entry TF is allowed but flagged ("exit TF finer than entry TF").

### E.4 Disagreement reporting
The panel reports per timeframe: agrees / opposes / neutral / unavailable relative to the primary summary, e.g.
"Context up · 15M pausing · 3M CHoCH↓ 10:42 (opposes context)". Nothing is forced into one direction, and the primary
summary is never changed by these lines.

## F · Data schema and versioning proposal

- **regime-0.3:** `23_REGIME_0_3_DESIGN.md` §7. A separate content-addressed artifact; `sentinel_regime_labels` rows
  with `version='regime-0.3'`. regime-0.2 is never rewritten.
- **structure events `struct-0.1` [proposed]:** artifact `structure_struct-0.1_<sha>.json` per dataset, plus a new
  table:

```sql
-- PROPOSED, not executed
CREATE TABLE sentinel_structure_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NOT NULL, version VARCHAR(32) NOT NULL, tf VARCHAR(8) NOT NULL,
  kind VARCHAR(16) NOT NULL,            -- BOS | CHoCH | MSS | attempt | break_failed | reset | ambiguous
  direction VARCHAR(8) NULL, qualifier VARCHAR(32) NULL,
  ref_opened_at_ms BIGINT NULL, ref_price DECIMAL(40,28) NULL,
  formed_at_ms BIGINT NOT NULL, confirmed_at_ms BIGINT NOT NULL,
  state_before VARCHAR(64) NOT NULL, state_after VARCHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_structure_events_identity (dataset_id, version, tf, kind, ref_opened_at_ms, confirmed_at_ms),
  KEY sentinel_structure_events_time (dataset_id, tf, confirmed_at_ms)
);
```
- **Provenance in each artifact:** dataset id, source files' sha256, definition (lq-0.5), version, parameters (k = 2,
  N, MSS option), the sha of the code module, built_at. Loader checks counts the way `observer_load.py` does.
- **Migration/load [proposed, not executed]:** DDL `0019_…` and a loader step after the regime-0.3 load. Owner
  approval is needed for both (snapshot-class operation).

## G · Automated acceptance-test plan

| # | Requirement | Test | State |
|---|---|---|---|
| 1 | 4H/1H/15M regime-0.2 exact | `test_sentinel_regime03_prep.py` T-1/T-2/T-5 | **pass** |
| 2 | 30M/5M candles + regime | 5M aggregation existing; 30M + regime-0.3 → T-3/T-8 | 5M pass (existing); 30M/0.3 **pending** |
| 3 | 1M/3M swing confirmation | `…structure_spec` swing tests | **pass** |
| 4 | BOS / CHoCH both directions | worked example + conformance | **pass** (raw) / labels **pending** |
| 5 | MSS both directions | `test_pending_event_classifier…` | **pending** (D-2) |
| 6 | Wick without qualifying close | `test_wick_beyond_or_close_at_the_level…` (no break today); attempt label pending | **pass** / **pending** |
| 7 | False breakout | `test_false_breakout…` (nothing today); break_failed pending | **pass** / **pending** |
| 8 | Duplicate suppression | `test_a_broken_reference_is_consumed…` | **pass** |
| 9 | Provisional vs confirmed | `test_pending_provisional_swings…` | **pending** |
| 10 | Missing/duplicate/incomplete/out-of-order | load-hygiene + 3M-hole tests (input is a time-keyed map, so order cannot matter) | **pass** |
| 11 | Timestamps / session boundaries | daily-break omission, confirmed-at-close tests | **pass** |
| 12 | No look-ahead | swing confirmation + point-in-time tests (1M, 3M) | **pass** |
| 13 | Historical/live parity | point-in-time tests + real 2,787-row cross-check | **pass** (event-level live parity pending wiring) |
| 14 | Entry/exit selection | `test_pending_execution_timeframe_selector` | **pending** (D-3) |
| 15 | Disagreement / unavailable data | `test_sentinel_viewer_mtf.py` + E.4 tests to add | panel **pass**; E.4 pending |
| 16 | Reproducibility across versions | pins (regime-0.2) + event identity (C.7) | regime **pass**; events pending |
| 17 | Viewer labels = backend | to add with wiring (Node test feeding served events) | **pending** |

### G.1 · Status update 2026-10-18 (appended; the table above is unchanged)

**Sources.** `29_PHASE1_CLOSURE_RECONCILIATION.md` §3.1, §7, §9 and §10. Test runs of 2026-10-18 on the working tree:
- the regime / struct / MTF / viewer suites: 146 passed, 1 skipped (1D);
- E-2: 18 passed;
- PHP `SentinelSchemaPlanTest`: 10 passed.

Phase 1 is **not closed** by this update.

| # | Requirement | Status 2026-10-18 | Evidence |
|---|---|---|---|
| 1 | 4H/1H/15M regime-0.2 exact | **pass** | T-1/T-2/T-5, T-9 (real data) |
| 2 | 30M/5M candles + regime | **pass** | `test_compute_gives_regime_03_equal_to_regime_02_and_the_approved_coverage`, `test_30m_bars_are_the_complete_epoch_aligned_merge_of_1m`; truncation invariance E-2 |
| 3 | 1M/3M swing confirmation | **pass** | `…structure_spec` |
| 4 | BOS / CHoCH both directions | **pass** (labels) | `test_labels_follow_the_definition_table_and_mss_is_the_second_break_after_a_choch`, `test_every_production_break_is_labelled_once…` |
| 5 | MSS both directions | **pass** (D-2) | same; `test_event_classifier_labels_the_worked_example` |
| 6 | Wick without qualifying close | **pass** | `test_attempts_and_level_closes_are_not_breaks_and_failed_breaks_follow_d4` |
| 7 | False breakout | **pass** (D-4) | same |
| 8 | Duplicate suppression | **pass** | unchanged |
| 9 | Provisional vs confirmed | **pass** (D-5) | `test_provisional_swings_only_at_the_unfinished_edge` |
| 10–12 | Hygiene, sessions, no look-ahead | **pass** | plus `test_events_are_point_in_time` |
| 13 | Historical/live parity | **pass** | resumable = full recomputation (`test_sentinel_resumable.py`); **E-1:** live-served rows equal the loaded DB rows, 992 regime + 385 events, 0 mismatches (doc 29 §7) |
| 14 | Entry/exit selection | **pass** (D-3) | `test_execution_timeframe_selector`, execsel tests |
| 15 | Disagreement / unavailable (E.4) | **pass** | `test_relation_to_the_unchanged_primary_context` (agrees / opposes / ranging / mixed / unavailable); viewer-mtf state tests; Gate 7B D-1 (doc 29 §9) |
| 16 | Reproducibility across versions | **pass** | content-addressed artifact; idempotent loader; DB plan 0 inserts, 92,576 events identical (§Q) |
| 17 | Viewer labels = backend | **pass** | `test_viewer_events_equal_the_backend_classifier_labels_and_timestamps` |

**Out of scope or recorded elsewhere.**
- **1D:** deferred out of Phase 1 (CTO 2026-10-18).
- **Verification policy:** (c) (CTO 2026-10-18, §N/§O).
- **Gates 6D–6F:** accepted (CTO 2026-10-18, §Q).
- **Gate 7B record:** doc 29 §9. No Gate 7A record exists.

## H · Regression-test plan for regime-0.2
- Golden synthetic pins and loaded-snapshot pins (`test_sentinel_regime03_prep.py`). They are sensitive to every
  regime constant (checked 2026-10-16).
- Existing `test_sentinel_lq05.py` (regime-0.2 only adds ranging; truncation invariance) and engine/P4–P6 suites stay
  green.
- After implementation: T-3 (regime-0.3 = pins) and T-9 (real-data rebuild = snapshot pins; owner-approved build).

## I · File-by-file implementation plan (after Gate 5)

| Step | File | Change |
|---|---|---|
| 1 | `data/bars.py` | `Timeframe.M30` only. **`AGGREGATED` is NOT changed.** [verified] It drives the data-quality gate (`data/gate.py`, `gate_lq02.py`), `propagation.py`, `resolution.py`, `instrument/coindcx_xau.py`, `asof.py`, the observer and live, so adding 30M there would change gate reports and every series build. 30M is aggregated only by the regime-0.3 builders (steps 4 and 6). |
| 2 | `facts/regime.py` | `REGIME_03`, `REGIME_03_TFS = (M5, M15, M30, H1, H4)`; `regime(…, REGIME_03)` → regime-0.2 branch. |
| 3 | `state/structure_events.py` (new) | `classify(series) -> list[StructureEvent]` (C.3–C.5), `provisional_swings(series)`. Pure; reads `swings()`/`structure()`. |
| 4 | `observer.py` + new `observer_mtf.py` | Build the regime-0.3 and struct-0.1 artifacts (separate files; the snapshot is untouched). |
| 5 | `database/sentinel/ddl/0019_sentinel_structure_events.sql`, `store/observer_load.py` | Table + loader. |
| 6 | `live/source.py` | Compute regime-0.3 extra TFs + structure events per TF **only when that TF closes a bar** (cache rows), and serve them in `/api/live/view`. |
| 7 | `viewer/db_source.py`, `viewer/server.py` | Serve regime-0.3 / events for replay days. |
| 8 | `viewer/static/mtf.js`, new `viewer/static/execsel.js`, `app.js`, `index.html` | Coverage from served version; five data states; execution panel + selector. |
| 9 | `bots/tradegenome_sentinel/execution_selector.py` (new, small) | Shared constants + validation used by tests and served to the viewer. |
| 10 | tests | Turn pending tests on; add T-9…T-13 of `23_` and #15/#17 above. |

## J · Proposed production diff (not applied) and risk assessment

```diff
--- a/bots/tradegenome_sentinel/data/bars.py
+++ b/bots/tradegenome_sentinel/data/bars.py
@@ class Timeframe(Enum):
     M15 = 15
+    M30 = 30   # regime-0.3 display only; deliberately NOT in AGGREGATED (gate, resolution, observer facts unchanged)
     H1 = 60
     H4 = 240
--- a/bots/tradegenome_sentinel/live/source.py   (sketch)
+            m30 = build(Timeframe.M30, m1, {Timeframe.M30: aggregate(m1, Timeframe.M30)}, end, start=self.history_start)
--- a/bots/tradegenome_sentinel/facts/regime.py
+++ b/bots/tradegenome_sentinel/facts/regime.py
-REGIME_01, REGIME_02 = "regime-0.1", "regime-0.2"
+REGIME_01, REGIME_02, REGIME_03 = "regime-0.1", "regime-0.2", "regime-0.3"
+REGIME_03_TFS = (Timeframe.M5, Timeframe.M15, Timeframe.M30, Timeframe.H1, Timeframe.H4)  # viewer only; 1D deferred
@@ def regime(series, version=REGIME_01):
-    if version not in (REGIME_01, REGIME_02):
+    if version not in (REGIME_01, REGIME_02, REGIME_03):
         raise ValueError(...)
+    rules = REGIME_02 if version == REGIME_03 else version   # regime-0.3 = regime-0.2 rules, wider coverage
@@
-            if not ranging and version == REGIME_02 and ...
+            if not ranging and rules == REGIME_02 and ...
+++ b/bots/tradegenome_sentinel/state/structure_events.py   (new; ~150 lines)
+@dataclass(frozen=True)
+class StructureEvent:
+    tf: str; label: str; direction: str | None; qualifier: str | None
+    ref_opened_at: datetime | None; ref_price: Decimal | None
+    formed_at: datetime; confirmed_at: datetime; state_before: frozenset; state_after: frozenset
+    status: str = "confirmed"
+def classify(series, n_fail=3, mss="transition_confirmed") -> list[StructureEvent]: ...
+def provisional_swings(series) -> list[ProvisionalSwing]: ...
```

| Risk | Effect | Mitigation |
|---|---|---|
| Adding a `Timeframe` member | code that iterates `Timeframe` (rather than `AGGREGATED`) would pick up M30 | Grep run 2026-10-16: no code iterates `Timeframe` itself (`for tf in Timeframe` / `list(Timeframe)`: none). Re-check at implementation time. `AGGREGATED` stays unchanged (verified consumers in step I-1). Run the engine, gate and P4–P6 suites; facts stay pinned by `facts_sha256`. |
| regime-0.3 drifts from 0.2 | context mismatch | T-1/T-3 pins (exact) |
| 1M event noise (6.4 breaks/h, 47% of CHoCH fail, §K) | misleading entry cues | MSS option (a), confirmation filter, failed-break labels; all shown as evidence, never as signals |
| Live cost | slower rebuilds | per-TF recompute on close; budget D-8 |
| Snapshot / DB writes | evidence corruption | separate artifacts and versions; owner-approved loads only |
| Selector misread as a signal | trading on labels | display-only wording, no order paths, vocabulary guard test |

## K · Test execution report (2026-10-16)

Commands (repo root, `bots\.venv`):

```
python -m pytest bots/tradegenome_sentinel/tests/test_sentinel_structure_spec.py -q -rs
  → 15 passed, 4 skipped (PENDING: structure_events ×3, execution_selector ×1)
python -m pytest …/test_sentinel_regime03_prep.py …/test_sentinel_lq05.py …/test_sentinel_facts.py
                 …/test_sentinel_observer_load.py …/test_sentinel_viewer_mtf.py -q -rs
  → 71 passed, 3 skipped (PENDING regime-0.3 ×3)   [run earlier today, files unchanged since]
```

Read-only evidence scripts (session scratchpad, no repo/DB writes; MySQL SELECT only):
- `structure_census.py`: the existing detector on the live-viewer history, last 5 days (~105 open-market hours),
  data to 2026-10-16 10:50 UTC:

| TF | Breaks/h | CHoCH | Transition-confirmed (MSS opt. a) | Failed CHoCH | Structure() full-history time |
|---|---|---|---|---|---|
| 1M | 6.35 | 228 | 120 | 108 | 2.06 s |
| 3M | 1.97 | 69 | 37 | 32 | 0.70 s |
| 5M | 1.18 | 43 | 20 | 24 | 0.45 s |
| 15M | 0.44 | 14 | 5 | 9 | 0.15 s |

  No invalid entries on any of these TFs in the history.
- `preview_5m_1m.py`: regime-0.2 on 5M/1M; the 4H/1H/15M recomputation = the viewer's served rows (2,787, 0 differences).
- `b2_count.py`: bar validity (`23_…` §4).

**Unresolved:** labels, attempts, failed breaks, provisional swings, the selector, regime-0.3, 30M, viewer wiring and
event-level live parity are all **pending implementation**. Nothing here is a validated trading edge. The census
counts events; it says nothing about their usefulness.

## Owner decisions (Gate 5)
- **D-1** 1D boundary (= B-1). Deferred.
- **D-2** MSS definition: (a) transition-confirmed BOS [recommended] · (b) CHoCH + displacement · (c) synonym.
- **D-3** Selector style defaults (E.1) and the default confirmation filter.
- **D-3a** (owner, 2026-10-24: "i also want 15 min in entry as i do nat gas in 15 mins entry"): **15M is an allowed
  entry timeframe** (entry 1M · 3M · 5M · 15M). Style defaults unchanged; the choice is saved per viewer, so natural
  gas (8768) can keep 15M while gold keeps its own. Display only, as before. ez-0.1 zones and struct-0.1 events
  already covered 15M (it was an exit timeframe), so nothing new is computed.
- **D-4** break_failed window `N` (proposal 3 bars) and whether attempts are stored or display-only.
- **D-5** Show provisional swings in the viewer (proposal: yes, dotted, never as events).
- **D-6** Storage: new table + artifact (F) or artifact-only for a first slice.
- **D-7** Approval to implement steps I-1…I-10, in the order given, with loads only after review of built artifacts.
- **D-8** Live cost budget (proposal ≤ +1 s per rebuild after per-TF caching).

---

## L · Implementation record (Gate 5, 2026-10-16) — implemented, NOT loaded, NOT deployed

Owner decisions applied: **D-2** MSS = the second qualifying break in the same direction after a CHoCH
(`transition_confirmed`). **D-3** scalping 1M/1M · intraday 3M/5M · swing 5M/15M (configurable starting defaults, not
profitability claims). **D-4** failed-break window = 3 completed bars; wick `attempt` and exact-level `close_at_level`
are recorded separately and are not breaks. **D-5** provisional swings are display-only. **D-6** separate versioned
artifacts and a separate idempotent load (not executed). **D-8** measured below. Scope change vs §B: **1D stays
deferred** (regime-0.3 = 4H/1H/30M/15M/5M).

| Step | Implemented in | Notes |
|---|---|---|
| I-1 | `data/bars.py` | `Timeframe.M30`; `AGGREGATED` unchanged (verified consumers: gate, gate_lq02, propagation, resolution, instrument, asof, observer, live) |
| I-2 | `facts/regime.py` | `REGIME_03`, `REGIME_03_TFS`; regime-0.3 runs the regime-0.2 rules |
| I-3 | `state/structure_events.py` (new) | `classify()`, `provisional_swings()`, `struct-0.1`; raises `StructureEventError` if its reference reconstruction ever disagrees with `state/structure.py` |
| I-4 | `observer_mtf.py` (new) | shared builder (`all_series`, `series_m30`, `compute`, `view`, `TfCache`), content-addressed artifact; `--write` needs owner approval |
| I-5 | `database/sentinel/ddl_proposed/0019_sentinel_structure_events.sql`, `store/mtf_load.py` (new) | DDL kept **outside** `ddl/` so `sentinel_db.php migrate` cannot apply it; loader defaults to a read-only plan, `--commit` to load |
| I-6 | `live/source.py` | mtf layer in the background rebuild with per-timeframe cache; timings in status |
| I-7 | `viewer/server.py` | replay mtf computed once in memory (background thread; `pending` until ready); `meta.mtf` incl. selector config; `/execsel.js` |
| I-8 | `viewer/static/mtf.js`, `execsel.js` (new), `app.js`, `index.html` | five data states, served coverage, 1M/3M structure lines, execution panel + selector, entry/exit chart markers via the single marker merge |
| I-9 | `execution_selector.py` (new) | allowed values, D-3 defaults, validation, `meta()` |
| I-10 | `tests/test_sentinel_mtf_layer.py`, `test_sentinel_viewer_execsel.py` (new); `test_sentinel_structure_spec.py`, `test_sentinel_regime03_prep.py`, `test_sentinel_viewer_mtf.py` updated | see K-2 |

**K-2 · Test evidence (2026-10-16).**
- Relevant regression set (36 files: data, aggregate, loader, parity, sessions, facts, lq-0.2…0.5, engine core/c4/gamma,
  P4 modules, P6 sim unit tests, live, observer load, review/verdict, every viewer test, new tests): **580 passed,
  1 failed, 1 skipped**. The failure was the Phase A wiring assertion on the literal `MTF.rows(S.day, …)` call, which
  changed by design. It was updated to the new call (rows from regime-0.2 merged with regime-0.3, still at
  `S.asOf`) and re-run: `test_sentinel_viewer_mtf.py` **39 passed**. Skip = PENDING 1D (B-1).
- Includes **T-9**: regime-0.3 4H/1H/15M rebuilt from the gated cache equal the loaded regime-0.2 snapshot rows
  (1,168 / 4,334 / 17,336), every field. Also includes the golden synthetic pins and the independent §1.1/§1.3
  re-implementation.
- PHP `SentinelSchemaPlanTest`: **10 passed** (DDL folder unchanged).
- Not run: the parallel session's research/oracle tests (sr03, st3, o2) and `test_sentinel_sim_p6_real.py`. Not
  touched by this change.

**K-3 · D-8 live measurement** (real `LiveSource.rebuild()` over the real merged history, stub feed, no network, no
writes; this machine):

| Rebuild | Facts + regime-0.2 (existing) | mtf layer (new) | Total |
|---|---|---|---|
| cold | 37.4 s | 17.7 s | 56.7 s |
| warm, no new minute (all cache hits) | 38.3 s | 1.2 s | 40.5 s |
| +1 minute (a 5M bar closed) | 40.9 s | 12.3 s | 54.4 s |
| +3 minutes | 39.6 s | 8.1 s | 49.7 s |
| +30 minutes (all timeframes changed) | 37.0 s | 16.6 s | 54.9 s |

Every new minute recomputes `struct:1M` (~5.0–5.6 s; full history). 5M regime adds ~4.3 s per 5M close, 3M structure
~1.7 s per 3M close. Working set: baseline 673 MB (peak 740) → with the layer 823–893 MB (peak 891–1,048).
**No hard budget set (per D-8).** The candidate optimisation is a resumable structure-event walk for 1M/3M
(carry the walker state forward instead of re-walking history). It changes no output and must be proved by the
point-in-time tests.

**K-4 · Real-data volumes** (gated history): events 1M 57,025 · 3M 19,615 · 5M 11,892 · 15M 4,044; about half of all
1M breaks are followed by `break_failed` within 3 bars. These are counts, not edge.

**K-5 · Browser smoke (headless Chrome).** (a) The running :8766 viewer (old server process, new static files)
degrades gracefully: no page exception, only a 404 for `/execsel.js`, and the panel says to restart. (b) A test
instance (:8777, `--no-live`): 5M/30M validated regime-0.3 rows, 3M/1M structure lines, entry 3M / exit 5M evidence
equal to `/api/day` events (labels, directions, timestamps), style → scalping gives 1M/1M with the replay time
unchanged, BOS/MSS/✕ markers on the 3M chart.

**Release steps (each needs owner approval):** (1) review the diff. (2) Restart the 8766 viewer, which deploys the
live/replay wiring. (3) `python -m bots.tradegenome_sentinel.observer_mtf --write` to build the artifact. (4) Move
`ddl_proposed/0019…` into `ddl/`, update the two PHP counts, run `sentinel_db.php migrate --dry-run`, then `migrate`.
(5) `python -m bots.tradegenome_sentinel.store.mtf_load ARTIFACT` (plan), then `--commit`. (6) Commit. Trading
usefulness is NOT established by any of this; it needs separate historical replay and cost-aware validation.

---

## M · Review fixes R1–R5 and the resumable scanners (Gate 5 · controlled phase, 2026-10-16) — not deployed

**Review fixes.**
- **R1** `app.js`: server error text is escaped (`esc()`) in both panels.
- **R2** `mtf_load`: refuses when the `regime-0.2` 4H/1H/15M baseline is not loaded; it never skips the equality
  proof.
- **R3** `observer_mtf.content_key`: the cache key hashes every entry's open time and OHLC, so a revised bar
  invalidates.
- **R4** `app.js::regimeDay`: a covered timeframe without a chart tab (30M) gets closed bars derived for the panel
  only, so staleness is detected and no tab is added.
- **R5** unused `observer_mtf.TFS` removed; stale `mtf.js` comment corrected.

**Resumable scanners** — `state/resumable.py` (new). `TfScanner` mirrors swings → structure → classify → regime-0.2
rules one entry at a time. All constants and tables are imported from the production modules, and those modules are
unchanged; they stay the reference and the fallback. `ResumableTf` adds fingerprints, checkpoints every 1,000
entries, rollback to the latest checkpoint at or before a changed entry, and a kept-output window.
`observer_mtf.ResumableStore` gives the `compute()` shape plus `verify()`. `live/source.py::_mtf` uses it when
`observer_mtf.RESUMABLE` is true and the store is healthy, with a **shadow full recomputation on the first build and
on every 30M close**. Any mismatch switches the live source to the full path for good, surfaced in
`status.mtf.resumable`. The gated history (before the gated end) is trusted after first processing and is not
re-fingerprinted; the shadow check covers it.

**Equivalence evidence** (`tests/test_sentinel_resumable.py`):
- Every step vs a fresh full recomputation, on noisy data: 1M (1 day), 3M (2 days), 5M (4 days, with regime), 15M
  (9 days), 30M (12 days).
- Irregular grid prices (ties, exact-level closes) over 4 seeds, plus missing bars.
- Late gap fill, revised bar, retracted tail and moved history start, all recovered from a checkpoint (not from 0).
- The kept window; the shadow guard catching a change inside the trusted part; the live fallback after a mismatch.
- **Real data:** 230 deterministic cut points over 12 days on 1M/3M/5M/15M/30M equal fresh full recomputations, and
  prefix equals a freshly built series at sampled cuts. The full history store equals `compute()`, and its 4H/1H/15M
  rows equal the `regime-0.2` snapshot pins.
- The AMBIGUOUS branch is not reachable from valid data with k = 2 and strict closes (none in the real history); its
  mirror is checked by state injection.

**Measured** (real `LiveSource.rebuild()`, real merged history, stub feed, no writes; one process per mode):

| | full path (before) | resumable (after) |
|---|---|---|
| mtf layer per new minute | 7.7–18.8 s | **1.2–1.6 s** |
| shadow verify (first build and each 30M close) | — | +14.7–16.0 s, 0 mismatches (3 of 3) |
| cold first build, mtf part | 18.9 s | 31.5 s (includes verify) |
| working set steady / peak | 895–946 / 1,049–1,194 MB | 780–812 / 936–1,020 MB |

The remaining ~1.3 s per minute is mostly the 30M series build (it aggregates all 1M history). It is not yet
optimised. The pre-existing facts rebuild (38–45 s) is unchanged.

---

## N · Gate 5B — trusted-history integrity and verification policy (2026-10-16) — supersedes §M where they differ

**Defect found in review (fixed).** §M trusted every entry *opened* before the gated end. In live, a bucket that
opens before the gated end but closes after it (e.g. the 4H bucket holding the gated end) also contains archive or
feed minutes. A late fill or revision there would not have been re-checked.

**Detection, exactly.**
1. *What can change.* Every timeframe is built only from the merged 1M minutes (plus a fixed calendar). In the live
   source, gated minutes are held in a **read-only mapping** (`MappingProxyType`) and `Bar` is a frozen dataclass,
   so gated minutes cannot change in-process. Minutes at or after the gated end (archive or feed) can change.
2. *What is re-checked.* `ResumableTf(trusted_until=gated_end)` fingerprints once only the entries whose bucket
   **closes** at or before the gated end. Every other entry, including boundary-straddling buckets, is
   re-fingerprinted on **every** update: open time, OHLC and volume.
3. *How soon.* At the update that receives the changed series, before that update produces any output.
4. *Recovery.* The scanner restores the latest checkpoint at or before the first changed entry (checkpoints every
   1,000 entries; the initial state is checkpoint 0), truncates outputs and fingerprints to it, and re-scans. A
   different first entry (moved history start) means a full reset.
5. *Defence in depth.* The trusted part is still covered by verification (below). A change there that bypassed the
   read-only mapping is caught by the next check of that part, which disables the path.

**Verification policy.** First build: every part (9 parts: regime 5M/15M/30M/1H/4H, events 1M/3M/5M/15M) against
fresh full recomputations. Every later rebuild: the next part in rotation, so every part is checked every 9 rebuilds
(about 9 minutes). This replaces §M's "all parts on each 30M close" (spike ~16 s, every 30 min) with the same total
work spread out. Measured per part: regime 5M 3.9 s, 15M 1.3 s, 30M 0.7 s, 1H 0.3 s, 4H 0.1 s; events 1M 5.6 s,
3M 1.7 s, 5M 1.0 s, 15M 0.3 s (cycle about 14.9 s). Verification is not reduced.

**On a problem.** A mismatch in any part, or any exception in the resumable path, calls `disable()`. The path is
switched off for good (until restart), and **the same rebuild serves the full recomputation**
(`mode: "full (resumable disabled: …)"`). Status shows `healthy`, `disabled_reason`, `mismatches`, the last check
and the per-part `verified_at`. Served resumable payloads carry `verified_at`.

**Measured** (real `LiveSource.rebuild()`, real merged history, stub feed, no writes):
- Resumable mtf part: cold 28.9 s (includes all-parts verify 14.4 s); later rebuilds 1.3–6.8 s (average about
  3.0 s, including that rebuild's verify part).
- Full path (before, unchanged): 7.7–18.8 s per rebuild.
- Working set: resumable 767–810 MB, peak 936 MB; full path 895–946 MB, peak 1,049–1,194 MB.
- Facts rebuild unchanged (36.9–38.7 s).

---

## O · Gate 5C — verification semantics, viewer marking, detection delay (2026-10-16)

**Terms (exact).**
- `healthy` (store and `status.mtf.resumable`): true while the resumable path is active and no verification
  mismatch or resumable-path exception has occurred since the process started. False is sticky until restart. From
  the rebuild that set it, every payload is a full recomputation.
- A **part** is one of 9 output streams: `regime:5M|15M|30M|1H|4H` (regime-0.3 rows) and `struct:1M|3M|5M|15M`
  (struct-0.1 events).
- Per part (`verification.parts[part]` in every resumable payload and in status):
  - `verified_at`: wall time of the last check that found the part's kept rows equal to a fresh full recomputation.
  - `verified_asof_ms`: the data time that check covered (the series end at that rebuild). **Rows confirmed at or
    before it are verified.** A rollback (a processed input changed) lowers it to just before the first re-scanned
    entry's close.
  - `state`: `verified_now` (checked on this rebuild, through the series end), `resumable_unverified` (rows newer
    than `verified_asof_ms` exist or may exist), or `never_verified`.
  - `rebuilds_ago`: rebuilds since that check.
- `verification.mode`: `resumable`, or `full` (live after a disable, or the full path; replay always). Full output
  is the reference and is verified by construction.

**Viewer.**
- `ExecSel.verified(mtf, part, row)` decides per row: full → verified; resumable → only if
  `row.at_ms <= verified_asof_ms`.
- Unverified rows carry an **unverified** badge in the entry/exit evidence lists, the 5M/30M regime rows and the
  1M/3M structure lines. Their chart markers are grey with a trailing "?".
- Each evidence list ends with its part's line, e.g. "struct:3M · resumable · checked 3 rebuilds ago · rows to 14:05
  verified".

**Disable before serving.** In `LiveSource._mtf` the resumable output of a rebuild is returned only after that
rebuild's check and only if the store is still healthy. A mismatch in the checked part, or any exception, disables
the store first, and the same rebuild returns the full recomputation. The snapshot is published only after `rebuild()`
completes, so no output from a rebuild that detected a problem is served as resumable.

**Maximum detection delay.**
- *Input changes* (late fill, revision, retraction, moved start): detected at the update that brings them, before
  that update's output exists. Delay 0.
- *Logic divergence of the resumable code itself* (rows that differ from the batch reference for unchanged input):
  caught at the next check of that part. With 9 parts, one per rebuild, a wrong row first produced at rebuild k is
  served as **unverified** on at most 8 rebuilds and caught on the 8th or 9th rebuild after it. Live rebuilds start
  for each new settled minute and run about 40–47 s (measured), so in practice about one rebuild per minute: worst
  case about 8–9 minutes.

**Trading-decision risk.** During that window a divergent 1M/3M event could be shown as entry or exit evidence. It
would carry the **unverified** badge and a grey marker, and nothing places orders. The residual risk is a trader
acting on an unverified label within about 9 minutes of it appearing.

Owner options, not implemented:
- (a) Check the selected entry and exit parts every rebuild, e.g. +5.6 s for `struct:1M` (scalping).
- (b) Hide unverified events, at the cost of up to about 9 minutes' delay.
- (c) Keep the current policy: rotation plus marking.

---

## P · Gates 6A–6C — artifact, migration preparation, read-only load plan (2026-10-16) — nothing applied or loaded

**6A artifact.** `storage/bot-sentinel/observer/0c6c9a4616ea/mtf_regime-0.3_struct-0.1_e05527ad0a0e.json`.
- File sha256 `84e68565…`, rows sha256 `e05527ad…`.
- Regime 5M 52,008 · 15M 17,336 · 30M 8,668 · 1H 4,334 · 4H 1,168.
- Events 1M 57,025 · 3M 19,615 · 5M 11,892 · 15M 4,044.
- 4H/1H/15M equal the frozen regime-0.2 snapshot row for row (0 discrepancies).

**6B migration preparation.** `database/sentinel/ddl/0019_sentinel_structure_events.sql` (sha256 `b433d83c…`).
- It is the reviewed `CREATE TABLE` statement, byte-identical to the former `ddl_proposed/` file minus its comment
  header: active DDL files are bare SQL, and the tool sends any header to MySQL as part of the statement.
  `ddl_proposed/` was removed.
- `SentinelSchemaPlanTest`: 18 → 19 DDL files and 17 → 18 tables (17 + the ledger), nothing else.
- `sentinel_db.php status`: 0001–0018 `applied` (no checksum mismatch), 0019 `pending`.
  `migrate --dry-run`: "would apply 0019 … nothing executed".
- **Additive:** one new table, no ALTER/DROP/data change; existing tables and rows untouched.
- **Idempotency:** the tool records each applied file and its sha256 in `sentinel_schema_migrations`. A re-run skips
  an applied file, refuses a changed one (`checksum_mismatch`) and blocks on a half-applied one (`PARTIAL`).
- **Rollback:** the tool never drops. Undoing 0019 is a manual, owner-approved `DROP TABLE sentinel_structure_events`
  plus deleting its ledger row; it loses only that table's rows. Its foreign key to `sentinel_datasets` adds no
  constraint in practice, because datasets are append-only (0017 triggers already forbid DELETE).
- `sentinel_*` is `db:pull`-protected by prefix. Like the other derived tables (`sentinel_regime_labels`,
  `sentinel_facts`) it has no append-only trigger.

**6C read-only plan.** The documented plan (`python -m bots.tradegenome_sentinel.store.mtf_load ARTIFACT`) stops with
MySQL 1146 because `sentinel_structure_events` does not exist until 0019 is applied. Run unchanged through a
SELECT-only wrapper (scratch `g6c_plan.py`: non-SELECT and commit refused; that one query answered as an empty table):
- dataset 5 (`0c6c9a4616ea`).
- **insert 83,514** `sentinel_regime_labels` rows under `regime-0.3`, and **insert 92,576**
  `sentinel_structure_events` rows under `struct-0.1`.
- 0 updates (the loader never updates), 0 skips (nothing loaded yet), 0 conflicts.
- regime-0.3 4H/1H/15M equal the loaded regime-0.2 rows (1,168 / 4,334 / 17,336 checked).
- 4 statements, all SELECT; database row counts and ledger unchanged afterwards.

**6C remediation (loader plan before migration).** `store/mtf_load.py::events_table_state()` checks `information_schema`
for `sentinel_structure_events`.
- If it is absent, the plan proceeds only when 0019 is verifiably **pending**: the DDL file is in `ddl/` and the ledger
  has no 0019 row. The plan then treats the table as empty and reports this in `assumptions`.
- Absent with a ledger row (`applied_but_objects_missing`), or absent with no DDL file, is refused (Conflict).
- SQL errors are never caught to detect this, so unrelated errors propagate.
- `--commit` refuses unless the table is present.

The documented command (`python -m bots.tradegenome_sentinel.store.mtf_load ARTIFACT`) now plans against the real
database. Its output matches §P exactly, and before/after the run the `sentinel_*` table list, row counts, `CHECKSUM
TABLE`s, ledger and regime labels per version are identical.

---

## Q · Gates 6D–6F — migration applied, data loaded, load verified (2026-10-16; recorded 2026-10-18)

**Provenance.** §P was written before these steps (file last edited 2026-10-16 21:13 IST) and still reads "nothing
applied or loaded". The steps themselves left no written record, so this section is reconstructed on 2026-10-18 from
the database and the loader, read-only (SELECT statements only; no write, commit or ledger change). The split into
6D / 6E / 6F below follows the order of events; the original gate wording and the acceptance decision were not
recorded and are not inferred here.

**6D migration applied.** `sentinel_schema_migrations` row `0019_sentinel_structure_events.sql`: sha256
`b433d83c1b0f…`, 1 statement, `root@localhost`, 2026-10-16 21:25:22 IST. The ledger sha256 equals the file in `ddl/`
(`b433d83c1b0f67cf…`, the file reviewed in 6B). `sentinel_structure_events` exists, created at the same instant.
Ledger: 19 rows (0001–0019).

**6E data loaded** into dataset 5 (`0c6c9a4616ea`, lq-0.5), 2026-10-16 21:38:56–21:39:08 IST (`created_at`):

| Table · version | Rows | 6C plan |
|---|---|---|
| `sentinel_regime_labels` · `regime-0.3` | 83,514 — 5M 52,008 · 15M 17,336 · 30M 8,668 · 1H 4,334 · 4H 1,168 | insert 83,514 |
| `sentinel_structure_events` · `struct-0.1` | 92,576 — 1M 57,025 · 3M 19,615 · 5M 11,892 · 15M 4,044 | insert 92,576 |

- 0 duplicate natural keys in either table.
- Other label sets unchanged: `regime-0.1` (datasets 2–4) and `regime-0.2` (dataset 5), all `created_at` 2026-10-13.

**6F load verified.** The loader's own plan (`mtf_load.plan`) against the 6A artifact (file sha256 `84e68565…`), run
2026-10-18 under a guard that refused any non-SELECT statement (5 statements, all SELECT):
- `structure_events_table`: `present`; `assumptions`: none (the 6C remediation path is no longer used).
- 0 to insert; 83,514 regime and 92,576 event rows skipped as identical.
- 0 updates, 0 conflicts, 0 duplicate identities.
- `regime_02_equal`: 4H 1,168 · 1H 4,334 · 15M 17,336.

The database therefore holds exactly the 6A artifact, as planned in 6C.

**Still open.**
- Owner acceptance of 6D–6F is not recorded in the repo.
- Not committed: `ddl/0019_sentinel_structure_events.sql`, `store/mtf_load.py` and this document are untracked, and
  `tests/Unit/Sentinel/SentinelSchemaPlanTest.php` (19 DDL files) is uncommitted. Another checkout would see a database
  ahead of its schema files.
- Verification policy (§N): (a) / (b) / (c) undecided; live currently runs (c), rotation plus marking.
- Acceptance-table items still pending (§G): event-level live parity, #16 event reproducibility across versions,
  #17 viewer labels = backend, D-1 (1D boundary).
