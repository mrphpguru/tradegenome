# 18 · O-2 pre-P7 scratch measurement

Written 2026-10-15 (home machine) by Claude. **Status: measured; pending owner review.** This is an impact
measurement only: "scratch · impact measurement only · development · not evidence · no rule change".

- The approved O-2 rule (a) is unchanged, and so are `sr-0.2`, `bo-0.2`, `eng-0.2` and every frozen artefact.
- Nothing here authorises an alternative rule or starts P7.

**Requirement:** arch `12_…` §18 "P5 close-out", Decision 2. Before P7 reports any opportunity or performance
metric, a separate scratch analysis measures how many of the 20 absorptions into an already-ended survivor would have
reached SETUP under a candidate alternative rule.

## Result

**None of the 20 affected absorptions reaches SETUP under either alternative rule. No SETUP is added or lost anywhere
in the run.** The 45 SETUPs of `p4_fbb36b5102a1` (sr 7, bo 38) are unchanged, so P6's trade set would be unchanged.

| | `open_at_step` | `open_at_instant_start` |
|---|---|---|
| Affected absorptions | 20 (15 earlier instant + 5 same instant) | 20 |
| No longer absorbed (now independent) | **19** (14 + 5) | **14** (14 + 0) |
| Still absorbed, re-linked to a different survivor that is open | 1 (`3db8d982`) | 1 (`3db8d982`) |
| Still absorbed into the same survivor | 0 | 5 (the same-instant cases, by definition) |
| **Reached SETUP** | **0** | **0** |
| Furthest phase reached | `htf_confirmed` (9); `context_confirmed` (10) | `htf_confirmed` (6); `context_confirmed` (8) |
| How the independent ones ended | `SETUP_EXPIRED` 9, `CONFIRMATION_EXPIRED` 7, `CONTEXT_INVALIDATED` 3 | `SETUP_EXPIRED` 6, `CONFIRMATION_EXPIRED` 6, `CONTEXT_INVALIDATED` 2 |
| Undetermined | **0**: every case reached a terminal state inside the development period | **0** |
| Second-order changes | 2 candidates, 0 SETUPs (below) | the same 2 |
| Assessments | 7 WATCH became WAIT; SETUP 833 unchanged | the same |

No affected candidate reached `ltf_break`. The nine `htf_confirmed` cases passed stage 3 and then found no 5M break
with displacement within the window (`SETUP_EXPIRED`).

**Second-order effects.** These are the same under both rules, and both involve C4 holds:
- `1e04da5c` (long) is held by the now-independent `4e2915cf` (short): 30 held assessments on 2026-04-23.
- `d5751a82` (short) is first held by `3db8d982` (long) while it stays open from 01:33 to 01:45 (4 held assessments).
  Because of that hold it does not advance before `6cf81cd1` (long) reaches the conflict phase, and `6cf81cd1` then
  holds it (31 held assessments). In the frozen run the held assessments were 5 with `b0a49b36` and 4 with
  `6cf81cd1`, after which it advanced.
- In the frozen run both reached `zone_set` and ended `TRIGGER_EXPIRED` without a SETUP. Under the alternative they
  end earlier (`CONFIRMATION_EXPIRED` and `CONTEXT_EXPIRED`), still without a SETUP.
- One `sr.CONTEXT_USED` refusal record (anchor `b579e73c`) is no longer written. No other candidate changes; none is
  new or missing.

## The 20 cases

These are identified from the frozen ledger. The survivor is the sr candidate whose anchor the absorption's
`sr.absorbed_into` link names; there is exactly one per link. The class comes from when the survivor's terminal
record falls relative to the absorption record (by time, then ledger `seq`).

