# EMA20 Reclaim, Pullback & Break (5M scalp) — research report (30 Nov 2026)

Rule and pass line: `PREREGISTRATION.md` (committed `1c1e8034` before any result). Development data only; sealed data
**not opened**. Scripts in `scripts/`, all 163 configurations in `results/attempts.csv`.

## Verdict in one line

**Rule 0.1 fails on all six markets; no variant passes the full pass line.** It is a much healthier trade than the
EMA 5/9 hammer (fees are small, holds are 30–50 minutes), but before fees it is close to break-even. **One candidate
is worth your decision: crude with an EMA50 trend filter** — profitable in every neighbouring timeframe and EMA length,
but not yet distinguishable from luck on four months of data.

## 1 · Rule 0.1 as pre-registered (5M, development)

| Market | Trades | Win % | PF net | PF gross | Fees / gross | Net without best 3 | 4M / 6M gross PF | Pass |
|---|---:|---:|---:|---:|---:|---:|---|---|
| gold | 429 | 32.4 | 0.89 | 1.06 | 9 % | −595 pts | 1.30 / 1.17 | no |
| silver | 499 | 33.5 | 0.90 | 1.05 | 8 % | −20.5 pts | 0.98 / 1.01 | no |
| **crude** | 376 | 35.6 | **0.99** | **1.15** | 8 % | −11.0 pts | 1.09 / 1.13 | no |
| natural gas | 250 | 30.4 | 0.57 | 0.78 | 17 % | −1.4 pts | 0.82 / 0.75 | no |
| bitcoin | 1051 | 31.0 | 0.47 | 0.93 | 36 % | — | 1.02 / 0.97 | no |
| ether | 1131 | 31.8 | 0.56 | 0.97 | 30 % | — | 1.06 / 0.97 | no |

At 1:2 the break-even win rate before fees is 33.3 %; the rule wins 30–36 %. On every market it fails "beats random"
(the same entries with a coin-flip side do as well).

**Compared with the hammer:** trades last 30–50 minutes instead of one candle, and fees take 8–17 % of the gross on
the metals and energy instead of 30–65 %. The stop below the reclaim candle gives the trade room. What is missing is
direction: the pattern alone does not tell up from down.

## 2 · Variants, one at a time (102 runs, all markets, 5M)

