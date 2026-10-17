# 22 · Pre-P7 gate records: **drafts for owner decision**

Written 2026-10-16. **No gate here is marked passed.** Each record is a draft. It takes effect only when the owner fills
in the decision line; until then the gate is *pending owner decision*. P6 is not accepted and P7 is not authorised.
References: `18_…` (O-2), `19_…` (oracle), `20_…` (decision package), `21_…` (sr-0.3 plan).

---

## 1 · O-2: owner acceptance record (draft)

| Field | Content |
|---|---|
| Gate | O-2 pre-P7 scratch measurement (`12_…` §18 "P5 close-out", Decision 2) |
| Evidence | `18_O2_SCRATCH_MEASUREMENT.md`; `storage/bot-sentinel/research/o2_scratch/report.json` `48e64bed…5b4d`; the control ledger reproduces `232fc39c…7f4345` byte for byte |
| Question | Of the 20 contexts absorbed into an already-ended survivor, how many reach SETUP under "absorb only into an open survivor"? |
| Interpretation 1, `open_at_step` | the survivor must be open when the decision is made: 19 independent (14 + 5), 1 re-linked, **0 SETUP** |
| Interpretation 2, `open_at_instant_start` | a survivor ended within the same instant still counts as open: 14 independent, 5 stay absorbed, 1 re-linked, **0 SETUP** |
| Second-order effects | 2 lifecycles changed, no SETUP; 1 fewer `CONTEXT_USED`; WATCH 544 → 537; **SETUP set unchanged (45)** |
| Rule status | O-2(a) **unchanged** (Option A, 2026-10-15). Neither alternative is adopted. |
| Limitations | one rule family; "context not already invalidated" undefined; ended partners dropped, not merged; adoption would need engine-visible state, so a new sr version; no P6 simulation (not needed, identical SETUPs); development only, n = 20 |
| Interaction with sr-0.3 | None. sr-0.3 changes neither O-2(a) nor absorption. The measurement stays valid for sr-0.3 only if the replay of `21_…` §5 shows the same 46 absorptions; that is to be confirmed, not assumed. |
| **Owner decision** | ☐ Accept as meeting the O-2 pre-P7 gate · ☐ Require the second alternative to be defined and measured · ☐ Other: ______ · Date: ______ |

---

## 2 · ST-3 / BT-3: oracle gate decision (draft)

| Field | Content |
|---|---|
| Gate | The full independent module oracle before P7 (`13_…` ST-3, `14_…` BT-3; `15_…` G-27) |
| Evidence | `19_ST3_BT3_MODULE_ORACLE.md`; `oracle_st3_bt3/report.json` `2d3754c6…8075`, `findings.jsonl` `1045b48e…0829` (byte-identical across two runs); 29 tests |
| Result (run `p4_fbb36b5102a1`) | candidates 1,091 PASS / 2 DISCREPANCY / 4 AMBIGUOUS; candidate-instants 25,164 / 109 / 40 / 265 UNEVALUABLE; decisions 40,412 PASS; levels 1,492 PASS each (`expires_at` convention-specific); refusals 1,027 / 4; **45 of 45 SETUPs identical**, also in the documents-only run |
| Discrepancies | **D1** (109; window pass after the last entry under a C4 hold) and **D2** (2 + 4; a POI group re-ranked after seeding). Neither changes a SETUP or a decision. Proposed fix: `sr-0.3` (`21_…`). |
| AMBIGUOUS (admissible readings) | 40 candidate-instants across 7 named readings (`19_…` §5.2); 4 POI-group primaries; 549 equal-price target bases |
| UNEVALUABLE | 265 candidate-instants: a POI candidate before its first stage-3 window bar has closed. The documents do not define the reason; the ledger reports `sr.EMA_AGAINST`. Proposed: write the rule into `13_…` §19 ("before the first window bar: `EMA_AGAINST`") with sr-0.3, which needs no code change. |
| Limitations | facts consumed, not re-derived; readings are an enumeration; continuation after a named deviation; development only; no data gaps, so resets are untested; UNEVALUABLE codes, `DATA_GAP`, `sr.POI_INVALIDATED`, `sr.POI_EXPIRED` and the UNEVALUABLE decision class are not reached; ranks, evidence and costs are not compared (`19_…` §7–§8) |
| Options | (a) **Conditional acceptance**: gate met once sr-0.3 is implemented and the updated oracle reports 0 discrepancies on the sr-0.3 run (`21_…` §5 step 3). (b) Accept for sr-0.2 with D1 / D2 as known limitations. (c) Do not accept: require further work (state what). |
| Recommended | (a), consistent with the sr-0.3 direction already authorised |
| **Owner decision** | ☐ (a) · ☐ (b) · ☐ (c): ______ · Readings of `19_…` §5.2 accepted as admissible: ☐ yes ☐ amend: ______ · UNEVALUABLE clarification into `13_…`: ☐ yes ☐ no · Date: ______ |

