# 26 · Pending conditions: round-2 analysis and draft specification (PO-1 … PO-5)

> **Status: DRAFT FOR CTO APPROVAL, 2026-10-17. Analysis only; nothing is implemented.** *(Later: approved in principle and implemented as sr-0.5 / eng-0.3; the acceptance record is `22_…` §7. AC-7, AC-9 and AC-13 fail as written, for the candidate-id tie-break effect recorded there. On 2026-10-18 the CTO approved the post-run amendment AC-7A / AC-9A / AC-13A and accepted sr-0.5 / eng-0.3; the §6 criteria below stay as pre-registered. Authority is unchanged.)*
> - No module, engine, oracle, run, database, viewer or frozen artifact is changed.
> - The 265 candidate-instants stay **UNEVALUABLE** in every record.
> - `p4_fbb36b5102a1` (sr-0.2) stays authoritative, and **S-10 stays open**.
>
> - **Inputs.** `25_PENDING_CONDITIONS_PROPOSAL.md` was accepted as the basis.
> - **CTO provisional decisions:**
>   - PO-1: pending is distinct from evaluated failure;
>   - PO-2: option D, with explicit MET / UNMET / PENDING counts;
>   - PO-3: versioned definitions, with ancestry and effective date subject to S-10.
> - **Evidence:** `storage/bot-sentinel/research/po_pending_analysis/round2/` (§7).
> - **Runs.** Every number below is computed on both sr-0.2 `p4_fbb36b5102a1` and sr-0.4 `p4_960ed0f706a1`.
>   Where they differ, both are given.

**Method.**
- **Probes.** The oracles' compared simulations were run in memory, with read-only probes on the stage-3 and stage-4
  evaluations.
- **Re-ranking.** Each affected assessment was re-ranked from its recorded rank inputs.
- **Reconstruction check.** The script first requires the reconstruction to reproduce the engine's recorded rank
  order, leading reason and decision. It did so at **all 15,656** ranked assessments (15,633 on sr-0.4), and it stops
  on any mismatch.

---

## 1 · PO-1b: the countertrend cases and reason order

**The two countertrend instants belong to one candidate:**
- **Identity.** Sweep, short, anchor `54f65c6f70ae9990`, detected 2026-03-09 19:27 UTC.
- **Candidate id.** `b9b3aa18670d21a4` in sr-0.2 and `ed720dd641d26c83` in sr-0.4. The id contains the module
  version; the natural key is the same.
- **The pending instants.** At **20:09 and 20:12** its stage-3 window has no closed 15M entry, and its countertrend
  15M break has not been found. The module reports `sr.EMA_AGAINST`, "2 of 4".

**Its history** (identical in both runs):

| Instants (UTC) | EMA condition | 15M break | Reported reason | Rank | Instant's decision |
|---|---|---|---|---|---|
| 20:09, 20:12 | **PENDING** | not found | `sr.EMA_AGAINST` (2 of 4) | 2 of 2 | WAIT, lead `bo.NO_RETEST` (bo candidate `6311b0a4…`) |
| 20:15 – 20:57 | UNMET | not found | `sr.EMA_AGAINST` (2 of 4) | 2 of 2 | WAIT (bo) |
| 22:03 – 22:12 (after the session break) | UNMET | not found | `sr.EMA_AGAINST` | 2 of 2 | WATCH / SETUP (bo) |
| 22:15 – 22:42 | MET | not found | `sr.COUNTERTREND_NEEDS_15M_BREAK` (3 of 4) | 1 of 1 | WAIT, lead this candidate |
| 22:45 – 22:57 | UNMET | not found | `sr.EMA_AGAINST` (2 of 4) | 1 of 1 | WAIT, lead this candidate |
| 23:00 | — | never found | ends `INVALIDATED`, `sr.CONTEXT_INVALIDATED` | — | — |

**The two orders compared at 20:09 and 20:12:**

