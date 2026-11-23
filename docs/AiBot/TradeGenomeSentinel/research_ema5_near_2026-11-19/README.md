# Research · EMA5 near misses (19 Nov 2026)

Branch `exp/ema5-near`, worktree `../tg-ema5-near`. Research only: no Sentinel code, rule or alert changes.

## 1 · The question

The owner (19 Nov 2026), on a Telegram message such as:

> ⚪ NOT A SETUP SILVER: EMA5 near miss — SELL would be ready, but the 15:48 gap was 0.02, under the 0.03 filter …
> Result recorded only

asked: "research what all these alerts did — if we had taken those trades, what would have happened?"

A near miss is the full EMA5 setup, ready to trade, refused for one reason only: the gap at the start of the chain was
under the filter (`min_gap`) but above the near-miss level (`near_min`). The study therefore asks whether the gap
filter earns what it refuses.

## 2 · Method (approved by the owner before any result was read)

- **Part A: the live record.** Every near miss the live loop messaged and followed: `alerts/<market>/state.json`
  `ema5.near`, with exactly the results the loop recorded. Beside it, the real EMA5 paper trades from the same days.
  Totals by side and by session (doc 76), and every trade listed with a one-click chart link (the message's own "show"
  link, with entry, SL and target drawn).
- **Part B: the engine over history.** The live engine's `scan` runs twice per window: at `min_gap` (current) and at
  `near_min` (lowered). Near misses = lowered minus current, by setup key, which is exactly the loop's `near_view`.
  - Each trade is entered at the entry candle's first-minute open, with the rule's stop and target (rule 0.6: setup
    extreme + buffer, 1R target). If both are hit in the same minute, the stop counts. The market's fee is charged per
    fill. Trades are taken one at a time.
  - Near misses are split by session and by gap size (lower and upper half of the band).
  - Each market is compared with random entries: the same count, each with a side and risk drawn from the near misses,
    1R target, the same fee, 1,000 runs.
- **Markets and windows.**
  - **Gold:** every period (development, validation, holdout). All of them were already used to build EMA5, so gold's
    history is in-sample.
  - **Silver, crude, natural gas, BTC, ETH:** their development period only. The sealed period (1 Aug → forward start)
    is never read.
  - **Every market:** the forward record (from the profile's `forward_from` to the archive's last minute), replayed.
    Forward data is replayable for tracking and is never used to fit a rule.
  - **Values:** gold as live; silver with the engine's own values (doc 78); the others with gold's values times the
    market's volatility ratio, on its tick (as doc 78 made silver's). Where the tick leaves no band between `near_min`
    and `min_gap` (natural gas: both one tick), the market is reported as having no near-miss band.

## 3 · The four tests (fixed before any result was read)

Near misses justify lowering the filter on a market only if **all four** hold:

1. at least **30** near-miss trades in the live record;
2. the live record's near misses are **positive after fees**;
3. they are **not worse per trade** (average R) than the real setups of the same days;
4. in history they are **positive** and **above the 95th percentile of random entries** in every period.

If any test fails, near misses stay as messages only. If all four pass, the change goes to the owner as a new EMA5
version (doc 81). Nothing changes on its own. The report is rerun weekly until each live market has 30 near misses.

## 4 · Files

