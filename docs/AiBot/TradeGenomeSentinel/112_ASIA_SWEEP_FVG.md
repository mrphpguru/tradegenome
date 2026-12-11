# 112 · Asia sweep FVG 5M — gold (version 1.0)

Status: **live on paper from 11 Dec 2026** (gold only; owner 11 Dec: "Ok let's deploy, and today data you put as paper
live"). Engine `bots/tradegenome_sentinel/alerts/asiafvg.py` (engine name `asiafvg`, registry id `asia-sweep-fvg`).
Research: `strategy_library/entries/asia-sweep-fvg/research/research_asia_sweep_fvg_2026-12-10/` (REPORT.md, the
"Bigger candles: 5M and 15M" section; PREREGISTRATION_10).

## 0 · In one paragraph
Gold's last 4H candle before the daily break (13:00–17:00 New York) is the box. In the Asia hours (20:00–00:00 NY,
06:30–10:30 IST in winter) price often runs past one side of the box and comes back. After the run (the sweep), a 5M
candle closing through the last swing and the gap (FVG) it leaves give a limit order at the gap's middle back toward
the box: SL just beyond the sweep, target the other side of the box, and at +1R the SL locks a small profit.

## 1 · The rules (1.0, frozen)
New York clock (US summer time followed); sessions start Sunday–Thursday evenings; 5M candles of market-hour minutes.
1. **Box**: highest high / lowest low of the 5M candles 13:00–17:00 NY (under 40 candles: no trade).
2. **Sweep** (20:00–00:00 NY): a candle above the box high → look for a SELL; below the box low → a BUY. The extreme
   follows price.
3. **Shift**: a 5M close beyond the last 2-candle swing low (sell) / swing high (buy) formed before the extreme.
4. **FVG**: the newest 3-candle gap between the sweep and the candle after the shift. **Limit at its middle**, valid
   25 minutes; no fill → the next sweep is watched.
5. **SL** = sweep extreme ± 0.10. **Target** = the other side of the box; skip if under 1R, or if the SL is under 3 ×
   the round-trip cost.
6. **+1R**: SL moves to entry + costs + 0.1R. **Exit**: SL, target, or the open of the 04:00 NY candle.
7. One trade a session (the earlier fill of the two sides). Paper 0.40 lots; costs 0.01 % a fill + 0.10 pt slippage on
   stops and time exits.

## 2 · Evidence (research, before going live)
Gold CoinDCX 11 Jan – 10 Dec 2026, after costs: **48 trades, 65 % won, +22.0R, PF 2.19, beats 99.7 % of same-risk coin
flips, halves +17.0R / +5.0R**; silver +2.8R (39). Against it: 3M −4.7R and 15M −4.6R; the 5M candle start moved 1–4
minutes gives +12.5 / −4.5 / +1.6 / +16.5R (average with :00 +9.6R); crude +7.4R (not above random), natgas −9.3R.
Honest expectation: about +1R a month, ~4 trades a month, noisy months. Judged after ~30 closed paper trades.

## 3 · What Sentinel does (code)
- `alerts/asiafvg.py`: line-for-line port of research `engine2.py` (grid5 #1 on 5M); parity on all gold data 48 / 48
  trades, +21.95R (`tests/test_sentinel_asiafvg.py`, baseline `strategies/baselines/asia-sweep-fvg_1.0_xau.json`).
  Only closed 5M candles are read (an unfinished bucket is dropped).
- Alerts (`alerts/__main__.py pass_asiafvg`, one card a session): box ready (17:00 NY) → limit ready (limit, SL, TP,
  valid until) → IN THE TRADE (fill) → +1R move SL → result; no trade is recorded silently.
- Strategies page (registry `asia-sweep-fvg`, paper since 11 Dec IST: the 10 Dec NY session, 06:30–10:30 IST on 11 Dec,
  is the first paper session), Story (sweep, shift, FVG, entry, SL, TP, 1R/2R lines, the moved SL), trade tag "Asia
  sweep FVG 5M", decisions, protect, status, news rule stops.

## 4 · Auto trade
Not automated in 1.0: a resting limit entry, an SL moved at +1R and a 04:00 NY clock exit are not in the auto job.
Paper and by hand only (the cards give the limit, SL, TP and the new SL).

## 5 · Not in 1.0
Silver / crude / natgas (not above random), 3M or 15M candles, bias filter (failed on 1M, PREREGISTRATION_4).
