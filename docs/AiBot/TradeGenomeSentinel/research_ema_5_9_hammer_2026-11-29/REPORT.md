# EMA 5/9 Cross Hammer — research report (29 Nov 2026)

Rule and pass line: `PREREGISTRATION.md` (committed `145c6221` before any result). Development data only; validation,
holdout and sealed data **not opened**. Scripts in `scripts/`, every configuration tried in `results/attempts.csv`.

## Verdict in one line

**No edge. 596 configurations, 6 markets, 1–6M timeframes: none passes.** Before fees the setup is a coin flip; after
fees it loses everywhere. The one bright spot (gold 3M) is three lucky trades.

## 1 · Rule 0.1 as pre-registered (development)

| Market | TF | Trades | Win % | PF net | PF gross | Fees / gross | Random (same risk) median PF | Pass |
|---|---|---:|---:|---:|---:|---:|---:|---|
| gold | 1M | 494 | 25.1 | 0.36 | 1.14 | 65 % | 0.30 | no |
| gold | **3M** | 176 | 36.9 | **1.11** | **2.24** | 33 % | 0.61 | no (PF < 1.2, avg R < 0) |
| gold | 5M | 107 | 29.9 | 0.72 | 1.21 | 28 % | 0.66 | no |
| silver | 1 / 3 / 5M | 643 / 263 / 160 | 24–29 | 0.33 / 0.46 / 0.51 | 0.98 / 0.97 / 0.98 | 36–64 % | ≈ real | no |
| crude | 1 / 3 / 5M | 465 / 170 / 123 | 24–27 | 0.36 / 0.51 / 0.55 | 0.96 / 1.04 / 0.95 | 30–58 % | ≈ real | no |
| natural gas | 1 / 3 / 5M | 164 / 136 / 115 | 17–24 | 0.15 / 0.21 / 0.35 | 1.15 / 1.07 / 1.12 | 67–129 % | ≈ real | no |
| bitcoin | 1 / 3 / 5M | 1102 / 428 / 299 | 5–16 | 0.03 / 0.11 / 0.17 | 0.99 / 0.95 / 1.08 | 116–264 % | ≈ real | no |
| ether | 1 / 3 / 5M | 1187 / 481 / 312 | 8–17 | 0.05 / 0.16 / 0.18 | 1.03 / 1.04 / 0.87 | 97–214 % | ≈ real | no |

**Why it loses:** the median trade lasts **one candle**. A hammer whose body touches the EMA closes *at* the EMA, so
"exit on a close below either EMA" fires almost at once. Trades are tiny, so the fee is a large share of each one
(on crypto more than the whole gross move). Before fees the profit factor is ≈ 1.0 on 17 of 18 cells.

## 2 · Optimising, one factor at a time (522 runs, every market × 1/3/5M)

Window 3/5/10 · wick 1.5/3 · reward 1/1.5/3/none · exit EMA9 / EMA5 / none + hard stop · stop at the hammer end / at
EMA9 · wick touch · break-of-hammer entry · 1H EMA20 trend · EMA50 trend · hammer size vs ATR · minimum risk 2/4/8 ×
cost · buys only · sells only · conservative tie · 5-candle time stop.

- **Nothing passes anywhere.** Outside gold 3M no variant even reaches net PF 1.0 with a usable sample.
- On gold 3M several variants look good (break entry PF 1.58, buys only 1.62, window 3 1.57, risk ≥ 4 × cost PF
  2.7 on 26 trades), but all are on too few trades, fail the random control, or both, and they are all built on the
  gold 3M island below.

## 3 · Data science: what separates winners from losers? (exploratory, 5,914 trades)

Every trade of a wide net (window 10, wick 1.5, all markets, 3M + 5M) with 15 features known at the entry
(`results/diagnostics.md`). Outcome in the market's own ATR, before fees:

