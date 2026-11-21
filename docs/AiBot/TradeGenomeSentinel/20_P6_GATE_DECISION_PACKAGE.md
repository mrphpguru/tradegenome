# 20 · P6 gate decision package: oracle findings D1 / D2, G-24 baselines, O-2, readiness

> **Removed 21 Nov 2026 (owner):** the P4 modules, the opportunity engine core, the P4 ledgers, the P6 simulation and the gold page's P4 candidate and P6 review panels are deleted from main (doc 81 §7). This document is kept as the record of that research.

Written 2026-10-16. **Review and proposal only.** Nothing here changes a rule, a module, the engine, a frozen run, a
review record or a P6 artefact. Every decision below is the owner's; the recommendations are recommendations.
P6 is not accepted and P7 is not authorised by this document.

Sources:
- `19_ST3_BT3_MODULE_ORACLE.md` and `storage/bot-sentinel/research/oracle_st3_bt3/`:
  - `report.json`, sha256 `2d3754c6…8075`;
  - `findings.jsonl`, sha256 `1045b48e…0829`.
- The authoritative ledger `p4_fbb36b5102a1` (`232fc39c…7f4345`).
- `13_…`, `14_…`, `12_…`, `15_…`, `16_…`, `18_…`, and lq-0.1 / lq-0.2.
- The production code, read only, to locate causes.

---

## 1 · D1: a window's pass test is applied after the window's last entry

### Evidence

- **Scale:** 109 candidate-instants on 10 sr candidates (`report.json` → `d1_candidates`; `findings.jsonl`, cause
  `D1_window_pass_after_last_entry`).
- **Every case has a C4 hold spanning the window end.** The candidate's stage condition was met at the window's last
  entry while it was held, and the ledger keeps proposing the advance afterwards.
- **Stage 4 example (`sr long 237ad7623f12e98c`, ledger id `40fc0402b34ad24a`):**
  - stage 3 passes at 2026-03-09 01:15, so the 12-entry 5M window ends with the 02:10–02:15 bar;
  - a displaced up-break closes at 02:15, while the candidate is held;
  - `held` records (proposal `ltf_break`) continue at every instant 02:18 … 03:15, after the window has ended;
  - at 03:18, once the partner has ended, the candidate advances to `ltf_break` and ends `TRIGGER_EXPIRED` in the
    same instant.
- **Stage 3 example (`sr long 63cb25f3133a9c23`):**
  - the 8th 15M window entry closes 01:00, while the candidate is held;
  - `held` proposals (`htf_confirmed`) continue at 01:03, 01:06, 01:09 and 01:12;
  - it ends `CONFIRMATION_EXPIRED` at 01:15, when the 9th 15M bar closes.

### Exact cause (production code, read only)

| Where | What it does |
|---|---|
| `modules/sweep_reclaim/module.py:395–399` (`_stage3`) | The pass test runs **before** the expiry at every instant. It reads the latest window bar, and the pass is accepted while that bar is still the latest completed 15M bar (`latest is m15[-1]`). After the window's last entry the pass therefore stays available until the next 15M close: the 4-instant cases. |
| `module.py:408–415, 457–466` (`_breaks`, `_stage4`) | Breaks are bounded by the 12th entry's close, and `good` (a qualifying break) is tested before `complete` (expiry) at every instant. Once a qualifying break exists inside the window, the pass stays available **for the whole lifetime**: the 21–26-instant cases. |
| `engine/engine.py:260` | While a C4 hold lasts, each repeated advance becomes a `held` record. The module never returns the expiry, so the window does not close. |
| `module.py:486–491, 520–553` (`_trigger_window`) | The trigger timeout is **not** affected: `over` expires before any pass test. |

**Why it only appears under a hold.** A candidate that is not held advances at the last entry itself, so the
ordering makes no difference to it. D1 is an interaction between the module's "pass test first" ordering and the
engine's C4 hold.

### Documented intended behaviour

- `13_…` O-13: "at a window's **last entry**, the pass test runs before that window's expiry".
- `13_…` §13 E8: while held, "no stage is evaluated for either; their windows and lifetimes **keep running**".
- `12_…` §14 C4: while held, "the engine calls `step` only for terminal and expiry checks".

Read together, a window that ends during a hold expires the candidate at the first instant after its last entry.

### Classification

**An implementation defect against the current text, with a design question behind it.**
- The text is explicit: windows keep running, and the exception applies only *at* the last entry.
- The design question is whether a stage condition met inside the window should survive a hold that blocked its
  transition, so that the hold only delays the advance. The documents do not take that view.
