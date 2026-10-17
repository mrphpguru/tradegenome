# 19 · ST-3 / BT-3 independent module oracle

Written 2026-10-16. Status: **run complete, pending owner review · development period only · no rule change.** Owner
authorisation 2026-10-16, with the seven resolutions below. Nothing here changes `eng-0.2`, `sr-0.2`, `bo-0.2`, a
frozen ledger, a review record or a P6 artefact. O-2 stays pending owner review; P6 acceptance and P7 are not decided
here.

## 1 · Contract (as resolved by the owner, 2026-10-16)

| # | Resolution |
|---|---|
| 1 | Target the authoritative run `p4_fbb36b5102a1` (`eng-0.2`, `sr-0.2`, `bo-0.2`), including the `eng-0.2` C4 stay rule. ST-3 / BT-3's "sr-0.1 / bo-0.1" is read as these versions (`13_…` §18, `14_…` §18: rules unchanged). |
| 2 | Sources: `01_DEFINITIONS*` (lq-0.1 … lq-0.5), `13_…` and `14_…` (rules and owner decisions), `12_…` §4–5, §14, §17, §19, §20, and `00_STAGE0_ARCHITECTURE_AUDIT.md` for the coach EMA definition that lq-0.1 §2.4 points to. **No production code is imported or read as a rule source.** |
| 3 | Verdicts per candidate-instant (state, phase, reason) and per instant (decision class). An exact rank tie → `AMBIGUOUS`, never PASS or DISCREPANCY. |
| 4 | Entry, stop, target and invalidation compared strictly. `expires_at` compared only under `12_…` §17 item 5 (window end = last entry close + 1 minute; future bounds projected with no closure) and reported as a convention-specific comparison. |
| 5 | The session series is re-derived from the gated 1M cache under lq-0.2 §0.2–0.4 (and the lq-0.3 closed day). |
| 6 | Where ordering is implementation-defined (same-instant C4 order by candidate id; O-2 "seeded first"), the oracle evaluates every admissible order; if they disagree → `AMBIGUOUS`. O-2(a) is kept as approved. |
| 7 | Module-level evaluability is recomputed (`13_…` §3.4, `14_…` §3.3). An oracle-U instant that the ledger records as `WAIT NO_CANDIDATE` is reported in its own class. |

**Verdict classes.** `PASS` (oracle and ledger agree on a field the sources determine) · `DISCREPANCY` (they differ
on such a field) · `AMBIGUOUS` (the sources admit more than one value and the ledger holds one of them; the
admissible set is recorded) · `UNEVALUABLE` (the oracle cannot determine the expected value: missing evidence, or a
field the sources leave undetermined; the reason is recorded). Nothing unknown is counted as PASS.

## 2 · Rule-to-source matrix

Every rule the oracle implements, with the only text it was written from.

