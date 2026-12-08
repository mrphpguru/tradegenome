# Asia sweep → London reversal — report (2026-12-08)

Rules, grid and pass line: `PREREGISTRATION.md` (committed b48267a3 before any result). Scripts: `scripts/`
(`run.py <market> development`). Results: `results/<market>_development.json`, page `results/index.html`.

## Answer: FAIL on gold (and as a strategy)

No variant passes the pre-registered line on gold development (19 Feb → 24 Jun 2026, 90 London weekdays). By the
rules, validation, the holdout and paper are not opened. The other markets were run on their development data for
information only; none passes either.

## Gold, in plain words (box 00:00–07:00 London, E1 "back inside", 16:00 exit)

- On 55 of 90 days (61 %) London poked through the Asia high or low before 10:00.
- On 43 of those, price came back inside the box (the "trap"), and we sold or bought.
- Only **10 of the 43 (23 %)** went on to reach the other side of the box. Most fizzled in the middle or went back
  through the sweep.
- Taking the sweep direction did no better than a coin flip: the real trades made −5.4R, all opposite trades −5.1R,
  and the coin-flip control's median was −4.8R (real at the 49th percentile).

## Gold development, the grid

- **Primary** (07:00 · E2 CHoCH · other side · 13:00 · no filter): **6 trades**, too few to judge. The CHoCH entry
  (E2 / E3) rarely triggers before 10:00 (6–11 trades), and when it does the stop is often > 2 ATR away.
- The only family with enough trades is **E1 (back inside)**: 39–46 trades. **All 18 E1 variants without a filter
  lose** (profit factor 0.24–0.97).
- 9 of the 36 variants with ≥ 20 trades are positive; all use the "yesterday's direction" filter (F2) with ~23–29
  trades. The best: 07:00 · E1 · 2R · 16:00 · F2: 23 trades, PF 1.58, +8.0R. It fails test 1 (< 40 trades) and test 3
  (its own random 95th PF 1.62; the selection-adjusted bar 3.22). Its neighbours 06:30 (PF 1.18) and 13:00 exit
  (PF 1.23) are weaker.
- The trend filter F1 (15M EMA200) leaves too few trades to judge anywhere.
- Costs are 10–19 % of the gross move per trade, so they are not what kills it; the direction is.

## Other markets (development only, information)

| Market | Days | E1 · other side · no filter | Anything passing? |
|---|---|---|---|
| Silver | 115 | all 6 lose (PF 0.47–0.88) | no (1 of 48 variants ≥ 20 trades positive) |
| Crude | 85 | **all 6 win** (55 trades, PF 1.39–1.80, +19 to +38R) | no: below the random bar. A coin flip with the same stops and targets made +21.8R (median); the real +37.7R sits at the 80th percentile. Crude's big moves in Apr–Jul paid any wide target. |
| Natural gas | 85 | +0.2 to +10.5R, PF ≤ 1.18 | no |
| Bitcoin | 145 | all lose (−33 to −71R) | no (0 positive) |
| Ether | 145 | all lose (−29 to −37R) | no (0 positive) |

## Notes on the engine (interpretations of the pre-registration)

- With a trend filter, a signal on the blocked side is ignored and the other side may still trade the same day.
- X3: if the entry is already past the box middle, the whole position goes to the other side (as X1).
- The engine was spot-checked by hand on 2–17 Mar (boxes, sweeps, 5M swings) before reading the grid.

## Owner's choice (doc 81 §3)

Delete (owner, 8 Dec: "if it does not make money we delete it") or archive. Crude's result is not an edge by this
test; if wanted, it would be a separately registered new study.

## Where it misses (owner, 8 Dec: "but where it miss") — `scripts/miss.py`

