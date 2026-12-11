# Asia sweep → 1M shift + FVG (gold) · REPORT, 10 Dec 2026

**Answer: FAIL. No edge on gold or silver.** Owner's YouTube rule (4H box before Asia, sweep, 1M market structure
shift + FVG, entry at the FVG, SL past the sweep, TP 1:3, break-even at 1R), tested exactly as pre-registered
(`PREREGISTRATION.md`, committed before any result), with fees and slippage, against a same-risk coin flip.

## The rule as written (0.1)

| Data | Trades | Won | Net R | PF | Beats random |
|---|---|---|---|---|---|
| Gold development 19 Feb – 24 Jun | 65 | 28 % | +4.3R | 1.12 | 75 % (needed 90 %) |
| Gold, all history 19 Feb – 10 Nov (descriptive, after the fail) | 138 | 24 % | −11.5R | 0.87 | 48 % |
| Silver, all history (descriptive) | 134 | 21 % | −17.4R | 0.78 | 29 % |

Failed the development line (PF < 1.2, < 90 % of random, −4.5R without its best 3 days). A coin flip with the same
entries, stops and targets does as well. Break-even at 1R saved 14.2R and gave up 9.1R in development.

## The best variation (0.2), given its one fair chance

Of 12 pre-set cells (edge / middle × 3 / 5 / 10 min × BE on / off), only "FVG middle, no break-even" was positive
in both halves of development. Frozen as 0.2 (`PREREGISTRATION_2.md`) before any other data was read:

| Data (one look each) | Trades | Won | Net R | PF | Beats random |
|---|---|---|---|---|---|
| Gold development (in-sample) | 60 | 42 % | +19.9R | 1.50 | 94 % |
| Gold validation 24 Jun – 17 Aug | 24 | 21 % | **−10.4R** | 0.53 | 8 % |
| Gold holdout 17 Aug – 10 Nov | 43 | 26 % | **−6.1R** | 0.83 | 29 % |
| Silver development | 78 | 28 % | −6.4R | 0.90 | 40 % |
| Silver sealed 1 Aug – 10 Nov | 44 | 39 % | +12.1R | 1.39 | 86 % |

Fails 3 of 4 checks. The development result was selection luck (lesson 5).

## What it adds to what we knew

- Third sweep-and-shift study with no edge here: SMC OB + fib (5 Dec), Asia sweep → London reversal (8 Dec), and this.
  Whether the sweep reverses is a coin flip on gold; a 1M FVG entry does not change that.
- Buys lost in every run (gold all-history 0.1: sells +11.2R, buys −22.7R), the falling-gold-year pattern seen in doc 105.
- Fees were not the problem: median stop 7.6–9 pts, fees ~7–9 % of the moves.
- Sunday sessions have no 4H box under market hours (CME opens 18:00 NY), so Monday Asia is never traded.

## Every variant (11 Dec, owner: "try all different possibilities")

7,776 pre-registered cells (box 16–20 / 15–20 / 18–20, window to 24:00 / 02:00, swing 2 / 3, FVG in the leg / made by the
shift candle, 15M EMA 200 trend filter, entry edge / middle / far, wait 3 / 5 / 10 min, minimum stop 0 / 3 / 6 × cost,
TP 2 / 3 / 4R, BE on / off). 327 passed development with the random control; the 3 best families **all lost** on the
unseen gold months (−14.2R, −21.4R, −21.7R) and 2 of 3 on silver. Development vs unseen rank agreement −0.06.
`PREREGISTRATION_3.md`, `RESULTS_3.md`. No more grids (pre-registered).

## The MTF bias as filter or confirmation (11 Dec, owner; `PREREGISTRATION_4.md`, `results/bias_test.json`)