| | **P: pending code in EMA's place (fixed §5.2 order)** | **F: evaluated failure first** |
|---|---|---|
| Reason at 20:09, 20:12 | `sr.STAGE3_PENDING` | `sr.COUNTERTREND_NEEDS_15M_BREAK` |
| Reason at 20:15 (EMA evaluated, UNMET; break status unchanged) | `sr.EMA_AGAINST`: the same slot moves from pending to failed | `sr.EMA_AGAINST`: the reported blocker **switches from the break to EMA** although the break did not change |
| Consistency with the candidate's other 31 instants | Yes: EMA leads whenever it is not MET, and the break leads only when EMA is MET (22:15) | No: the break leads only while EMA is pending |
| Decision / leading reason of the instant | unchanged (candidate ranked 2nd) | unchanged |
| Ranking (option D) | unchanged: the count is the same under both orders | unchanged |
| Stay records | one reason change at 20:15 | one reason change at 20:15 |
| Rule complexity | one fixed precedence, independent of condition states | a second precedence layer ("failed before pending") that every later pending condition would inherit |

**Recommendation: P.**
- The precedence of §5.2 stays a single fixed order.
- A pending condition is reported by the pending code in its own slot.
- Under F, the reported blocker would change because a condition became *evaluable*, not because anything in the
  market changed.
- **Effect:** 2 candidate-instants of 1 candidate, with no effect on any decision, leading reason or rank.

---

## 2 · PO-4: stage 4 before its first 5M window entry

**The interval measured.** The stage-4 window is the first 12 session 5M entries opening at or after the stage-3
passing bar's close (§19.2). Its first entry closes 5 minutes after that close.

**The interval is structural.**
- 188 of the 189 candidates that reach stage 4 spend 1–2 evaluation instants in it, starting with the stage-3 pass
  instant itself.
- The 188 is a coincidence with the stage-3 figure; overlap is 64 candidates.

| Measure | sr-0.2 | sr-0.4 |
|---|---|---|
| Stage-4 evaluations before the first window entry closes | 326 | 324 |
| Candidates | 188 | 186 |
| **Candidates that pass stage 4 in that interval** (advance to `ltf_break`, most on to `zone_set` in the same instant) | **49** | **48** |
| Leading reason when ranked first: `NO_5M_BREAK` / `NO_DISPLACEMENT` / `NO_RETEST` / `NO_CONFIRMING_CANDLE` / `CONFLICT_CONTEXT` / `NO_3M_ZONE` | 138 / 88 / 27 / 6 / 4 / 1 | 138 / 87 / 27 / 6 / 4 / 1 |
| Oracle verdicts at those instants (non-PASS findings) | 2 DISCREPANCY (the known D1 / D2), 3 AMBIGUOUS (confluence primaries); **0 UNEVALUABLE** | 3 AMBIGUOUS; **0 UNEVALUABLE** |
| *Diagnostic only:* if `NO_5M_BREAK` there were counted as 2 pending conditions under D | 159 instants; 16 changes of best candidate (bo `run_confirmed` `bo.NO_RETEST` → sr `htf_confirmed` `sr.NO_5M_BREAK`); 0 decision changes | identical |

The sr-0.4 differences come from D1 (window expiry) and from the removed D2 duplicates.

**Why the stage-3 rule does not apply.**
- **The input exists.** Stage 4's break is defined over `closes_at ≥ context_start` up to the window's last entry
  (`13_…` §5.3). The window bounds only the **end** of the search. Before its first entry closes, the interval
  `[context_start, t]` is already populated and judged; the break is "not found yet" (UNMET), like the countertrend
  15M break.
- **Real lifecycles depend on it.** 49 (48) candidates **pass** stage 4 in this interval, because their break and
  displacement formed before the window opened. Treating the interval as pending would delay or remove those passes,
  changing lifecycles and possibly SETUPs and P6 trades. That is a strategy change, not a labelling change.
- **The oracle can already classify it.** The documents define the reason there, so the oracle has no UNEVALUABLE
  at these instants.

**Recommendation: PO-4 = no pending state in stage 4.**
- sr-0.5 states explicitly that `sr.NO_5M_BREAK` / `sr.NO_DISPLACEMENT` before the first stage-4 window entry are
  evaluated, UNMET results, and that this is unchanged.
- A guard test pins the 49 / 48 early passes.

---

## 3 · PO-5: the 38 changes of best candidate under D

**Every one of the 38 is a WAIT → WAIT instant, and in every case the new leader is a pending sr candidate in
`context_confirmed`.** Neither side of any of the 38 ever reaches a SETUP. All are same-module (sr) and
same-direction.

