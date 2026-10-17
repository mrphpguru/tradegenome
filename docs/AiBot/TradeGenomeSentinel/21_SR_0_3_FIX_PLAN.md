# 21 · `sr-0.3` fix plan (D1, D2): **proposal, not implemented**

> **Status (2026-10-17).** The title is kept as the plan was written.
> - **Implemented and run, uncommitted:** sr-0.3, 2026-10-16. Approval is recorded in `13_…` §19 as S-1 … S-9;
>   S-10 was not decided.
> - **Validation:** `storage/bot-sentinel/research/sr03_validation/`. It was reconciled after the run by
>   amendments A1 and A2 and two test-change notes (`22_…` §6.1). §8, cited by `12_…` §21, was never written;
>   `22_…` §6 is the record.
> - **CTO decision of 2026-10-17:**
>   - D1 (§1) is accepted;
>   - D2 (§2, time-invariant keys) is not adopted. It is replaced by option (b), the seed-instant rank, in sr-0.4
>     (`13_…` §20);
>   - the UNEVALUABLE clarification is not ratified.
> - **S-10 is open.**

Written 2026-10-16. Planning only: no code, rule, run, review record or P6 artefact is changed. The authoritative
`sr-0.2` / `bo-0.2` / `eng-0.2` run `p4_fbb36b5102a1` stays frozen. Reference: `20_P6_GATE_DECISION_PACKAGE.md` §1–§2.
Implementation waits for explicit owner approval of §7.

## 1 · D1: window expiry while held (stage 3 and stage 4)

### 1.1 Definitions

- **Window end `E`.**
  - Stage 3 (SR-5): `E3` is the close of the 8th session 15M entry with `closes_at ≥ context_confirmed_at`. This is
    unchanged from O-3.
  - Stage 4 (SR-8): `E4` is the close of the 12th session 5M entry opening at or after the stage-3 pass reference
    `X3`. `X3` stays **as `sr-0.2` computes it**: the close of the last 15M bar closed by the `htf_confirmed`
    transition (`module.py:403–406`). It is not changed here.
- **Last-entry instant `T`** is the first evaluation instant at or after `E`. It is the existing `seed_instant(ctx, E)`:
  `T = E` normally, and the first instant after the reopen when `E` falls on a closed instant, e.g. 17:00 NY.

### 1.2 Rule (`sr-0.3`)

At an evaluation instant `t`, for a candidate in the window's phase (stage 3: `context_confirmed`; stage 4:
`htf_confirmed`):

| Case | Behaviour | Code |
|---|---|---|
| `t < T` | unchanged: progress or stay | as `sr-0.2` |
| `t == T` | **pass test first** (O-13), on evidence inside the window. Stage 3: the latest window bar, which is the 8th. Stage 4: breaks with `closes_at ≤ E4`. Pass → `advance`; no pass → `end` | `CONFIRMATION_EXPIRED` / `SETUP_EXPIRED` |
| `t > T` | **expiry first**: `end` without running the pass test | `CONFIRMATION_EXPIRED` / `SETUP_EXPIRED` |

- **Held candidates (C4, `eng-0.2` unchanged).**
  - At `T`, a passing candidate proposes `advance`. The engine holds it, writing a `held` record, and the stay is
    recorded with `sr.CONFLICT_CONTEXT`.
  - At the next instant `t > T` the module returns the expiry `end`. The engine passes `end` steps while holding, so
    the candidate ends at that instant.
  - This is E8 ("windows keep running") with O-13 ("pass test only at the last entry").
- **Same-instant ordering (unchanged `eng-0.2` §20).** Holds are checked at each proposal in candidate order
  (`detected_at`, id).
  - If the partner is stepped *earlier* in that order and ends at `T`, the candidate is not held at `T` and advances.
  - If the partner is stepped *later*, the candidate is still held at `T`, then expires at `T + 1` instant.
  - The documents leave this order to the engine, so the plan keeps it and the oracle reports such instants as
    `AMBIGUOUS` (approved resolution 6, `19_…` §1). Owner decision S-2.
- **Unchanged:**
  - the trigger timeout and `zone_set` already expire before the pass after the last entry (`_trigger_window`
    `over`);
  - lifetime precedence (O-12);
  - every stage condition;
  - the C3 chaining within an instant;
  - **bo-0.2** has no C4 hold (`conflict_from_phase` unset), so D1 cannot occur there.