- The implementation is also inconsistent with itself: the carry-over lasts up to 12 minutes for stage 3, but for the
  rest of the lifetime for stage 4.

### Options

| | A. The documents govern: fix in `sr-0.3` | B. The implementation governs: amend `13_…` | C. Known limitation now (as O-2 Option A) |
|---|---|---|---|
| Change | The module expires a window at the first instant after its last entry, held or not | O-13 / E8 amended: a stage condition met inside its window survives a C4 hold. The stage-3 and stage-4 inconsistency must then be resolved in the text as well. | Recorded as a known `sr-0.2` / `eng-0.2` limitation; decision deferred |
| New version | **sr-0.3** (module only; the engine is unchanged) | None, if the text is written to match the code exactly. Otherwise sr-0.3 for consistency | None now |
| Historical SETUPs (development) | **Unchanged.** The documents-only oracle run gives the same 45 SETUPs and the same decision class at every instant. Its 24 differences come from an unrelated reading (`19_…` §6). | Unchanged | Unchanged |
| P6 results | Same trades expected. The run must be re-bound to a new ledger (new hash, new candidate ids). | Unchanged | Unchanged |
| P5 verdicts | 45 SETUP verdicts belong to the old run and ids; new delegated verdicts are needed for the new run | Unchanged | Unchanged |
| Future behaviour | A held candidate expires on schedule, so no advance on stale evidence (e.g. a 5M break an hour old) | Held candidates may advance late on stale window evidence | As B, until a version decision |
| Cost | P4 development re-run (≈18 min), oracle re-run (≈3 min), P6 re-run (≈25 s), the verdict re-check | Documentation only | Documentation only |

**Consideration for P7.** lq-0.1 §5 allows validation to be evaluated **once per version**, and at most 3 versions.
Changing D1 *after* P7 has read validation would spend a second validation slot on a version that differs only in
this behaviour. Deciding before P7 avoids that.

**Recommendation: Option A, in one sr-0.3 together with D2, before P7.**
- The documented behaviour is coherent; the current one treats stage 3 and stage 4 differently.
- Development shows no SETUP or decision impact, so the re-run is a verification, not a change of results.
- If the owner prefers not to re-run before P7, use **Option C**. P7's validation run then carries D1 behaviour,
  stated in its disclosures.

---

## 2 · D2: a POI group is re-ranked after seeding

### Evidence (findings, cause `D2_poi_group_reranked`)

| Group (touched together) | First candidate (ledger) | Second candidate (ledger) |
|---|---|---|
| 2026-05-04: 1H FVG `2ce9d259cf03b929` + 1H OB `6de565adeee06b61` (touch 10:04) | primary OB `6de5…`, detected 10:06 | primary FVG `2ce9…` (secondary `6de5…`), detected 10:15 and `CONTEXT_INVALIDATED` at once |
| 2026-05-11: 4H FVG `ae0fb2a2d0183d7b` + 4H OB `eff2baaa1bf5abc7` (touch 13:03) | primary OB `eff2…`, detected 13:03 | primary FVG `ae0f…` (secondary `eff2…`), detected 13:21 and `CONTEXT_INVALIDATED` at once |

The 4 seed-refusal discrepancies follow from this: later re-proposals are refused under the other key (2 ledger-only,
2 oracle-only).

### Exact cause (verified by calling `poi_confluence` / `poi_groups` at each instant)

| Instant | FVG confluence | OB confluence | Primary |
|---|---|---|---|
| 05-04 10:06 … 10:12 | 2 (overlap, discount) | **3** (overlap, `level_within_T`, discount) | OB |
| 05-04 10:15 | 2 | **2** (the nearby level is no longer active) | FVG (the "newer" key breaks the tie) |
| 05-11 13:03 … 13:18 | 1 | **2** (overlap, `level_within_T`) | OB |
| 05-11 13:21 | 1 | **1** | FVG |

- `module.py:141–155` (`poi_groups`) re-ranks each group at every instant, using the time-varying confluence count.
- `module.py:199–207` seeds under whichever member is top at that instant.
- The engine de-duplicates by candidate key (the primary anchor) and refuses only on the same anchor set, so a new
  primary is a new candidate.

### Documented intended behaviour, and a conflict in the documents

- **One candidate per group:** `13_…` §5.1 / O-2: "same-direction POIs first visible at the same instant form **one**
  candidate. Its primary anchor is the top lq-0.1 §1.8 rank." lq-0.1 §1.9 also says "one attempt per context".
- **But the rank is recomputed every instant:** lq-0.1 §3 says "POI rank … computed from the as-of view only. A rank
  or target is **never cached across `t`**", and lq-0.1 §1.8 says the rank "picks which POI is *reported* as the
  context".

