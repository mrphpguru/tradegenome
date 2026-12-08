# 105 · Asia box breakout — gold (version 1.0)

Owner, 8 Dec 2026: "Yes build. Backtest, paper test, live as we have EMA5. Write the rules details what we are doing in
this strategy, entry, exit etc. properly. Follow the rule of strategy deployment. Alert, auto trade, everything must
take care." Lifecycle: doc 81 §4 (go live). Research: `strategy_library/entries/asia-box-breakout/research/asia_sweep_london_2026-12-08`.

## 0 · In one paragraph

In the quiet Asian hours gold builds a range (the "Asia box"). When London opens, big players push price out of that
box, and on most days the move keeps going. We wait for price to break out of the box **in the direction of the trend**,
get in on the break, keep the stop back inside the box, set **no target**, and close whatever is left at 21:30 IST
(winter). Most trades lose a small fixed amount; a few days run far and pay for them.

## 1 · The rules (1.0, frozen)

All times are on the **London clock**, so UK summer time is handled. IST in winter (Nov–Mar); in summer subtract 1 h.

| # | Step | Rule | IST (winter) |
|---|---|---|---|
| 1 | **Days** | London Monday to Friday. | |
| 2 | **Asia box** | Highest high and lowest low of the 1-minute candles from 00:00 to 06:00 London. Skip the day if under 80 % of those minutes were recorded (data hole). | 05:30 – 11:30 |
| 3 | **ATR** | 15-minute ATR(14, Wilder) of the last 15M candle closed by 06:00. | |
| 4 | **Break levels** | Buy level = box high + 0.1 × ATR. Sell level = box low − 0.1 × ATR. | |
| 5 | **Window** | Entries only from 06:00 to 10:00 London. | 11:30 – 15:30 |
| 6 | **Break** | The first minute that trades through a level. It fills like a stop order: at the level, or at that minute's open if it already opened beyond it. If both levels are hit in the same minute, the buy is checked first. | |
| 7 | **Trend filter** | Buy only if the fill price is above the 15M EMA 200 (last 15M candle closed by then); sell only below it. A break against the trend is ignored, and the other side may still break and trade the same day. | |
| 8 | **Stop (SL)** | 1.5 × ATR back inside the box from the broken edge: buy SL = box high − 1.5 ATR; sell SL = box low + 1.5 ATR. Fixed: it never moves. | |
| 9 | **Skip** | No trade if the risk (entry to SL) is more than 3 × ATR. | |
| 10 | **Target** | None. | |
| 11 | **Exit** | At the SL (or at the minute's open if it opened through the SL), otherwise at the open of the 16:00 London minute (time exit). | 21:30 |
| 12 | **One a day** | At most one trade a day; no re-entry after a stop. | |
| 13 | **Size and costs** | 0.40 lots on paper (as EMA5). Costs: CoinDCX fee 0.01 % a fill, plus 0.10 pt slippage on the entry and on a stop or time exit. | |

**Worked example (gold, 30 Oct 2026).** Box 05:30–11:30 IST: high and low set the two levels. Price broke the low
early in London while below the 15M EMA 200, so a sell filled at the sell level; SL 1.5 ATR above the box low; it ran
all afternoon and closed at the time exit for **+7.1R**.

## 2 · Evidence (research, before going live)

| Data | Result | Note |
|---|---|---|
| Gold, all data 19 Feb – 8 Dec 2026 | **124 trades · 31 % won · +51.9R · PF 1.56 · +$216 at 0.40 lots** · worst dip 9.8R · longest losing run 9 | beats 97 % of same-risk coin flips; +16.7R without the best 3 days; 7 of 11 months positive |
| Gold validation 23 Jun – 14 Aug (unseen, one look) | 23 trades · +11.5R · PF 1.70 | passed its pre-registered line |
| Gold holdout 17 Aug – 8 Dec (sealed, one look) | 50 trades · +12.4R · PF 1.32 · +$54 | passed |
| Silver / crude sealed | −12.2R / +5.3R | **replication failed**: a gold-only rule |
| By side (gold, all) | sells +55.8R · buys −3.9R | 2026 was a falling gold year; buys must prove themselves |

The rule's shape (development, 8 Dec) was found after the reversal idea failed (research REPORT §1–2) and a daily map
of what London does with the Asia box (44 breakout runs, 6 fake-outs in 90 days). All past gold data is now used;
only the live record can add evidence. Judge the paper record after ~30 trades (doc 49).

## 3 · What Sentinel does (code)

- **Engine** `bots/tradegenome_sentinel/alerts/asiabo.py`: the rule as pure functions (`prep`, `day`, `book`,
  `trade`, `score`, `past`, `story`, texts). A line-for-line port of the research (`scripts/engine.py` + `breakout.py`);
  parity: the full gold history gives the research's 124 trades and +51.9R exactly, trade for trade
  (`tests/test_sentinel_asiabo.py` checks Oct–Nov against the archive).
- **Alerts** (`alerts/__main__.py pass_asiabo`, one Telegram card per day, doc 86):
  1. **Box ready** (heads-up at 11:30 IST): box high / low, both levels with their SLs, where the EMA 200 is.
  2. **In the trade** (ready, rings, Left / Took it buttons): entry, SL, no target, time exit time.
  3. **Time exit now** (at 21:30 IST, rings): the rule closes here, win or lose.
  4. **Result**: SL or time exit, R, $ at 0.40 lots, live score.
  5. **No trade today** (silent): no break, only a break against the trend, or risk over 3 ATR.
- **Auto trade**: see §4.
- **Strategies page** (`strategies/registry.json` id `asia-box-breakout`, engine `asiabo`): backtest = the live engine
  on the stored history to the go-live day (baseline `baselines/asia-box-breakout_1.0_xau.json`); paper = since live;
  real = your journal trades tagged "Asia box breakout"; the session table (doc 76: the rule trades only London hours).
- **Story view** (doc 89 / 102): box lines, break levels, the break minute, entry, SL, EMA 200, result.
- **Trade tag** (doc 66): "Asia box breakout" on Telegram and in the journal (`SentinelSetup::AsiaBox`).

## 4 · Auto trade (doc 98 / 99) — as tested, with the clock exit

Owner, 8 Dec 2026 22:18 IST ("Your call: auto trade — yes do"). Auto trade must trade a strategy **as tested** (memory
`feedback-auto-trade-as-tested`): its entry, its SL and its own exit.

- **Entry** (`entry: market` in the registry): the "In the trade" card is the signal; the auto job decides per panel
  cell (OFF / DRY / One-click) with every safety gate. Reward : risk is "n/a" (no target). One-click = ▶ Place (PIN)
  on the card: a market order, then the SL on CoinDCX (read back; refused or unseen → the position is exited at once).
  No target is placed.
- **Time exit** (`exit_at_ms` on the signal = 16:00 London): the reconciler, which watches every placed trade every
  15 s, sends the full exit (positions/exit, the same call as ✖ Close) once that time has come, and records
  `time_exit`. A failed exit is tried again every 15 s; after 3 failures the card says to close it yourself.
- **STOP** (kill switch): while auto trading is STOPPED the time exit is not sent; the card says to close it yourself.
  The SL stays on CoinDCX either way.
- Code: `auto/execute.py` (`Executor._time_exit`, reached from `repair`), `auto/run.py` (signal field), `protect/core.py`
  (`setups` carries the trade's `exit_at`). Tests: `test_sentinel_auto_recover.py` (closes once at its time; STOP;
  retries).
- To use it: on the auto trade panel, set the "Asia box breakout · gold" cell to DRY first, then One-click.

## 5 · Not in 1.0

Silver, crude and other markets (replication failed). Partial booking, trailing, break-even moves (research lesson 8:
they cut the few big days this rule lives on). A different box or window (all tested in research step 2).
