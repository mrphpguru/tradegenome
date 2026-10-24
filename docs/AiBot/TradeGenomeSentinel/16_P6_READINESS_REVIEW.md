# 16 · P6 readiness review

Written 2026-10-15 (office, `9d35874`). Companion to `15_P6_SIMULATION_SPEC_SIM_0_1.md` ("the spec"). Planning only:
nothing was implemented, run, committed or changed outside these two documents.

## Owner decision (2026-10-15): **GO, implementation authorised**

The owner approved every recommendation below, including all "decide first" items, plus the 19 batch defaults. The
decisions are recorded in spec §17, which also holds the pre-coding consistency check and six implementation
clarifications (C-1 … C-6). The original verdict is kept below for the record.

## SIM-OW-1 closed (owner, 2026-10-15); P6 acceptance pending

SIM-OW-1, the owner's chart spot-check from the spec §14 test matrix, is **closed as an owner-reviewed mechanics
check, with a documented limitation**. The record is spec §18.6.

- **Results:** 3 Pass and 2 Unable to verify; 0 Discrepancy and 0 Missing.
- **The two stop exits** (`77b7bf87`, `2ba8090b`) are corroborated by repeated CoinDCX data only. They are not
  independently verified against a different provider, and they remain **Unable to verify**.
- **Not established by the check:** strategy profitability, and independent validation of the market feed.
- **Not decided by the closure:** P6's overall acceptance, which is still pending with the owner. P7 is not
  authorised.
- **Still required before P7:** the O-2 scratch measurement and the full ST-3 / BT-3 oracle, as in the dependency
  table below.

## Verdict at writing: **NO-GO for implementation until the owner decides the "decide first" items. Then GO.**

The inputs are ready and verified. The rules are mostly fixed by approved documents. What blocks implementation is a
small set of owner decisions. Two of them exist because P6 must run over a frozen `eng-0.2` ledger, while the
architecture had assumed the engine itself would own entries.

## What is ready (verified on this machine, 2026-10-15)

- **Authoritative run `p4_fbb36b5102a1`.** Rebuilt here today; ledger sha256 `232fc39c…7f4345`, equal to the
  handover value. The two historical ledgers match their hashes too.
- **Tests:** 373 Sentinel Python tests and 13 PHP Sentinel tests pass.
- **Input rules exist and are approved:** entry timing (lq-0.1 §3.1), simulation (lq-0.1 §4), costs (§4), experiment
  discipline (§5), closures (lq-0.2 §0, §2), periods (D1), and the risk policy (`xau-lq01-1`).
- **Instrument contracts exist as code:** `CostModel` with unknown components (`instrument/costs.py`), `RiskPolicy`,
  the fee models `coindcx-fee-1` and `coindcx-fee-gst-1`, and the entry-recheck arithmetic (`engine/risk.py`).
- **No conflict with the ledger.** P6 only needs to read ACTIONABLE transitions and their levels. All 45 are
  complete, each candidate has exactly one, and each has an owner-accepted verdict.

## Findings from a read-only scan of the ledger (records only; no outcome computed)

| # | Finding | Consequence |
|---|---|---|
| 1 | 45 SETUPs: sr 7, bo 38. The last is on 2026-06-17. | No trade can reach the development end in this run (G-15 is moot here, but must still be specified). |
| 2 | **Both modules will have fewer than 50 development trades.** | Under lq-0.1 §5 (approved, unchanged), P7 classifies both as *inconclusive* whatever the outcomes. P6 can measure mechanics, costs and descriptive outcomes; it cannot make either module promotable on this sample. |
| 3 | 2 SETUPs (sr `845d5fe9`, bo `a76fc5ba`) have an eligible open after 14:00 NY on a 17:00-closure day. | Both will be `SESSION_END_NEAR`, so sr has at most 6 possible trades. |
| 4 | 1 same-instant, same-module tie: bo `2ba8090b` and `38703d2d` at 2026-03-30 13:39, identical levels and rank keys, broken by candidate id. 0 cross-module ties. | The version-independent tie-break is not needed for P6 (G-3). |
| 5 | 44 of 45 stops are off the 0.01 tick grid (24 decimal places, because the buffer is ATR-relative). | The stop fill price needs a rule (G-12). |
| 6 | A SETUP stays ACTIONABLE ("entry pending") in the ledger after its simulated entry. Effect on other candidates: **0 of 381** C4 holds; **7** cross-module conflict instants (one bo candidate), which changed only the assessment label, no lifecycle. | A ledger-consumer simulator is equivalent for this run (G-1). The one residual effect is that a SETUP blocked by the book cannot be retried later (sr O-17; G-2). |
| 7 | `B-XAU_USDT` is a perpetual with funding (`fr`/`efr` in the ticker). No approved document mentions funding. | Funding is an unknown cost, disclosed as such (G-18). |
| 8 | `session_end_before` (arch §6) was never built, and adding it to `instrument/` would break the P3-freeze guard. | Compute the closure inside the simulator (G-4). |
| 9 | No Sentinel "canonical scenarios" document exists. `docs/CANONICAL_SCENARIOS.md` is the main app's SD-1 catalogue. | The P6 golden fixtures become the canonical P6 scenarios (G-28). |
| 10 | lq-0.1's `D = 60 s` sensitivity row gives the same eligible bar as 20 s, by its own §3.1 item 3. | It needs no run; P6 states the identity. |