Sentinel's own bias-0.1 (4H/1H/30M/15M majority), rebuilt with Sentinel's code (99–100 % label parity with the chart
cache). 15 cells (0.1, 0.2, grid candidates 1–3 × none / filter / confirmation): **all fail**. Filter (skip trades
against the bias) still loses on gold 24 Jun – 10 Nov (−9.1R to −19.2R). Confirmation (only with the bias) leaves
1–8 trades a period: a sweep reversal is almost never with the bias (rule 0.1: 6 with, 34 against, 98 WAIT), because
the sweep runs in the trend's direction and the reversal trades against it.

## Not done

No paper, no Sentinel code (doc 81: the owner chooses archive or delete). Data: repo archive to 10 Nov 2026 (the
T40 MySQL has to 10 Dec; the last month was not read). Scripts: `scripts/run.py <xau|xag> <period> [--rule=0.2]
[--variations]`, about 3 s a run.

## Costs and break-even (11 Dec, owner; `scripts/be_cost.py`, `results/be_cost.json`)

Every result above includes CoinDCX fees (0.01 % a fill, ~0.9 pt a gold round trip) and 0.10 pt slippage on stops and
time exits. Rule 0.1 on all gold: fees 17.7R + slippage 1.7R over 138 trades; before costs it would be +7.9R, after −11.5R.
Break-even variants (moved at +1R, entries unchanged): stop exactly at entry −11.5R (32 exits at −0.15R) · stop covering
costs 0R net −6.4R · locks +0.1R net −6.0R (33 exits; vs no BE it gave up 6 winners worth 16.4R and saved 26 losers worth
32.9R) · locks +0.25R −14.3R (gave up 10 winners) · no BE −22.6R. Every variant loses from 24 Jun on (−13.6R to −22.4R).

## Deep check (11 Dec, owner "it must work, go deep"; `PREREGISTRATION_5.md`, `RESULTS_5.md`)

Audit: data clean (45,360 Asia-hour 1M candles, no gaps or flat candles); engine's conservative choices changed 0 trades;
limit fills are generous. Then 96 cells of readings not tried before (box = the 13–17 NY broker 4H candle, sweep must
close back inside the box, target = the other side of the box, BE lock +0.1R, 1-candle swings). Best 3 in development
(+25 to +43R, PF 1.9–3.3) all lost on unseen gold (−12.6 to −20.1R) and on silver. Every reading wins Feb–Jun and loses
Jul–Oct; the 4H box roughly halved after June (avg 23–49 pt → 15–21 pt).

## Every losing trade (11 Dec, owner; `scripts/loss_study.py`, `PREREGISTRATION_6.md`, `results/grid6_dev.json`)

Rule 0.1, 105 losers of 138: 38 wrong from the start (never +0.3R, stopped after a median 9.5 min), 32 went +0.3 to +1R
then stopped (median 24.5 min), 32 break-even after +1R, 2 time exits. 24 of 71 full stops later reached the 3R target the
same night. No trade fact (box size, box/ATR, stop size, stop/ATR, sweep depth, entry inside the box, entry time, 15M ATR)
pointed the same way in development and later months. Stop test (SL buffer 0 / 0.25 / 0.5 / 1 ATR × target re-measured or
kept × one re-entry after a stop × BE lock or none, 32 cells): 0 development candidates; the best development cell
(0.5 ATR + re-entry + BE lock, +16.4R) made −27.2R in the later months. A wider stop catches the hunted trades but pays
for it on every other trade. Replay page now shows each trade's best point, loser type and what price did after the stop.

## Second sweep, data map, prior-day level (11 Dec; PREREGISTRATION_7, _8, `scripts/daymap.py`)
Second-sweep entry (skip the first setup, trade after its stop): 15–19 dev trades a cell, best +5.8R, fails. Data map: the
16–20 NY box is broken in 98 % of Asia sessions and the other side is reached on 40–60 %, so its "sweep" is normal range.
The prior NY day's high/low (taken on 38–51 % of sessions) as the level: every cell positive Feb–Jun (best +18.7R, PF
3.3) and negative Jul–Nov on gold and silver. Across ~200 cells, every reversal reading flips at the end of June: one
regime change in 10 months of CoinDCX data can't be learned from. Longer gold history (more regimes) is the next need.

