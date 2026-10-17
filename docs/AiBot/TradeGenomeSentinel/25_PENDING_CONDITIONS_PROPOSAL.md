# 25 · Pending conditions: proposal for PO-1 … PO-3 (the 265 UNEVALUABLE cases)

> **Status: PROPOSAL, 2026-10-17. Not implemented and not adopted.** *(Later on 2026-10-17: accepted by the CTO as the
> basis for the next round. PO-1, PO-2 = D and PO-3 are provisionally decided. Round-2 analysis and the draft
> specification are in `26_PENDING_CONDITIONS_SPEC_DRAFT.md`.)*
> - No module, engine, oracle or run is changed by this document.
> - The 265 candidate-instants stay **UNEVALUABLE** in every record.
> - `p4_fbb36b5102a1` (sr-0.2) stays authoritative, and **S-10 stays open**.
> - Everything proposed here is **new behaviour**. If approved, it becomes a new module version with an effective date
>   (§7). It is never a restatement of sr-0.1 … sr-0.4.
>
> Context: `13_…` §20.3 (the open question and PO-1 … PO-3), `19_…` §5.3 (why the oracle cannot classify these
> instants). Evidence: `storage/bot-sentinel/research/po_pending_analysis/` (§10).

**CTO direction (2026-10-17).**
1. A condition that cannot yet be evaluated is distinct from a condition that has been evaluated and failed.
2. Pending conditions are not automatically counted as failed for ranking; ranking semantics are to be proposed and
   quantified before any implementation.
3. New behaviour is recorded as a new versioned definition.

---

## 1 · What the 265 cases are

**Stage 3** (`13_…` §5.2) judges the EMA condition on the latest 15M entry of the stage-3 window. That window is the
first 8 session 15M entries closing at or after the confirmation instant.

**Between confirmation and the close of the window's first 15M entry, there is no entry to judge.** That is 1–4
evaluation instants, at minutes :03 … :12 of a 15M bar. In this interval the code counts the EMA condition as
unmet: `ema_ok` is false when the window is empty. The documents do not say what should happen here.

That gives one **pending** situation, which shows in two places:

| Where it shows | Instants (sr-0.2 run) | Candidates |
|---|---|---|
| **Leading reason.** No earlier §5.2 code applies, so the module reports `sr.EMA_AGAINST`. **These are the 265**: the oracle's UNEVALUABLE instants, matched one for one. | 265 | 99 |
| **Rank key 4 only.** An earlier code leads, but the condition count still treats EMA as unmet. These are `sr.COUNTERTREND_NEEDS_SWEEP` (128), `sr.CONFLICT_CONTEXT` under a C4 hold (105) and `sr.NO_TARGET` (28). | 261 | — |
| **All pending stage-3 instants** | **526** | **188** |

**How the 265 split:**
- 263 are with-trend at "1 of 2", where EMA is the only open condition.
- 2 are countertrend at "2 of 4", where EMA is pending and the countertrend 15M break is not found yet.

**The pending set is identical on the sr-0.4 run** (`p4_960ed0f706a1`): same 526, same reasons, same conditions.

The other 261 have a defined leading reason, so the oracle reports them PASS. They matter here only because rank
key 4 also counts the pending EMA condition as unmet for them.

---

## 2 · Proposed condition lifecycle

Each stage-3 condition is in one of three states at an instant.

| State | Meaning | EMA condition (stage 3) |
|---|---|---|
| **PENDING** | The input the condition judges does not exist yet. The condition is neither met nor failed. | No entry of the stage-3 window has closed by `t`. |
| **MET** (evaluable, pass) | Judged on available input; it passes. | The latest closed window entry closes beyond EMA5(15M) in the candidate's direction. |
| **UNMET** (evaluable, fail) | Judged on available input; it fails. While the window is open this is **not final**: the next entry can turn it MET. | The latest closed window entry does not close beyond EMA5(15M). |

**Transitions.**
- PENDING → MET or UNMET when the window's first entry closes. This happens once; a condition never goes back to
  PENDING.
- MET ↔ UNMET may alternate at each later window entry, exactly as today.
- **Window over.** When the window ends without the stage passing, the candidate ends `EXPIRED`
  (`sr.CONFIRMATION_EXPIRED`), as in §19.1 / §20.1. PENDING cannot reach the window's end: the first entry closes
  before the last one.

**Scope.**
- The proposal covers **only the stage-3 EMA condition before the first window entry**, which is the situation the
  265 come from.
- **No other condition changes:**
  - The countertrend 15M break is searched from the context start, so it is evaluable from the first instant
    (UNMET while not found).
  - The sweep-confluence check and the target check use inputs that already exist.
- Whether other "nothing to judge yet" intervals should also become PENDING is unresolved (PO-4, §9). The main one is
  stage 4 before its first 5M window entry closes, which currently reports `sr.NO_5M_BREAK`.

