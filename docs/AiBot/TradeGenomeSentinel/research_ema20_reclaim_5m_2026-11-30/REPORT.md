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

## 9 · All data to 27 Nov + trailing exits (30 Nov 2026, EXPLORATORY)

Owner: "check in full data till yesterday, and check if we trail how it performs". Plan `TRAIL_PLAN.md` (commit
`887965be`, before the run); `scripts/trail.py`, `results/trail_all_to_20261129.json`, `results/trail_log.txt`.
Crude 1M = cache + live recorder (3 Nov → 27 Nov 21:59 UTC, the last market minute before the weekend; every minute
present). v0.2 entries; only the exit changes. Parity: T0 reproduces development (188, +10.27) and sealed (112, −0.53).

| Exit | All: trades | Win % | PF net | Net pts | Worst DD | Without best 3 | Random share ≥ | Dev PF | Sealed PF | **Forward 3–27 Nov** |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|
| T0 · 2R (v0.2) | 330 | 38.5 | 1.15 | +11.4 | −8.5 | +2.6 | 7.5 % | 1.22 | 0.98 | 30 tr, PF 1.30, +1.70 |
| **T3 · 3R target** | 314 | 32.5 | **1.37** | **+30.7** | **−6.9** | **+17.3** | **1.5 %** | 1.45 | **1.21** | 25 tr, PF 1.48, +2.72 |
| **C5 · 5M candle trail** | 359 | 48.5 | 1.19 | +12.0 | −7.7 | +2.9 | 1.5 % | 1.14 | **1.18** | 33 tr, PF 1.57, +2.96 |
| B · R-steps, no target | 347 | 28.5 | 1.19 | +12.4 | −8.5 | −0.6 | 3.5 % | 1.21 | 1.12 | 33 tr, PF 1.32, +1.74 |
| C15 · 15M candle trail | 357 | 37.8 | 1.25 | +17.5 | −11.8 | −7.9 | 3.0 % | 1.37 | 1.03 | 33 tr, PF 1.18, +0.94 |
| E · EMA20 close after +1R | 360 | 28.3 | 1.21 | +14.4 | −16.0 | −11.4 | 2.5 % | 1.31 | 1.03 | 33 tr, PF 1.05, +0.27 |
| B2 · break-even at +1R, 2R | 352 | 29.0 | 1.09 | +6.0 | −7.7 | −2.5 | 7.0 % | 1.12 | 0.98 | 33 tr, PF 1.28, +1.54 |
| D · 1R behind best | 370 | 34.1 | 1.07 | +3.7 | −6.1 | −6.7 | 11 % | 1.09 | 1.05 | 33 tr, PF 1.00, 0.00 |

Months, net points (all data): **T3** Apr +12.1 · May +1.8 · Jun +6.6 · Jul +1.7 · Aug +4.4 · Sep −0.2 · Oct +2.6 ·
Nov +1.6 (7 of 8 positive). **C5** +4.9 · +0.9 · −1.3 · +1.0 · +4.4 · −0.6 · +0.8 · +1.9 (6 of 8). C15 and E get
almost everything from April (+20, +22) and fail without their best 3 trades.

**Read (exploratory):**
- The forward weeks (3–27 Nov, never read before) are positive for v0.2 as it is (30 trades, PF 1.30) — small sample.
- **Letting winners run is what helps**, not tightening the stop: a 3R target (T3) is the strongest on every measure
  and positive in development, sealed and forward. The 5M candle trail (C5) is the steadiest (48 % won) and also
  positive in all three. Break-even moves (B2) and a tight trail (D) cut winners and do worst — as in doc 64.
- Caveats: 8 exits on reused data (dev + sealed); forward is only 25–33 trades. T3 and C5 are candidates to watch
  forward, not proven rules. Next honest step = a forward paper record, no money.

## 10 · Deep study: winners that turned into losers, then 14,028 combinations (30 Nov 2026, EXPLORATORY)

Owner: "Not satisfied… analyse all win trades converted into loss, try to learn, try permutations and combinations."
Plan `DEEP_PLAN.md` (`711ab762`). Scripts `deep_paths.py`, `deep_grid.py`, `deep_final.py`; results
`results/deep_paths.md|csv`, `deep_grid.md|json`, `deep_final.json`.

### What the paths say (380 entries, 1 Apr – 27 Nov)

| Losers at 2R (228) | Trades | Median best move | Peak at | Stopped after |
|---|---:|---:|---:|---:|
| Never reached +0.5R ("wrong from the start") | 126 (55 %) | +0.18R | minute 1 | 14 min |
| Reached +0.5…1R | 53 | +0.67R | 7 min | 27 min |
| **Were ≥ +1R, then stopped ("converted")** | 49 (21 %) | +1.38R | 31 min | 74 min |
| Winners (2R) | 151 | **+4.96R** | **230 min** | — |