| Area | Rule implemented | Source |
|---|---|---|
| Input: 1M | Rows parsed exactly (decimal text); aligned whole-minute times; closed by `downloaded_at`; OHLC consistent; identical duplicates kept once; conflicting duplicates excluded; rows at or after the development end dropped before any use | lq-0.1 §7 DQ-2, §9; lq-0.2 §5 |
| Input: facts | lq-0.5 snapshot facts and events, read as JSON; events after the development end dropped; file identity checked against the run's recorded `facts_sha256` and the cache hash in the snapshot identity | lq-0.5 §2; `13_…` §3.1; `14_…` §3.1 |
| Calendar | NY closures Fri 17:00 → Sun 18:00 and Mon–Thu 17:00 → 18:00, half-open, by a minute's open time; trading day 18:00 → 17:00; 2026-04-03 closed whole (Thu 18:00 → Fri 17:00) | lq-0.2 §0.2; lq-0.3 §1 |
| Series | UTC-epoch buckets from `HISTORY_START`; wholly closed buckets omitted; others are entries, valid iff every minute present (closed minutes included for mixed buckets); 1M series = open-market minutes | lq-0.1 §0, §9; lq-0.2 §0.1, §0.3, §0.4 |
| Runs and resets | An invalid entry restarts every series rule on its tf; an invalid open-market 1M entry is a reset `R` | lq-0.2 §0.4, §3.2 |
| ATR | Wilder 14 on true range within one contiguous valid run; first value at the 15th entry (mean of 14 TRs), then `(13·prev + TR)/14`; exact rationals | lq-0.1 §0, A1; lq-0.2 §0.4 |
| EMA5 | Standard EMA(5), α = 2/6, seeded with the SMA of the first 5 closes of the run; usable from the 50th entry of the run | lq-0.1 §2.4 ("the coach's EMA"); `00_STAGE0_…` (EMA: "Standard EMA(5), SMA-seeded"); lq-0.2 §0.4 |
| Swings | k = 2; `high[i] ≥` the 2 entries before and `>` the 2 after (mirror for lows); 5 consecutive valid entries of one run; confirmed at the close of `i + 2` | lq-0.1 §1.1; lq-0.2 §1.1 |
| Structure | State set over the five states; table of lq-0.1 §1.3; references = latest swing confirmed in the run before the bar's close and after the side's last consumption; break = close strictly beyond; beyond both = `ambiguous` (set reset, both consumed); invalid entry resets set and references; swings confirmed at a breaking close apply after the break | lq-0.1 §1.3; lq-0.2 §1.3; `12_…` §19 |
| FVG (3M/5M) | Three consecutive valid entries of one run; size ≥ 0.15·ATR, middle range ≥ 1.0·ATR, body ≥ 0.5·range, body in gap direction; ATR known when `i−1` opens; confirmed at close of `i+1` | lq-0.1 §1.6; lq-0.5 §1 |
| OB (3M) | On every 3M break: leg from the broken reference's pivot to `b`; `O` = lowest low (bull) rightmost on ties; last opposite candle in `[O−3, O]` of the run, no doji; leg contains a qualified same-direction FVG (three bars inside); full range; confirmed at close of `b`; one OB per candle and side | lq-0.1 §1.7; lq-0.5 §1; `13_…` O-9 |
| Fact state | Visible iff `confirmed_at ≤ t`; events visible iff `at ≤ t`; liquidity active = visible, not taken / expired / pooled / gap; zones by lq-0.5 states | lq-0.1 §0.1, §1.4, §3; lq-0.5 §1 |
| Take group | Same side, same take minute; primary: pool > level > PDH/PDL, then 4H > 1H, then lowest id | `13_…` §11 O-2b; `14_…` §11 |
| sr seeds | S1 (sweep path) and S2 (POI path) conditions 1–5 / 1–4; POI group = same-direction POIs first visible at one instant, primary by the lq-0.1 §1.8 rank | `13_…` §5.1, §17.3 |
| O-2 confluence | Sweep and same-direction POI touch within 60 min (between `sweep.at` and `touch.at`); the earlier first-evaluation instant survives (tie: sweep path); absorbed ends `sr.CONFLUENCE_ABSORBED`; survivor start = earliest, confirmation = latest; partners are seedable primaries; a confluence keeps its own path's terminal rules | `13_…` §5.1, O-2; `12_…` §17 item 6 |
| sr transitions | `13_…` §5.2 table, order O-13, stage conditions §5.3, class §5.4, levels §6, O-3 … O-19 | `13_…` §5–§6, §17 |
| bo seeds and transitions | `14_…` §5.1, §5.2 (order), §6, O-B1 … O-B15 | `14_…` §5–§6, §17 |
| Targets | Active trade-side 1H/4H levels and pools plus PDH (long) / PDL (short), strictly beyond the reference; nearest | lq-0.1 §1.10; `13_…` §6.3; `14_…` §6.3 |
| Risk policy | room ≥ 10.00; room ≥ 1.5 × stop distance; stop distance ≥ 0.25 × ATR(15M) known at `C`; exact | lq-0.1 §1.10, P25, A4; `13_…` §6.4; `12_…` §5.2 |
| Pre-trigger levels | entry reference at `zone_set` = zone near edge, at bo `retest` = latest 3M close; `expires_at` convention; ACTIONABLE stays `*.ENTRY_PENDING` with pre-entry invalidations and lifetime applying | `12_…` §17 items 4, 5 |
| Engine | phase → state maps; seeds before steps; re-step within an instant (C3); one attempt per anchor set (rule 5, refusal logged once); C4 hold for same-module opposite directions from `context_confirmed` (stay → `sr.CONFLICT_CONTEXT`, advance → `held`, end passes, U outranks); risk gate before ACTIONABLE | `12_…` §4.1, §14 C3/C4, §16, §20 |
| Decision class | UNEVALUABLE when every module fails evaluability; else SETUP / WATCH from the best stage with no blocking conflict; conflict = opposite directions both AWAITING or later | `12_…` §5.3, §5.4, §5.5, §16 |
| Evaluability | `13_…` §3.4 and `14_…` §3.3 requirements with `L = max(t − 4 h, session start, R)` | lq-0.2 §3.3; `13_…` §3.4; `14_…` §3.3 |