## Long history (PREREGISTRATION_9, 11 Dec; `scripts/load_long.py`, `scripts/long.py`, `results/long_xau.json`, `results/long_xag.json`)

**Data: there is no longer history on the T40.** The only 1M gold/silver series in MySQL `instrument_bars` that trade
20:00–04:00 NY are the CoinDCX perpetuals (no CME, OANDA or other 24-hour gold/silver; MCX excluded; the older
`storage/bot-backtest/xau_usdt_1m.json` is the same CoinDCX feed and starts the same minute). One vendor, nothing filled.

| Market | Series | First → last 1M | Market-hour minutes | Missing | Sessions |
|---|---|---|---|---|---|
| Gold | COINDCX:XAUUSDT:PERP (52929) | 9 Jan 2026 10:16 UTC → 10 Dec 23:59 | 330,584 | 0 | 239 (11 Jan – 9 Dec) |
| Silver | COINDCX:XAGUSDT:PERP (52930) | 19 Jan 2026 14:22 UTC → 10 Dec 23:59 | 322,054 | 4 (no gap ≥ 60 min) | 233 |

The DB series equals the repo archive (all but 40 gold / 2 silver minutes identical, small later revisions). So "long"
adds only 9 Jan – 18 Feb and the forward month to what was studied; reproduces 0.1 on 19 Feb – 10 Nov exactly (138 trades,
−11.51R). Costs as load.py (gold 0.01 %/fill, 0.10 slip + buffer; silver 0.0118 %, 0.01, 0.01).

**Q1 across years** (only one calendar year exists, 2026; halves split at 25 Jun gold / 30 Jun silver):

| Rule | Gold n · net R · PF · beats | Gold H1 / H2 | Silver n · net R · PF · beats | Silver H1 / H2 |
|---|---|---|---|---|
| 0.1 | 168 · −3.1 · 0.97 · 60 % | +6.2 / −9.3 | 165 · −23.1 · 0.76 · 28 % | −11.8 / −11.3 |
| 0.2 | 155 · +4.9 · 1.04 · 52 % | +21.3 / −16.4 | 145 · −0.2 · 1.00 · 57 % | −14.3 / +14.2 |
| grid5 #1 | 137 · +25.1 · 1.30 · 78 % | +35.8 / −10.8 | 127 · −7.7 · 0.89 · 63 % | −4.4 / −3.2 |
| P | 72 · −0.4 · 0.99 · 32 % | +12.8 / −13.2 | 73 · −9.3 · 0.75 · 71 % | +2.3 / −11.6 |

No rule beats ≥ 90 % of coin flips; none passes. Exploratory (not a pass line), gold by quarter for grid5 #1: Q1 +7.8,
Q2 +26.8, Q3 −8.8, Q4 −0.7 — the same "wins to June, loses after" shape as before.

**Q2 regime terciles** (trailing 20-session mean of the 20–24 NY range; cuts on the first half: gold 42.7 / 63.0 pt,
silver 1.71 / 2.41). The range fell after June so far that no gold session in H2 is "high" and every silver H2 session is
"low" (sessions low/mid/high H1→H2: gold 33/33/33 → 74/46/0, silver 32/32/32 → 117/0/0). Trades n and net R, H1 | H2:

| Rule | Gold low | Gold mid | Gold high | Silver low |
|---|---|---|---|---|
| 0.1 | 27 +3.5 \| 54 +7.1 | 23 +1.8 \| 34 −16.4 | 18 −3.3 \| 0 | 23 −13.9 \| 84 −11.3 |
| 0.2 | 25 +0.9 \| 47 +1.9 | 21 +12.8 \| 33 −18.2 | 17 +5.4 \| 0 | 21 −22.1 \| 71 +14.2 |
| grid5 #1 | 21 +23.5 \| 42 −9.1 | 16 −4.0 \| 27 −1.7 | 19 +20.7 \| 0 | 19 −1.9 \| 61 −3.2 |
| P | 12 +7.3 \| 26 −4.6 | 6 +5.6 \| 13 −8.6 | 6 +6.0 \| 0 | 12 +4.8 \| 38 −11.6 |