| Feature | Gross result per trade across its 5 buckets |
|---|---|
| hammer size, body share, wick shape | −0.04 … +0.03 ATR |
| candles from cross to hammer | −0.04 … +0.05 ATR |
| EMA spread, move into the cross, cross-candle size | −0.03 … +0.03 ATR |
| with / against 1H trend, with / against EMA200 | −0.02 / +0.02 ATR |
| buy vs sell, body colour, which EMA touched | ≈ 0.00 ATR |

**Every bucket of every feature is ≈ 0 before fees.** The hammer at the EMA after a 5/9 cross carries no direction
information on these markets at these speeds. The only things that move the *net* result are volatility (ATR as % of
price) and the London/New York overlap — they don't improve the direction, they only make the fee a smaller share of
the trade.

## 4 · Is gold 3M real? No.

- **Timeframe island:** gold 2M gross PF 1.2, 3M 2.2, **4M 0.84**, 6M 0.92. Silver at 2/3/4/6M: 0.7–1.4, nothing.
  A real edge does not disappear when the candle changes from 3 to 4 minutes (`results/neighbours_log.txt`, 56 runs).
- **Three trades:** the best three of 176 trades (+50, +43, +34 points, March–April) carry the result. Without the
  single best trade net turns negative (PF 0.95); without the best three −90 points (PF 0.71)
  (`results/gold3m_outliers.txt`).
- Months: Feb −7, Mar +25, Apr +53, May −38, Jun 0 points. Buys +70, sells −37.

## 5 · Deviation from the pre-registration (recorded)

The pre-registered random control mirrored the trade to the hammer's *other* end. A hammer has almost no wick there,
so the mirrored trade gets a tiny risk and a very near target, which flatters the control. A second control was added
(random side, **same risk size**, `sym_*` in the results). Both are reported; a pass needs both. It changes no verdict:
nothing came close.

## 6 · What a trader would take from this

1. **The pattern is a coin flip at 1–5M.** Hammer + EMA touch after a 5/9 cross is one of the most common retail
   scalping setups; here it has no direction edge, and 596 attempts could not create one. An exit or filter cannot
   turn a coin flip into an edge, only change how the coin-flip money is spent on fees.
2. **Fees decide scalping on CoinDCX.** A round trip costs ≈ 1.1 gold points (0.01 % a fill + 0.10 slippage) and ≈ 0.12 % of price on crypto. A 1–5M scalp
   needs ≥ 0.3R of gross edge just to break even; no variant shows it.
3. **What works in this repo is slower.** EMA buy 15M and the trendline F1 edge live on 15M. If the owner wants to keep
   the idea, the sensible v0.2 is a **new plan** (doc 81 §2.1): the 5/9 cross as a *15M trend* filter, the hammer
   only as a 3M/5M *pullback entry* in that trend, a hard stop at the hammer end, risk ≥ 4 × cost. That is a different
   rule and needs its own pre-registration.

## 7 · Owner's choice (doc 81 §3)

- **Delete** (recommended): remove branch and worktree, one line in doc 81 §7.
- **Archive:** keep the branch for a v0.2 multi-timeframe plan.
- Go live: not supported by the evidence.

## Files

| File | What |
|---|---|
| `scripts/load.py` | 1M caches (read-only), market hours for metals/energy (CME calendar), timeframe candles, costs, periods |
| `scripts/engine.py` | the rule and the minute-by-minute walk; `Params()` defaults = rule 0.1 |
| `scripts/metrics.py` | measures, both random controls, pass line, attempt log |
| `scripts/run_v01.py`, `run_ofat.py`, `run_neighbours.py`, `diagnose.py` | the four stages |
| `results/attempts.csv` | all 596 configurations with their measures |
| `results/v01_all.json`, `ofat_all.json`, `neighbours.json` | full results incl. by side / session / month |
| `results/diagnostics.md`, `diag_trades.csv` | the exploratory feature study |

Run: a separate venv with numpy (`uv venv -p 3.15 /tmp/hammer-venv && uv pip install numpy tzdata`), then
`/tmp/hammer-venv/bin/python scripts/run_v01.py` etc. Data hashes are in every result row.