| Absorbed at (UTC) | Absorbed | Path | Survivor, its end | Class | `open_at_step` | `open_at_instant_start` |
|---|---|---|---|---|---|---|
| 2026-02-20 15:15 | `f47bae6b` | sweep long | `05969951` CONTEXT_INVALIDATED 15:15 | same instant | htf_confirmed → SETUP_EXPIRED | absorbed |
| 2026-03-03 11:45 | `1db08625` | sweep long | `a31ad66d` CONTEXT_INVALIDATED 11:30 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-03-03 12:00 | `e1ca02a9` | sweep long | `a31ad66d` CONTEXT_INVALIDATED 11:30 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-03-26 05:57 | `8c29dedc` | POI long | `75105b13` CONTEXT_INVALIDATED 05:45 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-04-02 01:33 | `3db8d982` | POI long | `b0a49b36` CONTEXT_INVALIDATED 01:30 | earlier | absorbed at 01:45 into open `6cf81cd1` | same |
| 2026-04-06 09:45 | `174b3515` | POI short | `9c559104` CONTEXT_INVALIDATED 09:15 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-04-23 00:45 | `4e2915cf` | sweep short | `a5a25971` CONTEXT_INVALIDATED 00:30 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-04-23 18:00 | `1a4170bb` | sweep long | `ff909a69` CONTEXT_INVALIDATED 17:45 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-04-23 18:00 | `91611a45` | sweep long | `ff909a69` CONTEXT_INVALIDATED 17:45 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-05-04 10:30 | `b41db9bb` | sweep long | `95d05db0` CONTEXT_INVALIDATED 10:15 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-05-05 14:27 | `7f538879` | POI short | `77b7bf87` ZONE_INVALIDATED 14:27 | same instant | htf_confirmed → SETUP_EXPIRED | absorbed |
| 2026-05-11 13:30 | `1e81cc01` | sweep short | `0aa4c40e` CONTEXT_INVALIDATED 13:21 | earlier | context_confirmed → CONTEXT_INVALIDATED | same |
| 2026-05-15 05:21 | `eb866bf7` | POI long | `27d9ea30` CONTEXT_INVALIDATED 05:15 | earlier | context_confirmed → CONTEXT_INVALIDATED | same |
| 2026-05-18 12:48 | `4d5758cc` | POI short | `e46aab1c` CONTEXT_INVALIDATED 12:45 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-05-21 17:30 | `2761cf99` | sweep short | `e46f8d37` CONTEXT_INVALIDATED 17:30 | same instant | context_confirmed → CONTEXT_INVALIDATED | absorbed |
| 2026-05-29 15:15 | `48a19097` | sweep short | `d53c6f76` CONFLUENCE_ABSORBED 14:54 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-05-29 15:30 | `8ffb845d` | sweep short | `d53c6f76` CONFLUENCE_ABSORBED 14:54 | earlier | htf_confirmed → SETUP_EXPIRED | same |
| 2026-06-04 15:00 | `69aa2f4f` | sweep long | `e5a03349` CONTEXT_INVALIDATED 15:00 | same instant | context_confirmed → CONFIRMATION_EXPIRED | absorbed |
| 2026-06-08 01:45 | `d9802315` | sweep long | `2e06433c` CONTEXT_INVALIDATED 01:15 | earlier | context_confirmed → CONFIRMATION_EXPIRED | same |
| 2026-06-22 01:15 | `a37e8448` | sweep short | `8aae3a2e` CONTEXT_INVALIDATED 01:15 | same instant | htf_confirmed → SETUP_EXPIRED | absorbed |

Totals reproduce §18: 46 absorptions, of which 26 went into an open survivor and 20 into an ended one. The 20 split
as follows:
- 15 at an earlier instant: 13 `CONTEXT_INVALIDATED` and 2 `CONFLUENCE_ABSORBED` survivors;
- 5 earlier in the same instant: 4 `CONTEXT_INVALIDATED` and 1 `ZONE_INVALIDATED` (`77b7bf87`).
- By path: 14 sweep and 6 POI.

## Method

1. **One decision swapped, everything else replayed.**
   - `research/o2_scratch.py` wraps `SweepReclaim02` and overrides only the absorption decision in `_context`.
   - It keeps the sr-0.2 manifest, so candidate ids equal the frozen run's.
   - It replays the whole development period (2026-02-19 → 2026-06-24 IST; 40,412 instants) through the unchanged
     `eng-0.2`, `bo-0.2`, lq-0.5 snapshot and gated 1M cache, exactly as `research/replay.py` does.
   - Because every downstream effect is replayed rather than estimated, second-order effects such as C4 holds and
     `CONTEXT_USED` refusals are measured, not assumed.
2. **The control.** Rule `approved` (the wrapper with no change) reproduces the frozen ledger byte for byte:
   `232fc39c…7f4345`. The harness therefore adds nothing of its own.
3. **The alternative rules.** Both read only engine state at the decision instant, never a future record.
   - **`open_at_step`:** absorb only if the survivor candidate is not terminal in the engine when the absorbed
     candidate is stepped. Within an instant the engine steps candidates in `(detected_at, id)` order, so a survivor
     that ended earlier in the same instant counts as ended.
   - **`open_at_instant_start`:** a survivor that ended at this same instant still counts as open. This is the
     stricter reading, under which only the 15 earlier-instant cases can change.
