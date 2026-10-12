# Strategy Experiment Framework (research only)

Question: can a robust variant of the canonical Ladder Backtest (rulebook v1.0) reach a **60% win rate** while
keeping **positive net expectancy after modelled costs** and an **acceptable drawdown**? The 60% is an experiment
objective, not a promise. Nothing here changes rulebook v1.0, the six-rule engine, legacy Phase 1, stored results or
the live coach.

Code: `bots/xau_screenshot/backtest/experiment.py` (framework) and `backtest/experiment_plan.py` (the frozen plan:
periods, costs, batch definitions). CLI: `python -m bots.xau_screenshot.backtest.experiment_cli baseline|screen`.
Outputs: `storage/bot-backtest/experiments/` (gitignored), plus an append-only `registry.jsonl` of every attempted run.

## Isolation guarantees

- Experimental rule sets are in-memory `Version` objects with ids `exp-<id>`, parent `v1.0`, source `experiment`.
  They are never written to the rulebook store and can never become the active version; the live coach reads only the
  store. A test asserts the store is untouched after a batch.
- Run outputs carry `rules_v1.0.json` (the canonical rulebook format) only for v1.0 itself. Every experimental
  configuration is written as `experiment_<id>.json` in a separate format (`xau-experiment-config`) that the rulebook
  importer refuses, so an experimental rule set cannot be imported or activated by accident (a test checks this).
- Every run uses the existing engine through the existing door (`ladder_backtest.run_points` → `ladder_inputs.run_signal`
  → `ladder.simulate`). P&L is the engine's realized point-lots; costs are an explicit overlay on the engine's recorded
  fills, never a second P&L engine.