## 3 · Staged plan

1. **Inputs, calendar, series** (`inputs.py`, `calendar.py`, `series.py`), cross-checked against the gate's own counts
   (no invalid entry in any timeframe; 40,412 development instants).
2. **Derived context** (`derived.py`): ATR, EMA5, swings, structure walk, FVG, OB; unit-tested on hand-built bars.
3. **Facts and modules** (`facts.py`, `sr.py`, `bo.py`): straight-line step functions per candidate.
4. **Engine** (`engine.py`): instants, seeds, refusals, C3, C4, absorption, decisions; admissible-order evaluation.
5. **Comparison** (`compare.py`): ledger reconstruction by natural key and verdicts per unit.
6. **Run, sensitivity, determinism, integrity**; this document completed with the results.

Independence is enforced by test: the oracle package imports only the standard library (an AST scan).

## 4 · How the oracle works and why it is independent

- **Own inputs, own derivations.** It reads the gated 1M cache (`storage/bot-backtest/xau_usdt_1m.json`) and the
  lq-0.5 snapshot as files, re-derives the session series, ATR, EMA5, swings, structure, 3M/5M FVGs and 3M OBs from
  the §2 rules, and imports nothing from the Sentinel package outside `research/oracle_st3/` (AST test). Rows at or
  after the development end are dropped on load; no validation or holdout bar is used.
- **A check it did not write.** Its 1H/4H swings, FVGs and OBs reproduce every lq-0.5 snapshot fact exactly
  (677 + 181 levels, 210 + 76 FVGs, 24 + 13 OBs). So its ATR, swing, structure and zone code agrees with the fact
  layer, which was itself independently re-derived in `09_…` / `10_…`.
- **Readings, not guesses.**
  - Where the documents admit more than one behaviour, the oracle names a *reading* (§5.2).
  - It evaluates every candidate-instant under the primary readings, then again under each reading that would change
    something there.
  - It accepts the ledger's outcome only if it lies in that admissible set, and the verdict is `AMBIGUOUS` when the
    set has more than one member. Outside the set the verdict is `DISCREPANCY`.
- **Deviations.**
  - When no admissible outcome matches, the oracle tries named behaviours the documents do *not* admit, only to name
    the cause.
  - A match keeps the verdict `DISCREPANCY` and records the cause.
  - The oracle then continues from that state, so later instants are still checked. Otherwise every partner of a
    deviating candidate would be counted again.
- **Matching** is by natural key (module, direction, primary anchor), never by the ledger's hashed id. Per-instant
  ledger state is reconstructed from its records (a stay is recorded only when its reason or levels change).
- **Look-ahead.** Prices, facts and events are read only when closed or confirmed by `t`. Beyond `t` the oracle reads
  only calendar-determined bucket times (window ends), never prices. Truncation invariance of the derived context is
  tested.
- **Documents-only run.** The same simulation with no ledger choice anywhere (primary readings only) measures what
  the documents alone produce, for the impact statements in §6.

## 5 · Result (development period, 40,412 instants, run `p4_fbb36b5102a1`)

| Unit | PASS | DISCREPANCY | AMBIGUOUS | UNEVALUABLE |
|---|---|---|---|---|
| Candidates (existence, detection instant, seed phase and reason, secondary anchors) | 1,091 | 2 (D2) | 4 | 0 |
| Candidate-instants (transitions, state, phase, reason, C4 `held`) | 25,164 | 109 (D1) | 40 | 265 |
| Decision class per instant | 40,412 | 0 | 0 | 0 |
| Levels: entry reference, stop, target, invalidation, entry zone (each) | 1,492 | 0 | 0 | 0 |
| Levels: `expires_at` (**convention-specific**: `12_…` §17 item 5) | 1,492 | 0 | 0 | 0 |
| Levels: target basis fact | 943 | 0 | 549 (equal-price targets) | 0 |
| Seed refusals (rule 5, logged once) | 1,027 | 4 (consequence of D2) | 0 | 0 |

**SETUP transitions: all 45 identical** (bo 38, sr 7): the same candidates at the same instants, in both the compared
run and the documents-only run.