---

## 3 · Proposed reason semantics (PO-1)

**R-1. A new code.**
- `sr.STAGE3_PENDING` is a proposed name; final naming and user-facing text are for the product owner.
- It is reported where the code now reports `sr.EMA_AGAINST` while the EMA condition is PENDING.
- It keeps EMA's place in the §5.2 order: `COUNTERTREND_NEEDS_SWEEP`, `NO_TARGET`, **pending code**,
  `COUNTERTREND_NEEDS_15M_BREAK`.
- It therefore appears **exactly at the 265**.
- `sr.EMA_AGAINST` keeps one meaning: evaluated and failed.

**R-2. Kind WAIT, not UNEVALUABLE.** The proposal is WAIT, like the existing implementation-level code
`sr.ENTRY_PENDING`. Reasons:
- **U means something else.** U codes mean the instrument's data cannot support an evaluation (warm-up, gaps, flat
  data). Here the data is fine; the rule simply has nothing to judge yet.
- **C4 holds.** Under a C4 hold a U code outranks `sr.CONFLICT_CONTEXT` (engine C4 rule). A U-kind pending code would
  replace `sr.CONFLICT_CONTEXT` at **105 held instants** (47 of them where the held candidate is ranked first). With
  kind WAIT the hold reason is unchanged.

**R-3. Order against the countertrend break.**
- With R-1's order, a countertrend candidate whose EMA is pending and whose 15M break is also missing reports the
  pending code.
- The alternative reports the evaluated failure (`sr.COUNTERTREND_NEEDS_15M_BREAK`) first.
- **This affects 2 of the 265.** It is listed as an open product choice (PO-1b).

**R-4. Evidence.** The `sr.stage3` evidence item already records `window_entries: 0` and `close: none`. The proposal
adds `ema_state: pending|met|unmet` as an input, record-only.

---

## 4 · Ranking alternatives for rank key 4 (PO-2)

**Rank key 4** compares "matched / declared conditions of the current phase" exactly as a fraction. It decides only
between candidates that tie on keys 1–3: same lifecycle state, same number of blocking against-items, and same
`rr_net` (in practice, no levels yet). Let `m` = conditions met, `d` = declared, and `p` = pending (0 or 1 here).

| | Rule | A pending with-trend candidate becomes | Footprint |
|---|---|---|---|
| **A** | Status quo: pending counts as unmet: `m/d` | "1 of 2" | none (excluded by CTO direction 2) |
| **B** | Pending left out of both counts: `m/(d−p)` | "1 of 1": equal to a stage whose every evaluable condition is met | module only (the reported pair changes), engine unchanged |
| **C** | Pending counted as met: `(m+p)/d` | "2 of 2": treated as a pass | module only; treats an unevaluated condition as success |
| **D** | **Three-valued:** key 4 stays `m/d` (pending is not met), then **fewer evaluated failures** `(d−m−p)/d` breaks the tie | "1 of 2, 1 pending": above "1 of 2, 1 failed", below "2 of 2" | **engine change.** `Step.conditions` gains a pending count, and `rank.py` key 4 gains the second component. That means **eng-0.3**; bo-0.2 reports `p = 0` and ranks as before. |

---

## 5 · Quantified effects (counterfactual re-ranking of the recorded runs)

### Method
- **Pending set.** The oracle's compared simulation was run in memory with a probe that records every stage-3
  evaluation and whether a window entry has closed yet.
- **Re-ranking.** Every assessment that contains a pending candidate was re-sorted under A–D, using the rank inputs
  recorded in that assessment (`rank_keys`). Its decision and leading reason were then recomputed by the engine's rules.

### Reconstruction check
Before any counterfactual was computed, the reconstruction reproduced the engine's own output with **0 mismatches**:
- the recorded rank order at all **15,656** assessments that rank candidates (15,633 on sr-0.4);
- the recorded leading reason at all **14,814** WAIT/WATCH instants (14,791 on sr-0.4);
- the recorded decision at all **515** affected instants.

### Results
Identical on sr-0.2 `p4_fbb36b5102a1` and sr-0.4 `p4_960ed0f706a1`:

| Effect | A + R-1 (relabel only) | B | C | D |
|---|---|---|---|---|
| Assessment instants with a pending candidate | 515 | 515 | 515 | 515 |
| Instants whose rank order changes | 0 | 38 | 40 | 40 |
| Instants whose **best** candidate changes | 0 | 38 | 38 | 38 |
| **Decision class** changes (WAIT / WATCH / SETUP) | **0** | **0** | **0** | **0** |
| Leading reason `sr.EMA_AGAINST` → pending code | 218 | 246 | 246 | 246 |
| Leading reason `sr.NO_DISPLACEMENT` → pending code | 0 | 3 | 3 | 3 |
| Second reason at `CONFLICT_DIRECTION` instants | 0 | 0 | 0 | 0 |
| SETUPs / candidate lifecycles | unchanged | unchanged | unchanged | unchanged |
| P6 trade records (`sim.jsonl`) | unchanged | unchanged | unchanged | unchanged |
| P6 `metrics.json` `first_reason` | EMA_AGAINST −218, new code +218 | EMA_AGAINST −246, NO_DISPLACEMENT −3, new code +249 | same as B | same as B |
| Extra `stay` ledger records (R-1 relabel) | ≈ +84 | ≈ +84 | ≈ +84 | ≈ +84 |