- `scripts/load.py`: settings, windows, the archive and the live record (read-only; the live tree's engine and database).
- `scripts/live.py` → `results/live.json`: Part A.
- `scripts/study.py` → `results/data.json`: Part B.
- `scripts/build.py` → `results/index.html`: the page, which applies §3.

Rerun everything from the live tree's venv:

```
cd ../tg-ema5-near/docs/AiBot/TradeGenomeSentinel/research_ema5_near_2026-11-19
~/sentinel/tradegenome/bots/.venv/bin/python scripts/live.py
~/sentinel/tradegenome/bots/.venv/bin/python scripts/study.py
~/sentinel/tradegenome/bots/.venv/bin/python scripts/build.py
```

## 5 · Results

See `results/index.html`, which the home page lists. Summary written in §6 after each run.

## 6 · Results, 19 Nov 2026 (first run)

Check: the forward replay reproduces every near miss the live loop recorded, with the same entry and result (gold 25
of 25, silver 3 of 3). Gold has 2 more, on 11 Nov 23:12 and 12 Nov 02:30 IST, which the loop found ~4 h late (it was
down that evening). By design those were messaged but not tracked, since nobody could have acted on them.

| Market | Live record: near misses vs real setups, same days | History (near misses only, R after fees) | Answer |
|---|---|---|---|
| Gold | 27 trades, 10 won / 17 lost, **−9.91R** (−0.37R per trade) vs real 31 trades, +0.24R | dev +1.60 (random pct 64) · validation −11.82 (36) · holdout −7.48 (40); forward replay −11.65 (pct 3) | **Fails** (tests 2, 3, 4) |
| Silver | 4 closed, 2 / 2, −0.15R (1 open) vs real 3, +0.84R | dev −3.76 (34); forward +0.05 | **Fails** (tests 2, 3, 4) |
| Crude | not live | dev **+21.69R on 194 (pct 99)**; forward +6.34 on 28 (pct 79) | History passes; no live record |
| Natural gas | not live | no near-miss band (filter and near level are both one tick) | Nothing to study |
| Bitcoin | not live | dev −109.16 on 282 (pct 40); forward +0.90 | Fails (test 4) |
| Ether | not live | dev −98.43 on 289 (pct 15); forward −1.96 | Fails (test 4) |

**Reading.**
- On gold and silver, where EMA5 is live, the near misses do worse than the setups the filter lets through, live and in
  history alike. The gap filter keeps out trades that lose.
- Crude's development result is the one exception. Five markets were tested, so one landing above the 95th percentile
  by chance is not unlikely (about 1 in 4). It counts only if crude's forward record keeps it up; the weekly rerun
  follows it.
- Nothing changes in Sentinel: near misses stay as messages.

**Correction, 19 Nov evening.** The EMA warm-up first read two days before each window. On a market with a sealed
period, that touched sealed days before the forward window. The warm-up now never does (`load.minutes`). On rerun,
every history figure above came out the same, and the live-record check still passes.

Live record at the rerun:
- **Gold:** 28 near misses, 11 won / 17 lost, −9.00R.
- **Silver:** 5 closed, 3 / 2, +0.79R, against real setups +0.84R on 3 trades.

The answers are unchanged.

## 6.1 · Weekly recheck, 23 Nov 2026

**Data source.** Sentinel's old candle table was dropped on 22 Nov, after its history moved into the platform's
one store (`instrument_bars`, proven identical). `load.py` now reads that store. Every development, validation and
holdout figure came out the same as on 19 Nov, which confirms that the data is unchanged. Random percentiles move by a
point or two between runs: they are random draws.

Check: the forward replay reproduces every near miss the live loop recorded: gold 33 of 33, silver 5 of 5. Gold
still has the 2 known late ones, 11 Nov 23:12 and 12 Nov 02:30 IST.

| Market | Live record: near misses vs real setups, same days | Forward replay (near misses) | Tests 1 · 2 · 3 · 4 | Answer |
|---|---|---|---|---|
| Gold | **32 closed** (1 overlaps a real trade), 14 won / 18 lost, **−7.25R** (−0.23R per trade) vs real 38 trades, +4.88R (+0.13R per trade) | 66, −11.23R (pct 5) | **pass** · fail · fail · fail | **Fails, settled** (30+ reached; still losing, worse than real setups) |
| Silver | 5 closed, 3 / 2, **+0.79R** (+0.16R per trade) vs real 6 trades, +1.78R (+0.30R per trade) | 19, −0.05R (pct 42) | fail (5 of 30) · pass · fail · fail | **Fails** (too few; worse per trade; history negative) |
| Crude | no live near-miss record (the live loop tracks gold and silver) | 33, **+7.06R** (pct 82); real setups 30, +4.52R | — · — · — · fail (forward under the 95th pct) | History still positive, not proven |
| Natural gas | — | no near-miss band | — | Nothing to study |
| Bitcoin | — | 16, +2.44R (pct 92) | fail on development (−109.16R) | Fails |
| Ether | — | 20, −3.37R (pct 47) | fail | Fails |

**Reading.**
- Gold has passed 30 live near misses, and they still lose (−7.25R), while the real setups of the same days made
  +4.88R. The gap filter keeps out losing trades on gold; that answer is now settled by the live record too.
- Silver needs ~25 more live near misses before test 1 can pass. So far it is +0.79R, but less per trade than the
  real setups, and its history is negative.
- Crude's forward near misses stay positive (+7.06R on 33), but below the 95th percentile of random entries.
- Nothing changes in Sentinel: near misses stay as messages.