| Class | Instants | What the pending candidate overtakes | Leading reason | Kept under phase-first ranking |
|---|---|---|---|---|
| Same phase, EMA | **28** (11 candidate pairs, 10 days) | another `context_confirmed` sr candidate at "1 of 2", `sr.EMA_AGAINST` evaluated | `EMA_AGAINST` → `STAGE3_PENDING` | 28 / 28 |
| Same phase, countertrend | **7** | another `context_confirmed` sr candidate at "1 of 4", `sr.COUNTERTREND_NEEDS_SWEEP` | unchanged (`NEEDS_SWEEP` → `NEEDS_SWEEP`) | 7 / 7 |
| **Cross phase** | **3** | an `htf_confirmed` sr candidate at "1 of 2", `sr.NO_DISPLACEMENT` | `NO_DISPLACEMENT` → `STAGE3_PENDING` | **0 / 3** |

### The 7 countertrend instants

Each row is the new leader (pending), followed by the old leader (evaluated failure).

| Instants (UTC) | New leader (pending) | Old leader (evaluated) | Outcomes |
|---|---|---|---|
| 2026-05-01 12:24, 12:27 | `a27ab70b…` short, anchor `1aa4c21b…`, 1 of 4 | `1e419421…` short, anchor `d7697880…`, 1 of 4 | new ends 12:30 `CONTEXT_INVALIDATED`; old ends 14:00 `CONTEXT_INVALIDATED` |
| 2026-05-08 02:06, 02:09, 02:12 | `e0796fff…` short, anchor `b20a9e21…` | `5493e348…` short, anchor `c793ae7a…` | new ends 04:00 `CONFIRMATION_EXPIRED`; old ends 03:45 `CONFIRMATION_EXPIRED` |
| 2026-06-01 13:24, 13:27 | `6efe95c8…` long, anchor `d4fbbfbf…` | `bc22f11b…` long, anchor `c6b85f57…` | new ends 15:15 `CONFIRMATION_EXPIRED`; old ends 15:00 `CONFIRMATION_EXPIRED` |

### The 3 cross-phase instants

| Instants (UTC) | New leader (pending) | Old leader (evaluated) | Outcomes |
|---|---|---|---|
| 2026-05-04 10:06, 10:09, 10:12 | `d3d17dec…` long, OB `6de565ad…` (the 05-04 POI group's primary), `context_confirmed`, 1 of 2 | `942f21f6…` long, anchor `9272468d…`, `htf_confirmed`, 1 of 2, `NO_DISPLACEMENT` | both end 10:15 `CONTEXT_INVALIDATED` |

(sr-0.2 ids; sr-0.4 has the same 38 instants and pairs by natural key.)

### Phase-first as a diagnostic (not proposed)

Lifecycle state stays first; the phase's position within that state comes second.

| Comparison | Order changes | Best-candidate changes | of which same-module (sr earlier → later phase) | of which cross-module (bo `run_confirmed` → sr `htf_confirmed`) | Decision changes |
|---|---|---|---|---|---|
| status quo (A) vs A + phase-first | 85 | 85 | 8 | 77 | 0 |
| D vs D + phase-first | 88 | 88 | 11 (8 + the 3 above) | 77 | 0 |

**The status quo already has 8 cross-phase leads, with no pending change involved.** In each, an sr
`context_confirmed` candidate leads an `htf_confirmed` one by rank key 4:
- 2026-03-02 16:03 – 16:12;
- 2026-03-03 11:09, 11:12;
- 2026-04-02 01:27;
- 2026-06-04 02:57.

**Phase-first across modules needs a definition the documents do not have.** No document equates a bo phase with an
sr phase. The 77 cross-module changes come entirely from the diagnostic's own choice (bo `run_confirmed` = position
0, the same as sr `context_confirmed`).

**Recommendation: resolve PO-5 separately**, not in the pending-conditions version.
1. **It is a different question.** Cross-phase ranking exists today (8 instants) whatever the pending decision; D
   adds 3.
2. **Its reach is wider.** It changes the engine's rank across modules (85 leaders today, 77 of them depending on an
   undefined bo ↔ sr phase equivalence) and needs its own architecture decision (arch §5.3).
3. **Attribution.** Combining it would mix two effects in one pre-registration.