**Where the 38 changes of best candidate come from.** The same 38 under B, C and D. In every case a pending
candidate overtakes a candidate whose condition was **evaluated and failed**:
- **28:** another stage-3 sr candidate at "1 of 2" with `sr.EMA_AGAINST` (example: 2026-03-06 01:51 UTC);
- **7:** a countertrend sr candidate at "1 of 4" with `sr.COUNTERTREND_NEEDS_SWEEP` (example: 2026-05-01 12:24);
- **3:** an sr candidate already at `htf_confirmed` ("1 of 2", `sr.NO_DISPLACEMENT`; example: 2026-05-04 10:06). Rank
  key 1 is the lifecycle *state*, not the phase, so key 4 already compares fractions across phases today. B, C and D
  let a candidate that has not yet passed stage 3 lead over one that has.

**Two further order changes, C and D only.** On 2026-05-27, at 12:24 and 12:27, a pending sr candidate at "0 of 2"
moves above two bo candidates at "0 of 2" below the top. The best candidate does not change.

### Why decisions, SETUPs and P6 trades cannot change
- **Ranking is output-only in eng-0.2.** Modules read neither the rank nor `last_reason`. The decision follows the best
  candidate's *state*, and key 4 only reorders candidates of equal state.
- **SETUP instants.** At all 20 SETUP instants with a pending candidate present, the ACTIONABLE candidate ranks above
  it by key 1. So P6's `rank_position_at_C` is unchanged.
- **Stay records.** The relabel changes `stay` records (a stay is written when the reason changes), not transitions.

---

## 6 · Recommendation (for CTO / product owner decision)

- **PO-1:** yes. Use R-1 and R-2: a distinct WAIT-kind code at exactly the 265, with `sr.EMA_AGAINST` reserved for an
  evaluated failure.
- **PO-2: D, three-valued.**
  - **Why D.** It is the only rule that keeps the two distinctions the direction asks for. A pending condition is
    **not** counted as met (unlike C, and unlike B in effect), and it is **not** counted as failed (unlike A). The
    displayed count stays honest: "1 of 2, 1 pending", not "1 of 1".
  - **Effect.** On the recorded data its effect on the leader is identical to B and C: 38 instants, all WAIT → WAIT.
  - **Cost.** An engine version (eng-0.3), because the 2-number condition contract cannot express it.
  - **Without an engine change:** B is the module-only fallback. Its cost is that a pending stage reads as fully met
    ("1 of 1").
- **The cross-phase effect** (3 instants where a stage-3 candidate overtakes an `htf_confirmed` one) comes from key 4
  comparing fractions across phases. That is pre-existing behaviour, flagged for the product owner (PO-5) and not
  changed by this proposal.

---

## 7 · Versioning (PO-3)

1. **Module.** The chosen semantics become a new module version, `sr-0.5` (proposed), with its own section in `13_…`
   and an **effective date**. The text states that sr-0.1 … sr-0.4 have no defined reason before the first stage-3
   entry, and that their records stay as they are.
2. **Engine.** If D is chosen, **eng-0.3** (`12_…`) adds the pending count to `Step.conditions` and the second
   component of rank key 4. eng-0.2 stays frozen. bo-0.2's behaviour is unchanged under eng-0.3 (`p = 0`), but its
   runs record the new engine version.
3. **Base version.** Which version sr-0.5 builds on depends on **S-10**: sr-0.4 (D1 + D2(b)) or sr-0.2. Until S-10 is
   decided, the proposal is written against the pending behaviour only, which is identical in both.
4. **Oracle.** A new versioned oracle copy adds a rule for the pending reason and conditions (`UNSPEC` → defined).
   The existing oracles keep reporting the 265 as UNEVALUABLE against the old runs.
5. **Authoritative data.** The authoritative data is unchanged until a separate approval. The 265 stay UNEVALUABLE in
   every existing record; a new run under sr-0.5 is a new run.

---

## 8 · Test plan (for the implementation gate; nothing here is implemented)

**Before the run.** Pre-register the expectations in a write-once file, before the new replay exists:
- the 265 instants as the exact set where the new code is the leading module reason;
- the 526 instants as the exact pending set;
- the 38 best-candidate changes (or 0 under A);
- the reason deltas of §5;
- equal decision class at all 40,412 instants;
- the same 45 SETUPs with identical levels;
- P6 `sim.jsonl` identical by natural key, with `metrics.json` identical except `first_reason`, which must equal §5's
  delta.

