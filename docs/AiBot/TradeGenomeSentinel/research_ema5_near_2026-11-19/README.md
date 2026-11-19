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