**Accepted interim cost:** under D, the 3 cross-phase instants on 2026-05-04 report the pending code ahead of an
`htf_confirmed` candidate. Neither candidate reaches a SETUP; both end at 10:15.

---

## 4 · Reconciliation: 265, 526 and 249

All sets are of candidate-instants unless marked "instants". The figures are identical on both runs.

```
526 pending stage-3 candidate-instants (188 candidates; 515 instants, 11 of them with two pending candidates)
├── 265  pending AND module reason sr.EMA_AGAINST   == the oracle's 265 UNEVALUABLE, exactly (both directions)
│   ├── 218  ranked first today (A)                  → lead relabelled under any option (all WAIT)
│   ├──  31  ranked lower today, first under D        → 28 overtake an evaluated EMA_AGAINST, 3 an htf NO_DISPLACEMENT
│   └──  16  never first, even under D
│        ├── 10  second of two pending candidates at one instant; the other (also pending, detected earlier) leads
│        ├──  4  SETUP instants (2026-04-08 07:03–07:12): an ACTIONABLE candidate leads by rank key 1
│        └──  2  the countertrend case of §1: a bo candidate leads by rank key 2 (0 vs 1 blocking against-items)
└── 261  pending, but an earlier §5.2 code or a C4 hold gives the reason (defined; oracle PASS)
         128 COUNTERTREND_NEEDS_SWEEP · 105 CONFLICT_CONTEXT (held) · 28 NO_TARGET
         7 of the 128 become leaders under D (§3), with the reason unchanged (NEEDS_SWEEP)

249 instants whose leading decision reason becomes sr.STAGE3_PENDING under D
    = 218 + 31   (= 246 from sr.EMA_AGAINST [218 + 28] + 3 from sr.NO_DISPLACEMENT)
38 changes of best candidate = 28 + 3 (inside the 31) + 7 (countertrend, reason unchanged)
```

- **Why the 261 are not UNEVALUABLE.** Their reason is fixed by an earlier code or by the hold. Their *rank* still
  counted EMA as unmet, which is what D changes.
- **Why 265 ≠ 249.** 265 counts candidates whose own reason is undefined. 249 counts instants whose *decision* reports
  the pending code, which needs that candidate to lead.

---

## 5 · Draft specification (sr-0.5 / eng-0.3; ancestry and effective date subject to S-10)

### 5.1 Condition states (sr, stage 3)

**States.**
- **PENDING:** no entry of the stage-3 window (`13_…` §5.3) has closed by `t`.
- **MET:** the latest closed window entry closes on the setup side of EMA5(15M).
- **UNMET:** it does not.

**Transitions.**
- PENDING → MET or UNMET when the window's first entry closes. It happens once; nothing returns to PENDING.
- MET ↔ UNMET may alternate at each later window entry.
- The window's end is unchanged (§19.1 / §20.1).

**Scope.**
- Only the EMA condition can be PENDING.
- The countertrend 15M break, the sweep-confluence check, the target, and every stage-4/5 condition are evaluable
  from the first instant (PO-4). This is stated in sr-0.5 as unchanged behaviour of those conditions.

### 5.2 Reason precedence (stage 3)

The fixed order is:
1. `COUNTERTREND_NEEDS_SWEEP`
2. `NO_TARGET`
3. **EMA slot:** `STAGE3_PENDING` if PENDING, `EMA_AGAINST` if UNMET
4. `COUNTERTREND_NEEDS_15M_BREAK`

The reported reason is the first applicable one (PO-1b = P).

- **The new code.** `sr.STAGE3_PENDING`: kind **WAIT**; name and user-facing text to be confirmed.
- **Never coexisting.** `sr.EMA_AGAINST` is never reported while EMA is PENDING.
- **C4 hold.** Under a hold, the reason stays `sr.CONFLICT_CONTEXT` (WAIT kind, engine C4 unchanged).
- **Evidence.** The `sr.stage3` item gains `ema_state: pending | met | unmet` (record-only).

### 5.3 Ranking semantics (eng-0.3, option D)

**The condition count.** `Step.conditions` becomes `(met, declared, pending)`:
- `0 ≤ met`, `0 ≤ pending`, and `met + pending ≤ declared`;
- `failed = declared − met − pending`;
- a 2-tuple, or an absent pending count, means `pending = 0`.