1. Most losers were never winners — no exit can save them; only the entry can.
2. Winners first dip ≈ −0.46R, then run ≈ 5R over ≈ 4 hours. Break-even moves, half booking, time stops and tight
   trails cut exactly those winners: in the grid every "protect" device lowers the result **in both halves**.
3. The chance of reaching +xR before the stop gives expected R (before fees) +0.06 at 1R, +0.19 at 2R, +0.30 at 3R,
   **+0.34 at 4R**, +0.18 at 5R.
4. Winners vs losers at entry: the **move into the reclaim over the last 2 hours** (prior run, in the trade's
   direction) is 1.31 ATR for winners vs 0.79–0.84 for losers. Losers are mostly reclaims that try to turn a falling
   market; winners are dips **inside a move that is already going our way**.

### Walk-forward grid (A = Apr–Jul, B = Aug–27 Nov)

8 targets × 4 break-even × 8 trails × 3 half-bookings × 4 time stops (2,004 exits) × 7 filters. Exit rankings agree
between halves (rank correlation 0.55–0.78), so the exit lesson is real structure: **wide target, no protection**.
Of the filters, only **prior run** helps in both halves; EMA gap and IST hours look good on A and fade on B (overfit).

### Finalists, one trade at a time (all data)

| Version | Trades | Win % | PF net (gross) | Net pts | Worst DD | Without best 3 | PF A / B | Random share ≥ |
|---|---:|---:|---|---:|---:|---:|---|---:|
| v0.2 (2R) | 331 | 38.4 | 1.13 (1.34) | +10.4 | −8.5 | +2.2 | 1.20 / 1.04 | 10.5 % |
| v0.2 + 4R | 300 | 26.7 | 1.40 (1.61) | +33.7 | −6.6 | +18.6 | 1.52 / 1.22 | 1.5 % |
| prior ≥ 0.5 ATR, 4R | 206 | 29.1 | 1.50 (1.72) | +29.3 | −6.3 | +15.0 | 1.64 / 1.31 | 1.0 % |
| **prior ≥ 0.75 ATR, 4R** | **189** | **31.2** | **1.64 (1.88)** | **+33.2** | **−5.5** | **+18.9** | **1.80 / 1.42** | **1.5 %** |
| prior ≥ 1.0 ATR, 4R | 168 | 29.8 | 1.56 (1.79) | +26.6 | −7.3 | +12.3 | 1.72 / 1.35 | 2.5 % |
| prior ≥ 0.75 ATR, 5R | 187 | 26.2 | 1.63 (1.86) | +33.8 | −8.5 | +15.9 | 1.67 / 1.56 | 2.5 % |
| prior ≥ 1.5 ATR, 4R | 132 | 28.0 | 1.49 (1.69) | +18.9 | −7.0 | +4.6 | 1.82 / 1.07 | 5 % |

Plateau: prior run 0.5–1.0 ATR × target 3–5R is positive in both halves everywhere (1.5 ATR starts to fade on B).
**Candidate v0.3** = v0.2 entries + "the close of C0 is ≥ 0.75 ATR beyond the close 24 candles (2 h) earlier, in the
trade's direction" + target 4R, no break-even, no trail. Months: Apr +11.6 · May +3.9 · Jun +3.8 · Jul +4.6 ·
Aug +6.7 · Sep −2.5 · Oct +1.6 · Nov +3.8 (7 of 8 positive; v0.2: 5 of 8, tiny).

**Honest limits:** the prior-run threshold was found by looking at all data (Part 1) before the folds, and ~14,000
combinations were scored, so B is not a clean test. The plateau and the trader logic (buy dips in a move, let winners
run) are what make it believable. Proof can only come from data nobody has seen: **crude from 30 Nov on**, as a
pre-registered forward paper record (no money).

## 11 · Drill (30 Nov 2026): replication, cost stress, entry quality — `DRILL_PLAN.md` (`fa148cb8`)

| Market (development) | v0.2 net PF | v0.3 net PF | v0.3 gross PF |
|---|---:|---:|---:|
| gold | 0.85 | 0.48 | 0.56 |
| silver | 0.90 | 0.90 | 1.03 |
| natural gas | 0.60 | 0.80 | 1.05 |
| bitcoin | 0.45 | 0.64 | 1.05 |
| ether | 0.53 | 0.74 | 1.14 |

**Replication FAILS** (pre-registered: better on ≥ 4 of 5 ✓ 4/5; PF ≥ 1.10 on ≥ 3 of 5 ✗ 0/5). Wide target travels
(gross up on natgas, BTC, ETH); the prior-run filter does not (gold, silver worse). Cost stress on crude: v0.3 PF 1.64
→ 1.34 at 3 × slippage + 1 tick; v0.2 1.13 → 0.95. Entry quality: "wrong from the start" is not predictable at entry;
only the 15M EMA50 trend and "not after a chasing candle" agree in both crude halves (`results/drill_entry_features.md`).
All findings: `LEARNINGS.md`. Scripts `drill_replicate.py`, `drill_crude.py`, `simcore.py`.

## 12 · Trade management on crude (30 Nov 2026, EXPLORATORY) — `MANAGE_PLAN.md` (`c141bce8`)

