# Trend Rider — stages 1–2 report (30 Nov 2026)

Plan doc 100 (`79979b62`), pre-registration `PREREGISTRATION.md` (`5557f1c0`, before any data). Development data
only; **sealed data not opened** (no finalist). Scripts `scripts/rider.py`, `run_stage12.py`; results
`results/stage12.json`, `stage12_log.txt`, `attempts.csv` (60 rows).

Note: doc 100 §5 says "12 runs per market"; its table lists 9 variants, so the frozen set is **10 runs per market**
(tr-0.1 + 9). Nothing else was run.

## Verdict

**FAIL. tr-0.1 and all 9 variants fail the pre-registered line on all four CME-type markets (0 of 4 pass in every
run).** By doc 100 §6 there is no finalist and no stage 3.

## tr-0.1 (development)

| Market | Trades | Win % | PF net | PF gross | Net | Half 1 / Half 2 | Without best 3 | Random 95th | Fails |
|---|---:|---:|---:|---:|---:|---|---:|---:|---|
| gold | 79 | 34.2 | 1.20 | 1.38 | +130.5 | +151.5 / −21.0 | −24.4 | 1.39 | random, half 2, best 3 |
| silver | 140 | 26.4 | 0.83 | 0.95 | −7.2 | −2.8 / −4.4 | −13.9 | 1.21 | all |
| crude | 88 | 29.5 | 1.04 | 1.18 | +1.3 | +5.4 / −4.1 | −7.8 | 1.29 | most |
| natural gas | 19 | 15.8 | 0.34 | 0.41 | −0.24 | | | | too few, loses |
| bitcoin | 16 | 31.2 | 1.57 | 1.94 | | | | | too few |
| ether | 25 | 20.0 | 0.58 | 0.71 | | | | | loses |

## The variants, PF net (gold / silver / crude / natgas)

| Variant | gold | silver | crude | natgas | Closest to passing |
|---|---:|---:|---:|---:|---|
| tr-0.1 | 1.20 | 0.83 | 1.04 | 0.34 | |
| trend 1H | 1.25 | 0.71 | 1.17 | 0.53 | |
| trend 15M + 1H | 1.59 (47 tr) | 0.88 | 1.31 (62 tr) | 0.52 | gold: too few trades, half 2 negative |
| confirmation 0 | 0.94 | 0.97 | 0.95 | 0.41 | |
| confirmation 0.75R | 1.25 | 0.57 | 0.53 | 0.45 | |
| **target 3R** | **1.34** | 1.02 | 0.98 | 0.24 | **gold: both halves +, without best 3 +72; fails only random (1.34 vs 1.38)** |
| no target | 1.38 | 1.03 | 0.70 | 0.37 | |
| no deadline | 1.16 | 0.83 | 1.10 | 0.32 | |
| no trend exit | 1.17 | 0.75 | 1.01 | 0.34 | |
| timing 3M | 0.70 | 0.95 | 0.90 | 1.27 (19 tr) | |

## What it taught (exploratory)

1. **The combined lessons did not add up to an edge.** Trend filter + confirmation + wide target + deadline, each
   helpful on crude in the EMA20 study, gave PF ≈ 0.8–1.3 across the CME markets; no market passed.
2. **Crude lessons did not transfer even to crude.** Confirmation +0.75R, the best on crude in the EMA20 study,
   is the worst here on crude (PF 0.53) and silver (0.57). The earlier crude results depended on that study's exact
   entries — more evidence they were partly fitted.
3. **Gold is the one market that responds to the trend filter** (gross PF 1.31–1.81 in every trend-filtered run,
   strongest with 15M + 1H agreeing). Consistent with EMA buy 15M, which already runs live on gold with a trend
   filter. Gold with a 3R target came closest to passing (failed only the random control, 1.34 vs 1.38).
4. **Confirmation helps gold** (+0.5R: PF 1.20 vs 0.94 at the break) but not silver or crude.
5. **The size gates and the established-trend rule leave natural gas and crypto with 10–36 trades** in 4–7 months:
   too few to judge; with the 0.059 % fee, crypto stays out of 5M work.
6. Fees are no longer the problem (6–11 % of gross on metals); the problem is direction.

## Owner's choice (doc 81 §3)

- **Delete** (doc 100 §6 says fail → delete): one line in the doc 81 register, branch and worktree removed.
- **Archive**: keep the branch; the gold finding (trend filter + 3R) could seed a gold-only plan later — it would
  need its own pre-registration, and gold's sealed data (24 Jun → 10 Oct) is still unread for this family.