Module-level evaluability (`13_…` §3.4, `14_…` §3.3) was recomputed at every instant. Neither module has an
unevaluable instant, matching the run's `module_unevaluable_instants = 0`. The re-derived series has no invalid
entry on any timeframe, as the lq-0.5 gate reports.

### 5.1 Discrepancies (two root causes; neither changes a SETUP)

**D1: a window's pass test is applied after the window's last entry (109 candidate-instants, 10 sr candidates).**
- **What the ledger does.** When a C4 hold spans the end of a stage-3 or stage-4 window, the ledger keeps the
  window's own pass test alive after its last entry, on evidence inside the window. The candidate stays held
  (`held` records continue) and advances once the conflict clears.
- **What the documents say.**
  - Windows keep running while a candidate is held (`13_…` §13 E8: "no stage is evaluated for either; their windows
    and lifetimes keep running").
  - Pass-before-expiry is allowed only *at* the last entry (O-13).
  - So the oracle expires the candidate at the first instant after the last entry.
- All ten later end without a SETUP in the ledger:

| Candidate | D1 instants (UTC) | n | Ledger end |
|---|---|---|---|
| sr long 237ad7623f12e98c | 2026-03-09 02:18 – 03:18 | 21 | `ltf_break` `TRIGGER_EXPIRED` |
| sr long f5e3d784ecf2d1af | 2026-03-09 02:18 – 03:18 | 21 | `ltf_break` `TRIGGER_EXPIRED` |
| sr long 2cfeef160424a81a | 2026-05-01 10:48 – 12:03 | 26 | `ltf_break` `TRIGGER_EXPIRED` |
| sr short 41e425a9080409ae | 2026-04-20 03:48 – 05:03 | 26 | `ltf_break` `TRIGGER_EXPIRED` |
| sr long 36c0d19e727a7eff | 2026-05-27 08:33 – 08:42 | 4 | `context_confirmed` `CONFIRMATION_EXPIRED` |
| sr long 63cb25f3133a9c23 | 2026-03-12 01:03 – 01:12 | 4 | `context_confirmed` `CONFIRMATION_EXPIRED` |
| sr short 36bbefc7069cd771 | 2026-04-16 02:33 – 02:42 | 4 | `context_confirmed` `CONFIRMATION_EXPIRED` |
| sr long 4793fa300c68c559 | 2026-03-26 23:03 | 1 | `ltf_break` `TRIGGER_EXPIRED` |
| sr long ad4534435c4a086d | 2026-02-24 15:48 | 1 | `ltf_break` `TRIGGER_EXPIRED` |
| sr long cd3ba6b2f5a65462 | 2026-05-06 14:03 | 1 | `htf_confirmed` `SETUP_EXPIRED` |

- **Impact: lifecycles and reason codes only.**
  - While a D1 candidate stays open, its opposite-direction partner stays held (`sr.CONFLICT_CONTEXT`) longer than
    the documents allow. Those partner instants agree with the ledger once the oracle follows D1.
  - The documents-only run (no D1) gives the same 45 SETUPs, and the same decision class at every instant except
    the 24 explained in §6.
- It is an `eng-0.2` / sr-0.2 behaviour in an area the documents settle (E8, O-13). Whether the documents or the
  implementation should change is an owner decision.

**D2: a POI group is re-ranked after seeding (2 extra candidates; 4 refusal records follow from it).**
- **The two groups:**
  - 2026-05-04: 1H FVG `2ce9d259cf03b929` and 1H OB `6de565adeee06b61`, touched together.
  - 2026-05-11: 4H FVG `ae0fb2a2d0183d7b` and 4H OB `eff2baaa1bf5abc7`.
- **What the ledger does.** It seeds each group under one primary. 9 and 18 minutes later it seeds a second
  candidate with the other member as primary, which is invalidated at once.
- **What the documents say.** `13_…` §5.1: the group forms **one** candidate.
- **Impact.** Two short-lived extra candidates, no SETUP and no decision change. The refusal records then sit under
  the other key (2 ledger-only, 2 oracle-only).

### 5.2 Ambiguous outcomes (the documents admit more than one; the ledger's is one of them)

| Reading (alternative in brackets) | Candidate-instants |
|---|---|
| O-2 absorption before (after) phase progress, for a sweep candidate absorbed at its sweep | 15 |
| `zone_set` with no target reports `sr.NO_TARGET` and keeps its levels (or the retest / candle code) | 10 |
| More than one failing risk check: `12_…` §5.2 and `13_…` §6.4 list them in different orders | 4 |
| bo `retest` with no target reports `bo.NO_TARGET` (or `bo.NO_HOLD_CANDLE`) | 4 |
| Zone far side counted from the zone's confirmation (or from the `zone_set` instant) | 3 |
| Stage-4 window counted from the passing 15M bar (or the stage-3 transition instant) | 2 |
| At the trigger timeout's last entry, `ltf_break` expires (or may still chain through `zone_set` to a SETUP) | 2 |
| **Candidates:** POI group primary where the lq-0.1 §1.8 confluence key decides and is underdetermined (`12_…` §17 item 7) | 4 |
| **Target basis:** equal-price targets (the price is compared and agrees; the fact chosen is a tie) | 549 |

No same-instant C4 ordering ambiguity and no decision-class ambiguity (conflict scope) arose in development.

### 5.3 Unevaluable outcomes

- **265 candidate-instants:** a POI-context sr candidate at `context_confirmed` before the first 15M bar of its
  stage-3 window has closed.
- **Why it is unevaluable:** state and phase agree, but the reason is not determined by the documents. `13_…` §5.2
  defines `EMA_AGAINST` on "the latest completed 15M close **in the window**", and there is none yet.
- **What the ledger reports:** `sr.EMA_AGAINST` at all 265. These are counted as UNEVALUABLE, not PASS.

## 6 · Documents-only impact

With no ledger choice (primary readings only):
- **SETUPs:** the same 45.
- **Decision class:** equal at 40,388 of 40,412 instants.
- **The 24 others:** WATCH (oracle) against WAIT (ledger) on 2026-03-17 05:45–06:12, 2026-04-15 01:12–01:39 and
  2026-06-17 03:00–03:09.
  - These are three sr candidates whose zone was already closed beyond before `zone_set`.
  - Under the primary reading (far side counted from `zone_set`) they wait at `zone_set`.
  - The ledger ends them `ZONE_INVALIDATED` at `zone_set`, which the alternative reading admits (§5.2).
  - No SETUP is involved.

## 7 · Coverage

Reached and agreed in development (counts in `report.json` → `coverage`):
- **sr:** every transition of the phase graph (`take` → … → `zone_retest`). Reasons:
  - `TAKE_UNDECIDED`, `LIQUIDITY_RUN`, `CONTEXT_INVALIDATED`;
  - `CONFLUENCE_ABSORBED` (from `take` and from `context_confirmed`);
  - `COUNTERTREND_NEEDS_SWEEP`, `NO_TARGET`;
  - `CONFLICT_CONTEXT` (stays, and 279 `held` advances);
  - `EMA_AGAINST`, `COUNTERTREND_NEEDS_15M_BREAK`, `CONFIRMATION_EXPIRED`;
  - `NO_5M_BREAK`, `NO_DISPLACEMENT`, `SETUP_EXPIRED`;
  - `NO_3M_ZONE`, `NO_RETEST`, `NO_CONFIRMING_CANDLE`;
  - `ZONE_INVALIDATED` (from `zone_set` and from `zone_retest`);
  - `TRIGGER_EXPIRED`, `CONTEXT_EXPIRED`, `ENTRY_PENDING`;
  - `RISK.RR_TOO_LOW`, `RISK.TARGET_TOO_CLOSE`;
  - `sr.CONTEXT_USED` refusals.
- **bo:** every transition (`break` → `run_confirmed` → `retest` → `hold`). Reasons:
  - `RUN_UNDECIDED`, `SWEPT_NOT_RUN`, `NO_RETEST`, `NO_TARGET`, `NO_HOLD_CANDLE`;
  - `CLOSE_BACK_INSIDE` and `LIFETIME_EXPIRED`, each from all three later phases;
  - `HOLD_EXPIRED`, `ENTRY_PENDING`, all three `RISK.*`;
  - `bo.ANCHOR_USED` refusals.
- **Engine:** seeds before steps, refusals logged once, C3 multi-phase instants, C4 holds, the risk gate, and the
  SETUP / WATCH / WAIT decision classes, including `CONFLICT_DIRECTION` instants.

**Not reached in development, so not verified on real data:**
- `sr.POI_INVALIDATED` can never be reached under O-13. The POI's own-timeframe close beyond its far side is also a
  15M close beyond it, and `CONTEXT_INVALIDATED` is reported first. Observation only.
- `sr.POI_EXPIRED` is unreachable while SR-4 < P21, as `13_…` §14 ST-2 records.
- `sr.RISK.STOP_TOO_TIGHT` occurs for bo only.
- Every UNEVALUABLE code and `DATA_GAP`: development has no invalid entry and no unevaluable instant. The oracle
  computes the requirements but does **not** model resets; it refuses to run if the series has an invalid entry.
- The `UNEVALUABLE` decision class.
- TRIGGERED / CANCELLED / CLOSED belong to P6 (SIM-OR-1), not to this oracle.

**Not compared, by the contract (§1):**
- the leading candidate and leading reason of each assessment (rank keys, exact ties);
- evidence and counter-evidence items (record-only);
- `rr_net` and the cost columns.

## 8 · Limitations

- **Shared inputs.** The oracle consumes the snapshot's facts and events rather than re-deriving them; the fact
  layer's own re-derivations are `09_…` and `10_…`. The 1H/4H fact reproduction checks the oracle's code, not the
  snapshot's lifecycle events.
- **Readings and deviations are an enumeration.** A choice the documents leave open that is not listed would show up
  as a DISCREPANCY, never as a silent PASS. The deviations explain discrepancies; they are not accepted behaviour.
- **Following a deviation.** When a named deviation explains a discrepancy, the oracle continues from the ledger's
  state, so a wrong diagnosis would hide follow-on differences for that candidate. The documents-only run is the
  check on that: the same SETUPs, and 24 explained decision differences.
- **Period.** Development only. It has no data gaps, so reset behaviour is untested.
- **Precision.** Numbers are exact decimals at 60 digits, compared with a 1e-20 tolerance. The ledger stores 28
  significant digits, and stops agree to that precision.

## 9 · Files, hashes and commands

**New and uncommitted:**
- `bots/tradegenome_sentinel/research/oracle_st3/`: 9 files, whose sha256 are in `report.json` → `code_sha256`.
- `bots/tradegenome_sentinel/tests/test_sentinel_oracle_st3.py`: 29 tests.
- This document.
- `storage/bot-sentinel/research/oracle_st3_bt3/` (not gitignored):
  - `report.json`, sha256 `2d3754c68b1ddd78743192d0e3587d4d66aac9b9e63d810386ad00fdc2998075`;
  - `findings.jsonl`, sha256 `1045b48e6c7abd900ee073b4807f980b05de46601fc674093f371d58962a0829`, byte-identical
    across two full runs.

**Inputs:**
- Ledger: `232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345`.
- 1M cache: `58fa3a120a90eb09876dad650e83352fad5292c40372b86e55e39547dad59670`, equal to the snapshot's recorded
  source file.
- Snapshot file: `b12fe1357a8111c0c9aafa824077e5b52acb92f2a80d21b7026283901bff2537`. Its facts hash
  `dcd2bbfc5e78e8bf7eacbb9d4dcf0f1f0d81aef781df40f82876b6413dabb996` equals the run's `versions.context`.

**Commands:**

```
# full run (about 3 minutes); the output folder is write-once
bots\.venv\Scripts\python.exe -I -c "import runpy,sys; sys.path.insert(0,'.'); sys.argv=['x']; runpy.run_module('bots.tradegenome_sentinel.research.oracle_st3.run', run_name='__main__')"
# tests (about 2 minutes with real data)
bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests/test_sentinel_oracle_st3.py -q
```

**What the tests cover:**
- independence: the import scan;
- calendar and series boundaries;
- hand-computed ATR, EMA, structure and FVG cases, and the lifetime across a break;
- the 1H/4H fact reproduction and truncation invariance;
- agreement on a 6,000-instant sample, except the named causes;
- **sensitivity:** each of five one-rule changes is detected:
  - stage-3 window 7;
  - trigger timeout 9;
  - minimum R:R 1.4;
  - stop-buffer floor 0.25;
  - confluence window 45 minutes;
- determinism;
- the published report against its inputs and this code.

## 10 · What this does and does not establish

- **It does:**
  - The engine plus sr-0.2 / bo-0.2 reproduces the documents' lifecycle decisions over the development period. The
    only exceptions are two named, bounded discrepancies (D1, D2) that change no SETUP and no decision class.
  - The 45 SETUPs P6 consumed are exactly the ones the documents produce.
- **It does not:**
  - accept P6 or authorise P7;
  - measure profitability;
  - change O-2, which stays pending owner review;
  - decide D1 or D2: whether the documents or the implementation should change is an owner decision, and a change
    would be a new engine or module version, not an edit of `p4_fbb36b5102a1`.