Owner: "can we manage so that we minimise SL hits, or moving to BE, or any idea." 380 v0.2 entries (and the v0.3
subset), each rule vs its baseline in both halves; `scripts/manage.py`, `manage_final.py`; `results/manage.md|json`,
`manage_final_log.txt`.

| Management (4R target, all entries) | R saved on losers | R given up on winners | Verdict |
|---|---:|---:|---|
| Break-even at +1R (touch) | +95 | −139 | worse |
| Break-even at +1R after a 5M close | +76 | −107 | worse |
| Soft BE: +1R → stop −0.5R | +48 | −77 | worse |
| BE at +1R after 60 min | +71 | −91 | worse |
| 5M structure trail from +1R | +98 | −136 | worse |
| Book ⅓ at +2R | +46 | −68 | worse |
| Exit if a 5M close back beyond EMA20 in the first 2 candles | +9 | 0 | better, both halves |
| No progress after 60 min → exit | +16 | −6 | better, both halves |

One trade at a time, v0.3 entries:

| Version | Trades | Win % | PF | Net | Worst DD | Full stops | PF A / B | Random share ≥ |
|---|---:|---:|---:|---:|---:|---:|---|---:|
| v0.3 (4R, no management) | 189 | 31.2 | 1.64 | +33.2 | −5.5 | 68.8 % | 1.80 / 1.42 | 1.5 % |
| **+ no progress 30 min → stop −0.5R** | 193 | 30.6 | **1.78** | **+37.9** | **−5.0** | 69.4 % | **1.85 / 1.67** | **0.5 %** |
| + no progress 60 min → exit | 193 | 32.6 | 1.73 | +34.4 | −5.3 | 62.2 % | 1.77 / 1.67 | 0.5 % |
| + both (EMA20 first 2 + no progress 30 min) | 193 | 30.6 | 1.82 | +38.9 | −4.8 | 61.7 % | 1.89 / 1.71 | 13.5 % |

Neighbours: no-progress 30–60 min and EMA20 window 1–3 candles all PF 1.69–1.82; 20 min drops to 1.56; target 5R
1.83, 3R 1.58. **Read:** break-even is the wrong tool for this entry; the right tool is giving a trade a deadline to
start working (no progress) — it cuts stop hits on the trades that were wrong from the start while leaving winners
their room. Crude-only and exploratory (v0.3's entry filter did not replicate on other markets, §11).

## 13 · Wait, then enter (30 Nov 2026, EXPLORATORY) — `WAIT_PLAN.md` (`ed470b8f`)

Owner: "More than half the losers go wrong from the first minute — why not wait, then enter?" Same setups, same stop,
target kept at the original 4R price; `scripts/wait.py`, `wait_final.py`; `results/wait.md|json`, `wait_final_log.txt`.

| v0.3 setups, one trade at a time | Trades | Win % | PF | Net | PF A / B | Worst DD | Full stops | Avg win / loss |
|---|---:|---:|---:|---:|---|---:|---:|---|
| Enter at the break | 189 | 31.2 | 1.64 | +33.2 | 1.80 / 1.42 | −5.5 | 69 % | +1.45 / −0.40 |
| Enter at the break + no-progress 30 min | 193 | 30.6 | 1.78 | +37.9 | 1.85 / 1.67 | −5.0 | 69 % | +1.47 / −0.36 |
| Wait +0.25R | 158 | 37.3 | 1.65 | +31.0 | 1.77 / 1.47 | −5.8 | 63 % | |
| Wait +0.5R | 130 | 44.6 | 1.74 | +30.9 | 1.79 / 1.68 | −4.6 | 55 % | |
| **Wait +0.75R** | **111** | **52.3** | **2.02** | **+34.3** | **2.20 / 1.77** | **−3.7** | **48 %** | +1.17 / −0.64 |
| Wait +1.0R | 96 | 58.3 | 1.90 | +26.8 | 1.99 / 1.79 | −3.4 | 42 % | |
| Wait for a 5M close beyond + no-progress 30 min | 140 | 38.6 | 1.88 | +32.5 | 1.99 / 1.69 | −4.8 | 61 % | |
| Wait 15 min | 86 | 51.2 | 2.23 | +29.4 | 2.61 / 1.80 | −4.6 | 49 % | (10 / 20 min: 1.82 / 1.64, unstable) |

On all v0.2 setups the same pattern: PF 1.40 → 1.55 at +0.75R, net +33.7 → +32.9, DD −6.6 → −5.0, full stops
73 % → 55 %. Re-measuring the target from the later entry (4R of the larger risk) is worse in every case.

**Read:** waiting for +0.5–0.75R does exactly what the owner expected — the "wrong from the start" trades never
fill and stop-outs fall from ~70 % to ~50 % — but it makes about the same money with fewer, larger-risk trades. Its
value is a smoother record (higher PF, smaller drawdown, fewer fees), not a bigger one. Crude-only, exploratory.