**Unit tests (synthetic fixtures).**
- PENDING before the first window entry; it never returns after that entry closes.
- MET and UNMET from the first entry onward.
- Expiry unchanged.
- The pending code appears only when no earlier §5.2 code applies.
- Under a C4 hold the reason stays `sr.CONFLICT_CONTEXT` (kind WAIT).
- `sr.EMA_AGAINST` never appears while pending.

**Rank tests** (rank.py for D, module output for B): the 28 / 7 / 3 patterns of §5 as fixtures. For D:
- "1 of 2, 1 pending" > "1 of 2, 0 pending, 1 failed";
- "2 of 2" > "1 of 2, 1 pending";
- bo candidates rank exactly as under eng-0.2.

**Regression tests.**
- The old versions replay byte-identically (sr-0.2 → `p4_fbb36b5102a1`; sr-0.4 → `p4_960ed0f706a1`).
- eng-0.2 stays pinned for them.
- Two new-version replays are byte-identical.

**Oracle tests.** The new oracle reports 0 discrepancies and 0 UNEVALUABLE on the new run. The old oracles are
unchanged.

**P6 tests.** SIM-OR-1 over the new P6 run has 0 failures, and the authoritative P6 run is untouched.

**Viewer and vocabulary tests.** The label/help text for the new code passes the viewer's label tests and any
forbidden-vocabulary guard. The viewer default is not changed.

---

## 9 · Unresolved product decisions

- **PO-1.** Adopt a distinct pending reason? Proposed yes (R-1 / R-2). Final code name and user-facing text are open.
- **PO-1b.** For the 2 countertrend instants, report the pending code or the evaluated
  `sr.COUNTERTREND_NEEDS_15M_BREAK` first?
- **PO-2.** Ranking rule A / B / C / D. D is proposed; B is the fallback if no engine change is wanted.
- **PO-3.** Version names (`sr-0.5`, plus `eng-0.3` if D), effective date, and base version (follows S-10).
- **PO-4.** Should the pending concept extend to other intervals with nothing to judge yet? The main candidate is
  stage 4 before its first 5M window entry closes, which reports `sr.NO_5M_BREAK` today. Not measured here; it would
  need its own oracle reading.
- **PO-5.** Key 4 compares condition fractions across phases (3 of the 38 changes). Pre-existing behaviour; keep it
  or rank by phase first?
- **S-10** (CTO): which run is authoritative. It stays open, and this proposal does not depend on it except for §7.3.

---

## 10 · Evidence and reproduction

Folder: `storage/bot-sentinel/research/po_pending_analysis/` (new; read-only analysis, no run or oracle modified).

| File | sha256 (prefix) | What |
|---|---|---|
| `probe_pending.py` | `f9e52d5d26dea0ff` | runs an oracle's compared simulation **in memory** with a probe on `sr_progress`; writes only its output file |
| `probe_sr02.json` / `probe_sr04.json` | `e8e8703b359d08e6` / `18b774ad785ea698` | every stage-3 evaluation: oracle key, ledger id, instant, pending flag (10,778 / 10,766 rows; 526 pending each) |
| `analyse.py` | `65e462dfea15b5e6` | counterfactual re-ranking A–D, validation counts, reason deltas, stay-record estimate |
| `effects_sr02.json` / `effects_sr04.json` | `e22134dc151a983f` / `1dbc60992024b083` | the §5 numbers |
| `breakdown.py`, `conflict2.py` | `88bf518740ba576c`, `dc170dca6170c2a1` | the 28 / 7 / 3 breakdown; the `CONFLICT_DIRECTION` second-reason check |

Commands (repo root, `bots/.venv/Scripts/python.exe`):

    python <dir>/probe_pending.py oracle_st3 <out>/probe_sr02.json            # ~2 min
    python <dir>/probe_pending.py oracle_st3_sr04 <out>/probe_sr04.json       # ~2 min
    python <dir>/analyse.py storage/bot-sentinel/research/p4_fbb36b5102a1/ledger.jsonl <out>/probe_sr02.json \
        storage/bot-sentinel/research/oracle_st3_bt3/findings.jsonl <out>/effects_sr02.json
    python <dir>/analyse.py storage/bot-sentinel/research/p4_960ed0f706a1/ledger.jsonl <out>/probe_sr04.json \
        storage/bot-sentinel/research/oracle_st3_bt3_sr04/findings.jsonl <out>/effects_sr04.json

The stay-record figure (+84) is an estimate from the per-instant reason series. It does not affect lifecycles, SETUPs
or P6 trades. The exact figure is a pre-registered expectation for the implementation gate.
