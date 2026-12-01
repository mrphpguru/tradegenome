# 58 · Natural gas: 3M FVG after a 15M CHoCH, rules A and B, paper record (frozen 2026-11-05)

Owner 2026-11-05: "I agree start with A then B". Natural gas only (`B-NATGAS_USDT`). Sentinel places no orders. Both rules are recorded on paper from new candles. A rule change means a new version.

All data from 1 Apr to 4 Nov 2026 shaped these rules, so that period cannot prove them. The record counts only CHoCH candles that close after 2026-11-06 00:00 UTC (05:30 IST), a day no one had seen when this was written.

Times are IST and fixed, and 1 tick = 0.001. Structure is `struct-0.1`, unchanged. Sell is the mirror of buy.

## 1 · Shared rule

1. Signal: every 15M CHoCH, known when its candle closes. MSS and BOS are not used.
2. FVG: three 3M candles in a row, A, B and C. C opens at or after the CHoCH candle's close. C's low is above A's high by at least 1 tick. B closes up. C is not inside B: reject when C's high is at or below B's high and C's low is at or above B's low.
3. Only the first FVG that passes the rule's test is used. If it gives no trade, that signal is finished.
4. Entry: a limit at the middle of the FVG, rounded down to a tick, placed when C closes. It fills when a 1M candle trades at least 1 tick through it.
5. Session: the first touch of the limit must be from 18:00 to before 23:00 IST. A first touch outside that is no trade.
6. No fill on Thursdays from 10:15 to 10:45 New York time.
7. Cancel: the end of the CoinDCX day (05:30 IST), or a 15M close below the start of the move.
8. Start of the move: the lowest 15M low from the broken swing's candle to the CHoCH candle.
9. Stop: 1 tick below the start of the move. A stop under 5 ticks is no trade.
10. Target: 1R. Exit only at the stop or target, with no trailing. A candle that opens past the stop exits at its open. Stop and target in one 1M candle counts as the stop. A trade still open after 10 days closes at the 1M close.
11. One trade at a time for each rule: a setup is skipped if that rule's earlier trade is still open at the fill.
12. Costs: fee 0.0118 % a side (unconfirmed), 1 tick of slippage on stops and time exits, none on targets. Funding is not included.

## 2 · The two rules

| | FVG test | FVG must form |
|---|---|---|
| **Rule A** | The shared test only | Any time before the cancel |
| **Rule B** | Gap of at least 5 ticks, **or** the bodies of A and C are both not inside B's high-to-low range | C closes within 30 minutes of the CHoCH candle's close. Otherwise the setup is cancelled |

Rule B's "or" follows the owner's words: "min 5 ticks or all 3 candles no one overlapping", then "no overlap means A and C body not inside the B".

## 3 · What is already known (1 Apr to 3 Nov 2026, seen data)

| | Trades | Won | Apr to Jul | Aug to 3 Nov | Total | Random runs as good, of 20 |
|---|---|---|---|---|---|---|
| Rule A | 77 | 59.7 % | +9.4R | +2.3R | +11.7R | 1 |
| Rule B | 24 | 45.8 % | −3.8R | +0.8R | −3.0R | 15 |

`scripts/paper_daily.py --check` reproduces both lines exactly. None of this is proof: the session was chosen after seeing the data, and the wider searches did not beat random directions.

## 4 · The record

`strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/scripts/paper_daily.py` runs from `archive/run_archive.cmd` after the 06:00 IST archive. It recomputes from the start date, so a missed day fills itself in, and stops itself under 3 GB of free memory. It writes `strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/results/paper_forward.json` and `storage/bot-sentinel/natgas_paper/record.json`. Page: `results/paper_forward.html`.

A rule is judged after at least 30 closed trades, using net R and the win rate against the break-even rate. Rule A is judged first, as it trades more often.

## 5 · Every session is tracked (owner 2026-11-05)

Owner: "i want to test it all session and there performance so we need to keep track those". Rules A and B stay as frozen, judged on 18:00 to 23:00. The record also keeps each rule in 05:30-13:30, 13:30-18:00, 23:00-05:30 and all day, with the session test (rule 5) as the only change. Each session is its own book with one trade at a time, so a trade in one never blocks another, and the books overlap with "all day". These extra books are tracking only. Moving a rule to another session would be a new version.

