# TradeGenome Sentinel — Phase 1 closure reconciliation (regime-0.3 / struct-0.1 layer)

**Status: RECONCILIATION — Phase 1 is NOT closed.** Written 2026-10-18.

**CTO decisions recorded 2026-10-18 (§6).**
- **P1-B1:** Gates 6D–6F **accepted** on the reported evidence.
- **P1-B2:** verification policy **(c)**.
- **P1-B4:** **1D deferred out of Phase 1**, existing skip retained.

The other blockers remain open (§5, §8).

**Evidence collection was read-only throughout:**
- tests run;
- SELECT-only database queries;
- GET-only viewer status;
- `git status` / `git grep`.

**Nothing was changed:** no code, database, snapshot, frozen evidence, git index or parallel-session file.

**Why a separate document.** Doc 24 (`24_EXECUTION_REFINEMENT_DESIGN.md`), doc 23 and the Phase 1 code belong to the
parallel session, which was unreachable on 2026-10-18. This document leaves them untouched (doc 24 §Q was added
earlier at the owner's request) and records the reconciliation beside them.

**Roadmap position.** Phase 1 of the four-phase FVG/OB roadmap: close and document the existing regime/structure
evidence and acceptance gates. Phase 2 (doc 28, approved for design) does not start implementation before this closes.

---

## 1 · Gate ledger

| Gate | Record | Content | Evidence status | Owner acceptance |
|---|---|---|---|---|
| 5 | doc 24 §L / §K | regime-0.3 + struct-0.1 implemented (I-1 … I-10); D-2 … D-8 applied | implemented; tests pass today (§3) | not recorded |
| 5 review | doc 24 §M | R1–R5 fixes, resumable scanners | tests pass (`test_sentinel_resumable.py`) | not recorded |
| 5B | doc 24 §N | trusted-history integrity, verification policy | implemented; live verification healthy (§3) | **policy (c) chosen by the CTO 2026-10-18 (§6)** |
| 5C | doc 24 §O | verification semantics, viewer marking, detection delay | implemented and tested | not recorded |
| 6A–6C | doc 24 §P | artifact `e05527ad…`, 0019 prepared, read-only plan, loader remediation | true when written; superseded by 6D–6F | not recorded |
| 6D–6F | doc 24 §Q (reconstructed 2026-10-18) | 0019 applied 2026-10-16 21:25:22 IST; load 21:38:56–21:39:08; load verified | **verified, re-confirmed today (§2)** | **accepted by the CTO 2026-10-18 (§6)** |
| 7A / 7B | **none in docs** | viewer context decisions D-1 (context at the event's own close), D-2 (unverified label changes), D-4 (marker legend) | tests only (`test_sentinel_viewer_execsel.py` comments "Gate 7B", lines 102, 220); pass | **no written record** |

---

## 2 · Gate 6D–6F evidence (re-confirmed 2026-10-18, SELECT only)

**6D — migration applied.**
- Ledger row `0019_sentinel_structure_events.sql`, sha256 `b433d83c1b0f…`, matching the file in `ddl/`. Applied
  2026-10-16 21:25:22 IST.
- `sentinel_structure_events` exists. The ledger holds 19 rows.

**6E — data loaded,** dataset 5 (`0c6c9a4616ea`):
- `regime-0.3`: 83,514 rows (5M 52,008 · 15M 17,336 · 30M 8,668 · 1H 4,334 · 4H 1,168);
- `struct-0.1`: 92,576 rows (1M 57,025 · 3M 19,615 · 5M 11,892 · 15M 4,044);
- 0 duplicate keys; older label sets unchanged.

**6F — load equals the artifact.**
- `mtf_load.plan` against artifact `84e68565…` under a SELECT-only guard found 0 to insert, everything identical,
  0 conflicts. regime-0.3 4H/1H/15M equal regime-0.2 (1,168 / 4,334 / 17,336).

**Acceptance.** **Accepted by the CTO on 2026-10-18** on this evidence (P1-B1, §6).

---

## 3 · Acceptance criteria reconciled with current evidence

**Test evidence, run 2026-10-18 on the current working tree:**
- `test_sentinel_regime03_prep`, `_structure_spec`, `_mtf_layer`, `_resumable`, `_viewer_mtf`, `_viewer_execsel`:
  **146 passed, 1 skipped**. The skip is `PENDING: 1D deferred until the day-boundary decision B-1`.
- PHP `SentinelSchemaPlanTest`: **10 passed** (it expects 19 DDL files and 18 tables, which matches the applied 0019).

**Live evidence** (`/api/live/status`, GET):
- resumable store `healthy: true`, `mismatches: []`;
- 182 verification checks since the restart;
- every part `verified_now` or `resumable_unverified`, none `never_verified`.

### 3.1 Doc 24 §G — the table text predates Gate 5 and is stale

| # | Requirement | §G says | Current evidence | Status |
|---|---|---|---|---|
| 1 | regime-0.2 4H/1H/15M exact | pass | T-1/T-2/T-5 + `test_t9_…` (real data) | **pass** |
| 2 | 30M/5M candles + regime | 30M/0.3 pending | `test_compute_gives_regime_03_equal_to_regime_02_and_the_approved_coverage`, `test_30m_bars_are_the_complete_epoch_aligned_merge_of_1m`, `test_30m_timeframe_and_boundaries_and_aggregated_unchanged` | **pass** |
| 3 | 1M/3M swing confirmation | pass | `…structure_spec` | **pass** |
| 4 | BOS/CHoCH labels | labels pending | `test_labels_follow_the_definition_table_and_mss_is_the_second_break_after_a_choch`, `test_every_production_break_is_labelled_once…` | **pass** |
| 5 | MSS | pending (D-2) | same test; `test_event_classifier_labels_the_worked_example` (no longer skipped) | **pass** |
| 6 | Wick without a qualifying close | attempt pending | `test_attempts_and_level_closes_are_not_breaks_and_failed_breaks_follow_d4`, `test_wick_attempts_exact_level_closes_and_failed_breaks` | **pass** |
| 7 | False breakout | break_failed pending | same tests (D-4, 3 bars) | **pass** |
| 8 | Duplicate suppression | pass | unchanged | **pass** |
| 9 | Provisional vs confirmed | pending | `test_provisional_swings_only_at_the_unfinished_edge`, `test_provisional_swings_are_never_confirmed_events` | **pass** |
| 10–12 | Data hygiene, sessions, no look-ahead | pass | plus `test_events_are_point_in_time` | **pass** |
| 13 | Historical/live parity | event-level pending | resumable = full recomputation at every step (`test_every_step_equals_a_fresh_full_recomputation`, `test_real_data_incrementally_over_twelve_days_at_230_deterministic_cut_points`, `test_real_full_history_store_equals_full_compute_and_the_regime_02_baseline`); live healthy with 0 mismatches. **Direct check E-1 (§7):** live-served rows equal the loaded DB rows, 1,377 / 1,377, 0 mismatches | **pass** |
| 14 | Entry/exit selection | pending (D-3) | `test_execution_timeframe_selector`, `test_style_defaults_are_the_approved_d3_values…`, `test_invalid_selections_fall_back…` | **pass** |
| 15 | Disagreement / unavailable (§E.4) | E.4 pending | `test_relation_to_the_unchanged_primary_context` (agrees / opposes / ranging / mixed / unavailable); `test_five_data_states…`; `test_sentinel_viewer_mtf` unavailable / stale / missing tests | **pass** |
| 16 | Reproducibility across versions | events pending | `test_artifact_write_is_content_addressed_and_never_overwrites`, `test_loader_is_idempotent_and_stops_on_conflicts`; DB plan today: 92,576 events identical | **pass** |
| 17 | Viewer labels = backend | pending | `test_viewer_events_equal_the_backend_classifier_labels_and_timestamps` | **pass** |

### 3.2 Doc 23 §8 (regime-0.3 test plan) — the table text is also stale

| Test | Doc 23 says | Current | Status |
|---|---|---|---|
| T-1, T-2, T-5, T-6, T-7 | PASS | unchanged | **pass** |
| T-3 | pending | `test_regime_03_reproduces_regime_02_primary_rows` | **pass** |
| T-4 | pending | `test_regime_03_coverage_is_the_approved_set` | **pass** (5M/15M/30M/1H/4H; 1D excluded by the Gate 5 scope change) |
| T-8 | pending | `test_30m_timeframe_and_boundaries_and_aggregated_unchanged` (30M); 1D part skipped | **pass (30M)** / **1D deferred** |
| T-9 | — | `test_t9_regime_03_on_the_real_gated_data_equals_the_loaded_regime_02_snapshot` | **pass** |
| T-10 | to add | prefix invariance for regime 5M/30M covered by the resumable cut-point tests; no dedicated regime truncation test | **pass, indirect** (E-2) |
| T-11 | to add | 1D only | **deferred** (B-1 of doc 23) |
| T-12 | to add | measured in doc 24 §K-3 (D-8, no hard budget) | **measured, no budget** |
| T-13 | to add | `test_eight_rows_in_three_groups_and_only_covered_timeframes_carry_a_regime`, `test_only_closed_bars_count…` | **pass** |

---

## 4 · Git reconciliation (status only; nothing staged)

**Index.** It holds **47 paths staged by the parallel session** (its pending sr-0.5 commit). None of them is a
Phase 1 file.

**Dependencies.** Neither `HEAD` nor the staged sr-0.5 versions import any of the uncommitted Phase 1 modules
(`git grep` on `HEAD` and `--cached`, 2026-10-18). The Phase 1 set is therefore an **independent commit group**.

| File | Git | Owner (as recorded) | Note |
|---|---|---|---|
| `database/sentinel/ddl/0019_sentinel_structure_events.sql` | untracked | parallel session (§L I-5, §P 6B) | **applied to the DB**, so it must be committed with its ledger checksum `b433d83c…` unchanged |
| `bots/tradegenome_sentinel/store/mtf_load.py` | untracked | parallel session | loader used for 6E |
| `tests/Unit/Sentinel/SentinelSchemaPlanTest.php` | modified | parallel session | 18 → 19 files, 17 → 18 tables; passes |
| `storage/bot-sentinel/observer/0c6c9a4616ea/mtf_regime-0.3_struct-0.1_e05527ad0a0e.json` | untracked | parallel session | 53 MB; under GitHub's 100 MB limit, above its 50 MB warning |
| `observer_mtf.py`, `execution_selector.py`, `state/structure_events.py`, `state/resumable.py` | untracked | parallel session | owner confirmed by that session's messages of 2026-10-17 / 18 |
| `facts/regime.py`, `data/bars.py` | modified | parallel session | REGIME_03, M30 |
| `live/source.py`, `viewer/server.py`, `viewer/static/app.js`, `viewer/static/index.html` | modified | parallel session, plus 2 lines of this session in `app.js` | this session's off-session fix is already committed (`cf2cda3`); the remaining hunks are the parallel session's MTF wiring, plus this session's two `offSession` lines inside its MTF panel |
| `viewer/static/mtf.js`, `execsel.js` | untracked | parallel session | |
| tests `test_sentinel_{mtf_layer,regime03_prep,structure_spec,resumable,viewer_mtf,viewer_execsel}.py` | untracked | parallel session | 146 passed / 1 skipped |
| `docs/…/23_REGIME_0_3_DESIGN.md`, `24_EXECUTION_REFINEMENT_DESIGN.md` | untracked | parallel session; doc 24 §Q by this session | |
| `docs/…/28_…`, `29_…` (this file) | untracked | this session | Phase 2 spec and this reconciliation |
| `HANDOVER.md`, `todo.md` | modified | mixed | not part of the Phase 1 group without review |

**Deployed from uncommitted code.** The 8766 viewer (restarted 2026-10-18 09:48 IST) runs the working tree. Its
regime-0.3 / struct-0.1 layer is therefore served from these uncommitted files.

**Proposed commit method (not executed).** After the owner confirms ownership and the parallel session agrees or
has handed over:
- build the commit with a temporary index containing only the Phase 1 group;
- never `git add -A`;
- the 47 staged sr-0.5 paths stay staged and untouched.

---

## 5 · Blockers to explicit Phase 1 closure

| ID | Blocker | Status 2026-10-18 |
|---|---|---|
| P1-B1 | Owner acceptance of Gates 6D–6F | **Resolved:** accepted by the CTO (§6) |
| P1-B2 | Verification policy (doc 24 §N/§O) | **Resolved:** policy (c) (§6) |
| P1-B3 | Gates 7A/7B have no written record | **Open:** plan §8.2 |
| P1-B4 | 1D timeframe (doc 23 B-1) | **Resolved:** deferred out of Phase 1; skip retained (§6) |
| P1-B5 | Stale acceptance tables in doc 23 §8 and doc 24 §G | **Open:** plan §8.3 |
| P1-B6 | Phase 1 files uncommitted; the applied 0019 is not in git | **Open:** plan §8.4 |
| P1-B7 | Parallel session unreachable; ownership not established | **Open:** plan §8.1; gates B3, B5 and B6 |

**Optional evidence.**
- **E-1:** done, **pass** (§7).
- **E-2:** a dedicated regime 5M/30M truncation-invariance test (T-10). Not blocking unless the CTO requires it.

**Phase 1 closes only on an explicit owner record** that resolves P1-B3, B5, B6 and B7, after a review of this
document. This document is not that record.

---

## 6 · CTO decisions (2026-10-18)

| ID | Decision | Effect |
|---|---|---|
| P1-B1 | **Gates 6D–6F accepted** on the evidence of §2 and doc 24 §Q. | 0019 applied, the regime-0.3 / struct-0.1 load and its verification are accepted. The DB rows are the accepted record for dataset 5. |
| P1-B2 | **Verification policy (c):** rotating verification (one part per rebuild, all 9 parts every 9 rebuilds) with a visible **unverified** badge on rows newer than a part's last check. On any mismatch or exception the resumable path is disabled and the same rebuild serves the full recomputation (doc 24 §N/§O). | Options (a) and (b) are not adopted. The residual risk in doc 24 §O (an unverified label shown for up to about 9 minutes) is accepted, with the badge as its control. Nothing places orders. |
| P1-B4 | **1D deferred out of Phase 1.** The existing skip (`test_pending_daily_timeframe`, `PENDING: 1D deferred until the day-boundary decision B-1`) is retained. | Doc 23 B-1, B-3 and T-11, and the 1D part of T-8, are out of Phase 1 scope. Regime-0.3 coverage stays 4H / 1H / 30M / 15M / 5M. |

---

## 7 · E-1 — live viewer rows against loaded DB rows (read-only, 2026-10-18)

**Method.**
1. GET `/api/live/day?date=D` from the running 8766 viewer (PID 6160) for every UTC day from `gated_end − 31 d` to
   `gated_end`: 32 days, 6.2 s.
2. Union the served `mtf` rows by natural key, asserting that overlapping responses carry identical content.
3. SELECT dataset 5 rows: `sentinel_regime_labels` (`version = 'regime-0.3'`) and `sentinel_structure_events`
   (`version = 'struct-0.1'`), both with confirmation ≤ `gated_end` (2026-10-10 11:44 UTC).
4. Compare per timeframe over the window the live store retains:
   `[gated_end − 1 day − lookback(tf), gated_end]`, rows kept iff `at_ms ≥` that bound (`state/resumable.py`
   `keep_from_ms`). Lookbacks: 1M 4 h · 3M 8 h · 5M 12 h · 15M 2 d · 30M / 1H 7 d · 4H 30 d.
   - Earlier history is not served by live, so it isn't comparable this way. It is covered by 6F (DB = artifact) and
     by `test_real_full_history_store_equals_full_compute…`.
   - Rows after `gated_end` have no DB counterpart by design.

**Live state during the check.** Every response was `mode = resumable`, `healthy = true`.

**Comparison keys.**
- **regime:** `(tf, opened_at_ms)` → `(at_ms, label, structure, volatility, atr)`, with `atr` compared as Decimal.
- **events:** `(tf, label, direction, ref_opened_at_ms, confirmed_at_ms)` → `(qualifier, ref_price, formed_at_ms,
  state_before, state_after)`, with `ref_price` compared as Decimal. Missing direction or reference is mapped to an
  empty string / 0, as `mtf_load` stores it.

| Part | TF | Window from (UTC) | Live rows | DB rows | Equal | Live only | DB only | Field mismatch |
|---|---|---|---|---|---|---|---|---|
| regime | 5M | 2026-10-08 23:44 | 256 | 256 | 256 | 0 | 0 | 0 |
| regime | 15M | 2026-10-07 11:44 | 222 | 222 | 222 | 0 | 0 | 0 |
| regime | 30M | 2026-10-02 11:44 | 249 | 249 | 249 | 0 | 0 | 0 |
| regime | 1H | 2026-10-02 11:44 | 125 | 125 | 125 | 0 | 0 | 0 |
| regime | 4H | 2026-09-09 11:44 | 140 | 140 | 140 | 0 | 0 | 0 |
| events | 1M | 2026-10-09 07:44 | 165 | 165 | 165 | 0 | 0 | 0 |
| events | 3M | 2026-10-09 03:44 | 91 | 91 | 91 | 0 | 0 | 0 |
| events | 5M | 2026-10-08 23:44 | 72 | 72 | 72 | 0 | 0 | 0 |
| events | 15M | 2026-10-07 11:44 | 57 | 57 | 57 | 0 | 0 | 0 |
| **total** | | | **992 + 385** | **992 + 385** | **1,377** | **0** | **0** | **0** |

**Result: PASS.**
- The script and its output are outside the repo (session scratchpad: `e1/e1_compare.py`, `e1/e1_result.json`,
  sha256 `c69d9463ebf171d0…`).
- No write of any kind: GET only and SELECT only.
- **Limits.** The comparison covers the live-retained window only. It is a point-in-time check of one viewer process
  (started 2026-10-18 09:48 IST, working tree).

---

## 8 · Plan for P1-B3, B5, B6, B7 (not executed; preserves parallel-session ownership)

### 8.1 P1-B7 — establish ownership (first; gates the rest)

**Facts.**
- The parallel session (`tradegenome-c7`) wrote the regime-0.3 / struct-0.1 work (doc 24 §L), and named its own
  ownership of `observer_mtf.py` and `execution_selector.py`, and of its sr-0.5 staged set, on 2026-10-17 / 18.
- It was not listed on 2026-10-18.

**Plan.** The owner chooses one of:
- **(a) Resume it.** It then performs B3 / B5 / B6 for its own files. This session supplies §3 and §7 as evidence.
- **(b) Hand over named files to this session.** That needs an explicit list (§4 table) and a statement that its
  staged sr-0.5 set (47 paths) stays with it, untouched and unstaged.

Until one is recorded, this session edits none of those files.

### 8.2 P1-B3 — Gates 7A / 7B record

**Known.** "Gate 7B" appears only in `test_sentinel_viewer_execsel.py`:
- line 102: D-1, neutral and mixed context told apart from unavailable;
- line 220: D-1 context at the event's own close, D-2 unverified label changes, D-4 marker legend.

**No trace of "Gate 7A"** exists in the repository.

**Steps.**
1. Under the §8.1 outcome, read `viewer/static/execsel.js`, `mtf.js` and those tests (read-only). Write a
   **reconstructed** Gate 7A / 7B record: each decision, its implementation, its tests and their result. In this
   document (§9) if this session does it; in doc 24 if the parallel session does.
2. The owner confirms whether a Gate 7A existed, and accepts or amends the D-1 / D-2 / D-4 record.
3. Run `test_sentinel_viewer_execsel.py` (read-only) and cite the result.

### 8.3 P1-B5 — stale acceptance tables (doc 23 §8, doc 24 §G)

**Constraint.** These are append-only records: the original tables stay as written.

**Steps.**
1. Under the §8.1 outcome, append a dated "Status update 2026-10-18" to doc 23 §8 and to doc 24 §G. Each lists the
   §3.1 / §3.2 rows with test names and results, and cites this document and §7.
2. Record T-10 as indirect (E-2 optional), T-11 and the 1D part of T-8 as deferred (P1-B4), and T-12 as measured with
   no budget (D-8).

**Do not rewrite** the earlier text or the §L release-steps paragraph.

### 8.4 P1-B6 — commit the Phase 1 group (needs separate CTO approval to stage and commit)

1. **Freeze the list.** Use the §4 table. The owner confirms ownership and decides on the 53 MB artifact: in git (the
   bot-data policy), or out of git with its hash recorded.
2. **Dependency check, both directions.**
   - The group must not need any sr-0.5 staged path or any other untracked file. Check: export a tree with
     `HEAD` + the group into the scratchpad and run the Phase 1 suites there (the same suites as §3, plus the PHP
     schema test).
   - `HEAD` and the staged sr-0.5 set must not need the group. Already shown by `git grep` on 2026-10-18 (§4).
3. **Integrity.**
   - The `0019` file is byte-identical to the ledger checksum `b433d83c1b0f…`.
   - The artifact's hash is `84e68565…`.
   - The frozen lq-0.5 snapshot, the regime-0.2 pins, P4 / P6 / oracle outputs and the sr-x validation folders are
     unchanged.
4. **Staging method.** A temporary index containing only the group: `GIT_INDEX_FILE`, `read-tree HEAD`,
   `update-index --cacheinfo`, `write-tree`, `commit-tree`, `update-ref` with the expected old `HEAD`.
   - Then sync only the group's paths in the shared index.
   - Never `git add -A`. The 47 staged sr-0.5 paths stay staged.
5. **Mixed files.**
   - `live/source.py`, `viewer/server.py`, `app.js` and `index.html` carry the parallel session's MTF hunks.
   - `app.js` also carries this session's two `offSession` lines, inside that panel.
   - The group takes the whole working-tree versions, after the owner confirms no other session's unrelated hunks
     are in them.
6. **No push or deploy.** The commit message lists the group, the evidence (§2, §3, §7) and the CTO decisions (§6).
7. **Excluded unless reviewed:** `HANDOVER.md`, `todo.md`, docs 28 / 29 (Phase 2 / this record, which may be
   committed separately), and the parallel session's sr-0.5 work.

### 8.5 After B3, B5, B6 and B7

The owner reviews this document and the B3 / B5 records, then signs an explicit Phase 1 closure record. Only then is
Phase 1 closed, and Phase 2B may be considered for authorization.

---

## 9 · Gate 7 record (reconstructed 2026-10-18 under the P1-B7 handover)

### 9.1 Gate 7A — no record found
The repository holds **no trace of a "Gate 7A"**. A full-text search of code, tests and docs found only the unrelated
sr-0.5 acceptance identifiers `AC-7A` / `AC-9A`. This document does **not** assert that a Gate 7A existed, was
decided or was accepted.

### 9.2 Gate 7B — reconstructed from implementation and tests
**Source of the name.** Two comments in `tests/test_sentinel_viewer_execsel.py`:
- line 102: *"Gate 7B D-1: neutral (ranging) and conflicting (mixed) context are told apart from unavailable data"*;
- line 220: *"Gate 7B: context at the event's own time (D-1), unverified label changes (D-2), marker legend (D-4)"*.

No written decision record, author note or acceptance exists beyond these comments and the code.

- **Numbering.** Gate 7B's D-1 / D-2 / D-4 are a separate namespace from the Gate 5 owner decisions D-1 … D-8 of doc 24
  (where D-1 is the 1D boundary).
- **No D-3.** No Gate 7B D-3 is referenced anywhere, and none is inferred.

| Item | Behaviour (from the code) | Implementation | Tests (2026-10-18) |
|---|---|---|---|
| **D-1** context at the event's own time | A structure break's relation to the primary context is computed with the alignment **known at the event's own close** (`MTF.alignmentAt(day, e.at_ms / 1000)`), not at the viewing instant. The live feed state is not passed (it describes the present). Relations: `agrees` / `opposes` (directional context), `ranging` (4H ranging, neutral), `mixed` (timeframes conflict), `unavailable` (insufficient data). Non-break events have no relation. Texts: "with context", "against context", "context ranging", "context mixed", "context unavailable". | `viewer/static/execsel.js` `relation`, `RELATION_TEXT`; `viewer/static/mtf.js` `alignmentAt`; `app.js` `renderExec` | `test_relation_to_the_unchanged_primary_context` **PASSED** · `test_d1_relation_uses_the_context_known_at_the_events_own_close` **PASSED** · `test_d1_page_computes_each_events_relation_at_its_own_close` **PASSED** |
| **D-2** unverified label changes | A regime label change shown in "Label changes, last 4 h" is marked **unverified** when it comes from a regime-0.3 resumable part that has not been checked through that instant (`verified_asof_ms`). Rows of 4H / 1H / 15M come from the full regime-0.2 build and are the reference, so they are always verified. Full-mode output is always verified. This is the viewer side of verification policy (c). | `execsel.js` `regimeVerified`, `verified`; `app.js` label-change block (`class="badge unv"`) | `test_d2_label_changes_from_unchecked_regime_rows_are_marked_unverified` **PASSED** |
| **D-4** marker legend | Every chart marker text has a legend entry taken from the struct-0.1 definitions: `BOS`, `CH` (CHoCH), `MSS`, `✕` (failed break within the next `FAIL_WINDOW` = 3 completed bars; state unchanged) and the suffix `?` (unverified resumable output). | `execsel.js` `markerText`, `MARKER_LEGEND`; `app.js` legend render | `test_d4_marker_legend_covers_every_marker_text_with_the_struct_definitions` **PASSED** |

**Test runs, 2026-10-18 (Node v24.18.0).**
- The five Gate 7B tests: **5 passed**.
- Full `test_sentinel_viewer_execsel.py` + `test_sentinel_viewer_mtf.py`: **57 passed**.
- The same tests pass in the exported candidate tree (§11).

**Status.** This is a reconstruction, for CTO review. Owner acceptance of Gate 7B is **not recorded**: it is part of the
Phase 1 closure review.

---

## 10 · E-2 — regime-0.3 5M / 30M truncation invariance

**Test file.** `bots/tradegenome_sentinel/tests/test_sentinel_regime03_truncation.py` (new, 2026-10-18).

**Approved implementation, used unchanged:**
- `facts/regime.regime(…, REGIME_03)`;
- `data/session_series.build` for 5M;
- `observer_mtf.series_m30` for 30M;
- `observer_mtf.regime_row`.

No definition, snapshot or production file is changed.

| Test | What it shows | Result |
|---|---|---|
| `test_both_timeframes_are_in_the_approved_regime_03_coverage_and_the_fixture_is_not_trivial` | 5M / 30M are in `REGIME_03_TFS`. More than 100 rows, at least 2 distinct labels and a known ATR per timeframe, so equality is not vacuous. | passed |
| `test_a_build_truncated_at_any_instant_equals_the_full_build_up_to_it` × 6 | The build over 1M truncated at the cut equals the full build's rows with `at ≤ cut`, every field (exact ATR), and nothing beyond. Cuts: mid-bucket, on a 30M boundary, inside the daily break, on the weekend, minutes after the Sunday reopen, a later weekday. | 6 passed |
| `test_future_candles_cannot_alter_labels_confirmed_before_them` × 6 | Every candle after the cut is replaced by a different, strongly trending path. Rows with `at ≤ cut` are unchanged, and rows after the cut do change (a sensitivity check). | 6 passed |
| `test_every_instant_of_one_day_is_prefix_invariant_for_30m` | 30M prefix equality at all 1,440 minutes of one UTC day, the daily break included. | passed |
| `test_real_development_data_is_prefix_invariant` × 4 | The gated 1M cache truncated before `DEV_TO` (development period only; validation / holdout untouched). Prefix equality at 2026-03-10 13:37, 04-30 21:00, 05-15 20:59 and 06-19 08:13 UTC. | 4 passed |

**Results.**
- Working tree: **18 passed** (112 s).
- Exported candidate tree: included in **164 passed, 1 skipped** (§11).

**This closes T-10 for 5M and 30M**; 1D is deferred (P1-B4).

---

## 11 · Phase 1 commit candidate (prepared; NOT staged, NOT committed)

### 11.1 Ownership and index protection (Step 1)

| Item | Value |
|---|---|
| `HEAD` | `cf2cda31247b9df28d1cd59ccfd4bd1b28b9a5d3` |
| Working-tree entries | 80, plus the new E-2 test = 81 |
| Shared index | the parallel session's **47 staged sr-0.5 paths**. `sha256(git diff --cached --raw)` = `f7386b40e119f908…` before and after every step. `.git/index` was not written (mtime 09:47 IST). |

**Mixed files** (`live/source.py`, `viewer/server.py`, `viewer/static/app.js`, `viewer/static/index.html`).
- All remaining hunks are the regime-0.3 / struct-0.1 MTF and execution-panel wiring, plus this session's two
  `offSession` lines inside that panel in `app.js`, plus one whitespace line in `source.py`.
- None is sr-0.5, and none is staged. **No ownership conflict.**
- Ownership of the group was handed over to this session by the CTO (P1-B7, 2026-10-18).
- The parallel session's staged set is untouched.

### 11.2 Manifest (25 paths; candidate tree built in an isolated temporary index)

| Kind | Path |
|---|---|
| Migration (applied) | `database/sentinel/ddl/0019_sentinel_structure_events.sql` |
| PHP test | `tests/Unit/Sentinel/SentinelSchemaPlanTest.php` |
| Data / facts / state | `bots/tradegenome_sentinel/data/bars.py`, `facts/regime.py`, `state/structure_events.py`, `state/resumable.py` |
| Layer | `bots/tradegenome_sentinel/observer_mtf.py`, `execution_selector.py`, `store/mtf_load.py` |
| Live / viewer | `bots/tradegenome_sentinel/live/source.py`, `viewer/server.py`, `viewer/static/app.js`, `viewer/static/index.html`, `viewer/static/mtf.js`, `viewer/static/execsel.js` |
| Tests | `bots/tradegenome_sentinel/tests/test_sentinel_{mtf_layer,regime03_prep,structure_spec,resumable,viewer_mtf,viewer_execsel,regime03_truncation}.py` |
| Docs | `docs/AiBot/TradeGenomeSentinel/23_REGIME_0_3_DESIGN.md`, `24_EXECUTION_REFINEMENT_DESIGN.md`, `29_PHASE1_CLOSURE_RECONCILIATION.md` |

**Excluded:**
- the 53 MB artifact (out of git by CTO decision);
- doc 28 (Phase 2);
- `HANDOVER.md`, `todo.md`;
- the parallel session's sr-0.5 work, staged or not;
- every other untracked file.

### 11.3 Integrity and frozen evidence (Step 5)

| Check | Result |
|---|---|
| `0019` file sha256 | `b433d83c1b0f67cf51632e762eb960cf8c3511e245f000188767d6e45f108334`: **equals** the CTO-given checksum and the ledger row (`sentinel_schema_migrations`, applied 2026-10-16 21:25:22.596) |
| Artifact (out of git) | `storage/bot-sentinel/observer/0c6c9a4616ea/mtf_regime-0.3_struct-0.1_e05527ad0a0e.json`, 53,049,589 bytes, file sha256 `84e685657599f1c37b9e8b02414584eec07a631edf6db23d47803488161a060f`. Rows sha256 `e05527ad0a0e289359db7a3c844b8f4c0e81c4ae634b20f75fe304b1ac1dd304`: stored, and recomputed from the file. Identity: dataset `0c6c9a4616ea`, `lq-0.5`, built 2026-10-16 15:20:42 UTC. |
| Artifact reproducibility | The current code hashes equal the artifact's `code_sha256` (6 files). **Rebuilding in memory** from the gated 1M cache (`storage/bot-backtest/xau_usdt_1m.json`, sha256 `58fa3a120a90eb09…`) gives rows sha256 **`e05527ad…`, identical** (41 s, nothing written). DB = artifact (6F); live = DB (E-1). |
| Frozen files in git (`git diff HEAD`) | lq-0.5 snapshot `snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json`, `reports/` (14), P4 `p4_fbb36b5102a1`, P6 `p6_682c7a465b785170`, oracles `oracle_st3_bt3`, `oracle_st3_bt3_sr03`, `sr03_validation` (10), `p4_e09d8d6df46b`, `p6_883c21c611a56be9`, `reviews/` (122): **0 changed, 0 untracked** |
| Frozen DB rows (SELECT) | regime-0.1 (datasets 2–4) and regime-0.2 (dataset 5, 22,838 rows): last write 2026-10-13. lq-x facts (2,013 / 2,002 / 2,002 / 2,591) and fact events (21,521): last write 2026-10-13. regime-0.3 (83,514) and struct-0.1 (92,576): last write 2026-10-16 (the accepted load). Datasets 1–5 unchanged; ledger 19 rows. |
| sr-0.4 / sr-0.5 | `sr04_validation` / `oracle_st3_bt3_sr04` are in `HEAD` (committed by the parallel session). The sr-0.5 outputs are in its staged set, untouched. |

### 11.4 Dependencies (both directions)

- **Group → others.** The candidate tree is `HEAD` + the 25 paths only. Its suites pass there (§11.5), so the group
  needs no sr-0.5 staged path and no other untracked file. The scripts in `index.html` all exist in the candidate.
- **Others → group.** `git grep` on `HEAD` and on the staged index finds no import of `observer_mtf`,
  `execution_selector`, `state.resumable`, `state.structure_events` or `mtf_load`.
- **PHP.** The DDL folder and `SentinelSchemaPlanTest.php` are byte-identical between the candidate and the working
  tree. `php artisan test tests/Unit/Sentinel/SentinelSchemaPlanTest.php`: **10 passed** (75 assertions).

### 11.5 Exact-tree tests

**Setup.** The candidate tree was exported with `git archive` into the session scratchpad. It has no `.env`, so MySQL
tests skip, and no artifact, by design.

| Run | Result |
|---|---|
| Phase 1 suites + E-2 (7 files) | **164 passed, 1 skipped** (`PENDING: 1D deferred`) |
| Full `bots/tradegenome_sentinel/tests` | see below |

### 11.6 Commit (not executed; needs explicit CTO approval)

1. Rebuild the candidate in a temporary index from the then-current files. Check that the 25 blob hashes are
   unchanged, or re-test.
2. `commit-tree` on `HEAD`, then `update-ref HEAD <new> <expected old>`.
3. Sync only the 25 paths in the shared index. The 47 staged paths stay staged.
4. No push and no deploy.

**Full suite in the candidate tree:** **706 passed, 2 failed, 50 skipped** (20 min). The skips are local data not in git (P4/P6 ledgers, MySQL) and the 1D pending.

**The 2 failures are not caused by the Phase 1 group.** Both fail identically in a pure `HEAD` export (no Phase 1 files) and pass in the working tree.

1. `test_sentinel_dealing_range_02.py::test_parity_with_the_frozen_walk_at_every_gated_4h_close_and_every_historical_observation`
   needs `research/p4_7450d0eebdb9/ledger.jsonl`. That file is git-ignored (`.gitignore:67`, every research
   `ledger.jsonl`), and the test asserts instead of skipping when it is absent (1,168 instants, not > 2,500).
2. `test_sentinel_fact_identity.py::test_every_fact_id_in_the_complete_current_snapshot_is_unique_and_events_resolve`
   picks the newest `observer/1bc363b5ff5c` snapshot by **mtime**. `git archive` gives both snapshots the same
   mtime (the commit time), so the test reads the old lq-0.2 snapshot `0ac34bf32998`. Its 6 duplicate ids are
   exactly the documented historical collisions (`COLLIDING`).

These are pre-existing test fragilities in files outside the group. Fixing them is a separate decision (§12).

---

## 12 · Status after the 2026-10-18 execution (Phase 1 NOT closed)

| ID | Status |
|---|---|
| P1-B1, B2, B4 | resolved by the CTO (§6) |
| P1-B7 | **handover recorded:** the Phase 1 group belongs to this session. The parallel session's 47 staged sr-0.5 paths are untouched (index hash `f7386b40…` unchanged). |
| P1-B3 | **record written** (§9): Gate 7B reconstructed; Gate 7A undocumented. Pending CTO review and acceptance. |
| P1-B5 | **done:** status updates appended to doc 23 (§8.1) and doc 24 (§G.1), original tables unchanged. |
| E-2 | **done:** 18 passed (§10). |
| P1-B6 | **candidate prepared** (§11): manifest of 25 paths, integrity verified, artifact out of git with its hash and reproducibility recorded, exact-tree tests run. **Not staged, not committed.** |

**For the CTO.**
1. Review §9 (Gate 7B) and accept or amend it.
2. Decide whether the two pre-existing, environment-dependent test failures (§11.5) block the commit. Options:
   - accept as documented;
   - or approve a separate fix of those two tests (outside the Phase 1 group).
3. Approve or reject staging and committing the §11.2 candidate.
4. Sign the Phase 1 closure record. **Phase 1 is not closed until that signature.**

---

## 13 · Phase 1 commit outcome (2026-10-18, CTO-approved for the exact 25-path manifest)

This section was written **after** the commit, so it is not part of commit `77c707ec` and is left uncommitted.

### 13.1 Pre-commit verification (all passed)

| Check | Result |
|---|---|
| `HEAD` before | `cf2cda31247b9df28d1cd59ccfd4bd1b28b9a5d3` |
| Shared index | 47 staged sr-0.5 paths; `sha256(git diff --cached --raw)` = `f7386b40e119f908941c69f5666211e7b05f0a0f0abedeeb69140a73045f8ea7`; `.git/index` sha256 `ccd0c570…1bea`, mtime 09:47:37 IST |
| Working-tree blobs of the 25 paths | all equal the reviewed manifest hashes (0 mismatches); none overlaps the staged set |
| Candidate tree, rebuilt in a fresh temporary index | `36b50e6e61f3dd6b85622f5c5a3861a7f47d8c9d`, **identical** to the reviewed tree (§11); exactly the 25 manifest paths against `HEAD` (18 added, 7 modified, no mode change) |
| `0019` sha256 | `b433d83c1b0f67cf51632e762eb960cf8c3511e245f000188767d6e45f108334` (unchanged) |
| Artifact | 53,049,589 bytes, sha256 `84e685657599f1c37b9e8b02414584eec07a631edf6db23d47803488161a060f`; untracked and absent from the tree |
| Frozen files in git | lq-0.5 snapshot, `reports/` (14), `reviews/` (122), P4 `p4_fbb36b5102a1` / `p4_e09d8d6df46b`, P6 `p6_682c7a465b785170` / `p6_883c21c611a56be9`, oracles `oracle_st3_bt3`, `_sr03`, `_sr04`, `sr03_validation` (10), `sr04_validation` (8): **0 changed, 0 untracked** |
| Phase 1 suites + E-2 on a fresh export of `36b50e6e` | **164 passed, 1 skipped** (1D), as reviewed |
| PHP `SentinelSchemaPlanTest` | **10 passed** (75 assertions); DDL folder and test byte-identical to the tree |

### 13.2 Commit

| Item | Value |
|---|---|
| Commit | `77c707ecc992630238aea6e8c45f52c5e9c528c2` |
| Parent | `cf2cda31247b9df28d1cd59ccfd4bd1b28b9a5d3` |
| Tree | `36b50e6e61f3dd6b85622f5c5a3861a7f47d8c9d` |
| Paths | **25** (the §11.2 manifest exactly) |
| Method | `commit-tree` from the temporary index, then `update-ref HEAD <new> <old>`; then only the 25 paths synced in the shared index with `update-index --cacheinfo` |
| Push / deploy | **none** |

### 13.3 Post-commit verification

| Check | Result |
|---|---|
| Staged set | the same 47 sr-0.5 paths; `sha256(git diff --cached --raw)` = `f7386b40…8ea7`, **unchanged**. (`.git/index` bytes changed only by the 25 synced entries.) |
| Phase 1 files left uncommitted | **none** (`git status` on the 25 paths is clean); only this §13 edit of doc 29 |
| Full Sentinel suite on the committed tree (export) | **706 passed, 2 failed, 50 skipped** (21 min) — identical to §11.5. The 2 failures are exactly the documented, pre-existing ones: `dealing_range_02` parity (`assert 1168 > 2500`, git-ignored ledger) and `fact_identity` (old lq-0.2 snapshot by mtime, the 6 documented colliding ids). Not modified, per the CTO. |
| Database | not touched (no migration, no load) |

### 13.4 Phase 1 closure record

| ID | Status |
|---|---|
| P1-B1, B2, B4 | resolved by the CTO (§6) |
| P1-B3 | Gate 7B record §9; Gate 7A undocumented |
| P1-B5 | done (doc 23 §8.1, doc 24 §G.1) |
| P1-B6 | **committed** `77c707ec`; artifact out of git, hash and reproducibility recorded |
| P1-B7 | handover done; parallel session's staged set intact |
| E-1, E-2 | pass (§7, §10) |
| Known exceptions | two environment-dependent tests outside the group (§11.5), accepted as documented |
| Deferred | 1D (T-8/T-10 1D parts, T-11) |

**All checks passed.** Phase 1 is ready for closure; it is **closed on the CTO's signature** below.

CTO signature: CTO (approved, CTO directive "Phase 2B, Slice 0 and Slice 1") Date: 2026-10-18