### 1.3 Code paths (proposed change, `modules/sweep_reclaim/module.py` only)

| Where | Change |
|---|---|
| `_stage3` (lines 359–400) | If the window is complete and `ctx.t > seed_instant(ctx, E3)` → `end CONFIRMATION_EXPIRED` before evaluating blockers. Otherwise as now. |
| `_breaks` / `_stage4` (lines 408–468) | If `complete` and `ctx.t > seed_instant(ctx, E4)` → `end SETUP_EXPIRED` before testing `good`. Otherwise as now. |

Both go in a new class `SweepReclaim03(SweepReclaim02)` with `MANIFEST_03` (`version = "sr-0.3"`; the parameters are
unchanged). `SweepReclaim` and `SweepReclaim02` are untouched, so `sr-0.1` and `sr-0.2` still reproduce their runs.

## 2 · D2: POI group identity after seeding

### 2.1 Group

A POI group `G` is the set of same-direction 1H/4H FVG/OB facts whose first-touch **seed instant**
(`seed_instant(touch.at)`) is equal. This is unchanged and time-invariant.

### 2.2 Identity: fixed, from time-invariant keys

`primary(G)` = the first member by **(4H before 1H, then newer `formed_at`, then the lowest fact id)**.
- These are the lq-0.1 §1.8 rank keys *without* the confluence count. "Fresh" ties for every member at seeding, since
  each is a first touch.
