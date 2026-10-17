# 27 · S-10: which run and specification are authoritative (decision package)

> **Status: RECOMMENDATION FOR CTO DECISION, 2026-10-17. Nothing is changed by this document.**
> - `p4_fbb36b5102a1` (sr-0.2) stays authoritative until the CTO decides.
> - No run, oracle, engine, viewer, database row or frozen artifact is touched.
> - The approved PO-1 … PO-5 decisions and the 19 acceptance criteria of `26_…` §6 are unchanged.
>
> **Origin.** S-10 was raised in `21_…` §7: "whether a verified sr-0.3 run becomes the authoritative run for P6
> acceptance and P7, superseding `p4_fbb36b5102a1` (which stays frozen as history)". sr-0.3's D2 was not adopted
> (`13_…` §19 status note), so the question now concerns sr-0.4 and the coming sr-0.5.

## 1 · Three separate questions

| Question | What it decides | Affected by S-10? |
|---|---|---|
| **Historical reproducibility** | Every recorded run stays frozen and can be re-derived from its own code version. | **No.** It holds whatever S-10 decides (§2). |
| **Future base version** | Which specification sr-0.5 inherits: the rules it starts from, and the run its acceptance criteria compare against. | Yes |
| **Authoritative run** | Which recorded run is *the* reference for P6 acceptance, P7, G-24 baselines, G-25 sensitivity, P5 / SIM-OW-1 review records, and the code defaults (`plan.py` `DEFAULT_PROFILE`, `replay.py` `LATEST`). | Yes |

The two "Yes" rows need not have the same answer at the same time. The recommendation (§5) uses that.

## 2 · Historical reproducibility (holds under every option)

| Run | Version | Reproducible by current code? | Evidence |
|---|---|---|---|
| `p4_7450d0eebdb9` | sr-0.1, eng-0.1 | **No.** It needs eng-0.1. The commit `34c1cc7` (eng-0.2) changed held-stay records. HEAD code and working-tree code agree with each other (`7ba8c857…`). | `22_…` §6.3 |
| `p4_fbb36b5102a1` | sr-0.2, eng-0.2 | **Yes, byte-identical** (`232fc39c…`) | `22_…` §6.3 |
| `p4_e09d8d6df46b` | sr-0.3, eng-0.2 | yes (its own validation) | `sr03_validation/` |
| `p4_960ed0f706a1` | sr-0.4, eng-0.2 | **Yes, byte-identical**, from four independent replays (`8620654f…`), the last on 2026-10-17 | `22_…` §6.4, §6.6 |

**Commitments under any option:**
- All runs, oracle outputs, P5 verdicts (`reviews/candidates/`) and SIM-OW-1 records (`p6-reviews/`) stay as they are.
- eng-0.2 stays frozen and pinned for every existing module set; acceptance criterion AC-2 repeats this.
- A change of authority **never** edits a historical record. It only adds new records that name the new run.

## 3 · What the candidates are

### Evidence for comparison

| | sr-0.2 `p4_fbb36b5102a1` | sr-0.4 `p4_960ed0f706a1` |
|---|---|---|
| Specification status | the specification as frozen, with two known defects: D1 (expiry while held) and D2 (re-rank duplicates) | D1 accepted by the CTO; D2 = option (b), CTO decision 2026-10-17 |
| Independent oracle | **DISCREPANCY: 2 candidates, 109 candidate-instants, 4 refused seeds** (the D1 / D2 findings); 265 UNEVALUABLE; 4 AMBIGUOUS | **0 DISCREPANCY** in every unit; 265 UNEVALUABLE; 4 AMBIGUOUS (the confluence primaries) |
| Decisions | 40,412 instants | **equal class at all 40,412** (S4-6) |
| SETUPs | 45 | **the same 45** (natural key, instant, levels) |
| P6 trades | `p6_682c7a465b785170`: 641 records | `p6_e5e1c392e3445fcb`: **641 / 641 identical** by natural key; SIM-OR-1 0 failures |
| Candidates | includes the 2 D2 duplicates | no duplicates; lifecycles differ only for the D1 set and its C4 partners (S4-5) |
| Committed to git | yes (`2df5804`) | **no**: the code, runs and validation records are in the working tree only |
| Pre-registration | n/a (historical) | passed, except S4-8; that failure was explained and an amendment was approved post-run (`22_…` §6.6) |

### The 45 SETUP candidates (what review records would need)

Measured on 2026-10-17 by natural key, comparing records with sequence number and candidate id set aside.

- **38 bo SETUPs.** Same candidate ids; records identical.
- **7 sr SETUPs.** New candidate ids, because the id includes the module version. Lifecycle and evidence are
  identical.
  - 3 are byte-identical.
  - 4 POI SETUPs differ only by the record-only `sr.reported_poi` evidence item, in 31 records.
- **SIM-OW-1.** The 8 records cover 5 candidates: 3 bo keep their ids; 2 sr (`0231caf3…`, `77b7bf87…`) get new
  ids. They are stored under the P6 run `p6_682c7a465b785170`.

**Precedent (P5 close-out, 2026-10-15).** When the authoritative run moved from eng-0.1 to eng-0.2, verdicts were
**not transferred**. 45 new verdict records were written on the new run, each with its provenance (the earlier
record, unchanged) and a byte-identity revalidation (`reviews/candidates/p4_fbb36b5102a1_*.json`).

### What depends on "authoritative" today
- P6 overall acceptance (pending) and P7 (not authorised).
- G-24 baselines and G-25 sensitivity: both pending, and both "branch from the authoritative run"
  (`22_…` §3, G25-2).