The documents never say whether a later rank change may change a candidate's identity. The implementation follows
the "never cached" rule and so breaks "one candidate".

### Classification

**An unresolved ambiguity between two documented rules.** The resulting behaviour, two candidates for one context,
contradicts the explicit "one candidate" and "one attempt" rules, so its *consequence* is an implementation defect.

### Options

| | A. Identity fixed at seeding, rank used for reporting (`sr-0.3`) | B. Group-level rule 5 in the engine (`eng-0.3`) | C. Accept and document | D. Known limitation now |
|---|---|---|---|---|
| Change | The primary is chosen once, at the group's first evaluation instant, or by a time-invariant key. The current top rank is still reported as evidence. Re-proposals of the group are no-ops. | A seed whose anchors overlap the primary or secondary anchors of any existing candidate of the module is refused | A rank flip may seed a second candidate; the docs say so | Recorded; deferred |
| New version | sr-0.3 (module only) | eng-0.3 (engine; breaks the P3-freeze guard by design; new run) | None | None now |
| Development SETUPs / P6 | Unchanged (both extras ended at once; the documents-only oracle gives the same 45) | Unchanged | Unchanged | Unchanged |
| Future behaviour | One context, one hypothesis | Same, plus a general overlap rule for future modules | **Risk:** two candidates from one context could both reach SETUP, which double-counts a trade and breaks "one attempt" | As C, until decided |

**Recommendation: Option A, in the same sr-0.3 as D1.**
- It follows lq-0.1's own wording that the rank chooses what is *reported*, and it keeps "one candidate per group".
- It needs no engine change.
- C is not recommended because of the double-counting risk. Choose D if D1 is also deferred.

---

## 3 · G-24: baseline specification proposal (`base-0.1`, draft)

### 3.1 Established requirements (already approved; cited)

| # | Requirement | Source |
|---|---|---|
| R-1 | **Sweep-only (sr):** "enter at the 15M sweep close-back, stop beyond the sweep extreme, same target and room/RR rules, no 15M/5M/3M refinement" | lq-0.1 §5 baseline 2; `13_…` §12 |
| R-2 | **Run-only (bo):** "enter at the eligible open after the `run` close, stop `L` ∓ buffer, same target and risk policy, with no retest or hold" | `14_…` §12, approved `14_…` §17.3 |
| R-3 | Deterministic; the same periods and the same costs as the module | lq-0.1 §5 "Baselines" |
| R-4 | A module that does not beat the sweep-only baseline's expectancy is rejected | lq-0.1 §5 "Rejection" |
| R-5 | Required before P7, as a separate spec; mirror is already in P6 | `15_…` §17.1 G-24 |
| R-6 | Entry timing, recheck, cancellation, walk, exits, costs, books, gates and metrics as P6 `sim-0.1` | lq-0.1 §3.1, §4; `15_…` §4–§10 |
| R-7 | Development only; validation and holdout sealed; labelled "development · provisional · not evidence" | lq-0.2 §5; `15_…` G-27 |

### 3.2 Proposed rules (each D: an assumption that needs owner approval)

| # | Item | Sweep-only (`baseline:sweep_only:sr`) | Run-only (`baseline:run_only:bo`) |
|---|---|---|---|
| A-1 | Population | Every take group that meets sr S1 #1–3 (sr §5.1 / §11) and whose primary has a `sweep` event. **No POI contexts and no confluence.** One attempt per take group. | Every take group (the same function) whose primary has a `run` event. One attempt per take group. |
| A-2 | Direction | Opposite to the take (sell-side → long) | With the take (buy-side → long) |
| A-3 | Decision instant `C` | `sweep.at` (the judging 15M close) | `run.at` (the 3rd judging 15M close) |
| A-4 | Entry reference at `C` | The 15M close at `C` | The 15M close at `C` |
| A-5 | Stop | `sweep_extreme` ∓ `max(0.10 × ATR(5M), 0.20)`, with ATR known at `C` (the sr P30 buffer; O-11) | `L` ∓ `max(0.10 × ATR(5M), 0.20)` (the bo BO-8 buffer) |
| A-6 | Target | The nearest active opposing liquidity beyond the entry reference (lq-0.1 §1.10, the sr §6.3 function) | The nearest active run-side liquidity beyond the entry reference (`14_…` §6.3) |
| A-7 | Risk policy at `C` | room ≥ 10.00, R:R ≥ 1.5 gross, stop sanity 0.25 × ATR(15M). A failure means **no trade**, recorded as a WAIT code; there is no retry. | same |
| A-8 | HTF filter | **None.** The 4H class is recorded only, so the baseline measures what the 15M → 3M stack adds. An S row with the countertrend gate can be registered. | None (as bo-0.2) |
| A-9 | Evaluability | sr §3.4 requirements at `C`; failing → UNEVALUABLE, counted (development has 0) | bo §3.3 at `C` |
| A-10 | Entry, gates, walk, exits, fills, costs | Exactly `sim-0.1`: E-1 … E-12, B-1 … B-3 in the baseline's own book, walk rules 1–10, the G-12 stop fill, fees 0.01% (and the 0.0118% column), slippage rows 0 / 0.10 / 0.25 / 0.50 with targets at 0 | same |
| A-11 | Generator | A **straight-line research generator** reading the frozen lq-0.5 facts (sweep / run events are confirmed at `C`) and the gated 1M bars. **No engine run and no module.** It is causal by construction: every input is confirmed by `C`. | same |
| A-12 | Mirror | The existing P6 mirror applies to the baselines too, as a book option | same |