## Dependency classification (spec §13)

| Dependency | P6 | Before P7 | Before P8 |
|---|---|---|---|
| Module-level `UNEVALUABLE` channel | non-blocking (0 module-U instants in development) | precondition check only: validation must also report 0 | **required** |
| Version-independent rank tie-break | non-blocking (use the recorded `eng-0.2` rank) | non-blocking (fixed versions) | — (required before any cross-version comparison) |
| Full ST-3 / BT-3 oracle | non-blocking to build P6 | **required** (as decided 2026-10-15) | — |
| O-2 scratch measurement | non-blocking | **required** (as decided 2026-10-15) | — |
| G-1, the ledger consumer versus `eng-0.3` | **blocking decision** | — | re-assess (`eng-0.3` for live entry state) |
| G-2, no retry of a blocked SETUP | **blocking decision** | — | re-assess with G-1 |

P6 also adds its own **independent simulator oracle** (SIM-OR-1) as a P6 acceptance item. It covers the 45 SETUPs, so
it is cheap.

## Decisions requested (spec §16)

**Decide first** (they change the architecture, the trade set or a P7 criterion):

| # | Decision | Recommendation |
|---|---|---|
| G-1 | Simulator as a consumer of the frozen ledger, or `eng-0.3` | Consumer |
| G-2 | A blocked SETUP is final for that book | Accept as a documented limitation; report the count |
| G-5 | Daily −3R basis | Gross R, inclusive |
| G-12 | Stop fill price | Adverse tick rounding; 1R exact |
| G-15 | A trade open at development end | `UNRESOLVED PERIOD_END`; no validation read |
| G-18 | Funding | Unknown, disclosed, not modelled |
| G-21 | Profit-factor basis | R (points also shown) |
| G-24 | Baselines | Mirror in P6; sweep-only and run-only as a separate spec before P7 |
| G-25 | Sensitivity scope | Cost rows plus max hold, trade-through and no-limits rows; module rows as a separately authorised step |
| G-27 | Status of P6 development numbers | Label "development · provisional · not evidence" until O-2 and the oracle are done |

**Batch** (conservative defaults; approve together): G-3, G-4, G-6 … G-11, G-13, G-14, G-16, G-17, G-19, G-20, G-22,
G-23, G-26, G-28, G-29.

## Go / no-go checklist for implementation

- [ ] The owner explicitly authorises P6 implementation (planning authorisation does not cover it).
- [ ] G-1 and G-2 decided.
- [ ] The other "decide first" items decided: G-5, G-12, G-15, G-18, G-21, G-24, G-25, G-27.
- [ ] The batch items approved, or individually amended.
- [ ] The §13 dependency classifications accepted.
- [ ] The cost statement accepted. Confirmed: 0.01% per fill. Unconfirmed: 0.0118%. Assumed: slippage rows. Unknown:
      spread, funding and the contract multiplier, with no currency P&L.
- [ ] The test matrix (spec §14) accepted as the P6 acceptance criteria, including SIM-OR-1 and the owner spot-check
      SIM-OW-1.
- [ ] Decisions written into spec §17. `sim-0.1` is then frozen; any later rule change is `sim-0.2`.
- [ ] On the implementing machine, at start:
  - the ledger sha matches;
  - 373 + 13 tests pass;
  - the Sentinel paths are clean in `git status`;
  - the 90 verdict files are unchanged.
- [ ] Agreed that implementation writes only new files under `research/` and `tests/`, plus one P6 run directory, and
      changes nothing in `engine/`, `context/`, `instrument/` or `modules/`.

**Status at writing: 0 of 10 checked.** Work stopped there until the owner approved.

**Status after the owner's decision (2026-10-15):**
- Items 1–8 are met by the owner's approval and the spec §17 record.
- Item 10 is an implementation rule, applied.
- Item 9 (start-of-implementation preconditions) is verified at the start of implementation and reported in the P6
  implementation record.
