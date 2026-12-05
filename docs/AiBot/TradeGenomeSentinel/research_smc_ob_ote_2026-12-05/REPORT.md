# SMC sweep → CHoCH → order block + fib zone (15M) — report (2026-12-05)

Rule 0.1 exactly as pre-registered (`PREREGISTRATION.md`, commit e8388d8d, pushed before any result). Development data
only; no sealed minute was read. Scripts: `scripts/engine.py`, `scripts/run_v01.py`; raw numbers `results/v01.json`.
Data identity: NIFTY 50 index 455,783 1M rows (`instrument_bars`, 20 Aug 2021 → 31 Jul 2026, 1,226 trading days,
sha256 of the export 3ffc5069896e…); CoinDCX caches as the EMA20 study.

## Verdict: FAIL — no edge, on every market and every variant that matters

| Market | Trades (OB + HALF) | Win % | Profit factor (net R) | Avg net R | Net R | Random control PF (median / 95th) | 10M / 30M gross PF |
|---|---|---|---|---|---|---|---|
| **NIFTY** (5 years) | 229 | 38.0 | **0.60** | −0.23 | **−52.5** | 0.84 / 1.02 | 0.98 / 0.91 |
| Crude | 68 | 38.2 | 0.77 | −0.14 | −9.7 | 0.81 / 1.28 | 0.76 / 1.23 |
| Gold | 86 | 38.4 | 0.74 | −0.16 | −13.5 | 0.80 / 1.14 | 0.84 / 1.09 |
| Silver | 94 | 39.4 | 0.81 | −0.12 | −11.3 | 0.81 / 1.15 | 1.18 / 0.96 |
| Natural gas | 67 | 38.8 | 0.73 | −0.16 | −10.5 | 0.69 / 1.03 | 1.54 / 0.40 |

Pass-line checks for NIFTY (the only market with ≥ 100 trades): PF ≥ 1.20 ✗ · avg R > 0 ✗ · beats random p95 ✗
(it is **below the random median**) · 2 of 3 thirds positive ✗ (−19.0, −15.6, −18.0) · net without best 3 > 0 ✗ ·
10M and 30M gross PF > 1 ✗. **It lost in every calendar year 2021–2026** (−6.9, −13.4, −7.4, −7.0, −16.2, −1.6 R).

**The order-block question: FAIL.** OB was worse than the plain 50 % fib entry in both NIFTY halves (PF 0.48 vs 0.53,
0.69 vs 0.73) and also on crude, gold and natural gas; better only on silver. The order block made the setup worse.

**The two-target exit:** HALF ≈ T1 ≈ T2 everywhere (T2, the nearest swing high above, is usually just above T1). No
exit choice turns any market positive in a way that survives the checks; the best cells (FIB + T2 on gold, PF 1.06,
125 trades; crude, PF 1.04, 109 trades) are coin-flip level, below the pass line, with a losing third.

## What was learned

1. **The deeper the pullback fill, the worse.** OB fills (top of the OB inside the 50–78.6 % zone, i.e. deeper) won
   38 % against 42–50 % for the 50 % fill, at a similar ~1R first target. A limit that fills deep in the pullback is
   mostly filled by price that is continuing against the trade (adverse selection of limit orders).
2. **Real < random.** On NIFTY the rule's own direction did worse than a coin flip at the same risk (0.60 vs median
   0.84): after a sweep and a CHoCH the 15M pullback continues against the "new" direction more often than not.
3. **Costs are not the reason.** Gross PF before costs is 0.74 on NIFTY; costs take 26 % of gross wins but the setup
   loses before them.
4. **This confirms the earlier removals.** Sweep · Break · Retest (doc 74) and Sweep + shift (doc 80) failed the same
   way; adding the order block and the fib zone (the "textbook" SMC refinements) does not rescue the idea.
5. **Teaching charts are chosen after the fact.** The picture shows two trades where every rule lines up. Over five
   years of NIFTY the same rule found 2,545 sweeps → 686 CHoCHs → 229 filled trades, and lost money on each kind.

Caveat: the picture was NIFTY Midcap; this test used NIFTY 50 (the index Sentinel has), which is the closer liquid
contract to trade. Rule details a reader might set differently (2-candle swings, 12-candle CHoCH window, intraday
exit) were fixed in advance; changing them now would be fitting to the result.

## Next (owner decides, doc 81)

No sealed test (nothing to confirm). Archive (keep branch + worktree) or delete (one register line). Recommendation:
**delete**; the record is this report and the register line.