Expected population, not a result: the authoritative run has 316 take groups whose take became a sweep and 121 that
became a run (bo `SWEPT_NOT_RUN` 316, `run_confirmed` 121). Gates and the risk policy reduce these.

### 3.3 Outputs and reproducibility

- **Plan:** `plan.json` with `baseline_version: base-0.1`, `sim-0.1`, the input ledger and snapshot hashes, the
  periods, the cost rows and the bootstrap seed. Its hash names a write-once directory
  `research/p6b_<plan_hash>/`, which refuses a re-run.
- **Files:**
  - `baseline.jsonl`: exactly one record per (book, baseline entry), in the `sim.jsonl` schema plus `baseline_kind`
    and the source fact ids;
  - `metrics.json`: the `15_…` §10 metrics per baseline;
  - a **comparison table**: module against baseline expectancy (gross and net, per slippage row, with n), with no
    verdict language (the SIM-ME-10 guard).
- Development only, and sealed: the SIM-IN-3 guard.

### 3.4 Acceptance criteria (proposed)

| ID | Test | Mode |
|---|---|---|
| BL-1 | Golden fixtures. Sweep-only on sr E1 hypothetical: `C` 10:15, entry 10:16 open, stop 4155.70 − buffer, target 4184.60. Run-only on bo B0: `C` 14:45, entry 14:46 open, stop 4231.40 − 0.20, target 4247.00. | A |
| BL-2 | One fixture per rule: each A-7 failure, A-9 U, and each of B-1…B-3 and E-4…E-10 | A |
| BL-3 | Population identity: the counts reconcile with the fact layer (swept / run take groups) and the funnel identities hold | A |
| BL-4 | **Independent oracle** (as SIM-OR-1): a straight-line recompute equals `baseline.jsonl` record for record | A |
| BL-5 | Determinism (byte-identical re-run), truncation invariance, write-once directory, frozen artefacts unchanged | A |
| BL-6 | Isolation: no import of `engine/`, `modules/` or the coach (as SIM-DT-6) | A |
| BL-7 | Owner spot-check of ~5 baseline trades in the viewer | O |
| BL-8 | Owner approval of A-1 … A-12 and of the comparison table's format | O |

---

## 4 · O-2 gate review summary (`18_O2_SCRATCH_MEASUREMENT.md`)

- **Question.** Of the 20 contexts absorbed into a survivor that had already ended (15 at an earlier instant, 5
  earlier in the same instant), how many would reach SETUP under "absorb only into an open survivor"?
- **Method.**
  - The authoritative replay was re-run with one decision swapped by a wrapper.
  - The control (no swap) reproduced the frozen ledger **byte for byte**.
  - The rule was evaluated with decision-instant information only.
- **Two timing interpretations:**
  - `open_at_step`: the survivor must be open at the moment of the decision step.
    - 19 became independent (14 earlier-instant + 5 same-instant); 1 was re-linked to another open survivor.
    - **0 reached SETUP**; the furthest phase was `htf_confirmed`.
  - `open_at_instant_start`: a survivor that ended within the same instant still counts as open.
    - 14 became independent; the 5 same-instant cases stay absorbed; 1 was re-linked.
    - **0 reached SETUP**.
- **Second-order effects (both interpretations).** Two candidates' lifecycles changed; neither reached SETUP. There
  was one fewer `CONTEXT_USED` refusal, and WATCH 544 → 537 (WAIT +7). **The SETUP set is unchanged (45).**