4. **What an un-absorbed candidate does.**
   - It is its own context. An ended earlier partner contributes nothing: no earlier start and no later confirmation.
   - Later-seeded partners are absorbed into it as rule (a) says.
   - If another earlier partner is still open, it is absorbed into that one; this is the `3db8d982` case.
5. **Comparison.** `report()` compares the frozen ledger with each alternative ledger: per case, the phases reached,
   any ACTIONABLE transition (= SETUP) and the terminal reason; across the run, the candidate set, the outcomes, the
   SETUP set, held records, seed refusals and assessment decisions.

## Limitations

- **This is one candidate rule family, "absorb only into an open survivor".**
  - The other alternative named in §18, "absorb only when the survivor's context was not already invalidated", is
    not defined precisely enough to measure. A survivor's end is not always a context invalidation: two ended
    `CONFLUENCE_ABSORBED` and one ended `ZONE_INVALIDATED`. It needs an owner definition first.
  - On the 17 cases whose survivor ended `CONTEXT_INVALIDATED`, the two rules coincide.
- **Ended partners are dropped, not merged.** The un-absorbed context does not inherit the ended survivor's earlier
  start. That is a design choice of this measurement.
  - A variant that kept the merged start would have a shorter lifetime, and so no more time to reach SETUP.
  - It was not run, so this statement is a property of the lifetime rule, not a measurement.
- **The alternative needs engine-visible state.** The wrapper reads the engine's candidate table, which a stateless
  approved module cannot see (arch §17). Adopting either rule would need a new `sr` version and an engine-visible
  link, with an owner decision. Nothing here is a design for that.
- **Only lifecycles are measured.** No P6 simulation was run on the alternative ledgers. None is needed for this
  question: the SETUP set is identical, so the P6 trade set would be identical.
- **Development period only.** No validation or holdout data was read. Twenty cases in four months is a small sample;
  the result describes this period, not the rule in general.

## Files and reproduction

| File | Content |
|---|---|
| `bots/tradegenome_sentinel/research/o2_scratch.py` | The wrapper, the write-once runner, read-only ledger readers, `classify`, `diff`, `report` |
| `bots/tradegenome_sentinel/tests/test_sentinel_o2_scratch.py` | 5 tests: wrapper identity and rule semantics; the 26 / 15 / 5 classification against the frozen ledger; `report.json` against its ledgers (it rebuilds the report and compares; skipped without the ledgers) |
| `storage/bot-sentinel/research/o2_scratch/<rule>/summary.json` | Each run's replay summary, plus `o2_scratch.rule` and the status |
| `storage/bot-sentinel/research/o2_scratch/<rule>/ledger.jsonl` | Each run's ledger (gitignored like every research ledger; rebuild with the commands below) |
| `storage/bot-sentinel/research/o2_scratch/report.json` | The comparison: every case, every second-order difference, all hashes |

| Ledger | sha256 |
|---|---|
| frozen `p4_fbb36b5102a1` | `232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345` |
| `approved` (control) | `232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345` (identical) |
| `open_at_step` | `b8ce78b7ac3070fda1febce0ed4fc7e816338b1d3b7b1ad7f9543e66bdab5bb5` |
| `open_at_instant_start` | `1eb1ffdcdfcd98a0912baaafdb5a55768f9a806ce63782bd78f111ccd0627b83` |

Each run takes about 18 minutes; the three can run in parallel. A run directory is write-once.

```
bots\.venv\Scripts\python.exe -I -u -c "import sys, runpy; sys.path.insert(0, r'<repo>'); sys.argv=['o2','run','<rule>']; runpy.run_module('bots.tradegenome_sentinel.research.o2_scratch', run_name='__main__')"
bots\.venv\Scripts\python.exe -I -u -c "import sys, runpy; sys.path.insert(0, r'<repo>'); sys.argv=['o2','report']; runpy.run_module('bots.tradegenome_sentinel.research.o2_scratch', run_name='__main__')"
```

**Integrity.** These were byte-identical before and after the runs:
- the 129 frozen P4/P5 files (`research/p6.py` `frozen_files()`: the three P4 ledgers and summaries, the lq-0.5
  snapshot and every review and verdict file);
- the 5 P6 run files, matching their manifest;
- the 8 SIM-OW-1 review records.

## What remains

- **Owner review** of this measurement and its limitations, and, if wanted, a precise definition of the second
  alternative rule. Recording the gate as met is the owner's decision.
- **Still mandatory before P7:** the full ST-3 / BT-3 independent module oracle, and P6's overall acceptance (pending).
- O-2 itself stays as approved: Option A, a documented known limitation.