- Every member's fields are fixed once the fact exists, so the same group always proposes the same `(module,
  direction, primary)` key.
- Re-proposals are therefore a no-op while the candidate is open and `sr.CONTEXT_USED` once it is terminal. No second
  candidate can appear.
- Secondary anchors are the other members, unchanged.
- The **governing zone** for the POI path's terminal rules (15M far side, `invalid`, `mitigated`) and for the 15M
  invalidation level is the identity primary's zone, as now. Owner decision S-4.

### 2.3 Reporting: the current rank, every step

- The full lq-0.1 §1.8 rank, including confluence, is still computed at every `t`: "never cached across `t`"
  (lq-0.1 §3).
- It is **reported**, not used as identity. Each step records a new evidence item `sr.reported_poi`:
  `{reported, rank_order, confluence:{id:count,items}}`, `polarity: neutral`, `observed_at = t`.
- When the top-ranked member changes after seeding, the item shows the new reported POI; the candidate, its anchors
  and its rules do not change.
- This follows lq-0.1 §1.8's own wording, that the rank "picks which POI is *reported* as the context".
- **Document amendment needed:** `13_…` O-2 says the primary is "the top lq-0.1 §1.8 rank". sr-0.3 changes this to
  "identity by time-invariant keys; the §1.8 rank is reported" (a new `13_…` §19).

### 2.4 Code paths (proposed, `module.py` only)

| Where | Change |
|---|---|
| `poi_groups` (141–155) | A new helper, `poi_groups_static`, orders members by `(tf, -formed_at, id)` only; used by `SweepReclaim03.seed` and `_context` (partner lists). `poi_groups` is kept for sr-0.1 / sr-0.2. |
| `_counter` | Adds the `sr.reported_poi` item for POI-path candidates and for confluence survivors with POI partners. It is record-only and changes no gate. |
| `_context` (274–312) | Partners are taken from `poi_groups_static`, so a partner's identity is also stable. |

### 2.5 Effect on development (predicted from the oracle; to be confirmed by the replay)

- **The D2 groups** (2026-05-04, 2026-05-11):
  - one candidate each, with primary the FVG (newer `formed_at`) instead of the OB seeded first in sr-0.2;
  - it ends as the ledger's extra candidate did (`CONTEXT_INVALIDATED`, 10:15 / 13:21);
  - the earlier OB candidate does not exist.
- **The 4 groups the oracle flagged `AMBIGUOUS`** may change primary to the static choice. None reached SETUP.
- **Every other group is unchanged:** single-member groups, and multi-member groups decided by timeframe.

## 3 · Version impact

| Component | Change | Version |
|---|---|---|
| `modules/sweep_reclaim/module.py` | a new `SweepReclaim03` / `MANIFEST_03`; sr-0.1 and sr-0.2 untouched | **sr-0.3** |
| `modules/breakout_retest/` | none | bo-0.2 |
| `engine/`, `context/`, `instrument/` | **none**. The P3-freeze guard and the pinned `eng-0.2` `engine.py` hash stay green. | **eng-0.2** |
| `research/replay.py` | add `MODULE_SETS["0.3"] = (SweepReclaim03, BreakoutRetest02)`; the default stays `"0.2"` until the owner switches it | research driver (S-6) |
| `research/plan.py:20` | a new P6 plan entry for `sweep_reclaim@sr-0.3` and its params hash, so a new plan hash and a new P6 run directory | P6 plan (S-6) |
| `viewer/candidates.py:33–34` | add `sr-0.3` to `SUPPORTED`, so the new run can be reviewed | viewer (S-6) |
| `13_…` | a new §19 "sr-0.3": D1 and D2 semantics, the O-2 identity amendment, the `sr.reported_poi` item | docs (S-5) |
| `12_…` | a new record §21 after implementation | docs |

**Only `sr-0.3` is required; no engine version.** The engine already passes `end` steps while holding, and identity
stability needs no engine-side overlap rule.

## 4 · Tests (new: `tests/test_sentinel_sr03.py`)

### 4.1 Reproduce each defect, then prove the fix

| ID | Test | sr-0.2 | sr-0.3 |
|---|---|---|---|
| R03-D1-1 | Synthetic, extending the E8 conflict fixture in `test_sentinel_modules_p4.py`: a long passes stage 3 at `E3` while held by a short; the short ends at `E3 + 2` instants | `held` at `T`, `T+1`, `T+2`, then advances | `held` at `T`, `CONFIRMATION_EXPIRED` at `T+1` |
| R03-D1-2 | As D1-1 for stage 4, with a displaced 5M break inside `W4` | `held` for the rest of the hold, then `ltf_break` | `SETUP_EXPIRED` at `T+1` |
| R03-D1-3 | Not held: the pass at `T` is identical in both versions; a pass at `T` followed by C3 chaining in the same instant | same | same |
| R03-D1-4 | `E` is the 17:00 NY closed instant: `T` = 18:03 after the reopen; the pass at 18:03 is allowed and the expiry comes at the next instant | — | as stated |
| R03-D1-5 | Ordering: the partner ends at `T` stepped earlier (pass) vs later (held, then expired) | — | both, as §1.2 |
| R03-D1-6 | Real data (≤ 2 days of bars each): `63cb25f3133a9c23` at 2026-03-12 01:03 and `237ad7623f12e98c` at 2026-03-09 02:18, with their ledger histories as candidate views | `advance` (defect reproduced) | `end` |
| R03-D2-1 | Synthetic: two same-instant 1H POIs whose confluence flips after seeding | two candidates | one candidate; the `sr.reported_poi` item changes; re-proposals are no-ops / `CONTEXT_USED` |
| R03-D2-2 | Real data at 2026-05-04 10:06–10:15 and 2026-05-11 13:03–13:21 | primary flips; a second key appears | one stable key |
| R03-D2-3 | Static order: 4H > 1H, then newer, then id; independent of fact states and of `t` | — | as stated |

### 4.2 Nothing else changes

| ID | Test |
|---|---|
| R03-N-1 | `SweepReclaim`, `SweepReclaim02`, their manifests and params hashes are byte-for-byte the same (existing P4 / dealing-range tests unchanged and passing) |
| R03-N-2 | `SweepReclaim03` differs from `SweepReclaim02` only in `version`, `seed` / `_context` grouping, the two expiry guards and the record-only evidence item (AST / method diff test) |
| R03-N-3 | Purity, the import whitelist and no price literal (ST-5, ST-8) for the new class |
| R03-N-4 | The P3-freeze guard is unchanged and green, so `engine.py` is still the pinned `eng-0.2` |
| R03-N-5 | The existing sr golden fixtures in `test_sentinel_modules_p4.py` (E1, E2, E3, E4, E6, E8, E10, O-2b) give identical transitions when run with sr-0.3 |
| R03-N-6 | The existing targeted suites pass: P4 modules, engine C4, dealing range, isolation, viewer candidates, P6 sim, the oracle |

## 5 · Replay, oracle, SETUP comparison and P6 re-run

| Step | Command / output | Expected (prediction, to be measured) | Gate |
|---|---|---|---|
| 1. Development replay | `research.replay --modules 0.3` → new write-once `p4_<hash>/` (about 18 min); run twice | byte-identical ledgers | determinism |
| 2. Ledger comparison sr-0.2 → sr-0.3 | a new research script `research/compare_runs.py`, by natural key (module, direction, primary anchor) | differences confined to the 10 D1 candidates, their C4 partners, and the D2 / ambiguous POI groups; **SETUPs: the same 45**, same instants and levels; **decision class equal at all 40,412 instants** | every other difference stops the plan |
| 3. Oracle | the oracle updated **only from the amended `13_…` §19 text** (D2 identity; D1 is already its primary reading) → new output dir `oracle_st3_bt3_sr03/`; the existing outputs are untouched | 0 discrepancies; `AMBIGUOUS` / `UNEVALUABLE` as before | no unexplained discrepancy |
| 4. P6 re-run | a new plan (sr-0.3) → new `p6_<plan_hash>/`; `sim.jsonl` compared by natural key | identical trades, fills, costs and metrics | identity, or each difference explained |
| 5. P5 verdicts | new delegated verdicts for the 45 SETUPs on the new run (provenance: the old record) | 45 `correct` | owner acceptance (S-7) |
| 6. Integrity | frozen 129 + P6 5 + reviews 8 + the old oracle outputs: hashes before and after | identical | required |

### 5.1 Comparing across versions without false discrepancies from rank ties

Candidate ids include the version, so the `eng-0.2` §5.3 id tie-break orders exact ties differently. `12_…` §19
measured 1,496 such assessments between sr-0.1 and sr-0.2. The comparison therefore:

1. maps every id to its natural key;
2. compares the **decision class** exactly;
3. compares `ranked` as an ordered list of **tie classes**: candidates equal on rank keys 1–4 and `detected_at` form
   one unordered set. Order *within* a class is version-dependent and expected; order *between* classes must match;
4. compares the leading reason as the **set of reasons in the top tie class**;
5. compares P6's same-instant order (G-3) the same way. The known 2026-03-30 13:39 bo tie, with identical levels and
   bars, may swap attribution between its two candidates, with identical economics.

A difference that survives steps 1–5 is a discrepancy that must be explained. No engine change is needed for this:
it is a comparison method, not a new tie-break.

## 6 · What stays frozen

`p4_fbb36b5102a1` and all frozen P4/P5 artefacts, `p6_682c7a465b785170`, the 8 SIM-OW-1 records, the oracle outputs
`oracle_st3_bt3/`, the O-2 outputs, and every pre-existing working-tree change. New runs write to new directories only.

## 7 · Owner decisions required before implementation

| # | Decision | Proposed |
|---|---|---|
| S-1 | Held at `T`: stay held at `T` and expire at the next instant, **or** expire at `T` itself when the advance is held | stay at `T`, expire next (O-13 pass-first at `T`, E8 thereafter) |
| S-2 | Keep `eng-0.2`'s candidate-order hold check (no engine change), with order-dependent instants reported `AMBIGUOUS` | keep |
| S-3 | D2 identity key: time-invariant (4H > 1H, newer, id) **or** the full rank evaluated at the seed instant (needs as-of ATR / range recomputation in a stateless module; more code, more risk) | time-invariant |
| S-4 | The governing zone of a POI candidate is its identity primary | yes |
| S-5 | Amend `13_…` (new §19 sr-0.3, O-2 identity wording) and record `12_…` §21; lq-0.1 … lq-0.5 unchanged | yes |
| S-6 | Authorise the non-module edits: `replay.py` module set, `plan.py` sr-0.3 entry, viewer `SUPPORTED` | yes |
| S-7 | P5 for the new run: delegated verdicts for the 45 SETUPs (owner-accepted), or a fresh review | delegated, with provenance |
| S-8 | Oracle update scope: D2 identity from the amended text only; new output directory | yes |
| S-9 | The tie-class comparison method of §5.1 (no version-independent tie-break in the engine now) | yes |
| S-10 | Whether a verified sr-0.3 run **becomes the authoritative run** for P6 acceptance and P7, superseding `p4_fbb36b5102a1` (which stays frozen as history) | yes, after §5 passes |
