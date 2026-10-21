# TradeGenome Sentinel — Phase 2B implementation readiness (`zone-0.1`)

**Status: PLAN ONLY (2026-10-18). Phase 2B implementation is NOT authorized and has not started.**
- Source: `28_FVG_OB_ZONES_ZONE_0_1_SPEC.md` revision 4 (approved for design). This document adds no rule.
- Where doc 28 is silent or ambiguous, the gap is listed in §3. It is not decided here.
- No code, schema, database, snapshot, oracle run, default or authoritative version was changed to write this.

---

## 1 · Repository state at preparation (2026-10-18)

| Item | Value |
|---|---|
| `HEAD` | `77c707ecc992630238aea6e8c45f52c5e9c528c2` (Phase 1), parent `cf2cda31…`, tree `36b50e6e…` |
| Shared index | 47 staged sr-0.5 paths of the parallel session; `sha256(git diff --cached --raw)` = `f7386b40e119f908941c69f5666211e7b05f0a0f0abedeeb69140a73045f8ea7` (unchanged since before the Phase 1 commit) |
| Unstaged, not this session's | docs 15 / 16 / 17, `HANDOVER.md`, `todo.md`, `storage/bot-coach/{auto_state.json, early_watch.jsonl}` |
| Unstaged, this session's | doc 29 §13 (commit outcome, closure record unsigned) |
| Untracked | doc 28; the 53 MB mtf artifact (out of git by decision); this document |

**Phase 1 closure.** Doc 29 §13.4 carries an empty CTO signature line. Doc 28 §15 still says "Phase 1 still open"; that
remains true until the signature.

---

## 2 · Readiness by area

### 2.1 Lifecycle states and events (doc 28 §6)

| Item | Spec | Building block | Readiness |
|---|---|---|---|
| creation | zone row at `confirmed_at` | `_fvgs`, `_order_blocks` output | ready |
| `z_touch` | first 1M bar opening ≥ `confirmed_at` intersecting `[bottom, top]` | `lc.touched` predicate (`low ≤ top and high ≥ bottom`) | predicate reusable; the scan must be new (`_scan` returns GAP immediately, §8 needs deadlines) |
| `z_mit_partial` | from the touch bar: bull `low ≤ mid`, bear `high ≥ mid` | none (lq-0.5 `ce` is FVG-only, inside a 480-min window) | new |
| `z_mit_full` | bull `low ≤ bottom`, bear `high ≥ top` (no tick) | none (lq-0.5 `fill` needs ≥ 1 tick) | new |
| `z_invalid` | first own-tf completed bar opening ≥ `confirmed_at`, close beyond the far edge | `lc.invalidated` predicate | predicate reusable; new scan |
| `z_expired` | `E` = close of own-tf session entry 120 from the anchor, `touched` attribute | lq-0.5 `expiry_at` counts from confirmation, untouched only | new; needs a **calendar** of session entries beyond the data end (`sessions.bar_closed`), not the series |
| `z_gap` | at `D(m*)` when `m*` is confirmed missing | none | new |
| States | pending / ACTIVE / TOUCHED / PARTIALLY_MITIGATED / FULLY_MITIGATED / INVALIDATED / EXPIRED / UNKNOWN | — | pure projection `state_at(events, t)`; new |
| Precedence | §6.4: emission order, same-instant order, one terminal (`z_invalid > z_expired > z_gap`) | — | new; fully specified |
| `observation_pending` | derived flag, not an event | — | new |

### 2.2 Detection on 5M / 15M / 30M / 1H (doc 28 §5)

- **Series.** 5M / 15M / 1H via `data/session_series.build` + `data/aggregate`; 30M via `observer_mtf.series_m30`
  (committed in `77c707ec`, now owned by this session; the doc 28 §2.1 / §11 "untracked, coordinate" notes are stale).
- **FVG.** `zones._fvgs(s)` unchanged, then drop rows whose `spans_closure` attribute is true (Z-2), counting them as
  `fvg_rejected_discontinuity`. The attribute already implements exactly `a.close ≠ m.open or m.close ≠ c.open`.
- **OB.** `zones._order_blocks(s, filtered_fvgs)` unchanged. Its `derived_from` holds the lq `Fact.id` of the
  displacement FVG; `zones01` maps it back to that FVG's `zone_key` through the filtered list it passed in.
- **Counters not exposed by `_order_blocks`:** `ob_duplicate_break` (§5.2.7) and `k` for B-1. See §3, A-6.
- **B-1.** After `_order_blocks`: `k = idx(break entry b) − idx(OB candle) + 1` over session entries; drop when
  `k ≥ 120`, count `ob_expired_before_available` once, dated at the would-be `confirmed_at`.
- **Development measurements already in doc 28 §5.4** (formation only): max `k` = 14, so B-1 is expected to fire 0 times.

### 2.3 lq-0.5 compatibility; unchanged 3M / 5M decision-time consumers

| Consumer | Rule | Safeguard |
|---|---|---|
| `facts/zones.py`, `facts/model.py` | byte-identical (ZT-22) | hash pinned in a test; `zones01` imports, never edits |
| `MarketContext.fvgs` / `.order_blocks` (`context/market_context.py:161–168`) | unchanged (C-3) | additive `zones01` provider only; existing provider tests run unchanged |
| `modules/sweep_reclaim/module.py` | unchanged (Z-10); **staged by the parallel session** | not opened for writing |
| lq-0.5 1H / 4H snapshot facts | authoritative for their consumers | separate definition and rows; never mixed |
| `live/source.py` `zone_facts(series)` (line 216) | lq-0.5 live facts unchanged | `zones01` output added beside it in 2B-live, under its own key |

### 2.4 Point-in-time access and no look-ahead

- Visibility: zone iff `confirmed_at ≤ t`; event iff `at ≤ t` (§4.2). Implemented in `state_at` and the provider.
- Inputs at `t`: `series.upto(t)` only; a forming higher-tf bar is never read (§7).
- Proven by ZT-8 (± 1 minute around `confirmed_at`), the prefix property (M-7: 200 instants) and an E-2-style
  future-replacement test (replace every minute after a cut, earlier rows unchanged, later rows do change).
- **Path dependence:** Wilder ATR and swings depend on the run start, so every build (replay, live, test) must start at
  `HISTORY_START` (live already does: `LiveSource(history_start=HISTORY_START)`).

### 2.5 Missing minutes, market closures, UNKNOWN (doc 28 §8)

- Inputs become `(minute, ohlcv, available_at)`. Gated cache / archive: `available_at = close`. Live: from
  `LiveCache` `fetched_at_ms` (see §3, A-1 and A-2).
- `om(m, n)` and `D(m)` from `sessions.closed` only (closed minutes never count). `present(m, T)` is a pure function.
- Per zone: find `m*`; before `D(m*)` stop (no event ≥ `m*.open`, `observation_pending`); recovered → resume with true
  `at`; otherwise `z_gap` at `D(m*)`, UNKNOWN. Late corrections are never applied, counted once (`late_minute`).
- Closures: whole-hour windows ⇒ every 5M–1H bucket is wholly open or closed (no mixed bucket below 4H).
- **Unresolved:** what formation does downstream of a temporarily missing minute (§3, A-3) — the single largest gap.