- Entry-quality filters only *remove* signals the six-rule engine produced (a removed signal is a skip, not a trade).
  They read data available when the signal is decided (the signal's own 299-candle window), never later candles.

## Data, periods and the holdout seal

- Dataset id: SHA-256 (first 12 hex) of the two cache files (`xau_usdt_15m.json`, `xau_usdt_1m.json`), recorded with
  their from/to/downloaded-at. A plan run on a different dataset id is refused.
- Chronological periods, by signal candle open time in chart time (IST, UTC+05:30, as every candle is stamped), frozen before any experiment ran:

  | Period | From (inclusive) | To (exclusive) | Use |
  |---|---|---|---|
  | Development | 2026-01-15 | 2026-06-24 | Screening and combination testing |
  | Validation | 2026-06-24 | 2026-08-17 | Finalist selection (not used in screening) |
  | Holdout | 2026-08-17 | end of data | **Sealed**: one evaluation of one finalist |

  Development subperiods for stability: 2026-01-15 → 03-08, 03-08 → 04-30, 04-30 → 06-24.
- A trade belongs to the period of its signal. A trade that is still open at a period boundary is managed on the
  following candles (price data only; no other trade's result).
- The holdout is sealed in code: running it needs an explicit `unseal` naming the single finalist, and the screening
  CLI cannot pass one. Known limitation: v1.0's full-period results (which include the holdout dates) were already
  viewed in the Phase 0 summary; the holdout is untouched for every *candidate*, not for the v1.0 benchmark.

## Costs (assumed, not verified)

Costs are applied to every recorded fill (entries, partial bookings and exits): `qty × (price × fee% + slippage)`.
None of these values is verified against CoinDCX contract or fee terms; no INR figure is claimed.

| Scenario | Fee per fill (% of notional) | Slippage per fill (price points per lot) |
|---|---|---|
| Gross | 0 | 0 |
| Cost A (primary for screening) | 0.02% | 0.10 |
| Cost B (stress) | 0.05% | 0.25 |

## Metrics (every configuration)

Signals, trades, closed and incomplete trades, and every exclusion (filtered, skipped while a trade was open, stop
policy refused, data gaps). Win rate (a win = gross realized > 0, as in the baseline) with a Wilson 95% interval and a
Bonferroni-adjusted interval for the number of configurations tested; net win rate per cost scenario. Gross and net
P&L, expectancy per trade and per lot filled, profit factor, maximum drawdown (closed trades in exit order) and
maximum losing streak, average win and loss, BUY/SELL, milestone touches/bookings/transitions (from
`ladder_journey`), and the three development subperiods.

## Batch 1 — one-factor-at-a-time screening (development period only)

Every configuration is v1.0 + Fixed 10.00 + TP2 Close All with exactly one factor changed.

| Id | Factor | Exact semantics |
|---|---|---|
| `base` | — | v1.0 unchanged |
| `room15`, `room20` | A · Rule 5 room | `min_room` 15.00 / 20.00 (the six rules replayed with that room) |
| `struct_strict` | A · structure | BUY only when the engine's structure state is HH/HL; SELL only when LH/LL. Signals accepted by v1.0 on a structure *transition* are skipped |
| `ema_retest` | A · EMA confirmation | Keep a signal only when the coach's EMA sequence (`coach/context.phase_timeline` over the signal's window, retest tolerance 0.20 and window 6 from the rulebook) runs in the signal's direction and has reached at least the EMA retest. An EMA cross alone is skipped |
| `range_filter` | A · range market | Kaufman efficiency ratio of the last 20 completed closes = abs(net change) / sum of abs(changes). ER < 0.30 is a range market: the signal is skipped (also when the sum is 0) |
| `e1_only` | B · exposure | E2 and E3 quantity 0 (not placed). Experiment-only: a saved rulebook version cannot hold a 0 quantity |
| `ladder_half` | B · exposure | E1 0.30, E2 0.15, E3 0.15 |
| `stop8`, `stop12` | C · initial stop | Fixed 8.00 / 12.00 from E1 |
| `structural` | C · initial stop | Structural stop policy (evaluated separately; refused signals are counted) |
| `targets_tight` | D · targets | Milestones +4 / +8 / +12 |
| `targets_wide` | D · targets | Milestones +6 / +12 / +18 |
| `book_heavy` | D · booking | Book 50% at +5.00 and 25% at TP1 |
| `trail` | D · TP2 | Trail instead of Close All |

Values were chosen before any run and are not tuned. The ER threshold 0.30 and length 20 are the commonly used
defaults, fixed here once.

### Promotion rule (fixed before running)

A configuration is **promising** (eligible for Batch 2 combinations) when, on the development period:

1. it has at least 100 closed trades;
2. its net points per lot filled under Cost A is greater than the baseline's; and
3. its maximum drawdown under Cost A is no worse than 1.25 × the baseline's.

Reaching a 60% win rate is reported but does not by itself promote a configuration. Final acceptance (Phase 4) also
requires positive net expectancy under Cost A and B on validation, no subperiod collapse, and one holdout check.

## Batch 1 results (2026-10-11, plan `8c59eba8b6d7`, dataset `fc03190649f0`, development period only)

Run: `storage/bot-backtest/experiments/batch1_20261011_215557/` (two earlier attempts of the same batch are in the
registry: one before the filter values moved into the plan, one in which `e1_only` failed on its snapshot).

| Id | Closed | Win rate (95% CI) | Gross | Net per lot, cost A | Net per lot, cost B | Max DD, cost A | Rule verdict |
|---|---|---|---|---|---|---|---|
| base | 790 | 42.7% (39.3–46.1) | −343.43 | −2.767 | −5.919 | −1,435.02 | baseline |
| room15 | 641 | 42.1% (38.4–46.0) | −342.40 | −2.912 | −6.064 | −1,240.38 | not promoted |
| room20 | 550 | 42.4% (38.3–46.5) | −269.70 | −2.843 | −5.993 | −1,057.03 | not promoted |
| struct_strict | 490 | 41.6% (37.3–46.0) | −262.08 | −2.944 | −6.102 | −933.48 | not promoted |
| ema_retest | 632 | 43.4% (39.5–47.2) | −172.59 | −2.520 | −5.675 | −1,053.77 | promising |
| range_filter | 495 | 40.8% (36.6–45.2) | −303.09 | −3.042 | −6.196 | −981.10 | not promoted |
| e1_only | 781 | 41.0% (37.6–44.5) | −182.49 | −2.882 | −6.038 | −676.86 | not promoted |
| ladder_half | 787 | 42.2% (38.8–45.7) | −233.91 | −2.725 | −5.878 | −1,025.41 | promising |
| stop8 | 807 | 39.4% (36.1–42.8) | −267.45 | −2.610 | −5.762 | −1,380.41 | promising |
| stop12 | 774 | 46.5% (43.0–50.0) | −307.08 | −2.711 | −5.865 | −1,373.06 | promising |
| structural | 677 | 58.9% (55.2–62.6) | −96.85 | −2.325 | −5.482 | −1,075.24 | promising |
| targets_tight | 834 | 48.3% (44.9–51.7) | −260.67 | −2.610 | −5.762 | −1,350.31 | promising |
| targets_wide | 756 | 40.2% (36.8–43.7) | −303.90 | −2.696 | −5.850 | −1,390.17 | promising |
| book_heavy | 790 | 42.7% (39.3–46.1) | −321.16 | −2.724 | −5.876 | −1,412.65 | promising |
| trail | 654 | 43.6% (39.8–47.4) | −287.68 | −2.782 | −5.938 | −1,199.63 | not promoted |

Findings (descriptive, development period only):

- No configuration has a positive gross or net result. Under Cost A every configuration loses 2.3–3.0 price points
  per lot filled; the assumed costs alone are about 2.1 points per lot per trade, more than any configuration's gross
  edge (the best gross is −0.22 points per lot, `structural`).
- Only `structural` reaches the 60% region (58.9%, 95% CI 55.2–62.6%; adjusted for 15 tests 53.3–64.3%), with an
  average loss of −7.95 against an average win of +5.29 (gross), so its win rate does not translate into a positive
  expectancy.
- The pre-registered promotion rule turned out to be permissive: against a strongly negative baseline it promotes
  9 of 14 configurations, several by differences of a few hundredths of a point per lot (e.g. `book_heavy` −2.724 vs
  −2.767), which are within noise. It is reported as fixed; it was not changed after seeing the results.

## Plan v2 — Batch 2, structural-stop focus (plan hash `f008ac0d0e7b`, fixed before Batch 2 ran)

Code: `backtest/experiment_plan_v2.py` (a new module; `experiment_plan.py` is not edited and its hash
`8c59eba8b6d7` is re-checked before every Batch 2 run), `backtest/experiment_criteria.py`,
`backtest/experiment_batch2.py`. Command: `experiment_cli batch2`. Same dataset, periods and cost models as Batch 1.

**Preservation first.** Before running, every Batch 1 report file and the baseline freeze are fingerprinted (SHA-256),
the registry is checked to hold Batch 1 entries on `fc03190649f0`, the Batch 1 plan hash, rulebook v1.0's hash
(`4f12017437a9`) and the dataset are checked; any failure stops the run before anything is written. v1.0 and the
control are re-run and must equal Batch 1's `base` and `structural` rows exactly. After the run every fingerprint and
the registry's earlier lines must be byte-identical (the registry is only appended to). A frozen baseline folder is
never rewritten: re-running `baseline` verifies it and refuses on any difference.

**Candidates** (all: Structural stop policy; v1.0 values for everything not listed; milestones measured from the
frozen weighted-average filled entry; bookings are percentages of the original filled quantity rounded down to the
lot step; after milestone 1 the stop moves to reference + `m1_stop`, after TP1 to reference + `m2_stop`, never
loosening (D1); at TP2 Close All exits the rest, Trail keeps it until a completed 15-minute close across EMA5 or the
stop):

| Id | Changes from the control |
|---|---|
| `s_control` (A) | none — Structural + canonical +5/+10/+15, 30%/30%, stops −5/+5, Close All (= Batch 1 `structural`) |
| `s_ema` (B) | + EMA retest or continuation filter (Batch 1 definition) |
| `s_tight` (C) | milestones +4 / +8 / +12 |
| `s_wide` (C) | milestones +6 / +12 / +18 |
| `s_book_heavy` (C) | book 50% at +5.00 and 25% at TP1 |
| `s_m1_be` (C) | stop after +5.00 at the reference entry (0.00) instead of −5.00 |
| `s_trail` (C) | Trail at TP2 instead of Close All |
| D | EMA filter + the best C: the C candidate with the highest gross points per lot among those that gain ≥ 0.50 points per lot over the control; if none gains that much, D is not run (and that is recorded) |

**Promotion to validation** — every criterion must pass (development period, closed trades):

1. Gross expectancy per trade > 0 in at least 2 of the 3 development subperiods.
2. Aggregate gross expectancy per trade > 0.
3. Net expectancy per trade > 0 under **Cost B** (0.05% per fill + 0.25 points per lot per fill) — the conservative
   model, because neither cost model is verified and a candidate must survive the worse one.
4. Meaningful improvement over `s_control`: gross gain ≥ **0.50 points per lot** and the per-trade gain ≥ **1.96
   standard errors** (independent-sample formula; the runs share signals, so this overstates the noise and is
   conservative). 0.50 is about a quarter of Cost A's per-lot cost (≈ 2.10) and more than ten times the differences
   Batch 1's rule promoted as "better" (e.g. 0.04).
5. Risk limits under Cost B: maximum losing streak ≤ **10** trades (v1.0: 10, structural: 6), and net P&L ≥ **1.0 ×**
   the maximum drawdown (a development period must at least earn back its worst drawdown).
6. At least **200** closed trades and **50** in each subperiod (a 60% win rate then has a 95% interval of about
   ±6.8 points), and the 95% lower bound of gross expectancy per trade (mean − 1.96 × sd / √n) > 0.
7. Gross P&L stays > 0 without the best **1%** of trades (at least the best **5**), and no calendar month holds more
   than **50%** of the total gross P&L.

A higher win rate alone promotes nothing. Passing promotes a candidate to the validation period only; validation and
the sealed holdout are run only after review.

### Batch 2 results (2026-10-11, plan v2 `f008ac0d0e7b`, development period — screening, not proof)

Run: `storage/bot-backtest/experiments/batch2_20261011_225710/` (`report.txt`, `comparison.csv`, `metrics.json`,
`plan.json`, `preservation.json`). Preservation passed before and after (28 Batch 1 / baseline files fingerprinted,
registry 45 → 53 lines, earlier lines byte-identical); v1.0 and the control reproduced Batch 1 exactly.

| Id | Closed | Win (95% CI) | Gross | Gross / trade | PF | Net / trade A | Net / trade B | Avg win / loss | Fails |
|---|---|---|---|---|---|---|---|---|---|
| v1.0 (reference) | 790 | 42.7% (39.3–46.1) | −343.43 | −0.435 | 0.82 | −1.808 | −3.869 | +4.52 / −4.12 | — |
| s_control (= B1 structural) | 677 | 58.9% (55.2–62.6) | −96.85 | −0.143 | 0.96 | −1.506 | −3.552 | +5.29 / −7.95 | 1–7 |
| s_ema | 561 | 59.4% (55.2–63.3) | −45.35 | −0.081 | 0.98 | −1.446 | −3.495 | +5.36 / −8.03 | 1–7 |
| s_tight | 765 | 60.4% (56.9–63.8) | −17.71 | −0.023 | 0.99 | −1.306 | −3.229 | +3.96 / −6.10 | 2–7 |
| s_wide | 629 | 58.0% (54.1–61.8) | −65.09 | −0.103 | 0.97 | −1.515 | −3.633 | +6.54 / −9.29 | 1–7 |
| s_book_heavy | 677 | 59.2% (55.5–62.9) | −69.43 | −0.103 | 0.96 | −1.466 | −3.511 | +4.64 / −7.00 | 1–7 |
| s_m1_be | 704 | 85.8% (83.0–88.2) | +13.58 | +0.019 | 1.01 | −1.332 | −3.359 | +3.30 / −19.77 | 1, 3–7 |
| s_trail | 573 | 58.3% (54.2–62.3) | +45.52 | +0.079 | 1.03 | −1.272 | −3.300 | +5.19 / −7.06 | 3–7 |

D was not run: no C candidate gained ≥ 0.50 gross points per lot over the control (best: `s_trail` +0.345,
`s_m1_be` +0.251, `s_tight` +0.183). **No candidate is promoted to validation**; validation and the holdout were not
run. The criteria were not changed after the results.

Descriptive notes: the largest gross gains are within noise (z ≤ 0.36 against the required 1.96). Every candidate
loses under both cost models (Cost B costs about 3.4 points per trade against a best gross of +0.079). `s_m1_be`
shows why a win rate alone means nothing here: moving the stop to the reference entry after +5.00 turns most
reversals into small wins (85.8% wins, average +3.30) while the remaining losses average −19.77.

## Plan v3 — confirmed fee recalculation + exit management (plan hash `6607dcc6f8a1`, fixed before running)

Code: `backtest/experiment_plan_v3.py`, `backtest/experiment_plan3_run.py`; command `experiment_cli plan3`. Plans v1
and v2 are not edited (their hashes are re-checked). Development period only.

**Costs.** Fee on every recorded fill (entries, partial bookings, stop and target exits) =
price × lots × contract size × fee%. Facts and assumptions:

| Item | Value | Status |
|---|---|---|
| Transaction fee | 0.01% of notional per fill | **Confirmed** by the trader (primary net figure) |
| Contract | unit_contract_value 1.0, quanto multiplier 1.0, linear (not inverse), USDT-settled → 1 lot = 1 troy oz, notional in USDT, point-lots = USDT | CoinDCX public instrument API, read 2026-10-11; not reconciled with a real fill |
| Listed fee | maker_fee = taker_fee = 0.0118 (%) | CoinDCX public instrument API; that it is 0.01% + 18% GST is **an interpretation**, reported as a second column |
| Slippage | +0.05 / +0.10 / +0.25 points per lot per fill | **Assumed** — sensitivity columns only, never in the primary net |
| Funding (every 4 h) | — | Not modelled |
| INR | — | Not claimed (USDT→INR 102 is illustrative) |

The cost models of plans v1/v2 (Cost A/B) were assumptions; their stored results are kept unchanged.

**Phase 1.** Every Batch 1 and Batch 2 configuration is re-run exactly as defined; its closed-trade count and gross
P&L must equal the stored report (else the run stops), then the plan v3 costs are applied.

**Phase 2 — exit management** (registered in the registry before running). Identical entries for all: v1.0 signals,
E1/E2/E3 0.30 at 0/−3/−6, Fixed 10.00 initial stop. Engine semantics as in plan v2 (frozen reference, bookings % of
the original filled quantity rounded down, D1). Signals are identical; the trades taken can differ, because a trade
that exits earlier frees the one-position slot sooner.

| Id | Exit rules |
|---|---|
| `x_base` | v1.0: +5 books 30%, stop → −5 · +10 books 30%, stop → +5 · +15 closes the rest |
| `x_be5` | as v1.0, but the stop moves to the entry (reference 0.00) after +5 |
| `x_book5_be` | +5 books 50% and the stop moves to the entry · +10 books 25%, stop → +5 · +15 closes the last 25% |
| `x_book10` | as v1.0, but +10 books 50% · +15 closes the last 20% |
| `x_runner_trail` | as v1.0 up to +15; the last 40% then runs until a completed 15-minute close across EMA5 against the trade, or the +5 stop (Trail) |
| `x_runner_ema_pre15` | **not run**: a runner exiting on a completed-candle EMA5 cross *before* +15 cannot be expressed — the canonical engine checks EMA5 only after TP2. Building it would be a second exit engine (needs approval) |

### Plan v3 results (2026-10-11, development period — screening, not proof)

Run: `storage/bot-backtest/experiments/plan3_20261011_232951/` (`report.txt`, `recost.csv`, `exits.csv`,
`metrics.json`, `plan.json`, `preservation.json`). All 53 earlier report files byte-identical before and after;
registry 53 → 86 lines (5 registrations before any run, 1 not-run record, 22 recalculations, 5 exit results).

**Phase 1.** Every one of the 22 configurations reproduced its stored gross P&L and closed-trade count exactly. With
the confirmed 0.01% fee (about 0.40 points per lot per fill at these prices, ≈ 0.6 per trade on average) every
configuration is still net negative; the two with positive gross results stay negative:
`s_trail` gross +45.52 → net −305.01 (−0.532 per trade, PF 0.83), `s_m1_be` +13.58 → −416.83. v1.0: −343.43 →
−834.34 (−1.056 per trade). The listed 0.0118% fee and any slippage only lower these further.

**Phase 2** (v1.0 entries, Fixed 10.00):

| Id | Closed | Win | Gross | Fees | Net | Net / trade | PF | Avg win / loss (net) | Max DD | Streak |
|---|---|---|---|---|---|---|---|---|---|---|
| x_base | 790 | 42.7% | −343.43 | −490.91 | −834.34 | −1.056 | 0.62 | +4.03 / −4.84 | −849.65 | 8 |
| x_be5 | 817 | 65.4% | −299.11 | −504.06 | −803.17 | −0.983 | 0.59 | +2.19 / −6.66 | −818.17 | 6 |
| x_book5_be | 817 | 66.6% | −287.78 | −504.06 | −791.83 | −0.969 | 0.59 | +2.11 / −6.97 | −802.69 | 6 |
| x_book10 | 790 | 42.7% | −360.63 | −490.92 | −851.54 | −1.078 | 0.61 | +3.98 / −4.84 | −866.25 | 8 |
| x_runner_trail | 654 | 43.6% | −287.68 | −404.12 | −691.80 | −1.058 | 0.61 | +3.85 / −4.85 | −719.58 | 8 |

Moving the stop to the entry after +5.00 lifts the win rate to 65–67% by turning reversals into small wins, while the
average loss grows; net expectancy improves by less than 0.1 point per trade and stays negative. No exit variant
reaches a positive gross result on v1.0's entries.

### Owner request — net break-even stop after +5 (2026-10-12, `x_net_be`, development)

After a live trade where the remaining 70% was stopped at reference −5 after +5 booked, the owner asked for a stop
that never gives back more than the +5 booking: stop = reference − 5.00 × 30 / 70 = **reference − 2.14** (the same for
any filled quantity). Registered and run on v1.0 entries (registry batch `owner_net_be`, not saved as a rulebook):
790→800 closed, gross win 65.1%, gross −321.09 (v1.0 −343.43, `x_be5` −299.11), net 0.01% −817.38. It protects the
trades that reach +5; the loss is made on trades that never reach +5. Not adopted; v1.0 unchanged.

## Plan v4 — combined RRR candidate (plan hash `289e22428735`, fixed before running)

Owner request 2026-10-12: combine the components that helped individually — **E1 only** (no averaging down),
**EMA5 retest** entry filter, **structural** stop, **Trail** after TP2 — as `c_combo`, with one ablation per
component (`c_ladder` restores E2/E3, `c_no_ema` drops the filter, `c_no_trail` uses Close All). Control: plan v2's
`s_control` (re-run; must equal its stored gross). Criteria: plan v2's seven, values unchanged, except the
conservative cost — **0.01% + 0.10 points per lot per fill** (fixed in the plan before running; plan v2's 0.05% +
0.25 is still reported). Code: `backtest/experiment_plan_v4.py`, `experiment_plan4_run.py`, `experiment_cli plan4`.

### Plan v4 results (2026-10-12, development period — screening, not proof)

Run: `storage/bot-backtest/experiments/plan4_20261012_092445/`. Prior records byte-identical; the control reproduced.

| Id | Closed | Win | Gross | Gross / lot | Fees | Net 0.01% | Net / lot | PF | Max DD | Promoted |
|---|---|---|---|---|---|---|---|---|---|---|
| s_control | 677 | 58.9% | −96.85 | −0.221 | −417.67 | −514.51 | −1.173 | 0.78 | −654.61 | control |
| **c_combo** | 450 | 60.2% | **+34.68** | +0.257 | −128.15 | −93.47 | −0.692 | 0.86 | −134.11 | no (3,4,5,6,7) |
| **c_ladder** | 461 | 58.8% | **+208.28** | **+0.701** | −283.18 | **−74.91** | **−0.252** | 0.95 | −174.37 | no (3,4,5,6,7) |
| c_no_ema | 549 | 58.7% | −48.91 | −0.297 | −156.61 | −205.51 | −1.248 | 0.77 | −251.38 | no |
| c_no_trail | 531 | 60.8% | +20.00 | +0.126 | −151.56 | −131.56 | −0.826 | 0.85 | −220.97 | no |

Findings:
- **EMA5 retest + structural stop + Trail together give the best gross edge so far** (`c_ladder` +0.70 per lot; the
  earlier best, `s_trail`, was +0.08 per trade). Removing the EMA filter or the trail removes most of it.
- **E1 only does not help in this combination**: it lowers fees but cuts the gross edge from +0.70 to +0.26 per lot.
  With the EMA retest entry and the structural stop (E2/E3 above the swing low), averaging adds to winners too.
- **Nothing is net positive.** `c_ladder` needs ≈ +0.95 gross per lot to cover 0.01% fees and is at +0.70; its
  improvement over the control is not statistically meaningful (z +0.93, need 1.96), its expectancy lower bound is
  negative, and one month carries 53% of the gross. No candidate is promoted; validation and the holdout were not run.

## Plan v5 — exit changes on `c_ladder` (plan hash `edb5754ad7e7`, fixed before running)

Owner request 2026-10-12. Base: plan v4's `c_ladder` (EMA5 retest + structural stop + Trail, E1/E2/E3), re-run and
required to equal its stored gross. One change each, chosen from c_ladder's exit breakdown (Trail EMA5 exits +15.8
gross per lot; trades stopped after +5 −2.9 per lot) — session / side / weekday slices were deliberately not used:
`d_runner` (+5 books 15% instead of 30%), `d_net_be` (stop after +5 = reference − 2.14), `d_both` (both). Criteria,
costs and control are plan v4's. Code: `backtest/experiment_plan_v5.py`, `experiment_plan5_run.py`,
`experiment_cli plan5`.