Gold, box 07:00, E1, paths to 16:00 London: 43 trades → **33 stopped** (median 26 min after entry; 25 of them never
got a quarter of the way to the other side; 3 reached the box middle first), **6 reached the other side**, 4 still open
at 16:00 (48–85 % of the way, all closed in profit). (Correction to §"Gold, in plain words": "10 reached the other
side" counted those 4; 6 did.) The other side is a median **7.0 R** away: gold's 2026 Asia box is ≥ 4 ATR on 41 of
43 days, while the stop sits just past the sweep wick. Sells 13/15 stopped, buys 20/28; entries before 08:00 19/24,
08:00–10:00 14/19; box 06:00: 37/46 stopped. The sweep was mostly the start of a real breakout.

## Step 2 · London breakout (PREREGISTRATION_2.md) — gate A not met; one consistent lead

Scripts `scripts/breakout.py`, results `results/bo_<market>_development.json`.

- **Primary** (07:00 · stop order · 1 ATR stop · 3R · with EMA200): 45 trades, PF 0.73, −10.6R. Fails.
- 161 of 216 variants are positive on gold development (in-sample: the rule was shaped by the daily map).
- **Gate A not met by any variant:** the best with ≥ 40 trades (06:00 · K1 · S2 · no target · F1: 53 trades, PF 1.64,
  +25.9R, both halves +) is below the selection-adjusted random bar (2.54) and negative without its best 3 (−6.1R).
- "Yesterday's direction" (F2) looks best on gold (69/72 variants positive) but on ~27 trades, and it does **not**
  replicate: its gold finalists lose on silver, BTC, ETH and are mixed on crude.
- **The lead: break with the 15M EMA200 trend, no target, out at 16:00.** The same family is positive on the
  development data of gold (+25.9R / 53), silver (+20.2R / 61) and crude (+24.4R / 61), across neighbouring stops,
  box ends and entries; flat on ETH (+1.8R), negative on BTC (−3.5R) and natural gas (−65.7R). It wins ~1 in 4 trades
  and lives on a few big days (negative without the best 3 on gold and silver); on silver and crude it sits below its
  plain random 95th percentile.
- By the pre-registration, validation is not opened. The next step (owner's decision): register this one rule as
  step 3 and spend gold's one validation look on it.

## Step 3 · The one rule on gold validation (PREREGISTRATION_3.md, owner "Yes do") — PASSES its line, thinly

Rule: 06:00 box · stop order at the break · only with the 15M EMA200 · stop 1.5 ATR inside the box · no target · out
16:00 London. Gold validation (London days 23 Jun → 14 Aug, 39 weekdays; `results/step3_xau_validation.json`):

- **23 trades, 8 won (35 %), +11.45R, profit factor 1.70** (+$58.90 at 0.4 lot). Pass line: net positive ✓, PF > 1.1 ✓.
- Note: London day 23 Jun starts before 24 Jun 00:00 IST, so its trade (−1.07R) is also in development; without it
  22 trades, +12.5R.
- Thin: first half −1.3R, second half +12.7R; two days (5 Aug +8.9R, 7 Aug +5.9R) carry it; without the best 3 it is
  −7.4R; buys +15.0R on 8, sells −3.6R on 15. Against the same-risk coin flip it sits at the 67th percentile (random
  median +6.9R, 95th PF 2.57): the "let it run till 16:00" shape earns much of it, the direction adds some.
- Next (owner's decision): the holdout one-shot (gold 17 Aug → now, ~75 weekdays) and the silver / crude sealed periods.

## Step 4 · Sealed one-shot + full data (PREREGISTRATION_4.md, owner "Do back test on full data") — `results/step4.json`

| Market | Sealed period (one-shot) | Full data (all periods) |
|---|---|---|
| **Gold** (holdout 17 Aug → 8 Dec) | **50 trades, 30 % won, +12.4R, PF 1.32, +$54 at 0.4 lot** · buys −10.5R, sells +22.9R · random pct 76 · without best 3 −10.4R | **124 trades, +51.9R, PF 1.56, +$216 at 0.4 lot** · worst dip 9.8R, longest losing run 9 · buys −3.9R, sells +55.8R · random pct 97 · without best 3 +16.7R · 7 of 11 months positive |
| Silver (1 Aug →) | 64, −12.2R, PF 0.76 | 125, +8.0R, PF 1.08 |
| Crude (1 Aug →) | 59, +5.3R, PF 1.11 | 120, +29.7R, PF 1.29 |
| Natural gas | 59, +15.0R, PF 1.24 | 123, −50.7R, PF 0.64 |
| Bitcoin | 51, +9.3R, PF 1.18 | 119, +5.8R, PF 1.05 |
| Ether | 56, −33.4R, PF 0.43 | 121, −31.6R, PF 0.72 |

**Against the pass line:** gold holdout **passes** (net positive, PF 1.32 > 1.1). Replication **fails** (needs both silver
and crude positive on their sealed periods; crude +5.3R, silver −12.2R). So: a **gold-only** candidate, not a rule
that works across markets. Gold's money comes from sells in a year when gold fell; buys about break even.
All sealed periods are now used for this rule; from here only forward (paper) data can add evidence.

## Moved to the library (8 Dec 2026, doc 81 §4)

Live as `asia-box-breakout` 1.0 (doc 105). The raw grid outputs (`results/*_development.json`, `results/bo_*.json`,
~18 MB) were left out of main: rebuild them with `scripts/run.py <market> development` and `scripts/breakout.py <market>
development` (they read the database through the live tree).