### 2.6 Persistence and insert-only safeguards (doc 28 §10, Z-6 conditional)

- Rows in `sentinel_facts` (`definition = 'zone-0.1'`, `params_hash`, `fact_key = zone_key`) and
  `sentinel_fact_events` (kinds `z_*` only). No migration.
- Loader `store/zone_load.py` follows `store/mtf_load.py`: verify artifact → plan (default) → `--commit` only with owner
  approval; insert-only; `Conflict` on any differing existing row; refuses non-`zone-0.1` definitions and non-`z_`
  kinds.
- `sentinel_facts` has **no** append-only trigger; insert-only rests on the loader. `sentinel_fact_events` triggers
  forbid UPDATE / DELETE.
- ZT-24 re-verifies the four conditions against the live schema (SELECT only) before any load. If any fails, the
  fallback (new tables 0020 / 0021) needs separate approval.

### 2.7 Tests ZT-1 … ZT-24

All 24 are specified in doc 28 §13 and map to slices in §5. Fixtures: synthetic `noisy(…)` series from
`test_sentinel_facts` plus hand-built bars for geometry/precedence; development-period cuts on the gated cache only
(validation and holdout stay sealed). ZT-15 / ZT-16 / ZT-20 need a synthetic `(minute, available_at)` stream builder.

### 2.8 Measurements M-1 … M-9

Development period only, script committed and hashed, output write-once under
`storage/bot-sentinel/research/zones01/` (as built in Slice 5). No outcome, hit-rate or P&L metric. M-5 and M-7 (live part) need
recorded `LiveCache` days; the 2026-10-17/18 sleep pauses are expected to appear as `z_gap` / `late_minute` there.

### 2.9 Replay / live parity and deterministic rebuild

- One function over `(minute, available_at)` for both paths (§8.4).
- Rebuild determinism: two builds byte-identical (ZT-19); artifact content-addressed by rows sha256; code hashes of
  `facts/zones.py`, `facts/zones01.py`, `state/{structure,swings,lifecycle,indicators}.py` recorded.
- Live cost: the current live rebuild is ~40 s; a full `zones01` scan per poll may not fit (M-9 measures it). A
  resumable path, like `ResumableStore`, is not in doc 28 and would be a separate decision.

---

## 3 · Unresolved ambiguities in doc 28 (not decided here)

**Update 2026-10-18:** all twelve were decided by the CTO and recorded in doc 28 revision 5 §1.3. Revision 5 raises one
new open item, R5-X1 (doc 28 §8.6), which gates Slice 3. The table below is kept as raised.