**Rank key 4.** It becomes `(−met/declared, +failed/declared)`, as exact fractions, with `(0, 0)` when
`declared = 0`. Keys 1–3 and 5 are unchanged.

**Display.** `rank_view` shows "m of d" and appends ", p pending" when `p > 0`.

**What reports a pending count.**
- sr reports `pending = 1` only in the stage-3 PENDING state; every other phase reports 0.
- bo-0.2 always reports 0, so its ranking is unchanged.

**Engine coexistence.** eng-0.2 stays frozen and pinned for every existing module set. Old versions replay under
eng-0.2; only the new module set runs under eng-0.3.

### 5.4 Versions

**What becomes new:**
- `sr-0.5`: §5.1, §5.2 and the PO-4 statement, plus a new `13_…` section with an effective date;
- `eng-0.3`: §5.3, with a new `12_…` section;
- a new versioned oracle copy (`oracle_st3_sr05`) with defined rules for §5.1 and §5.2.

**The base** is sr-0.4 or sr-0.2, depending on S-10. The figures in §4 and §6 hold for both bases.

**Historical records.** sr-0.1 … sr-0.4, their oracles and their runs are unchanged. They still have no defined
reason before the first stage-3 entry.

---

## 6 · Pre-registration checklist and acceptance criteria

These are written before any implementation, then fixed write-once before the new replay exists.

