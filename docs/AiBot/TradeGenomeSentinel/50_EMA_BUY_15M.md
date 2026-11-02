# 50 · EMA buy 15M — live signals on Sentinel (version 1.0)

Owner 2026-11-01: "please add it to our sentinel in /strategies and in alerts etc as you did previous one". The rule
came out of the buy research in the experiment worktree (branch `exp/ema5-snapback`,
`research_ema_buy_reverse_2026-11-01/REPORT.md` §9–18). Sentinel never places an order: messages state facts.

## 1 · The rule (1.0)

Gold, 15-minute candles of fifteen recorded minutes (spot session only), EMA(34) on the closes.

1. **Gap:** a candle whose high is more than 1 point below the EMA arms a buy (any number of gap candles).
2. **Return:** the first green candle with ≥ 45 % of its body above the EMA. While waiting, a close ≥ 0.25 below the
   last gap candle's low ends the setup.
3. **Confirm:** the next candle closes ≥ 0.35 above the return candle's close, else the setup ends.
4. **Entry:** the open of the candle after the confirm candle (0.40 lots).
5. **Stop:** the lowest low from the first gap candle to the confirm candle − 1. Not below the entry → void.
6. **Skip:** no trade when that stop is more than 4 × ATR below the entry. ATR = mean high − low of the 14 candles up
   to and including the confirm candle.
7. **Exit:** at entry + 1 × risk the stop moves to the entry, then at every 15M close up to the lowest low of the last
   three closed candles (never down); exit when a minute's low reaches it. Stop and 1R in the same minute = the stop.
8. One trade at a time; an ATR-skipped or void setup does not block the next.

Evidence (all in-sample, every stored month shaped the rule): gold 19 Feb – 31 Oct, 87 trades, 55 % won, +$284,
worst month −$12, deepest drop $79. Silver +$336 and natural gas +$98 (gold-equivalent, price-scaled). The live test
from 2 Nov 2026 is the first clean evidence.

## 2 · Code

- `alerts/emabuy.py`: the pure rule. The setup scan is the EMA5 engine's (`ema5.scan` on 15M candles with
  EMA 34; `ema5.m3_candles`, `ema5.ema` and `ema5.scan` take an optional timeframe / smoothing, defaults unchanged),
  so the buy is the exact mirror of the EMA5 sell, as researched. `step_trade` adds the ATR skip and the trail.
  Parity: run over the research data it gives the research's 87 trades, trade for trade.
- `alerts/__main__.py` `pass_emabuy`: reads 7 UTC days of recorded minutes (EMA 34 on 15M needs the warm-up).
  Messages, each once (`state.json` → `emabuy.sent`), a setup seen more than 5 minutes after its candle closed is
  recorded, not pushed:
  - **forming** (return candle closed; the close the confirm candle needs),
  - **setup ready** (entry candle, stop with its size in points and × ATR, 1R; a warning when it is over the ATR
    limit at the confirm close),
  - **skipped** / **void** at the entry,
  - **1R reached** (the stop moved to the entry and now trails),
  - **result** (exit kind, points and $, live score).
  An error in this pass is logged and shown on the page; it never stops the other alerts.
- `alerts/store.py`: settings `settings.emabuy` (on, heads-up, trail, gap, body %, cancel, confirm, stop buffer,
  ATR skip; 0 = never skip), page view `emabuy` (status, score, last trades).
- Viewer: `GET /api/alerts/emabuy/past?days=N` (1–30) runs `emabuy.past` with the saved settings on the recorder's
  minutes. Page (Alerts → "EMA buy 15M signals"): settings, "Use rule 1.0", status, live test, last trades, "Show past
  EMA buy setups on the chart" (localStorage `sentinel.emabuypast`; `?ebpast=N&ebsel=<entry ms>` opens on one setup).
  A click on a setup moves the chart to it on 15M, with a yellow band from the gap candle to the entry, G / R / C
  markers, the position box up to 1R, the trail stop as a violet step line to the exit, and for an ATR skip the real
  stop (red) against the 4-ATR limit (dashed orange).
- `/strategies`: registry entry `ema-buy-15m` (engine `emabuy`), baseline
  `baselines/ema-buy-15m_1.0_xau.json` built by `python -m bots.tradegenome_sentinel.strategies.tracker build
  ema-buy-15m xau` (the stored history to 10 Oct: 83 trades, 55.4 % won, +$285.00, worst drawdown $78.56). The
  tracker picks each strategy's engine from the registry (`tracker.ENGINES`). Paper rows show ATR skips; chart ↗
  links use `ebpast` / `ebsel`.
- Tests: `tests/test_sentinel_emabuy.py`.

## 3 · Not in 1.0

Break-even before 1R (REPORT §18: lowers profit), time / session / trend filters (did not hold across markets),
silver / natural gas signals (Sentinel's buy runs on gold; the other markets were cross-checks only).