Gold "low range" meets the letter of the line for 0.1 (+10.6R, 81 trades) and 0.2 (+2.8R, 72), but each has under 30
trades in H1 (lesson 4: not read), the "2/3 of years" test is one year, 12 cells were looked at, and silver's low range
loses on the same rules (−25.2R, −8.0R). Not a regime edge.

**Q3 forward month, CoinDCX 11 Nov – 10 Dec 2026** (read once): gold 0.1 15 trades +6.5R (PF 1.83, beats 82 %) · 0.2 13,
+0.1R · grid5 #1 15, +7.7R (PF 1.62, beats 77 %) · P 10, +0.9R. Silver 0.1 16, +1.4R · 0.2 12, +0.2R · grid5 #1 11,
−0.7R · P 8, +0.6R. A good gold month, but 10–16 trades and no rule beats 90 % of coin flips.

**Verdict against PREREGISTRATION_9:** no frozen rule passes. Over the whole series every rule fails the coin-flip bar
(best 78 %), silver does not replicate, and the regime split cannot be tested properly because the market's range moved
out of the first-half terciles. The question the pre-registration asked (more years, more regimes) cannot be answered from
T40 data: the only qualifying series start in January 2026. A real test needs an outside long gold 1M history (e.g. a
broker/CME export, kept as its own series) — the owner's call.

## Bigger candles: 5M and 15M (PREREGISTRATION_10, 11 Dec; `scripts/tf.py`, `results/tf_xau.json`, `results/tf_xag.json`)

Same 4 frozen rules on 1M candles grouped into 5M / 15M (swing 2 candles, wait 5 candles; `engine2.Sess(tf=)`, 1M results
unchanged). Whole CoinDCX series, after fees + slippage. Gold:

| Cell | Trades | Win % | Avg win / loss pt | Avg stop pt | Net R | PF | H1 / H2 | Beats | Silver net R |
|---|---|---|---|---|---|---|---|---|---|
| 0.1 5M | 81 | 30 | +26.4 / −11.3 | 16.7 | −3.5 | 0.92 | −10.8 / +7.3 | 42 % | −1.1 |
| 0.2 5M | 69 | 35 | +25.4 / −13.9 | 15.4 | −7.3 | 0.84 | −12.2 / +4.9 | 48 % | −7.5 |
| **grid5 #1 5M** | **48** | **65** | **+22.6 / −15.8** | **16.7** | **+22.0** | **2.19** | **+17.0 / +5.0** | **99.7 %** | **+2.8** |
| P 5M | 39 | 54 | +23.7 / −13.8 | 17.2 | +7.1 | 1.38 | +5.9 / +1.2 | 75 % | +6.0 |
| 0.1 15M | 38 | 42 | +27.2 / −14.2 | 23.8 | +3.4 | 1.24 | +1.6 / +1.8 | 63 % | −5.4 |
| 0.2 15M | 30 | 50 | +22.6 / −19.0 | 20.8 | +3.3 | 1.22 | −1.6 / +4.9 | 54 % | −9.3 |
| grid5 #1 15M | 13 | 38 | +14.0 / −21.0 | 17.3 | −4.6 | 0.45 | −2.8 / −1.8 | 21 % | −2.2 |
| P 15M | 17 | 59 | +14.5 / −19.9 | 25.9 | +0.1 | 1.01 | −0.5 / +0.6 | 67 % | +4.3 |