| ID | Where | Ambiguity | Why it matters |
|---|---|---|---|
| **A-1** | §8.1 | "`available_at` = the minute's **first settled** observation": is it the first `fetched_at_ms` at or after `close + SETTLE_SECONDS` (20 s), or the first fetch of any kind? | Defines `present(m, T)` for every live minute; parity tests need one answer. |
| **A-2** | §8.1, §8.3 | `LiveCache` keeps several `(fetched_at, candle)` rows per minute. Which **content** is used when a minute is revised after it became present, and is a post-presence content revision a `late_minute`, a REVISION, or ignored? §8.3.4 covers only minutes never present before `D(m)`. | Determines whether a zone can see two versions of one bar. |
| **A-3** | §8.3.5, §6.4.1 | A temporarily missing minute splits the run, which **resets Wilder ATR and swings** for all later entries of that run (`indicators.atr_as_of`, `segments`). Live could therefore form an FVG/OB after the hole that disappears once the minute is recovered, or miss one that appears later. Stored rows can't be deleted. Doc 28 blocks lifecycle events after `m*` but says nothing about **formations confirmed after `m*`** on that timeframe. Candidate rule: withhold all formations of a timeframe confirmed at or after the first unresolved minute until it resolves. | Without a rule, live can store zones replay never produces (a parity break, not a REVISION). |
| **A-4** | §8.1 | Live merges gated cache, DB archive and `LiveCache`. When a minute is in both the archive and `LiveCache`, which `available_at` applies (archive = close, cache = fetch time)? | Changes `present` for every archived live minute. |
| **A-5** | §4, §10 | **Live persistence.** `recorded_at` implies live rows are stored, but §10 specifies only the batch artifact + loader. Are live zones written to the DB, to a file, or kept in memory? Which `dataset_id` do live rows use? | Decides whether 2B-live writes anything. |
| **A-6** | §5.2.7, §6.5 | `ob_duplicate_break` and `k` are not exposed by `_order_blocks`, and `facts/zones.py` must stay byte-identical. Options: (a) `zones01` re-walks `structure(s).events` with a copy of the selection logic for counting only, cross-checked against `_order_blocks` output; (b) record counts as not measured. | (a) duplicates logic that could drift; a test pinning equality limits that. |
| **A-7** | §10 | Contents of `params` / `params_hash` are not listed. Proposed: thresholds, `OB_SEARCH_BARS`, `SWING_K`, `ZONE_TFS`, expiry 120, deadline 60, `HISTORY_START`, closed-day list. | Changing any of these must change the hash. |
| **A-8** | §5.3, §8.2 | `sessions.closed` reads `definition.closed_trading_days()`, which depends on the **active lq definition** (lq-0.2 has no Good Friday). `zone-0.1` is not a registered definition. Which calendar is it pinned to (presumably lq-0.5's)? | Changes buckets, `E` and `D(m)` around listed closed days. |
| **A-9** | §8.3 | `z_gap` at `D(m*)` when `D(m*)` falls inside a closed window is impossible (the 60th open minute closes in open time), but `T` in live may sit in a closure. Confirm that deadline evaluation needs no special case at the weekend (believed none). | Low; to be confirmed by ZT-15's pre-weekend hole. |
| **A-10** | §8.5, §11 step 7 | The hole re-request changes `live/feed.py` polling. Doc 28 calls it operational, but it alters feed behaviour. Is it inside the 2B-live authorization or a separate operational approval (together with keep-awake / supervision)? | Scope of 2B-live. |
| **A-11** | §11 step 4–5 | M-1 / M-2 scripts are "committed, hashed". Research scripts whose hashes are recorded are marked `-text` in `bots/tradegenome_sentinel/research/.gitattributes`, **a staged parallel-session file**. | Editing it would alter the shared staged set (see §4). |
| **A-12** | §2.1, §11, §15 | Stale text: `observer_mtf.py`, `execution_selector.py`, `mtf.js`, `execsel.js` and the `live/source.py` / viewer MTF hunks are committed (`77c707ec`) and owned by this session; "Phase 1 still open" changes on signature. | Documentation only; a revision-5 note would fix it. |

---

## 4 · Ownership conflicts and safeguards

| Path | Owner / state | Phase 2B need | Safeguard |
|---|---|---|---|
| `engine/*`, `modules/sweep_reclaim/module.py`, `research/{plan,replay}.py`, `viewer/candidates.py`, `tests/test_sentinel_modules_p4.py`, sr05 files | parallel session, **staged** | none (C-3, Z-10) | never opened for writing |
| `research/.gitattributes` | parallel session, **staged** | only if hashed research scripts live in `research/` (A-11) | put `zones01` scripts in a new folder with its **own** `.gitattributes` (e.g. `research/zones01/.gitattributes`), so the staged file is untouched |
| docs 12 / 13 / 22 / 26 | parallel session, staged | none | not touched |
| docs 15 / 16 / 17, `HANDOVER.md`, `todo.md` | unstaged, not this session's | none | not touched |
| `context/market_context.py` | committed, unowned changes: none | additive provider (slice 4) | additive hunk only; diff reviewed before staging |
| `live/source.py`, `live/feed.py` | committed (`77c707ec`, `cf2cda3`), this session | 2B-live (slice 7) | only after A-1–A-5, A-10 are decided |
| `viewer/static/*` | committed, this session; `viewer/candidates.py` staged by the parallel session | 2C (not in 2B) | out of scope |

**Commit procedure for every slice** (as for Phase 1): temporary `GIT_INDEX_FILE`, `read-tree HEAD`, add only the
slice's paths, `write-tree`, `commit-tree`, `update-ref HEAD <new> <old>`, then sync only those paths in the shared index.
Before and after: `sha256(git diff --cached --raw)` must equal `f7386b40…` (or the parallel session's then-current
value). Never `git add -A`, reset, checkout, clean or stash. Commit only on explicit approval.

---

## 5 · Files and dependencies

| File | New / modified | Depends on | Slice |
|---|---|---|---|
| `bots/tradegenome_sentinel/facts/zones01.py` | new | `facts/zones` (`_fvgs`, `_order_blocks`), `state/structure`, `state/lifecycle` predicates, `state/indicators`, `data/sessions`, `data/session_series` | 1–3 |
| `bots/tradegenome_sentinel/facts/zones01_stream.py` + `tests/test_sentinel_zones01_stream.py` | new | `zones01`, `data/session_series` | 3 |
| `bots/tradegenome_sentinel/tests/test_sentinel_zones01.py` | new | the above; `tests/test_sentinel_facts` fixtures | 1–3 |
| `bots/tradegenome_sentinel/context/market_context.py` | modified (additive) | `zones01` | 4 |
| `bots/tradegenome_sentinel/research/zones01/{build.py, measure.py, .gitattributes}` | new | `zones01`, `observer_mtf.series_m30`, `data/gate` | 5 |
| `storage/bot-sentinel/research/zones01/zones_zone-0.1_<rows-sha>.json` (development research artifact) | new, write-once | build | 5 |
| `storage/bot-sentinel/research/zones01/{measure,timing}_*.json` | new, write-once | measure | 5 |
| `storage/bot-sentinel/observer/0c6c9a4616ea/zones_zone-0.1_<rows-sha>.json` (loadable artifact, doc 28 §10) | not built; scope is a Slice 6 decision (§7, pre-G6) | build | 6 |
| `bots/tradegenome_sentinel/store/zone_load.py` + `tests/test_sentinel_zone_load.py` | new | `store/observer_load` (`Conflict`), DB | 6 |
| `live/source.py`, `live/feed.py`, `tests/test_sentinel_live.py` | modified | `zones01`, `LiveCache` | 7 (2B-live) |
| doc 28 (revision note), doc 30 | docs | — | each slice |

No migration. No change to `facts/zones.py`, `facts/model.py`, `definition.py`, regime or structure code.

---

## 6 · Staged sequence with an acceptance gate after each slice

| Slice | Content | Tests | Gate (CTO accepts before the next slice) |
|---|---|---|---|
| **0** | Decide A-1 … A-12. Doc 28 revision 5 records the answers. | — | **G0:** all ambiguities closed in writing |
| **1** | `zones01` detection: `zone_key`, Z-2 filter, OB via `_order_blocks`, `derived_from` mapping, B-1, counters | ZT-1 … ZT-7, ZT-14, ZT-23, ZT-21 (formation part), ZT-22 | **G1:** formations equal lq-0.5 minus Z-2 on 1H and `_fvgs` minus spanning on 5M; `facts/zones.py` hash unchanged; full Sentinel suite passes except the two documented exceptions |
| **2** | Lifecycle on final data (`available_at = close`): events, precedence, expiry calendar, `state_at`, `overlaps` | ZT-8 … ZT-13, ZT-18 | **G2:** prefix and future-replacement properties hold at the sampled cuts; every precedence case covered |
| **3** | Missing-data resolution: `D(m)`, `present`, recovery, `z_gap`, late correction, formation rule from A-3; needs R5-X1 decided | ZT-15, ZT-16, ZT-17, ZT-20 (synthetic streams) | **G3:** live and replay agree on identical `(minute, available_at)` streams; restart equals uninterrupted run |
| **4** | Additive `MarketContext` provider | ZT-21 (consumer part); existing `ctx` / `sweep_reclaim` suites unchanged | **G4:** no diff in existing provider outputs |
| **5** | Build + measurement scripts, artifact, M-1 … M-9 (development only) | ZT-19 (two builds byte-identical), ZT-22 | **G5:** measurement report reviewed; artifact hash and reproducibility recorded |
| **6** | Loader, plan only | ZT-24, ZT-19 (loader part) | **G6:** plan shows expected inserts, 0 conflicts; isolation tests pass; **`--commit` needs a separate approval** |
| **7** | 2B-live (only if authorized after G6; A-1–A-5, A-10 decided) | ZT-20 on recorded `LiveCache` days, M-5, M-7, M-9 | **G7:** live = replay over the recorded stream; rebuild cost measured |

Each slice: targeted tests, then the full Sentinel suite on an exported exact tree; a commit only on explicit approval,
with the temporary-index procedure of §4.

---

## 7 · Gate records

### G1 — Slice 1 (detection): ACCEPTED with the two known exceptions (2026-10-18)

| Item | Result |
|---|---|
| Candidate tree | `6573f76af21913bd1b9af23fffb1d0862be7ce09` = `HEAD 77c707ec` + `facts/zones01.py` (`e86ab75b`) + `tests/test_sentinel_zones01.py` (`26958f16`); temporary index, not staged, not committed |
| Slice 1 tests | 36 passed (working tree and exported tree) |
| Full Sentinel suite, exported tree | **742 passed, 2 failed, 50 skipped** (21 min 02 s). Failures: only `test_sentinel_dealing_range_02` and `test_sentinel_fact_identity` (doc 29 §11.5, accepted) |
| First run (tree `908503d7`) | 741 passed, 3 failed: plus `test_zt22`, which hashed raw bytes while the working copy of `facts/model.py` is CRLF. Fixed: the pin hashes LF-normalized content and pins the committed blob's value |
| Development counts | equal doc 28 §5.4 on all four timeframes; B-1 count 0; max `k` 14 / 14 / 11 / 12; 0 key collisions; 1H equals the frozen lq-0.5 snapshot minus Z-2 |
| Frozen evidence, shared index | unchanged (`f7386b40…`, 47 staged paths) |

### G2 — Slice 2 (lifecycle over final data): ACCEPTED by the CTO with the two known exceptions (2026-10-18)

| Item | Result |
|---|---|
| Candidate tree | `80bf40f88dd7362f3270d484eeec48b9f125aa27` = `HEAD 77c707ec` + `facts/zones01.py` (`a8d540a5`) + `tests/test_sentinel_zones01.py` (`f03c6a9a`); temporary index, not staged, not committed |
| zone-0.1 tests | 59 passed (36 Slice 1 + 23 Slice 2: ZT-8 … ZT-13, ZT-18, deadlines) |
| Full Sentinel suite, exported tree | **765 passed, 2 failed, 50 skipped** (21 min 24 s); only the two accepted failures |
| Prefix / future replacement | lifecycles at T = cut equal the full lifecycles up to the cut at 3 cuts (daily break, after the Sunday reopen, weekday); a replaced future leaves earlier events unchanged and changes later ones |
| Precedence | same-bar touch → partial → full; `z_invalid` over `z_expired` at the same instant; touch and invalidation inside one own bar at their own instants; confirming bar excluded |
| Gaps (final data) | pause before `D(m*)` (`observation_pending`), `z_gap` at `D(m*)` → UNKNOWN, expiry before `m*` wins; `D` skips the weekend and the daily break (A-9) |
| Development data | the gated 1M data to `DEV_TO` has **0 missing minutes**, so R5-X1 does not arise there; 1H lifecycles: 187 touch / 180 partial / 171 full / 162 invalid / 50 expired, 3 still open; ordered, one terminal, nothing after `E` |
| Cost | 5M development lifecycles 17 s (an index lookup replaced a per-zone dict: 137 s → 17 s, same output) |
| Interpretation to confirm | `overlaps` requires a positive-height intersection: zones sharing only an edge do not overlap (§9 says "intersect") |

### G4 — Slice 4 (consumer view): criteria met, placement deviation awaiting CTO decision (2026-10-18)

**Conflict found.** The planned additive provider in `context/market_context.py` (doc 28 §11 step 3) broke two existing
governance tests:
- `test_sentinel_modules_p4::test_zero_core_edits_since_the_p3_freeze_except_the_pinned_eng_0_3_files`: `context/` is
  frozen core since the P3 freeze;
- `test_sentinel_instrument_context::test_a_context_answers_only_for_its_own_time`: the public `MarketContext` API is
  pinned.

Neither test was changed (the first is in the parallel session's staged set). The edit was reverted; `context/` equals
`HEAD`.

**Implemented instead (needs CTO acceptance):** `facts/zones01.zones_at(ctx, tf)` → `ZoneState` (zone, events at ≤ t,
state, `observation_pending`, `layer = "zone-0.1"`). It reads only the context's public point-in-time API (`ctx.t`,
`ctx.entries`), so it cannot see anything closing after t. `PROVIDERS`, `MarketContext`, `ctx.fvgs` and
`ctx.order_blocks` are unchanged; `CONTEXT_VERSION` stays `ctx-0.1`, so P4 run identities are unaffected.

| Item | Result |
|---|---|
| Candidate tree | `a53a19f5e95a6cfdea32afaf0cc574ceb5fbf037` = `HEAD 77c707ec` + `facts/zones01.py` (`95b713b6`; G2 blob + 27 added lines, 0 removed) + `tests/test_sentinel_zones01.py` (`14b9a7c9`) |
| zone-0.1 tests | 67 passed (59 + 8 Slice 4) |
| ZT-21 consumer | `zones_at` = detection and lifecycle on data truncated at t (3 instants, all 4 timeframes); 5M FVGs = `ctx.fvgs("5M")` minus spanning; existing providers give identical results with and without zone reads |
| `sweep_reclaim` / context / engine, working tree (with the staged sr-0.5 changes) | **132 passed** (modules P4, sr05, oracle sr05, accept / amend sr05, instrument context, engine core / gamma / c4) |
| Full Sentinel suite, exported tree | **773 passed, 2 failed, 50 skipped** (22 min 21 s); only the two accepted failures |
| Frozen evidence, `context/`, shared index | unchanged (`f7386b40…`, 47 staged paths) |
| Not done | no memo (each call re-runs detection and lifecycle on the prefix; cost is for M-9); overlap rule and R5-X1 untouched; 30M needs a `30M` series in the context (not in the instrument calendar's default set) |

**G4 decision (CTO, 2026-10-18):** `facts/zones01.zones_at(ctx, tf)` accepted as the consumer-side provider; `context/` is
not changed.

### G5 — Slice 5 (build and measurements): criteria met, awaiting CTO acceptance (2026-10-18)

**Commands** (repository root, `bots/.venv/Scripts/python.exe`):
- `-m bots.tradegenome_sentinel.research.zones01.build --write` (twice);
- `-m bots.tradegenome_sentinel.research.zones01.measure --write` (twice).

**Basis.** Gated 1M cache, dataset `0c6c9a4616ea`, truncated before DEV_TO 2026-06-24 00:00 IST; zones counted by
`confirmed_at` in [2026-02-19, 2026-06-24) IST (doc 28 §5.4 basis; note: `data/gate.PERIODS` development starts
2026-02-01). `params_hash` `e9f6cd559bc8a50a`; calendar lq-0.5. Validation and holdout not read.

| Output (`storage/bot-sentinel/research/zones01/`) | sha256 | Reproducibility |
|---|---|---|
| `zones_zone-0.1_f93151d8db9e.json` (2,386,694 B; rows sha256 `f93151d8…`) | `2466a8b7…` | second build byte-identical (write-once accepted) |
| `measure_2b8e27fca0e9.json` (deterministic results) | `2b8e27fc…` | second run identical |
| `timing_2b8e27fca0e9_1.json` (run 1, idle machine) / `_2.json` (run 2, concurrent with the suite) | — | timings, not deterministic |

The artifact is a development-period research artifact, not the dataset-wide artifact for loading (Slice 6 decision);
the observer directory is unchanged.

| ID | Result (development) |
|---|---|
| M-1 | 5M fvg 1,274 bull / 1,347 bear, ob 197 / 208 (24,300 bars); 15M 385 / 398, 57 / 64 (8,100); 30M 152 / 186, 17 / 24 (4,050); 1H 70 / 88, 8 / 13 (2,025). Rejected by Z-2: 25 / 13 / 11 / 12. OBs lost to Z-2: 3 / 0 / 2 / 0 |
| M-2 | median size: FVG 0.56 / 0.52 / 0.54 / 0.60 ATR, OB 1.04 / 1.10 / 1.02 / 1.03 ATR; OBs per qualifying break 0.175 / 0.154 / 0.109 / 0.115 (full distributions in the file) |
| M-3 | 0 key collisions; 0 duplicate events; `ob_duplicate_break` 0 in the window (1 on 5M before it) |
| M-4 | terminal shares invalid / expired / open: 5M 0.786 / 0.214 / 0.0003; 15M 0.774 / 0.216 / 0.010; 30M 0.770 / 0.216 / 0.013; 1H 0.749 / 0.235 / 0.017. Median own bars to touch / partial / full: 2 / 4 / 6 (5M), 2 / 4 / 6 (15M), 2 / 5 / 8 (30M), 2 / 5 / 7 (1H) |
| M-5 | 0 missing 1M minutes in the data; 0 `z_gap`; 0 pending. Live part not measured (Slice 3, R5-X1) |
| M-6 | max `k` 14 / 14 / 11 / 12; `ob_expired_before_available` 0 |
| M-7 | 200 instants: 632,974 detections and 85,176 lifecycles compared, **0 mismatches**. Live part not measured (Slice 3 / 2B-live) |
| M-8 | 1H = frozen lq-0.5 snapshot minus Z-2 (179 = 179); 5M FVGs = lq-0.5 `_fvgs` minus spanning (3,193 = 3,193); `facts/zones.py` and snapshot hashes unchanged |
| M-9 (run 1) | full build: series 8.0 s; detect / lifecycle 3.0 / 18.5 s (5M), 0.7 / 8.9 (15M), 0.2 / 5.0 (30M), 0.1 / 3.5 (1H); traced peak 12.1 / 3.5 / 1.5 / 1.3 MiB. `zones_at` over 5 instants: mean / max 5.0 / 8.6 s (5M), 2.9 / 4.5 (15M), 2.2 / 3.3 (30M), 1.7 / 2.5 (1H); every call equal to the full build up to t |

**Performance targets.** Doc 28 sets **no hard budget** (M-9 is measurement only; doc 23 T-12 / D-8: no budget). The
incremental live-rebuild delta against the current ~40 s is not measurable before 2B-live.

**Hot path (cProfile, one 5M `zones_at`).** `lifecycle` loop 4.4 s own time of 12.9 s profiled; `Entry.closes_at`
(recomputing `opened_at + tf.delta` through an enum property, 1.6 M calls) ≈ 4.6 s cumulative. **Smallest safe
optimization (proposed, not applied):** read the precomputed `SessionSeries._closes` by index inside `lifecycle`
instead of `Entry.closes_at` — identical values, so identical outputs; expected ≈ 35 % less. A larger, separate option:
a caller-held cache of ended lifecycles (valid by the prefix property, M-7), as tried in the reverted context attempt.

| Gate item | Result |
|---|---|
| Candidate tree | `b6e1fbfb226ad034483e5bad93385308a75c5e63` = `HEAD 77c707ec` + `facts/zones01.py` (`95b713b6`, unchanged since G4) + `tests/test_sentinel_zones01.py` (`2be2daa4`) + `research/zones01/{__init__.py, .gitattributes, build.py (2e0f6e02), measure.py (a46fc03c)}` |
| zone-0.1 tests | 68 passed (67 + ZT-19) |
| Full Sentinel suite, exported tree | **774 passed, 2 failed, 50 skipped** (22 min 45 s); only the two accepted failures |
| Frozen evidence, `context/`, shared index | unchanged (`f7386b40…`, 47 staged paths); `research/.gitattributes` differs from HEAD only by the parallel session's staged lines |

**G5 decision (CTO, 2026-10-18):** Slice 5 accepted; apply the `closes_at` optimization.

### G5-b — `lifecycle` reads the precomputed closes (2026-10-18)

**Change** (`facts/zones01.py` only; `95b713b6` → `806bb000`): `lifecycle` iterates the 1M indices
`[first_index_from(confirmed_at), bisect_right(m1._closes, T))` and takes `x = m1._closes[j]` instead of evaluating
`Entry.closes_at` per minute and breaking at the first close after T. `_closes` is `[e.closes_at for e in entries]`,
built once by `SessionSeries` and sorted, so the stop index is exactly the old break point and every `x` is the same
value. Detection, events, ordering, states, expiry and gap handling are untouched.

**Regression tests** (`tests/test_sentinel_zones01.py`, +4): a verbatim copy of the G5 loop as the reference;
optimized = reference for every third zone on all four timeframes at T = end and at each event instant, E,
`confirmed_at` and the CUTS, each exactly and ± 1 s (> 1,000 calls); and around a gap deadline at D − 1 s, D, D + 1 s
(pending flag included). Mutation check: `bisect_left` in place of `bisect_right` fails all 4.

| Check | Result |
|---|---|
| zone-0.1 tests | 72 passed |
| Development artifact rebuild | rows sha256 `f93151d8…` (unchanged) |
| `measure_4e75e3efc6ab.json` vs `measure_2b8e27fca0e9.json` | equal except `basis.code_sha256["facts/zones01.py"]` |
| `zones_at` equal to full build up to t | true on all four timeframes |

| M-9 (idle machine) | before (`timing_2b8e27fca0e9_1`) | after (`timing_4e75e3efc6ab_1`) |
|---|---|---|
| lifecycle 5M / 15M / 30M / 1H | 18.5 / 8.9 / 5.0 / 3.5 s | 8.1 / 3.3 / 1.9 / 1.5 s |
| `zones_at` mean 5M / 15M / 30M / 1H | 5.0 / 2.9 / 2.2 / 1.7 s | 2.55 / 1.22 / 0.83 / 0.72 s |
| `zones_at` max 5M / 15M / 30M / 1H | 8.6 / 4.5 / 3.3 / 2.5 s | 4.05 / 1.86 / 1.22 / 1.06 s |
| detect 5M | 3.0 s | 3.0 s |

| Gate item | Result |
|---|---|
| Candidate tree | `732e1f661e5d8009e6973477cb73f3cefe281191` = G5 tree with `facts/zones01.py` `806bb000` and `tests/test_sentinel_zones01.py` `30847ea2` |
| Full Sentinel suite, exported tree | **778 passed, 2 failed, 50 skipped** (22 min 10 s); only the two accepted failures (`dealing_range_02` 1168 > 2500; `fact_identity` 6 lq-0.2 collisions) |
| `context/`, `facts/zones.py`, `sweep_reclaim`, frozen evidence, DB, shared index | unchanged (`f7386b40…`, 47 staged paths); nothing staged or committed |

**G5-b decision (CTO, 2026-10-18):** accepted as behavior-preserving; G5 artifact and measurement files kept unchanged. Slice 3 waits for the R5-X1 decision.

### G3 — Slice 3 (arrival stream, R5-X1 Option A `known_at`): ACCEPTED with the two known exceptions (2026-10-19)

New `facts/zones01_stream.py` (`e1a4b12d`) and `tests/test_sentinel_zones01_stream.py` (`9d749c98`, 20 tests); doc 28
revision 6. `known_at` = max(`at`, resolved `available_at`/deadline of every minute the row depends on), never
`recorded_at` or the wall clock; visible at t iff `at <= t` and `known_at <= t`; stored as `attributes.known_at_ms`
only when it differs from the market instant (no migration).

| Criterion | Test(s) |
|---|---|
| Final data: `known_at` = `at`; G5 rows reproduced | `test_final_data_rows_equal_detection_and_lifecycle_and_known_at_equals_at`, `…with_a_hole_still_has_known_at_equal_to_at`, `test_g5_development_rows_are_reproduced_through_the_stream` |
| ZT-15 recovery before / exactly at D; weekend hole | `test_zt15_a_recovered_minute_resumes…[before_deadline]`, `[exactly_at_deadline]`, `test_zt15_closed_minutes_do_not_count_a_hole…` |
| ZT-16 timeout → `z_gap` at D, UNKNOWN; late arrival never applied; A-1/A-2/A-4 | `test_zt16_a_minute_missing_at_its_deadline…[never]`, `[after_deadline]`, `test_zt16_a_blocked_expiry…`, `test_zt16_a1_a2_a4…` |
| ZT-17 withholding, recovery with original `confirmed_at`, post-gap formation; A-3 guard (injected formation) | `test_zt17_while_a_minute_is_unresolved…`, `…after_recovery…`, `…after_the_deadline…`, `test_zt17_the_a3_guard_withholds…` |
| ZT-20 live = replay; restart = uninterrupted | `test_zt20_live_polls_equal_the_replay…`, `test_zt20_a_restart…` |
| Stored form; visibility; insert-only; no provider change | `test_known_at_is_stored_in_the_existing_attributes_json…`, `test_no_row_is_visible_before_known_at_and_a_published_row_never_changes`, `test_slice3_leaves_the_final_data_layer_and_providers_unchanged` |

Mutations killed: `known_at := at`, exclusive deadline, exclusive settle, event `known_at` := zone `known_at`, and
no-withholding (by the A-3 guard only — with current params the post-gap ATR warm-up outlasts D, so real detection
cannot form in the window; see doc 28 §8.6).

| Gate item | Result |
|---|---|
| Targeted regression (zones01, zones01_stream, instrument_context, modules_p4, sr03, sr04, sr05), working tree | **196 passed** (21 min 05 s) |
| Candidate tree | `4b6892d113fcade6034d707931d921c7a6cf570f` = G5-b tree + `zones01_stream` `e1a4b12d` + its test `9d749c98` |
| Full Sentinel suite, exported tree | **798 passed, 2 failed, 50 skipped** (30 min 10 s); only the two accepted failures (`dealing_range_02` 1168 > 2500; `fact_identity` 6 lq-0.2 collisions); +20 vs G5-b = the new tests |
| G5 reproduction (no files written) | rows sha256 `f93151d8…`; measure sha256 `4e75e3ef…` = `measure_4e75e3efc6ab.json`; that file differs from `measure_2b8e27fca0e9.json` only in `code_sha256["facts/zones01.py"]` (G5-b) |
| `context/`, `facts/zones.py`, providers, `sweep_reclaim`, frozen evidence, DB, shared index | unchanged by Slice 3; HEAD `77c707ec`; staged hash `f7386b40…`, 47 paths identical to the saved list; nothing staged or committed |

### Pre-G6 — open items before Slice 6 (2026-10-19; nothing implemented)

- **Overlap (§9), for CTO confirmation; code unchanged.** `overlaps` returns an intersection only when both zones are
  visible (`t >= confirmed_at`) and non-terminal at t (mitigated states count as live), and `max(bottoms) <
  min(tops)` (positive height): a shared edge is no overlap; containment and identical ranges are. No kind, side or
  timeframe restriction. It reads final-data events; stream callers must pass `visible()` rows. No consumer exists
  (`zones_at` exposes none). ZT-18 covers the shared edge, visibility and the terminal instant.
- **Development window: consistent.** doc 28 §5.4, `build.DEV_FROM`, the zones01 test and every artifact's
  `identity.periods` use 2026-02-19 (lq-0.2 amendment D1, `data/gate_lq02.PERIODS`); `data/gate.PERIODS` (2026-02-01)
  is the pre-amendment table, not used. §5.4 counts match G5 M-1 exactly (§5.4 FVGs are pre-Z-2). `DEV_FROM` is a
  duplicated literal in `build.py` and the test, not imported.
- **Slice 6 gaps:** loadable artifact scope (development artifact `f93151d8` vs a dataset-wide build reading
  validation/holdout bars); storage of `top` / `bottom` (no DDL column; `zones01_stream.records` shows them as
  top-level keys); counts (Z-2, `ob_duplicate_break`, B-1) artifact-only; a new build script (editing `build.py`
  changes its recorded hash and would make a G5 rebuild conflict with the write-once file); MySQL available read-only
  for the plan run and dataset `0c6c9a4616ea` present in `sentinel_datasets`.

## 8 · Trader-first delivery stages (CTO directive 2026-10-19; working tree only, nothing staged or committed)

No Slice 6 loader: every layer below is computed in memory by the viewer (the regime-0.3 / struct-0.1 precedent) and
never written to the database. Each layer keeps its version and is named on screen; nothing is merged with lq-0.5.

### S1 — zone-0.1 replay overlay

- `viewer/zones01_overlay.py`: at viewer start, `zones01_stream.evaluate(final(gated 1M < DEV_TO), DEV_TO)`; the rows
  are re-serialised in the G5 row form and must hash to the accepted artifact (`f93151d8…`) or the overlay is refused.
  Days from 2026-06-24 IST are answered `sealed` (validation / holdout). `/api/day` carries `zones01`; `/api/meta`
  its status, hash and timings. Zones 28.7 s + rej-0.1 7.0 s + zsu-0.1, in a background thread like MTF.
- `viewer/static/zones01.js` (Node-tested): a row is shown at t only when `at <= t` and `known_at <= t`; the state is
  projected from the visible events only (`state_at` precedence); `paused` / `unresolved` from the holes list; §9
  overlap as of t; the lq-0.5 twin (same kind, tf, side, anchor) is named "≡ lq-0.5", never merged.
- Page: own canvas under the candles (sky bull / pink bear, FVG dashed / OB solid, hatched while paused); a zone panel
  (nearest 14 by edge distance: state, rejection, setup, confirmed, last event; detail with bounds, times, known_at,
  expiry, events, overlaps, twin). Chart drawing is **off by default** until the owner's visual review; the lq-0.5
  POI lines are unchanged. Timeframe switches never move the replay clock. `?at=<ISO>&zones=15M,1H` opens a state.
- Tests `test_sentinel_viewer_zones01.py` (17): payload fields; day window; holes; sealed / pending / error; refusal on
  a hash mismatch; **page = `evaluate(stream, t)` at every flip instant** on final data, a late minute, a missing
  minute (UNKNOWN only from D), a withheld formation; overlap parity with `zones01.overlaps`; twin; a real development
  day; wiring (own canvas, off by default, no lq-0.5 colours, replay clock only).

### S2 — live integration

- `live/feed.py`: `LiveFeed.available_ms` — per stored minute, the fetch time of the observation that made it
  canonical (poll, and `LiveCache.load` on restart); in memory only, the cache format is unchanged.
- `live/source.py`: each rebuild evaluates the recorded stream (`zones01_stream.recorded`, A-1 settled-first, A-4
  live over archive) at the feed clock T, from a fixed start `zones01_overlay.live_start` = UTC midnight 14 days
  before the gated end (2026-09-26). Failures are surfaced (`status.mtf.zones01`), never fatal to the facts build. The
  page uses the evaluation instant in Live.
- Fixed-start contract, measured on the development data (starts 03-02, 04-06, 05-11, 06-01 vs full history): every
  zone confirmed after its first day has the same key, bounds, times and events; only the `atr` attribute's trailing
  decimals differ (Wilder memory) and at most 5 FVGs within the first hours are missing. Tested on synthetic data.
- Cost on today's data (8,828 live + 3,616 archive minutes): **2.3–2.4 s** per evaluation warm (5.8 s cold), plus
  about 1 s for rej-0.1, on a ~39 s rebuild (about +8 %). Rows become known a median 22 s after the candle close.
- Tests `test_sentinel_live_zones01.py` (7): fetch times and reload; rows = an independent stream evaluation; nothing
  known after T; live rows known exactly at the settled fetch; payloads and timing; failure isolation; live / replay
  parity at every instant; the fixed start.
- **Open policy item (not changed):** 2,729 minutes of 2026-10-13 … 10-16 were fetched after their deadline by the
  catch-up polls after three viewer restarts. Under A-2 / A-3 they are never applied, so zone-0.1 live shows gaps /
  UNKNOWN there while lq-0.5 uses the backfill; 2026-10-16 onward is clean. Keeping strict R5-X1 or treating a
  catch-up backfill as archive is an owner decision.
- Not verified: the live overlay in a browser (a second live viewer would append to the shared LiveCache; the running
  viewer was not restarted).

### S3 — rej-0.1 closed-candle rejection (`facts/zones01_reject.py`)

The owner-approved P28 confirming candle (lq-0.1 §2.6, sr-0.1 §6.2) applied to every zone-0.1 zone; no new
threshold. A 3M bar closing at C rejects zone q when: R1 it opens at or after q's confirmation; R2 it traded into the
zone; R3 it closes in the zone's direction; R4 it closes beyond the near edge; R5 all its minutes are present; R6 q is
live at C (a terminal event at C wins); R7 C is within q's observed lifecycle. Every qualifying bar is a rejection;
`known_at` = max(zone known_at, resolution of every minute closing by C), = C on final data; never revised.
Development scope: 12,670 rejections; zones with at least one: 5M 58 %, 15M 69 %, 30M 74 %, 1H 77 % — a common
event, weak as a filter on its own. Tests `test_sentinel_zones01_reject.py` (17): each condition; brute-force
completeness; no rejection after the end; resolver = stream `known_at`; prefix property on final / late / missing
streams; page visibility from known_at. Owner confirmation pending: 3M as the confirmation timeframe for 5M–1H zones.

### S4 / S5 — zsu-0.1 setup assessment and trade preparation (`setups/zone_setup.py`)

Integration contract (each layer named in every payload): zone-0.1 zone · rej-0.1 trigger · regime-0.3 4H/1H/15M
bias (the viewer's alignment rule) · regime-0.3 `atr` = `atr_through` (O-11) · lq-0.5 liquidity target (P23) ·
RiskPolicy `xau-lq01-1`, fee `coindcx-fee-1`, spread unknown, slippage row 0.25. One assessment per rejection at C:
entry_ref = the confirming close (P24); stop = zone far edge ∓ max(0.10 × ATR(5M), 0.20) (P30 with PX := the zone's
far edge — **the one new mapping, owner confirmation pending**); target P23; checks min room 10, gross RR 1.5, stop ≥
0.25 × ATR(15M); `HTF.AGAINST` / `HTF.UNKNOWN` block ACTIONABLE. Assessments wait until the facts / regime build
covers C. The `engine/` + `modules/` stack (lq-0.5, regime-0.2, `sweep_reclaim`; staged by the parallel session and
protected) is **not** changed or merged: zsu-0.1 is a separate display-and-research layer.
Page: setup status per zone (watching · in zone · rejected · actionable / blocked) and a trade-preparation table
(entry, stop / invalidation, target, 1R, room, RR gross / net after costs, fee rows, spread **unknown**, slippage,
checks, bias, block codes), with ZSU lines on the chart; labelled "development · provisional · not evidence", price
points and R only (multiplier unverified), no orders. Tests `test_sentinel_zone_setup.py` (17): fact state =
`Fact.state_at`; target = `modules/common.nearest_target`; alignment = `mtf.js` for all 216 label combinations;
exact levels; every block code; the input-end guard; the page status sequence; the measurement's setups.

### S6 — development measurement (`research/zones01/setups_dev.py`; not evidence)

zsu-0.1 ACTIONABLE assessments → the unchanged sim-0.1 `Simulator` (CS-4 seal at DEV_TO, E-1 … E-12, §6.1 walk,
POSITION_OPEN / DAILY_LIMIT, base variant), development period only; output to a scratch file, nothing under storage/.

| Book | Setups | Closed | Gross R / trade | Net R, fee-1, slip 0 | fee-1, slip 0.25 | fee-gst, slip 0.50 | PF (fee-1, 0.25) |
|---|---|---|---|---|---|---|---|
| all rejections | 7,716 | 321 | −0.05 | −0.19 | −0.26 | −0.36 | 0.70 |
| first rejection only | 2,091 | 316 | −0.09 | −0.24 | −0.32 | −0.42 | 0.65 |

Exits (all rejections): stop 219, time 77, target 25. Every timeframe, kind and direction slice is negative.
**zsu-0.1 shows no edge in development; a P7 validation run is not justified for it** (validation stays sealed).
Assessments 10,520 (7,716 ACTIONABLE; blocks: RR 1,630, HTF.AGAINST 696, room 391, no target 360, stop 115).

### Gate record (2026-10-19)

| Item | Result |
|---|---|
| Full Sentinel suite, **working tree** (MySQL and local research data present) | **944 passed, 1 skipped, 0 failed** (33 min 51 s); 945 collected; +58 new tests (17 + 7 + 17 + 17) |
| The two known failures | Did not fail here. (Corrected in the stabilization gate below: `dealing_range_02` needs the gitignored frozen ledger; `fact_identity`'s snapshots are tracked — its cause was choosing the "current" snapshot by file mtime.) |
| Neighbouring suites after S1 (viewer, live, zones01, stream) | 270 passed |
| Integrity | HEAD `77c707ec`; staged hash `f7386b40…`, 47 paths identical; G5 files unchanged; `facts/zones01.py` `806bb000`, `zones01_stream.py` `e1a4b12d` unchanged; no DB write; viewer :8766 not restarted (LIVE, 0 failures); inspection viewer on :8767 `--no-live` only |

### Stabilization gate (CTO directive 2026-10-19; working tree only, nothing staged or committed)

**1 · Fix: fully mitigated zones gave new ACTIONABLE setups → zsu-0.2** (`setups/zone_setup.py`; zsu-0.1 superseded).
The assessment now reads the zone's events with `at <= C`; a zone FULLY_MITIGATED at C is BLOCKED with
`ZONE.FULLY_MITIGATED` (first code; other failing checks still reported; levels still shown for context). The zone,
its events and its rejections stay visible; rej-0.1 is unchanged. Each assessment carries `zone_state`. Development
scope, before → after: ACTIONABLE 7,716 → 4,530 (4,107 assessments carry the new code); closed trades 321 → 323;
net R / trade (fee-1) at slippage 0 / 0.25: −0.19 / −0.26 → −0.23 / −0.30; PF (0.25) 0.70 → 0.65. Still no edge;
zsu remains **experimental** (contract `status` "experimental · development · provisional · not evidence").

**2 · Calculation audit.** Hand-computed for a long and a short: entry_ref = confirming close (P24); stop = far edge ∓
max(0.10 × ATR(5M), 0.20) (P30 floor tested); target P23; 1R = |entry − stop|; room = |target − entry|; fees 0.0001 ×
entry and 0.0001 × target; cost_total = both fees + 2 × 0.25 slippage; RR gross = room / 1R, RR net = (room − cost) /
(1R + cost), both truncated. Finding: rr_net excludes the unknown spread — now stated in the payload
(`spread_included: false`, contract `costs`) and on the page ("after known costs …; the spread is unknown and not
included"). Spread stays `null` per fill; no currency, P&L, notional, lot or quantity field exists (tested).

**3 · Visibility validation.** Targeted suites (zones01, stream, rej-0.1, overlay, live zones, setup, viewer MTF,
live, execsel, viewer source): **259 passed**.

**4 · The two known tests — root causes and reproducible repair (assertions unchanged).**
- `fact_identity`: the snapshots are tracked; the test chose the "current" snapshot by file **mtime**, and a fresh
  checkout gives every file the same mtime, so it could pick OLD (the six recorded collisions) itself. Now: every
  snapshot except OLD, by name, each checked (parametrized), plus a test that one exists.
- `dealing_range_02`: `p4_7450d0eebdb9/ledger.jsonl` (43 MB) is gitignored; without it only the 1,168 walk instants
  remain (> 2500 fails). Now the ledger's 1,597 `against.dealing_range` instants are in
  `tests/data/dealing_range_02_ledger_instants.json`, bound to the sha256 in the tracked `summary.json`
  (`5c886295…`); when the ledger is present its bytes must match that sha256 and its instants must equal the fixture.
  The `> 2500` assertion and the parity check are unchanged.
- Also decoupled: the overlay test fixture now checks the recorded accepted hash (`f93151d8…`) instead of reading the
  untracked G5 artifact; a separate test binds the file to that hash when present.

**5 · Gate (run one after the other, never concurrently).**

| Run | Result |
|---|---|
| Full suite, working tree | **956 passed, 1 skipped, 0 failed** (33 min 05 s); the skip is the PENDING 1D regime test (B-1) |
| Full suite, exported tree `a23ed5ba…` (HEAD + this workstream's 27 files; no parallel-session staged change; no ledger, G5 artifact or `.env`) | **869 passed, 51 skipped, 0 failed** (27 min 18 s); `dealing_range_02` parity and all `fact_identity` tests **pass** there; skips = local-data / MySQL / git (14 sim_p6_real, 10 oracle_st3, 7 viewer_source, 5 sr04, 4 sr03, 4 p6review, 2 o2_scratch, 1 each candidates, modules_p4, regime03 1D, the historical-ledger byte check, the G5 artifact file) |
| Integrity | HEAD `77c707ec`; staged hash `f7386b40…`, 47 paths identical (export used an isolated temp index); G5 files unchanged; frozen ledger `5c886295…` unchanged; `zones01.py` `806bb000`, `zones01_stream.py` `e1a4b12d`; no DB write; viewer :8766 LIVE, 0 failures, never restarted |

### Product acceptance review (2026-10-19; working tree only)

- **UI acceptance, driven in a real browser** (headless Chrome over the DevTools protocol against an isolated viewer
  with live ON and a private LiveCache copy; the protected viewer and its cache untouched): **16 / 16** — regime rows
  4H / 1H / 30M / 15M / 5M; 3M and 1M BOS / MSS / attempt / failed-break evidence; a zone invisible 1 s before its known
  time and visible at it, its events hidden until their close; every timeframe tab keeps the replay instant, the zone
  set and no bar after the clock; a fully mitigated zone listed with its setup BLOCKED and the reason in words; an
  ACTIONABLE trade preparation whose 1R, room, known cost and RR gross / net recompute in the browser, spread null,
  "not evidence", "no orders", three ZSU chart lines; watching / in-zone explanations; validation day sealed; a real
  catch-up day (2026-10-14) disclosing 884 late minutes; live mode from the recorded stream, nothing known after T.
- **Defect fixed:** the zone payload did not disclose minutes that R5-X1 left unapplied after a catch-up. Now
  `zones01.late` (totals, and per day the minutes with their arrival) and a panel warning once they have arrived.
  Test: `test_after_a_sleep_the_catch_up_never_rewrites_what_was_known_and_discloses_what_it_did_not_apply` (feed
  DISCONNECTED while asleep, LIVE after one catch-up poll; late minutes disclosed and never applied; zones live at the
  pause end UNKNOWN at D; no published zone row changes; lq-0.5 revisions none; candles include the gap).
- **Deployment gap:** the protected viewer (:8766) still runs the code loaded 2026-10-18 09:48 — no zone, rejection or
  trade-preparation layer is in the product a trader sees until an authorized restart.

### ez-0.1 — FVG / OB on every entry and exit timeframe (owner decision 2026-10-19; working tree only)

- **Owner decisions:** FVG and OB checkboxes in the execution refinement panel, beside BOS / CHoCH / MSS; zones of
  **every** entry (1M / 3M / 5M) and exit (1M / 3M / 5M / 15M) timeframe; show **all** zones, highlighting those created
  by a structure break; rejection = a closed candle of the zone's own timeframe that trades into the zone and **closes
  outside it** on the trade side (no body-direction condition); stop = zone far edge **± 0.5 points**.
- **Build:** `facts/entry_zones.py` (ez-0.1) runs the zone-0.1 rules unchanged on 1M / 3M / 5M / 15M with R5-X1
  `known_at`. zone-0.1 untouched in behaviour: `detect` / `build_series` / `zones01_stream.evaluate` /
  `zones01_reject._Resolver` / `rejections` gained optional timeframe / rule parameters whose defaults are the previous
  code; accepted rows still `f93151d8…`; params hash unchanged (`zone_tfs` still 5M / 15M / 30M / 1H). Window: from UTC
  midnight 2 days before the evaluated day (Live and Replay use the same window for the same day; later-start contract
  tested). Replay: per day on request (`/api/entryzones`, ~1.5–5 s, cached), development scope only, later days sealed.
  Live: with each facts build (~0.6 s). Page: `viewer/static/entryzones.js` + `app.js` (panel lines, selected-zone
  detail, EZ zone / entry / stop chart lines, "R" markers for rejections of structure-move zones).
- **Tests:** `tests/test_sentinel_entry_zones.py` 16 passed; affected suites (zones01, stream, reject, viewer zones01,
  live zones01, zone setup, execsel, live) 229 passed after two fixes made without changing any test (the stream keeps
  the one-argument `detect` call for zone-0.1's own timeframes; the panel's data load moved out of the execution
  refinement block that must hold no `fetch`). Browser driver against an isolated viewer (private LiveCache copy):
  **9 / 9** — every entry / exit pair lists its own FVG / OB and rejections with stop levels; a 1M zone and its rejection
  invisible 1 s before their close and visible at it; stop = far edge ± 0.5; click → detail + EZ lines; unticking hides
  zones, detail and lines; validation day sealed; live from the recorded stream, nothing known after T.
- **Observed density (2026-06-10):** 1M 256 zones / ~400 rejections a day, 3M 86, 5M 54, 15M 15. Not measured for
  performance; display only, no orders. The protected viewer (:8766) runs the earlier code until an authorized restart.