### Plan v5 results (2026-10-12, development period — screening, not proof)

Run: `storage/bot-backtest/experiments/plan5_20261012_094541/`. Prior records byte-identical; s_control and c_ladder
reproduced.

| Id | Closed | Gross win | Gross | Gross / lot | Net 0.01% | Net / lot | PF | Max DD | Promoted |
|---|---|---|---|---|---|---|---|---|---|
| c_ladder (reference) | 461 | 58.8% | +208.28 | **+0.701** | −74.91 | −0.252 | 0.95 | −174.37 | — |
| d_runner | 461 | 58.8% | +199.78 | +0.673 | −83.41 | −0.281 | 0.95 | −201.99 | no (3,4,5,6,7) |
| d_net_be | 489 | 86.3% | +181.56 | +0.576 | −118.60 | −0.377 | 0.91 | −206.16 | no (3,4,5,6) |
| d_both | 489 | 52.1% | +138.65 | +0.440 | −161.51 | −0.513 | 0.89 | −245.61 | no (3,4,5,6,7) |

Findings:
- **Neither exit change adds edge; both lower it.** Booking less at +5 gives bigger wins but also bigger losses (the
  extra runner share is stopped more often than it trails); the −2.14 stop turns reversals into ~0 trades but cuts
  trades that would have recovered to TP1/Trail (28 more trades, −26.72 gross).
