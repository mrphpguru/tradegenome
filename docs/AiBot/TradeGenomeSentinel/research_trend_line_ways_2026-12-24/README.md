# Trend line: break, comes back, bounce, side by side (TODO PA-6)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "follow one by one", swing
size 5 ("Go with B"). Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

| Way | The start |
|---|---|
| `break` | a 15M candle closes across a line of 2 or more touches |
| `retest` | after that break price comes back to the line and a candle closes away again |
| `bounce` | price touches a line that holds and a candle closes away from it |

The fourth way, direction only, is not a start. It is tested as a check on top of each way (`side_1h`).

**Base version, the only one that can pass** (same for all three ways): 15M, swing 5, wicks, 2+ touches, sloping and flat
lines, first close; Monday to Friday, all hours, at most 3 trades a day one after another; in at the close; stop at the
last swing of the move, at least 1 ATR(14) away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, to see whether a result is an island. They can never be picked as the winner:
`side_1h` (1H trend line on the trade's side), `tf_30m`, `swing_3`, `target_3r`, `stop_line` (stop at the line, at least
1 ATR away).

Three ways × six versions × four markets = 72 runs. Twelve of them (the base) decide.

## Data, dates, costs

- Markets: gold `xau`, silver `xag`, crude `cl`, natural gas `natgas`: CoinDCX 1-minute candles in the T40's store.
- **Development:** the market's first day of data to 23 Oct 2026. Halves = the middle of that span.
- **Sealed:** 24 Oct to 23 Dec 2026 (IST days). The development command never loads these candles.
- Costs, on every trade (`bench.cost_pts`): gold 0.01 % a fill, the others 0.0118 % a fill, plus 0.002 % slippage.
  **Funding is not counted**; it is named beside every result.
- Two controls, 1,000 runs each: `flip` = the same entries, stop distance and target with a coin-flip side (this tests the
  line's direction); `random` = a random minute and side with the same risk (`bench.random_runs`, base only).

## Pass line (development), all of it

1. 60 trades or more.
2. Net R after costs above 0, and still above 0 with costs doubled.
3. Both halves above 0.
4. Above 0 without its three best trades.
5. Beats 99 % of `random` and 95 % of `flip` (strict, because twelve versions are tried).
6. At least 3 of its 5 neighbours above 0.

Passing all six = **candidate**. A candidate gets ONE sealed run: 15 trades or more, net above 0 after costs, and ahead of
80 % of `flip`. No candidate = no sealed run, and the sealed months stay closed.

## Known before the test (not clean)

- Gold is not fresh. Run 49 (draft 56: break, stop at the line with no smallest distance, 1H side check, one trade a day)
  already ran over 9 Jan to 23 Dec, the sealed months included: 122 trades, −₹21,378 after costs. A sealed gold `break`
  result is therefore weaker evidence than the others.
- Swing size 5 was picked by the owner from pictures of gold lines in the development months.
- The November study (`gold-trendline-research`, other line rules) found sloped lines lose on gold, and no edge on silver,
  natural gas or crude.

## Run (T40, read-only on the database, one at a time)

`scripts/run.py dev <market>` writes `results/dev_<market>.json`; `scripts/run.py report` prints the table;
`scripts/run.py sealed <market> <way>` refuses anything that is not a candidate, and refuses a second run.
Every run is reported, losers included.

---

# Development results (24 Dec 2026, T40; the text above is unchanged)

Judged by the pass line above, **before** the sealed run. Full table: `scripts/run.py report`.

| Base, net R after costs | gold | silver | crude | natural gas |
|---|---|---|---|---|
| break | **+42.5** (450 trades) | +24.9 (450) | +5.7 (339) | −24.1 (351) |
| retest | −43.3 (202) | −16.8 (198) | −16.8 (130) | +8.0 (132) |
| bounce | −37.5 (448) | −49.0 (407) | −20.7 (288) | −8.4 (275) |

- **Gold break is the only candidate.** It meets line 6 at the minimum: `side_1h` +17.4, `tf_30m` +12.5 and `target_3r` +78.2 are above 0;
  `swing_3` −42.2 and `stop_line` −48.9 are two failed neighbours, and the line allows two. So `swing_3` is a neighbour failure, not a
  failure of the version. It is a real warning: the result depends on the swing size the owner picked from gold pictures.
- **Silver break failed** (98.2 against 99 on `random`). The line is not moved, so its sealed months stay closed.
- Retest and bounce failed on every market.
- `target_3r` is higher than the base on gold and silver, but a neighbour can't be picked. It would need a new pre-registration on new data.
- Of gold's +42.5 R, sells made 34.9 and buys 7.6. Per trade: +0.09 R. Worst fall: 19.7 R. Funding is not counted.

The one sealed run is gold `break`, base version. Its pass: 15 trades or more, net above 0 after costs, ahead of 80 % of `flip`. These
months are not fresh for gold break (run 49, see above).

# Sealed run (24 Dec 2026): gold break FAILED

24 Oct to 23 Dec 2026, once: 83 trades, 33.7 % won, **−5.54 R after costs** (−1.66 R before them), profit factor 0.90, halves −9.53 and
+3.99, ahead of 21.4 % of `flip` (80 needed) and 34.8 % of `random`.

**Result: no trend line way passes as a strategy on its own.** These two months are used up: gold break is not tuned on them.
The 1H trend line side check was only a neighbour here and lifted no way to a pass, so its use as a filter beside other rules is
open, not shown. Any new version (3 R, for example) needs its own pre-registration and new months.