- The P5 verdicts: 45 records on `p4_fbb36b5102a1`.
- The SIM-OW-1 records: 8 records on `p6_682c7a465b785170`.
- `viewer/p6review.py`: `RUN_NAME = "p6_682c7a465b785170"`.
- `plan.py` `DEFAULT_PROFILE = "sr-0.2"` and `replay.py` `LATEST = "0.2"`.
- **The database is not affected.** `sentinel_research_runs`, `sentinel_sim_trades`, `sentinel_reviews` and the
  candidate tables hold 0 rows.

## 4 · Alternatives

| | A · Keep sr-0.2 as base and authority | B · Promote sr-0.4 now | **C · Base = sr-0.4 now; authority moves once, to the sr-0.5 run, on acceptance** | D · sr-0.3 |
|---|---|---|---|---|
| sr-0.5 inherits | sr-0.2 rules, including D1 and D2 | sr-0.4 rules | sr-0.4 rules | — |
| Consistent with CTO decisions (D1 accepted, D2(b)) | **no**: reintroduces both defects | yes | yes | **no**: D2 not adopted, §19.3 not ratified |
| AC-14 (new oracle 0 DISCREPANCY) achievable | **no**: the D1 / D2 findings would recur unless the oracle encoded the rejected behaviour | yes | yes | — |
| Authoritative run in the interim | sr-0.2 (2 / 109 / 4 known discrepancies) | sr-0.4 (0 discrepancies) | sr-0.2, unchanged until sr-0.5 is accepted | — |
| Practical difference in the interim | none | none for decisions, SETUPs or trades: they are identical | none: identical decisions, SETUPs and P6 trades | — |
| Review-record migrations (P5 45, SIM-OW-1 8) | 0 | **2**: to sr-0.4 now, then to sr-0.5 (sr ids change again, because the module version changes) | **1**: to sr-0.5 | — |
| Code-default changes (`DEFAULT_PROFILE`, `LATEST`, `p6review.RUN_NAME`) | 0 | 2 rounds | 1 round | — |
| Prerequisite | none | commit the sr-0.3 / sr-0.4 work; new P5 / SIM-OW-1 records | commit the sr-0.3 / sr-0.4 work (the base must be in git before sr-0.5 builds on it) | — |
| Risk | sr-0.5 validated against a base the CTO has rejected | the reference changes twice in a short period | the interim authority keeps known defects; mitigated because those defects do not reach decisions, SETUPs or trades | — |

## 5 · Recommendation: C, as three decisions

1. **Future base version = sr-0.4.**
   - sr-0.5 is sr-0.4 plus the approved PO-1 / PO-1b / PO-2 / PO-4 decisions.
   - Its 19 acceptance criteria compare against `p4_960ed0f706a1` and `p6_e5e1c392e3445fcb`, using the sr-0.4
     figures where a criterion depends on the base: AC-11 = **48** early stage-4 passes, and AC-2 replays both
     sr-0.2 and sr-0.4.
2. **Authoritative run stays `p4_fbb36b5102a1` (with `p6_682c7a465b785170`) until sr-0.5 has passed all 19
   criteria and the CTO accepts it.** Then the sr-0.5 run becomes authoritative in **one** switch:
   - new P5 and SIM-OW-1 records on the new run, with provenance and byte-identity revalidation, as in the
     2026-10-15 precedent; the old records are unchanged;
   - one round of code-default changes, each separately authorised;
   - `p4_fbb36b5102a1` stays frozen as history.
3. **Fallback.** If sr-0.5 is abandoned or substantially delayed, the CTO may promote sr-0.4 directly (option B).
   Its validation is complete, including the approved S4-8 amendment and a green full suite. The same migration
   steps would then apply once.

**Why not B.** sr-0.4 and sr-0.2 give the same decision at every instant, the same 45 SETUPs and the same 641 P6
trades. Promoting sr-0.4 now therefore changes no number that P6 acceptance, G-24 or G-25 would use. It would cost a
review-record migration that sr-0.5 then repeats, because sr candidate ids change with the module version.

**Why not A.** The CTO has already rejected the behaviour sr-0.2 would hand on (D1, D2). AC-14 could not be met
without encoding that behaviour in the new oracle.

## 6 · Preconditions and open items (not part of this decision)

- **Commit the base before building on it.** The sr-0.3 / sr-0.4 code, runs and validation records, the S4-8
  amendment, and docs 21–27 are uncommitted. They are interleaved with parallel-session work (MTF / regime files). A
  separately authorised, file-by-file commit should come before the sr-0.5 implementation, so that sr-0.5's
  ancestry is in history.
- **Viewer default run (open since 2026-10-16).** The P4 overlay defaults to the **newest** run (now sr-0.3's cached
  run; sr-0.4's after a restart; sr-0.5's later), not the authoritative one. Under C this gap persists until the
  switch. It is a separate decision and is unchanged here.
- **P6 acceptance and P7** remain separate decisions under any option.
- **Effective date for sr-0.5:** set at its implementation approval (PO-3).

## 7 · Evidence and commands

All read-only, from the repo root with `bots/.venv/Scripts/python.exe`:
- **Run and oracle figures:** `oracle_st3_bt3*/report.json` `counts`; `sr04_validation/comparison_*.json`;
  `sr04_validation/p6_comparison_*.json`.
- **SETUP identity:** `compare_runs.Run` / `setups` / `lifecycle` / `evidence` on both ledgers, comparing records
  without `seq` and `candidate`. Results: 38 bo identical; 7 sr with new ids; 3 byte-identical; 4 differing only by
  `sr.reported_poi` (31 records).
- **Review stores:** `storage/bot-sentinel/reviews/candidates/` (45 + 45 records, eng-0.1 and eng-0.2 runs);
  `storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/` (8 records, 5 candidates).
- **Database:** the Gate 7 state script (read-only SELECT / CHECKSUM). The candidate, research-run, sim-trade and
  review tables have 0 rows.