---

## 3 · G-24: baseline specification, decisions required

The full proposal is in `20_…` §3. Established requirements R-1 … R-7 are already approved and need no decision.

| # | Proposed rule (summary) | Approve | Amend to |
|---|---|---|---|
| A-1 | Population: sweep-only = take groups (sr S1 #1–3) whose primary is swept; run-only = those that ran; no POI contexts or confluence; one attempt per take group | ☐ | |
| A-2 | Direction: sweep-only against the take; run-only with it | ☐ | |
| A-3 | Decision instant `C` = `sweep.at` / `run.at` (judging 15M close) | ☐ | |
| A-4 | Entry reference at `C` = that 15M close | ☐ | |
| A-5 | Stop: `sweep_extreme` ∓ P30 buffer / `L` ∓ BO-8 buffer; ATR(5M) known at `C` | ☐ | |
| A-6 | Target: the module's own nearest-liquidity function from the entry reference | ☐ | |
| A-7 | Risk policy at `C` (10.00 room, 1.5 R:R gross, 0.25 × ATR(15M)); a failure means no trade and no retry | ☐ | |
| A-8 | No 4H class gate (recorded); a countertrend-gated S row may be registered | ☐ | |
| A-9 | Evaluability: the module's requirements at `C`; a failure is counted UNEVALUABLE | ☐ | |
| A-10 | Entry, gates, walk, fills and costs exactly as `sim-0.1`, in the baseline's own book | ☐ | |
| A-11 | Generated by a straight-line research generator from frozen facts and gated bars; no engine run, no module | ☐ | |
| A-12 | The P6 mirror is available for the baselines as a book option | ☐ | |
| BL-1 | Golden fixtures (sr E1 → sweep-only; bo B0 → run-only) | ☐ | |
| BL-2 | One fixture per rule, gate and cancellation code | ☐ | |
| BL-3 | Population and funnel identities reconcile with the fact layer | ☐ | |
| BL-4 | An independent oracle equals `baseline.jsonl` record for record | ☐ | |
| BL-5 | Determinism, truncation, write-once, frozen artefacts unchanged | ☐ | |
| BL-6 | Isolation (no engine, module or coach import) | ☐ | |
| BL-7 | Owner spot-check of ~5 baseline trades | ☐ | |
| BL-8 | Owner approval of the comparison table's format (no verdict language) | ☐ | |

Ordering: the baselines are independent of sr-0.3 (they are generated from facts, not from the module). The
module-against-baseline comparison uses whichever run the owner makes authoritative (`21_…` S-10).

---

## 4 · G-25: module-parameter sensitivity and limit-entry checks (scoping draft)

**Why it is a pre-P7 item.**
- lq-0.1 §5 rejects a result "if the sign of development net expectancy flips at the adjacent grid step of any **S**
  parameter (fragile)".
- P6 ran only the simulator rows: two fee models × four slippage rows, max hold 1.5 h / 4 h, target trade-through
  0.10, no risk limits (`15_…` G-25).
- The module rows and the P29 limit-entry row were explicitly left out.

**Module S rows (each is a new parameter set: a new `params_hash`, a new development replay of about 18 min, a P6 run
on it, and for sr the oracle by parameter override):**

| Module | Row | Values | Source |
|---|---|---|---|
| sr | SR-5 stage-3 window | 4 / 12 (default 8) | `13_…` §10.1 |
| sr | SR-6 stage-3 condition | cross candle only | §10.1 |
| sr | SR-9 5M break distance | 0.10 × ATR(5M) (default 0.00) | §10.1 |
| sr | SR-10 displacement FVG | size 0.10 / 0.25; range 0.8 / 1.3 | §10.1 |
| sr | SR-11 3M OB | body only; window `O − 5` | §10.1 |
| sr | SR-12 confirming candle | close beyond the midpoint | §10.1 |
| sr | SR-13 trigger timeout | 5 / 20 | §10.1 |
| sr | SR-14 stop | zone stop (zone far side ± buffer) | §10.1 |
| sr | SR-15 target | skip 1H levels closer than 10.00 | §10.1 |
| bo | BO-3 retest tolerance | 0.10 × ATR(15M); the pool tolerance | `14_…` §10.1 |
| bo | BO-4 invalidation | a 1H close instead of 15M | §10.1 |
| bo | BO-5 hold candle | close > `L` + 0.10 × ATR(15M) | §10.1 |
| bo | BO-6 hold window | 5 / 20 | §10.1 |
| bo | BO-8 stop | `L` ∓ buffer | §10.1 |
| bo | BO-9 target | skip 1H levels closer than 10.00 | §10.1 |
| policy | RP-2 minimum R:R | 1.0 / 2.0 | `13_…` §10.2 (a risk-policy row: an engine re-run) |

About 25 replays, roughly 7–8 h of compute, all on development only.

**Limit-entry row (P29 S):**
- sr: "limit at the zone's near edge, valid 5 3M bars" (lq-0.1 P29). This is a simulator rule over the existing
  SETUPs, so it needs no engine re-run. Its fill rule (touch or trade-through, slippage 0 as a resting order, expiry
  and cancellation) needs a short spec addendum to `15_…`.
- bo: no limit row is defined (`14_…` O-B15 refers to "an S row of P29 only", but bo has no zone). **Undefined, so an
  owner decision.**

**Out of scope unless the owner says otherwise:** fact-layer S rows (P4, P5, P7, P8, P9, P12, P13, P14, P17, P21).
Each is a new *definition* (lq-0.1 §5 "Versions") with a fact rebuild and new snapshot, not a module sensitivity.

**Decisions required:**

| # | Decision | Proposed |
|---|---|---|
| G25-1 | Scope: the module and policy rows above; fact-layer rows excluded | yes |
| G25-2 | Which run they branch from: sr-0.3 if it becomes authoritative (S-10), else sr-0.2. Run them after sr-0.3 to avoid doing them twice. | after sr-0.3 |
| G25-3 | The sr limit-entry fill rule (touch; slippage 0; valid 5 3M bars from `A`; cancellation codes as E-4 … E-10 where applicable) | approve, with a `15_…` addendum |
| G25-4 | The bo limit-entry row: define it (near edge = `L`?) or drop it | owner |
| G25-5 | Reporting: a sign flip at an adjacent step is a *fragility flag* per lq-0.1 §5, labelled "development · provisional"; with n < 50 every row is inconclusive anyway | yes |
| G25-6 | Each row is a write-once research run; none replaces the authoritative run | yes |

---

## 5 · Consolidated status (nothing marked passed here)

| Gate | Status |
|---|---|
| SIM-OR-1, SIM-OW-1, SIM-OW-2, the P6 run | complete (earlier records) |
| O-2 | **pending owner decision** (§1) |
| ST-3 / BT-3 | **pending owner decision** (§2); the sr-0.4 oracle reports 0 discrepancies (§6), with 265 UNEVALUABLE and 4 AMBIGUOUS primaries |
| sr-0.3 (D1, D2) | *(corrected 2026-10-17; this row said "plan pending approval; not implemented")* **implemented 2026-10-16, uncommitted**; S-1 … S-9 recorded as owner-approved in `13_…` §19. CTO 2026-10-17: D1 accepted, D2 not adopted, §19.3 not ratified (§6) |
| sr-0.4 (D1 + D2 option (b)) | **implemented and validated 2026-10-17, uncommitted, not authoritative** (§6). One pre-registered expectation failed (S4-8, explained); its amendment awaits the CTO. *(2026-10-17: amendment approved by the CTO and re-checked, §6.6. The pre-registered failure stands on record.)* |
| The 265 cases before the first stage-3 bar | **UNEVALUABLE**; product-owner decisions PO-1 … PO-3 pending (`13_…` §20.3) |
| S-10 (which run is authoritative) | **open**. `p4_fbb36b5102a1` (sr-0.2) remains authoritative |
| G-24 baselines | **pending decisions** A-1 … A-12, BL-1 … BL-8; not built |
| G-25 sensitivity / limit entry | **pending decisions** G25-1 … G25-6; not run |
| P6 overall acceptance | **pending owner decision**; not accepted |
| P7 | not authorised |

---

## 6 · sr-0.3 implementation record, CTO decision of 2026-10-17, and sr-0.4 validation

Recorded 2026-10-17. It reconciles the status above with what was done on 2026-10-16, after this file was written.
Nothing here accepts P6 or authorises P7, and S-10 stays open.

### 6.1 What was done on 2026-10-16 (sr-0.3), as found in the working tree

| Item | Record |
|---|---|
| Approval | `13_…` §19 is headed "owner-approved 2026-10-16, S-1 … S-9". S-10 was not decided. §5 above and `21_…` still said "not implemented"; this record corrects that. |
| Code | `SweepReclaim03` / `MANIFEST_03`. `SweepReclaim`'s POI grouping was refactored into a `_poi_groups` hook, so sr-0.1/0.2 code is not byte-untouched; behaviour is proven unchanged in §6.3. Uncommitted. |
| Run | `p4_e09d8d6df46b`, ledger `24201c8b1862ac93aca0f5c37a05047a5719977c9167a3994ae2dcca548101bd` |
| Oracle | `oracle_st3_bt3_sr03/`: 0 discrepancies under the §19.3 and §19.4 readings, so the 265 counted as PASS there |
| P6 | `p6_883c21c611a56be9`: 641 of 641 trade records identical to `p6_682c7a465b785170` |
| **Post-run reconciliation** | Four changes, each recorded as owner-approved, each decided **after** the result was seen: |
| A1 | R-6: the 2026-05-11 group's expected end changed 13:21 → 13:15. The plan's prediction was wrong; under fixed keys the FVG governed and closed beyond its far side at 13:15. |
| A2 | R-4 / C-5: the `sr.stage3` evidence item may be missing for one candidate (`75fd70…`) where the §19.1 expiry fired first. |
| O-5 note | The oracle test's reason parser split `('risk', 1)` on its comma; the parser was corrected and the criterion kept. |
| P6-2 note | `decision_instants_from_p4_summary.first_reason` (the P4 summary's per-instant first reasons, changed by D1) was exempted from the metrics comparison and assessed by C-2 / C-4. |

### 6.2 CTO decision, 2026-10-17

- **D1 accepted.** A held candidate expires at the first instant after the window's last entry, with the pass test
  first at that last entry (§19.1).
- **D2 revised to option (b).** The full confluence rank at the seed instant, frozen for the candidate's lifetime.
  This is sr-0.4 (`13_…` §20.2).
- **The 265: UNEVALUABLE.** §19.3 is not ratified. Pending product-owner decisions PO-1 … PO-3 (`13_…` §20.3).
- **sr-0.2 regression** to be proven by replay. Existing evidence is preserved, and the historical sr-0.2 run is
  not overwritten.
- **S-10 stays open.**

### 6.3 sr-0.2 regression (behaviour of the refactored code)

| Replay | Result |
|---|---|
| sr-0.2, working-tree code | ledger `232fc39c…7f4345`, **byte-identical** to `p4_fbb36b5102a1`; every summary field equal |
| sr-0.1, working-tree code vs pre-refactor `HEAD` code (both eng-0.2) | `7ba8c857…9d38` from both, **byte-identical** |
| sr-0.1 vs its historical run `p4_7450d0eebdb9` | differs, and is **not reproducible by any current code**. That run was made by `eng-0.1`; the committed `eng-0.2` change (`34c1cc7`, held stays report the conflict code) writes 39 more `stay` records. Unrelated to the refactor. |

Fresh replays were written to scratch directories, never into the historical run folders. Both historical ledgers
hash as before.

### 6.4 sr-0.4 validation (`storage/bot-sentinel/research/sr04_validation/`)

**Pre-registration.** Both files were written before their runs exist:
- `preregistered.json` (`2580e34e…0cf0`), before the replay;
- `preregistered_p6.json` (`743a62b2…831c`), before the P6 run.

| Check | Result |
|---|---|
| S4-1 determinism | two replays `8620654f…597b`, byte-identical (run `p4_960ed0f706a1`) |
| S4-2 | 40,412 instants, 0 module defects, 0 module-unevaluable instants |
| S4-3 | the same 45 SETUPs as sr-0.2: instants, entry, stop, targets and zones |
| S4-4 | all 12 multi-member POI groups give **one** candidate with sr-0.2's seed-instant primary and an identical lifecycle. 2026-05-11: OB `eff2baaa…`, 13:03 → 13:30 `CONTEXT_INVALIDATED`. 2026-05-04: OB `6de565ad…`, ends 10:15. |
| S4-5 | only sr-0.2's two re-rank duplicates are missing; lifecycle differences only for the D1 candidates and their C4 partners |
| S4-6 | decision class equal at all 40,412 instants; no rank or leading-reason difference outside the allowed set |
| S4-7 | each D1 candidate ends at its expected instant, phase and code |
| **S4-8** | **FAILED.** Absorptions total 46 and 26 open, as expected, but the split is 14 / 6, not 15 / 5. One case, sweep `baadab6e…` absorbed at 2026-05-11 13:30, now links to the group's **only** candidate (the frozen OB primary, ended 13:30: "same instant"). In sr-0.2 it linked to the FVG duplicate (ended 13:21), and in sr-0.3 to the FVG (13:15). The absorbed candidate's lifecycle is identical in all three runs. The prediction copied sr-0.3's split without allowing for the survivor identity following the primary; the behaviour is the intended consequence of option (b). **A proposed amendment (14 / 6) is not applied; it awaits the CTO.** *(Later on 2026-10-17: the CTO approved the amendment; see §6.6. This row is the original result and is kept as written.)* |
| S4-9 | against sr-0.3: lifecycle differences only in groups whose primary sr-0.3 changed (2026-05-11 and 2026-06-04); decision class equal everywhere |
| Oracle `oracle_st3_bt3_sr04/` | **0 discrepancies in every unit**; decisions 40,412 PASS; candidates 1,091 PASS and 4 AMBIGUOUS (the confluence-decided primaries); candidate-instants 25,152 PASS, 39 AMBIGUOUS, **265 UNEVALUABLE** (the very instants of the sr-0.2 oracle); the same 45 SETUPs, also documents-only |
| P6 `p6_e5e1c392e3445fcb` | 641 of 641 trade records identical; metrics identical apart from the pre-registered set-aside field; SIM-OR-1 0 failures over 641; the authoritative P6 run untouched. The set-aside-field check is marked failed only because it requires the whole replay comparison to pass (S4-8). |

### 6.5 Still open

- **S-10.** sr-0.4 does not become authoritative until the CTO decides. That decision should follow the S4-8
  amendment and the product-owner decisions PO-1 … PO-3.
- **ST-3 / BT-3** (§2): pending the owner.
- **The viewer** does not list sr-0.4 runs (`viewer/candidates.py` `SUPPORTED` unchanged). Not needed for
  validation. *(Corrected 2026-10-17: this was wrong when written. `SUPPORTED` does include `sr-0.4`. It was added in
  the same gate so the overlay can read the newest run, which `test_the_real_p4_run_loads_and_suggests_ten_review_days`
  requires. The overlay's default is still the newest run, not the authoritative one; that is unchanged and open.)*

### 6.6 S4-8 amendment (CTO approval, 2026-10-17; post-run, not pre-registered)

- **Original.**
  - `preregistered.json` (`2580e34e…`) expected 46 absorptions split 26 / 15 / 5.
  - Run `p4_960ed0f706a1` gave 26 / 14 / 6, so S4-8 failed in `comparison_p4_960ed0f706a1.json` (`1f4e749e…`).
  - Because of that, `p6_comparison_p6_e5e1c392e3445fcb.json` (`3ce846cd…`) failed its set-aside-field check.
  - All three files are unchanged; the failure stays on record.
- **Approved.** 26 / 14 / 6, approved by the CTO on 2026-10-17. Only the expectation changed; no code changed.
- **Cause.** Under D2 option (b), the 2026-05-11 POI group has one candidate: the OB primary, seeded at 13:03 and
  ended `CONTEXT_INVALIDATED` at 13:30.
  - Sweep candidate `["sweep_reclaim","short","baadab6e9e9edc4d"]`, absorbed at 13:30, now links to it, so it moves
    from "ended earlier instant" to "ended same instant".
  - In sr-0.2 it linked to the FVG duplicate re-seeded at 13:21, which ended at 13:21.
  - Its own lifecycle is identical in sr-0.2, sr-0.3 and sr-0.4.
- **Record and re-check.** `research/amend_s4_8.py` adds three write-once files to `sr04_validation/` and edits none:
  - `amendment_s4_8.json` (`26dea501…`).
  - `comparison_amended_p4_960ed0f706a1.json` (`c3a38c00…`):
    - The comparison is re-run from the ledgers. Its results are identical to the original, with S4-8 still failing
      as pre-registered.
    - S4-8A passes: 26 / 14 / 6, and only this one case changes class.
    - The sr-0.2 survivor is a removed duplicate.
    - The sr-0.4 survivor is the group's only candidate, with the frozen primary `eff2baaa…`.
    - The sweep candidate's lifecycle is unchanged.
  - `p6_comparison_amended_p6_e5e1c392e3445fcb.json` (`0063468d…`):
    - The P6 comparison is re-run with results identical to the original. The set-aside check passes on the amended
      replay comparison and no other check changes.
    - SIM-OR-1 was re-run: identical to the published report, 641 compared, 0 failures.
- **Re-simulation.** The P6 run re-simulated into a scratch directory is byte-identical to `p6_e5e1c392e3445fcb`
  (plan, sim, metrics and manifest).
- **Still open.** S-10 (sr-0.2 stays authoritative), PO-1 … PO-3, the 265 UNEVALUABLE, and the viewer's default run.