## 6 · Live messages (owner 2026-11-05)

Owner: "make it live as other startegy I want to take trade too alsong with paper". Rule A in 18:00 to 23:00 now sends messages like the other strategies, through `alerts/ngfvg.py` and `pass_ngfvg` in the alert loop (natural gas only, research on the owner's own decision). Sentinel still places no orders: the trader places them by hand.

Messages, each once: setup (WAIT before 18:00, PLACE NOW inside the session), place at 18:00, filled, result, cancel, no trade and skipped. On Thursdays, messages also warn about the gas report window of rule 6. A waiting limit gets "pull" 5 minutes before the window and "place back" when it ends, because a real limit could fill when the rule ignores fills. The rule itself does not change. Rule B and the other sessions stay paper only. Signals before the first pass are ignored, so a restart sends no old setups.

The paper record stays the evidence. It starts on 6 Nov, and it assumes every limit fills at its price, so hand trades may differ. Messages from 5 Nov are for practice and do not count.

Checked before going live, natural gas: over 26 Oct to 4 Nov the live engine gives the paper code's 4 trades, entry, stop and result. In an hour-by-hour replay nothing known changed later. One run takes under 2 seconds and about 65 MB.

## 7 · The same rule on crude (owner 2026-11-05)

Owner: "now implement it in crude same strategy in crude". `B-CL_USDT`, rule A, live messages and the strategy page, from 5 Nov. Every number in ticks is crude's own tick of 0.01: gap at least 1 tick, stop at least 5 ticks. Sessions, fees and all other rules are unchanged. Sentinel places no orders.

Two choices by the assistant, for the owner to overrule: the report window of rule 6 moves to crude's own weekly report, Wednesday 10:15 to 10:45 New York (EIA petroleum status, 10:30), and messages quote 3 quantity, about natural gas's notional at 100.

Crude never shaped this rule, so its history is a clean test. Result, 1 Apr to 4 Nov 2026: 86 trades, 51.2 % won, Apr to Jul −14.7R, Aug to 4 Nov +14.0R, total −0.7R, average stop 118 ticks. 8 of 20 random-direction runs did as well. So the rule shows no edge on crude's history, and rule B makes +0.7R on 46 trades. Paper starts with the new candles, and the strategy page tracks it.

## 8 · Every session alerted (owner 2026-11-13)

Owner: "I will also take trade which is outside trading session… analyse session wise backtest, paper and live". From 13 Nov, every new signal is alerted in every session, as its own trade. Each message is tagged with its world session (doc 75) and with whether it is inside or outside 18:00–23:00 IST. Rule A, its backtest and its live score do not change. The by-session table and the standing rule for every strategy are in doc 76.

## Rule A2 · void when the target comes first (owner 1 Dec 2026)

Owner, 1 Dec 2026, after a crude setup (limit 82.86) never filled while price ran through the 1R target to 84.11 and
the card still said "open": "with basic price-action knowledge this setup is nullified … research how long we wait."
Research `research_fvg_wait_2026-12-01` on `exp/fvg-wait` (750 fills, crude + natural gas, 1 Apr – 30 Nov, the live
engine's own book): fills that came after price had already touched the target lost in all four market-halves
(crude −8.5R / −3.3R, natgas −1.8R / −1.6R; 32 won / 38 lost on crude); voiding by time removed winners; once filled,
an early exit on a 3M close beyond the FVG was worse in all 12 cells.

- **From setups ready on 1 Dec 2026 00:00 IST:** a pending limit is **VOID** once a 1M candle touches the 1R target
  before the limit fills (a fill in the same minute counts). `alerts/ngfvg.py VOID_FROM_MS`; the paper record
  (`paper_daily.py`) applies the same from the same date. Setups before that keep rule A unchanged.
- **Cards:** PENDING (place the limit, not in the trade) → ENTERED (filled) or VOID (target reached first: cancel the
  limit) → result. **Chart:** the alert's entry / SL / target lines start at the setup candle; a pending limit is a
  dashed "PENDING LIMIT" line, a filled one a solid "ENTERED" line.