- **The approved rule is unchanged.** O-2(a) stays as approved (Option A, 2026-10-15), and the frozen run is
  authoritative.
- **Limitations:**
  - only one alternative rule family was measured;
  - "absorb only when the survivor's context was not already invalidated" is undefined;
  - ended partners are dropped, not merged;
  - adopting either rule needs engine-visible state, so a new sr version;
  - no P6 simulation was run, since the SETUP set is identical;
  - development only, 20 cases.
- **Owner decision:** accept the measurement as meeting the O-2 pre-P7 gate, or ask for the second alternative to be
  defined and measured.

---

## 5 · P6 readiness checklist

| Gate | Status | Evidence |
|---|---|---|
| P6 implementation authorised; decisions G-1 … G-29 recorded | **Complete** | `15_…` §17 |
| Run `p6_682c7a465b785170` with reconciliation identities | **Complete** | `15_…` §18.2–18.3; manifest `48deb183…13cb` |
| Automated acceptance matrix incl. **SIM-OR-1** (independent simulator oracle) | **Complete** (461 Sentinel tests at the run) | `15_…` §14, §18.4 |
| SIM-OW-1 owner spot-check | **Complete** (closed with a documented limitation) | `15_…` §18.6; 8 review records |
| SIM-OW-2: gap decisions and the provisional label | **Complete** | `15_…` §17 |
| O-2 scratch measurement (pre-P7) | **Pending owner review** | `18_…`; §4 |
| ST-3 / BT-3 independent module oracle (pre-P7) | **Run; pending owner review** (D1, D2 to decide) | `19_…`; §1–§2 |
| **P6 overall acceptance** | **Pending owner decision** | `16_…` |
| G-24 sweep-only / run-only baselines (pre-P7) | **Outstanding**: spec drafted (§3), not approved, not built | §3 |
| G-25 module S rows and the P29 limit-entry row | **Outstanding for P7** (lq-0.1 §5 fragility test needs S rows) | `15_…` §18.5 |
| Version-independent rank tie-break | **Outstanding**, needed only if trade lists are compared across versions, e.g. if sr-0.3 is cut | `12_…` §19 |
| Module-level UNEVALUABLE channel; G-1 `eng-0.3` re-assessment | **Outstanding, before P8** (not P6 / P7) | `15_…` §18.5 |
| Sample size | Fact, not a gate: 45 SETUPs (sr 6 trades, bo 32 trades) < 50, so inconclusive under lq-0.1 §5 | `15_…` §18.3 |

---

## 6 · Integrity (verified 2026-10-16, before and after this review)

- Authoritative P4 ledger sha256 `232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345`.
- The 129 frozen P4/P5 files (`p6.frozen_files()`, with their hashes) are byte-identical to the snapshot taken before
  the oracle work.
- The 5 P6 run files match their manifest; `manifest.json` is `48deb183…13cb`.
- The 8 SIM-OW-1 review records are unchanged.
- **Pre-existing working-tree changes are all preserved:**
  - the five SIM-OW-1 doc edits;
  - the O-2 files;
  - the oracle files and outputs;
  - the Coach's `auto_state.json` and `early_watch.jsonl`.
- **This review adds one file:** this document. The D2 rank check ran in the scratchpad and wrote nothing to the
  repository.

## 7 · Owner decisions required

1. **D1:** A (sr-0.3 to the documents), B (amend the documents to the code), or C (known limitation now).
   Recommended: A, before P7.
2. **D2:** A (identity fixed at seeding, sr-0.3), B (`eng-0.3` group-level rule 5), C (accept), or D (known
   limitation now). Recommended: A, in the same sr-0.3 as D1.
3. **If sr-0.3 is chosen:**
   - authorise the version and its development re-run;
   - authorise the oracle and P6 re-runs that verify it;
   - decide how the 45 SETUP verdicts carry over: new delegated verdicts on the new run;
   - decide the version-independent rank tie-break needed to compare trade lists across versions.
4. **ST-3 / BT-3:**
   - accept the oracle run as meeting the pre-P7 gate, including its readings (`19_…` §5.2) as admissible
     interpretations;
   - decide whether the 265 UNEVALUABLE reasons (`sr.EMA_AGAINST` before the first stage-3 bar) should be written
     into `13_…`.
5. **O-2:** accept the measurement as meeting the gate, or ask for the second alternative.
6. **G-24:** approve, amend or reject assumptions A-1 … A-12 and acceptance criteria BL-1 … BL-8, then authorise the
   baseline build.
7. **P6 overall acceptance**, with or without waiting for 1–6, and whether the "development · provisional · not
   evidence" label stays until the baselines are run.