- `d_net_be` is the only configuration so far that passes criterion 7 (no outlier / single-month dependence: 42% best
  month) — it is smoother, not more profitable.
- `d_both` is not a net break-even stop: −2.14 matches a 30% booking; with 15% booked the matching stop would be
  −0.88. It was run as registered.
- c_ladder remains the best gross configuration (+0.70 per lot vs ≈ +0.95 needed). The gap is not closed by exits;
  the remaining levers are entry selection (to be pre-registered, then confirmed on the validation period) or
  accepting that this signal family does not cover a 0.01% fee at this size.

## Diagnostic — structure-confirmation lag (2026-10-12, exploratory, **not a strategy candidate**)

Owner question: on 12 October the trader read a bearish progression from 08:00 while the structure engine said
TRANSITION until 09:15. How long is that lag, how often does it happen, and would a faster confirmation have improved
net results after fees? **Measured only** — no rule changed, no threshold tuned, nothing promoted, activated or carried
to validation. Registered in `registry.jsonl` as `batch: diag_structure_lag`, `kind: exploratory_diagnostic`,
`candidate: false`.

Identity: dataset `fc03190649f0` · rulebook v1.0 `4f12017437a9` · definition hash `815707812697` · development period
(start → 2026-06-24; validation and the sealed holdout not read) · Fixed stop · TP2 Close All · costs plan v3+
(primary fee 0.01% per fill; conservative 0.01% + slip 0.10). Code: `backtest/diagnostic_structure_lag.py`,
`experiment_cli structure-lag --case <coindcx.json>`; tests: `tests/test_xau_diagnostic_structure_lag.py`.