Reward 1 / 1.5 / 3 · stop at the lowest of C0–C2 · arm only after C2 · order valid to C4 / C5 · C1 high when both
red · stricter reclaim (C0 opens at or below the EMA) · min risk 2 / 4 / 8 × cost · 1H EMA20 trend · EMA50 trend
(5M, close on the trade's side and rising with it) · buys only · sells only.

Net PF ≥ 1.0 only in 8 of 102, and only on gold, silver and crude. The best by far:

| Crude, rule 0.1 + EMA50 trend | Value | Pass line |
|---|---|---|
| Trades | 188 (89 buys, 99 sells) | ≥ 100 ✓ |
| Win % | 38.3 | |
| PF net / gross | **1.22** / 1.43 | ≥ 1.20 ✓ |
| Net, 4 months | +10.3 crude points (risk ≈ 0.38 a trade); worst drawdown −8.5 | |
| Thirds | +5.1 / +1.4 / +3.8 | ≥ 2 positive ✓ (all 3) |
| Without the best 3 trades | +1.4 | > 0 ✓ |
| Buys / sells | PF 1.24 / 1.21 | both positive |
| Average net R | −0.008 | > 0 ✗ (by a hair) |
| Random control 95th % PF | 1.36 (14.5 % of random seeds do as well) | ✗ |

## 3 · Is crude + EMA50 real? Mixed evidence

**For:** unlike the hammer's gold 3M island, its neighbourhood holds.

| Crude + EMA50 | 4M | **5M** | 6M | 10M | EMA18 | EMA21 | EMA25 |
|---|---:|---:|---:|---:|---:|---:|---:|
| PF net | 1.11 | **1.22** | 1.37 | 1.17 | 1.16 | 1.24 | 1.30 |
| PF gross | 1.31 | 1.43 | 1.57 | 1.29 | 1.36 | 1.44 | 1.54 |
| Trades | 218 | 188 | 162 | 92 | 194 | 184 | 173 |

And the exploratory study (`results/diagnostics.md`, 3,736 trades) shows the EMA50 trend helps on **all four**
CME-type markets, not only crude (gross R per trade, with vs against the trend): gold −0.01 vs −0.12, silver +0.04 vs
−0.03, crude +0.18 vs −0.02, natgas +0.07 vs −0.23. On crypto it does nothing.

**Against:** found after ~170 configurations; 188 trades is a small sample, so the random noise band is wide; on gold,
silver and natgas the filter improves the rule but not enough to beat fees; the average net R is ≈ 0.

**Trader's read:** a trend filter making a pullback-in-trend entry better is the most ordinary, most believable
finding there is — this is what "buy the pullback in an uptrend" means. That it shows on all four commodity markets
makes it more credible than a one-market accident. But the edge on crude is thin (≈ +0.05 crude points a trade
after fees) and four months cannot prove it.

## 4 · Other exploratory notes (not results)

- Pooled over all markets, every feature is ≈ 0 R before fees except the trend split above.
- Very small stops (risk < 1 ATR or < 1.4 × cost) lose most; the minimum-risk filter helps but does not turn a market
  positive.
- The "off" session (outside Asia / London / New York) is the worst session pooled over all markets (net −0.92 R a trade).

## 5 · Owner's choice (doc 81 §3)

1. **Recommended: freeze "crude + EMA50 trend" as version 0.2 and test it once on crude's sealed data**
   (1 Aug → 3 Nov 2026, about 3 months, never read). Pre-registered pass line, one run, no changes afterwards. If it
   passes: paper on the Strategies page; if not: delete. This needs your yes (PREREGISTRATION §2).
2. **Archive** (keep the branch, as the hammer).
3. **Delete.**

## Files

| File | What |
|---|---|
| `scripts/load.py` | 1M caches (read-only), market hours (CME calendar), timeframe candles, costs, periods |
| `scripts/engine.py` | rule and 1M walk; `Params()` = rule 0.1 |
| `scripts/metrics.py` | measures, same-risk random control, pass line, attempt log |
| `scripts/run_v01.py`, `run_ofat.py`, `run_neighbours.py`, `diagnose.py` | the four stages |
| `results/attempts.csv` | all 163 configurations |
| `results/*_log.txt`, `*.json` | full results incl. by side / session / month |
| `results/diagnostics.md`, `diag_trades.csv` | the exploratory study |

Run with the hammer study's venv (`/tmp/hammer-venv`: numpy + tzdata on Python 3.15).

## 8 · One-shot sealed test of crude v0.2 (30 Nov 2026) — FAIL

Owner: "Yes run it". Pre-registered in `SEALED_TEST_v0.2.md` (commit `da34092f`) before the data was read; one run
(`scripts/run_sealed.py`, `results/sealed_v02.json`). Crude, entries 1 Aug → 3 Nov 2026.

| | Development (1 Apr – 1 Aug) | **Sealed (1 Aug – 3 Nov)** | Pass line |
|---|---:|---:|---|
| Trades | 188 | **112** | ≥ 60 ✓ |
| Win % | 38.3 | **37.5** | |
| PF before fees | 1.43 | **1.18** | |
| PF after fees | 1.22 | **0.98** | ≥ 1.10 ✗ |
| Net points | +10.27 | **−0.53** | > 0 ✗ |
| Worst drawdown | −8.50 | −4.96 | |
| Random control 95th % PF | 1.36 | 1.13 (18 % of random runs do as well) | |

Months: Aug +1.00 (PF 1.16), Sep +0.70 (1.07), Oct −1.16 (0.88). Buys +1.24, sells −1.78. Sessions flipped: Asia,
which carried development (+9.69), lost (−0.86); New York, flat in development, made +2.58 — the session split was
noise, as flagged.

**Read:** the win rate held (37.5 % vs 38.3 %) and the result before fees stayed positive (PF 1.18), so there may be a
small real tilt from the trend filter — but it shrank, and after fees it is break-even. v0.2 fails its pre-registered
line; by the plan the recommendation is **delete** (doc 81 §6), and the sealed crude data is now used.