| # | Criterion | Exact expectation |
|---|---|---|
| AC-1 | Determinism | Two new-version replays give byte-identical ledgers |
| AC-2 | Old-version replay | sr-0.2 → `p4_fbb36b5102a1` (`232fc39c…`) and sr-0.4 → `p4_960ed0f706a1` (`8620654f…`) byte-identical, under eng-0.2 |
| AC-3 | Pending set | Exactly the 526 candidate-instants of `round2_sr0x.json` / `probe_sr0x.json` (by natural key and instant) report `pending = 1`; no other instant does |
| AC-4 | New reason | `sr.STAGE3_PENDING` is the module reason at exactly the 265 (the base oracle's UNEVALUABLE set, by natural key and instant); `sr.EMA_AGAINST` occurs at none of the 526 |
| AC-5 | PO-1b | Anchor `54f65c6f70ae9990` short: `STAGE3_PENDING` at 20:09 and 20:12, `EMA_AGAINST` at 20:15 |
| AC-6 | Hold | The 105 held pending instants keep `sr.CONFLICT_CONTEXT` |
| AC-7 | Ranking | Rank order differs from the base at exactly 40 instants; the best candidate at exactly the 38 listed in `round2_*.json` `overtakes_D`; nowhere else |
| AC-8 | Decisions | Decision class equal to the base at all 40,412 instants |
| AC-9 | Leading reasons | Differ from the base at exactly 249 instants: 246 `EMA_AGAINST` → `STAGE3_PENDING`, 3 `NO_DISPLACEMENT` → `STAGE3_PENDING`; second reasons at `CONFLICT_DIRECTION` instants unchanged |
| AC-10 | Lifecycles | Every candidate's natural key, seed, transitions (instant, from, to, reason), levels and terminal state equal to the base. `stay` records differ only where the reason is `STAGE3_PENDING` or is the first reason after it |
| AC-11 | Stage 4 guard (PO-4) | The 49 (sr-0.2 base) or 48 (sr-0.4 base) early stage-4 passes are unchanged; no stage-4 condition reports `pending > 0` |
| AC-12 | SETUP parity | The same 45 SETUPs (natural key, instant, entry_ref, stop, targets, entry zone) |
| AC-13 | P6 parity | A new P6 run under the new profile: `sim.jsonl` identical to the base P6 run by natural key (641 records). `metrics.json` identical except `decision_instants_from_p4_summary.first_reason`, which changes by exactly `sr.EMA_AGAINST −246`, `sr.NO_DISPLACEMENT −3`, `sr.STAGE3_PENDING +249`. SIM-OR-1: 0 failures. The authoritative P6 run is untouched. |
| AC-14 | New oracle | 0 DISCREPANCY; candidate-instants: **0 UNEVALUABLE**, with the 265 now PASS under the defined rule; decisions 40,412 PASS; 45 SETUPs, also documents-only |
| AC-15 | Old oracles | The sr-0.2 and sr-0.4 oracles, run against their own runs, still report the 265 UNEVALUABLE (unchanged files) |
| AC-16 | bo under eng-0.3 | bo-0.2 candidates' rank order relative to each other is identical to the base at every instant |
| AC-17 | Unit fixtures | PENDING → MET/UNMET once; never back; precedence §5.2 including PO-1b; hold reason; rank: "1 of 2, 1 pending" > "1 of 2" (failed) and < "2 of 2"; a 2-tuple behaves as pending 0 |
| AC-18 | Viewer / vocabulary | The new code's label and help text pass the viewer label tests and the vocabulary guard; the viewer default run is not changed |
| AC-19 | Protected state | Database, artifact, DDL, snapshots, migration ledger and every historical run unchanged; full Sentinel suite and PHP `SentinelSchemaPlanTest` green |

**Pre-registration procedure.** Write `preregistered.json` with AC-3 … AC-16 as explicit sets and counts, generated
from the base ledger and the probes, **before** the new replay exists. Comparisons never edit it. Any post-run
amendment is recorded separately and needs CTO approval, as for S4-8.

---

## 7 · Decisions requested and trade-offs

| Item | Proposed | Trade-off left open |
|---|---|---|
| PO-1 | Adopted provisionally; code `sr.STAGE3_PENDING`, WAIT kind | Final name and user-facing text |
| **PO-1b** | **P**: pending code in EMA's slot | F reports a definite blocker (the 15M break) earlier, at the cost of a second precedence rule; affects 2 instants of 1 candidate |
| PO-2 | D, eng-0.3 | Needs an engine version; B (module-only) is the fallback, at the cost of "1 of 1" |
| PO-3 | sr-0.5 + eng-0.3 + oracle copy; effective date at approval | Base version waits on S-10 |
| **PO-4** | **No pending state in stage 4**; stated explicitly; guard test | Making it pending would change 49 / 48 lifecycles: a strategy change, not a label change |
| **PO-5** | **Separate decision**, outside this version | Interim: 3 cross-phase instants (2026-05-04 10:06–10:12) under D; 8 already exist today |
| S-10 | open (CTO) | Decides the base for sr-0.5 |

## 8 · Evidence

Folder: `storage/bot-sentinel/research/po_pending_analysis/round2/`, plus round 1 in the parent folder.

| File | sha256 (prefix) | What |
|---|---|---|
| `probe_stage4.py` | `a97d55035456804c` | stage-4 evaluations with the "no window entry closed" flag, from an in-memory oracle simulation |
| `stage4_sr02.json` / `stage4_sr04.json` | `66d1ff1d12c06f38` / `024913f8b4fdb598` | 2,560 / 2,449 stage-4 evaluations; 326 / 324 before the first window entry |
| `analyse2.py` | `d724d5792b27d7b2` | the reconstruction check, the reconciliation, D overtakes, phase-first diagnostic and stage-4 measures. Its in-script `po1b` field is incomplete; use `po1b.py`. |
| `round2_sr02.json` / `round2_sr04.json` | `c762ca8fab30c4f3` / `599a4db84a86cffe` | all §2–§4 figures, the 38 overtakes, and the 16 never-first instants |
| `po1b.py`, `po5.py` | `e17bb525b36deb70`, `b9ab5857feb6d8c0` | the §1 history table; the §3 individual listings and the 8 status-quo cross-phase leads |

**Commands** (repo root, `bots/.venv/Scripts/python.exe`; output to any scratch directory):

    python <dir>/probe_stage4.py oracle_st3 <out>/stage4_sr02.json
    python <dir>/analyse2.py storage/bot-sentinel/research/p4_fbb36b5102a1/ledger.jsonl <round1>/probe_sr02.json \
        <out>/stage4_sr02.json storage/bot-sentinel/research/oracle_st3_bt3/findings.jsonl <out>/round2_sr02.json
    python <dir>/po1b.py storage/bot-sentinel/research/p4_fbb36b5102a1/ledger.jsonl <round1>/probe_sr02.json
    python <dir>/po5.py storage/bot-sentinel/research/p4_fbb36b5102a1/ledger.jsonl <out>/round2_sr02.json

For sr-0.4, use `oracle_st3_sr04`, `p4_960ed0f706a1` and `oracle_st3_bt3_sr04`.