Definitions (fixed in the module before it ran; all read with the engine's own swing, structure and level functions):
- **Early read (bearish)** at a completed candle, no later candle used: the engine's latest confirmed swing high is
  lower than the one before it; the close is below EMA5 and EMA5 is lower than one candle earlier; the candle's high
  and low are both lower than the previous candle's. Bullish is the mirror image.
- **Lag**: for each change of the engine's structure direction into BEARISH (BULLISH) after a stretch with no
  direction, candles from the first early read in that stretch to the engine's confirmation. A stretch with an early
  read that turns the other way is a false start. A data gap ends a stretch.
- **Variant A** (early read): when the engine's structure has no direction, an early read gives it one.
- **Variant B** (swing confirmation 1): swings confirmed by 1 candle each side instead of 2 — structure, support /
  resistance (Rule 5 room) and the structural stop all follow. Every other rule unchanged in both variants.

### Results

Run: `storage/bot-backtest/experiments/diag_structure_lag_20261012_133922/` (`report.txt`, `definition.json`,
`variants.csv`, `results.json`, `per_candle.jsonl` — every evaluable development candle with its early read and each
variant's direction and signal, `case_20261012.csv` + the recorded CoinDCX response, `preservation.json`). Prior
records byte-identical; registry only appended (102 → 110 lines); the unchanged engine reproduced the stored Batch 1
base (790 closed, −343.4256 gross).

**12 October case** (live CoinDCX fetch 12:59, not the dataset):

| Time | What the candles showed | Engine |
|---|---|---|
| 08:00 | 4218.38 (07:30) confirmed as a lower high than 4222.58; close below a falling EMA5; lower high and lower low — first bearish early read | TRANSITION (lows still 4193.35 → 4205.82, a higher low) |
| 08:15–08:45 | three more lower-high / lower-low candles, EMA5 falling | TRANSITION — a staircase forms no swing low (one needs 2 later higher lows), and no close fell below 4205.82 |
| 09:00–09:15 | pullback (higher highs, higher lows) | 09:15: 4205.30 (08:45) confirmed, 0.52 under 4205.82 → **LH/LL** |

- **Lag: 5 candles** (08:00 → 09:15); 3 from the third consecutive lower candle. By the classic break of the higher
  low (first close below 4205.82, 09:30) the engine was one candle early.
- **Rule 5 would still have blocked it.** Under variant A, every bearish candle with sellers in control and the close
  below EMA5 — 08:15, 08:30, 09:15, 09:30, 10:00, 10:15, 10:30, 10:45, 11:30 — is WAIT on room (< 10.00 to the
  nearest swing low). No variant produced a signal from 08:00.

**How often (development period):**

| | Bearish | Bullish |
|---|---|---|
| Engine confirmations after a no-direction stretch | 533 | 559 |
| …led by an early read | 148 (28%) | 164 (29%) |
| Lag (candles) | median 2 · mean 3.86 | median 2 · mean 3.2 |
| Lag histogram 1/2/3/4/5/6/7/8/9+ | 37/42/21/5/5/11/2/9/16 | 51/39/26/15/7/9/2/3/12 |
| False starts (stretch with an early read that turned the other way) | 120 of 268 | 121 of 285 |

**Faster confirmation (sequential Ladder Backtest, closed trades):**

| Variant | Closed | Win | Gross | Net 0.01% | Net / trade | Net 0.01% + slip 0.10 |
|---|---|---|---|---|---|---|
| base (v1.0) | 790 | 42.7% | −343.43 | −834.34 | −1.056 | −937.60 |
| A early read | 833 | 43.0% | −333.11 | −852.00 | −1.023 | −961.08 |
| B swing confirmation 1 | 657 | 41.1% | −381.49 | −791.60 | −1.205 | −878.00 |

Findings:
- **Neither variant improved net results after fees.** A adds 43 trades at about break-even gross, so its net is
  lower; B is worse per trade, and its smaller total loss comes only from fewer trades.
- The lag is real and mechanical — confirmed swings cannot form inside an uninterrupted staircase — but it occurs in
  under a third of confirmations, is about 2 candles at the median, and an early read turns the other way about 45%
  of the time.
- Like the Rule 5 count of the same day, structure timing is not where the missing edge is.

Caveats: exploratory; two variants and one definition, fixed before the run but written after looking at 12 October
(so that day is not evidence for them); development period only; slippage assumed; the case day's early candles have
a shorter history behind them than the 299-candle replay window. An earlier ad-hoc version of these numbers in
conversation counted one still-open trade and capped lags at 9 — the recorded figures above supersede it.

## Diagnostic — Rule 5 room to opposing structure (2026-10-12, exploratory, **not a strategy candidate**)

Owner request: count every setup that Rule 5 alone blocks, describe what those setups did, and test three Rule 5
hypotheses defined before they ran. Research only — v1.0 unchanged, nothing promoted or activated. Registered as
`batch: diag_rule5_room`, `kind: exploratory_diagnostic`, `candidate: false`; all five variants registered before any
evaluation. Identity: dataset `fc03190649f0` · rulebook v1.0 `4f12017437a9` · definition hash `25df9bc77ae5` ·
development period (start → 2026-06-24; validation and the sealed holdout not read) · Fixed stop · TP2 Close All ·
room 10.00. Code: `backtest/diagnostic_rule5_room.py`, `experiment_cli rule5-room --case <history.json>`; tests:
`tests/test_xau_diagnostic_rule5_room.py`. Run: `storage/bot-backtest/experiments/diag_rule5_room_20261012_142332/`
(`report.txt`, `definition.json`, `setups.jsonl` — one record per blocked setup, `phase_a_summary.json`,
`variants.csv`, `results.json` — metrics and every sequential trade, `case_20261012_history.json` +
`case_20261012.json`, `preservation.json`). Registry appended 110 → 122 lines, prior records byte-identical, base
reproduced Batch 1 (790 closed, −343.4256 gross).

**Definitions (fixed before running; decision-time candles only; the only threshold is the rulebook's own room):**
- *Blocked by Rule 5 alone*: the engine says WAIT, and the same facts with both opposing levels set to "none in
  lookback" give BUY/SELL (Rules 1–4 and 6 pass).
- *Candidate levels*: the engine's own (confirmed swings within the 96-candle lookback, opposing side of the close).
- *Reaction*: support — highest high after the swing low, until a later candle closes below it, minus the low;
  resistance mirrored. *Significant*: reaction ≥ `min_room` (10.00). *Broken*: a later candle closed through it
  (the engine's own break: a close beyond the swing).
- **H1**: the nearest opposing level blocks only if significant. **H2**: room to the nearest significant level
  (minor levels skipped). **H3**: room to the nearest unbroken level. No qualifying level → "none in lookback", the
  engine's breakout / breakdown case. **R5_off**: reference only (Rule 5 lifted), not a hypothesis.
- *False entry*: closed at the initial stop without reaching +5.00.

Limitations: reaction can only grow with time, so a just-confirmed swing is usually minor (an age effect built into
the definition); other significance measures (higher-order swings, touch counts) were not tried, to avoid a
definition search. Room UNCLEAR never occurred in development, so every Phase A setup is room NO.

### Phase A — the 1,975 setups Rule 5 alone blocked (of 13,924 evaluable candles; each run on its own)

| Group | Setups | Gross win | +5 / +10 / +15 reached | False entry | Level touched | Gross / trade | Net / trade (0.01%) | MFE / MAE |
|---|---|---|---|---|---|---|---|---|
| All | 1,975 | 48.8% | 70% / 49% / 24% | 30.0% | 78% | −0.06 | −0.64 | 8.51 / 6.77 |
| BUY | 1,033 | 45.0% | 68% / 45% / 22% | 32.2% | 76% | −0.40 | −0.99 | 8.07 / 6.98 |
| SELL | 942 | 52.9% | 72% / 53% / 27% | 27.5% | 81% | +0.33 | −0.25 | 9.00 / 6.53 |
| Nearest level significant | 1,371 | 48.4% | 71% / 48% / 25% | 28.7% | 74% | +0.04 | −0.55 | 8.58 / 6.76 |
| Nearest level minor | 604 | 49.7% | 67% / 50% / 23% | 32.9% | 88% | −0.27 | −0.86 | 8.36 / 6.77 |
| Nearest level broken | 796 | 46.0% | 68% / 46% / 20% | 32.2% | 81% | −0.38 | −0.98 | 7.96 / 7.05 |
| Nearest level unbroken | 1,179 | 50.6% | 72% / 51% / 27% | 28.5% | 77% | +0.16 | −0.41 | 8.88 / 6.58 |
| SELL, passes H2 | 134 | 72.7% | 84% / 73% / 29% | 15.9% | 90% | +1.53 | +1.02 | 10.72 / 4.93 |
| BUY, passes H2 | 136 | 44.9% | 63% / 45% / 26% | 37.5% | 82% | −0.71 | −1.30 | 7.88 / 7.01 |

Gross win rate equals "+10 reached" by construction: under the v1.0 ladder a trade is gross-positive only once +10
is reached (after +5 the stop sits at reference − 5). Setups overlap in time, so the totals are not a P&L.

### Phase C — sequential Ladder Backtest (closed trades; net = confirmed 0.01% fee)

| Variant | Signals | Closed | Gross win | Gross | Net 0.01% | Net / trade | PF | Max DD | False entries | Mean MAE |
|---|---|---|---|---|---|---|---|---|---|---|
| base (v1.0) | 1,060 | 790 | 42.7% | −343.43 | −834.34 | −1.056 | 0.62 | −849.65 | 263 | 7.81 |
| R5_off (reference) | 3,035 | 1,623 | 45.6% | −249.75 | −1,232.45 | −0.759 | 0.70 | −1,289.67 | 493 | 7.33 |
| H1 significant nearest | 1,664 | 906 | 42.5% | −429.17 | −991.48 | −1.094 | 0.61 | −1,014.34 | 301 | 7.75 |
| H2 next significant | 1,330 | 811 | 42.9% | −323.02 | −825.87 | −1.018 | 0.63 | −838.15 | 267 | 7.75 |
| H3 unbroken | 1,392 | 1,039 | 43.8% | −374.08 | −1,017.01 | −0.979 | 0.64 | −1,058.22 | 340 | 7.61 |

Assumed slippage, reported separately (net with 0.01% + slip 0.05 / 0.10 / 0.25): base −885.97 / −937.60 /
−1,092.49; R5_off −1,335.50 / −1,438.55 / −1,747.70; H1 −1,050.79 / −1,110.10 / −1,288.03; H2 −878.79 / −931.71 /
−1,090.47; H3 −1,084.45 / −1,151.89 / −1,354.21.

Net per trade by development third (0.01%): base −1.41 / −1.27 / −0.44; H1 −1.28 / −1.22 / −0.80; H2 −1.37 / −1.16 /
−0.50; H3 −1.13 / −1.40 / −0.34.

Findings:
- **No hypothesis produces a usable edge; every variant stays clearly net negative after the 0.01% fee.**
- **H1 and H3 lose more than v1.0 in total** (H1 −157.14, H3 −182.67 net). H3 is slightly better per trade but takes
  249 more trades.
- **H2 is ahead of v1.0 by a negligible amount** (+8.47 net over 811 trades). It adds 35 trades worth +21.90 gross
  (about the fee) and displaces 13; it is better in two development thirds and worse in the third. Not evidence of an
  edge; not carried forward.
- In Phase A the only pocket with a positive net per trade is **SELL setups that H2 would pass** (134 setups, +1.02
  net per trade, 16% false entries) — the same SELL/BUY asymmetry seen before, too small and too regime-exposed
  (January–June 2026) to act on without a pre-registered test on the validation period.
- Lifting Rule 5 entirely (R5_off) raises the gross win rate but loses more in total: Rule 5 mostly limits how many
  trades are taken rather than separating good trades from bad.

### 12 October on the canonical sequential one-minute engine

Recorded CoinDCX 15m + 1m history, 8 October 00:00 → 12 October 14:22 IST (`case_20261012_history.json`; all 56
candles of the day parity-verified and evaluable). Rule 5 alone blocked: 06:15 BUY (room 1.81), 07:15 BUY (6.19),
07:30 BUY (4.90), and SELL at 09:15, 09:30, 10:00, 10:15, 10:30, 10:45, 11:30, 13:15 (rooms 0.17–5.39).

| Variant | Trades (sequential, gross point-lots) |
|---|---|
| base, H2 | 06:00 BUY → Milestone 2 stop (+3.90); 13:30 SELL still open at the end of the data |
| H1, H3 | 06:00 BUY (+3.90); **09:30 SELL @ 4203.59 → TP2 Close All 11:01 (+3.15)**; 13:30 SELL open |
| R5_off | 06:00 BUY (+3.90); 07:15 BUY → initial stop (−6.30); 09:15 SELL → TP2 Close All (+3.15); 10:30 SELL → M1 stop (−0.60); 11:30 SELL open |

The move was catchable by H1/H3 from 09:30 (gross, before fees) but not by H2 (the supports at 4205.82 and 4198.20
were significant); lifting Rule 5 would also have taken the losing 07:15 BUY. One day — not evidence.

## Diagnostic — v1.0 on other timeframes (2026-10-12, exploratory, **not a strategy candidate**)

Owner question: would the same strategy behave differently on 3m, 5m, 1h or 4h candles? Step 1 of the agreed plan —
research only: no rulebook, coach, simulator or live change. Registered as `batch: diag_timeframe`,
`kind: exploratory_diagnostic`, `candidate: false`; all nine configurations registered before anything was built.
Identity: dataset `fc03190649f0` · rulebook v1.0 `4f12017437a9` · definition hash `679fa090b73a` · development
period (start → 2026-06-24; validation and the sealed holdout not read) · Fixed stop · TP2 Close All. Code:
`backtest/diagnostic_timeframe.py`, `experiment_cli timeframe`; tests: `tests/test_xau_diagnostic_timeframe.py`.
Run: `storage/bot-backtest/experiments/diag_timeframe_20261012_145844/` (`report.txt`, `definition.json`,
`variants.csv`, `results.json` — metrics and every trade in real time, `preservation.json`). Registry appended
122 → 141 lines, prior records byte-identical.

**Method (no production code changed).** Each timeframe is built from the dataset's verified one-minute bars
(midnight-aligned buckets; an incomplete bucket is dropped, never bridged), then its time axis is rescaled linearly
onto the 15-minute grid (`synthetic = origin + (real − origin) × 15 / timeframe`) so the canonical `prepare` → six-rule
replay → ladder engine → metrics run unchanged. At 15 minutes the mapping is the identity, and the run is refused
unless it reproduces the canonical base — it did (790 closed, −343.4256 gross; trade-for-trade on the synthetic test
world). Everything the engine counts in candles stays in candles: EMA5, swing confirmation, the 96-candle level
lookback, the 299-candle window, the 1,344-candle replay limit. Fill sub-bars: 1h / 4h step through 15 sub-bars of 4 /
16 minutes; 3m / 5m use their real minutes then flat bars at the close.

**Variants (fixed before the run):** v1.0 distances unchanged, and v1.0 distances × √(timeframe / 15) — room, initial
stop, E2/E3 offsets, milestones and milestone stops, rounded to 0.01 (3m ×0.447, 5m ×0.577, 1h ×2, 4h ×4). For
information only, the observed median candle-range ratios to 15m were 0.41 / 0.55 / 2.14 / 4.73 (√-time: 0.45 / 0.58 /
2 / 4) — not used to choose anything.

### Results (closed trades; net = confirmed 0.01% fee)

| Config | Room / stop / +15 | Closed | Gross win | Gross / trade | Net 0.01% | Net / trade | PF | Max DD | Net, slip 0.10 (assumed) |
|---|---|---|---|---|---|---|---|---|---|
| 3m v1.0 | 10 / 10 / 15 | 1,848 | 46.7% | −0.12 | −1,353.72 | −0.73 | 0.72 | −1,369.64 | −1,591.86 |
| 3m scaled | 4.47 / 4.47 / 6.71 | 4,026 | 44.9% | −0.19 | −3,277.55 | −0.81 | 0.46 | −3,282.20 | −3,808.97 |
| 5m v1.0 | 10 / 10 / 15 | 1,450 | 47.5% | +0.01 | −833.56 | −0.57 | 0.76 | −847.80 | −1,012.18 |
| 5m scaled | 5.77 / 5.77 / 8.66 | 2,404 | 46.2% | −0.15 | −1,821.67 | −0.76 | 0.55 | −1,826.41 | −2,128.21 |
| **15m v1.0 (baseline)** | 10 / 10 / 15 | 790 | 42.7% | −0.43 | −834.34 | −1.06 | 0.62 | −849.65 | −937.60 |
| 1h v1.0 | 10 / 10 / 15 | 289 | 48.8% | +0.16 | −127.32 | −0.44 | 0.82 | −159.56 | −163.98 |
| 1h scaled | 20 / 20 / 30 | 171 | 52.1% | +0.43 | −25.95 | −0.15 | 0.96 | −105.88 | −46.77 |
| 4h v1.0 | 10 / 10 / 15 | 25 | 60.0% | +0.95 | +9.45 | +0.38 | 1.16 | −23.27 | +6.27 |
| 4h scaled | 40 / 40 / 60 | 14 | 57.1% | +1.25 | +10.46 | +0.75 | 1.11 | −34.67 | +8.90 |

Uncertainty (95% interval of gross per trade): 5m v1.0 −0.24 … +0.26; 1h v1.0 −0.41 … +0.73; 1h scaled −1.03 … +1.88;
4h v1.0 −1.27 … +3.18; 4h scaled −7.63 … +10.13. Net per trade by development third: 1h v1.0 −0.98 / +0.06 / −0.29;
1h scaled −0.33 / −0.20 / +0.13; 4h has **no trades in the first third** (the 299-candle window needs ~50 days of 4h
history, so its first trade is 2026-03-12) and 14 + 11 / 9 + 5 trades in the other two.

Findings:
- **Gross edge improves as the timeframe grows** (gross per trade −0.12 → +0.01 → −0.43 → +0.16 / +0.43 → +0.95 /
  +1.25), and fewer, larger trades pay the per-fill fee far less often — the fee is the same per trade whatever the
  target.
- **Shorter timeframes are worse, not better.** 3m and 5m take 2–5× the trades; scaling the distances down makes it
  much worse (the fee eats a 6.71 or 8.66 target).
- **1h scaled is the closest to break-even with a usable sample** (171 trades, −0.15 net per trade, PF 0.96, positive
  in one third) — still net negative, and its gross-per-trade interval spans zero.
- **4h is net positive but is not evidence:** 25 and 14 trades, none in the first third, every interval wide and
  including zero. It is reported, not promoted.
- No configuration qualifies under the plan criteria (minimum 200 closed trades, 2 of 3 positive thirds, …). The
  direction worth a **pre-registered** next step, if any, is 1h (scaled) and 4h on a longer history — the 4h sample
  can only grow with more data, not with more testing on this period.

Caveats: lookbacks are counted in candles (4h: 16-day level lookback, 224-day replay limit; 3m: 4.8 hours and 2.8
days); 1h / 4h fills use 4- / 16-minute sub-bars, so more trades take the adverse-first ambiguity path (4h v1.0: 7 of
25); 3m / 5m pad with flat bars at the close; 1-minute candles are not run (no finer data); nine configurations on
one period — expect at least one to look good by chance.