Fees fall from ~20R (1M, 0.1) to 4–6R (5M) and ~1–2R (15M). **One cell meets the pass line: grid5 #1 on 5M** (box 13–17
NY, target the other side of the box, FVG middle, BE lock +0.1R): 48 gold trades, +22.0R, without its best 3 still +8.8R,
beats 99.7 % of coin flips, both halves positive, silver +2.8R (39 trades). Exploratory: gold positive in 9 of 12 months
(Jul −2.3, Oct −3.1R), exits 14 target / 16 stop / 10 BE / 8 time, forward month 5 trades +0.4R; silver's months after
June are mostly negative. Cautions: 1 of 8 cells (chance can give one), ~4 trades a month, the H2 margin is small (+5.0R),
and grid5 #1 was chosen on gold Feb–Jun (on 1M). Per the pre-registration: worth a sealed forward test, not yet an edge.

**3M added (owner, 11 Dec, after 5M/15M were read; exploratory, not a pass-line cell).** Gold net R: 0.1 −11.4 (116
trades), 0.2 −32.4 (92), grid5 #1 −4.7 (72, 50 % won, beats 50 %, 4 of 12 months positive), P −1.6 (47). Silver: 0.1
−10.8, 0.2 +3.2, grid5 #1 +9.4 (beats 86 %), P −7.5. Fees 4–11R. **grid5 #1 gold by candle size: 1M +25.1R (beats 78 %),
3M −4.7R, 5M +22.0R (99.7 %), 15M −4.6R** — the 5M pass has losing neighbours on both sides, so it may be luck of the
candle size; that weakens it further. Forward test still the honest next check.

**5M candle start shifted (exploratory, 11 Dec):** grid5 #1 gold with 5M candles starting at :00/:01/:02/:03/:04 past
each 5 minutes: +22.0R (48) · +12.5R (49) · −4.5R (48) · +1.6R (35) · +16.5R (44); average +9.6R, 4 of 5 positive. So
the +22R is the luckiest version; the steady part is nearer +10R over 11 months, and it swings by ~25R on start time alone.

## Crude and natural gas (PREREGISTRATION_10 addendum, 11 Dec; `results/tf_cl.json`, `results/tf_natgas.json`)

CoinDCX CLUSDT / NATGASUSDT, 1 Apr – 10 Dec 2026 (all the history they have), same 4 rules × 1/3/5/15M, costs from
instrument/profile.py. **The one pre-registered question — does grid5 #1 on 5M replicate? — No.** Crude +7.4R (31 trades,
beats 52 %, second half −3.7R); natural gas −9.3R (21 trades, beats 11 %).

| Net R (trades) | 1M | 3M | 5M | 15M |
|---|---|---|---|---|
| Crude 0.1 | −19.3 (106) | −8.4 (78) | +9.4 (54) | −4.6 (26) |
| Crude 0.2 | +13.4 (96) | +2.9 (63) | +2.8 (42) | −2.5 (22) |
| Crude grid5 #1 | −35.0 (74) | −13.1 (47) | +7.4 (31) | −0.7 (6) |
| Crude P | −13.5 (42) | −4.2 (28) | −2.0 (17) | −3.3 (10) |
| Natgas 0.1 | −46.2 (90) | −33.0 (55) | −20.5 (49) | −1.1 (13) |
| Natgas 0.2 | −26.3 (62) | −16.0 (33) | −12.7 (33) | −3.9 (12) |
| Natgas grid5 #1 | −2.4 (45) | −14.0 (23) | −9.3 (21) | +3.2 (10) |
| Natgas P | −6.6 (31) | −3.4 (15) | −5.8 (13) | −0.6 (4) |

Descriptive only (32 cells): no crude or natgas cell beats 90 % of coin flips with ≥ 30 trades (crude 0.1 5M: +9.4R,
beats 88.5 %). Natural gas loses almost everywhere. **Conclusion across 4 markets:** grid5 #1 5M is positive on gold
(+22R; ~+10R averaged over candle start times), silver (+2.8R) and crude (+7.4R), negative on natgas (−9.3R), and beats
random only on gold. Not a general edge; at most a small gold-only one, to be checked forward on paper.
