# 107 · News bracket — gold and silver around Fed / CPI / jobs (version 1.0)

Owner, 10 Dec 2026: "Last night event gold move huge — analyse and plan if we can create strategy" → "Please do in
details as we will paper testing and live automate" → "Ok let's create a event strategy make it live follow the rule.
One more thing what are things we must record when we take trade or do paper for future analysis".
Lifecycle: doc 81 §4 (go live). Research: `strategy_library/entries/news-bracket/research/news_event_2026-12-10`
(pre-registration 887b7a02, results 73e608d6, on `exp/news-event` before the move).

## 0 · In one paragraph

When the Fed decides rates, or the US publishes CPI or the jobs report, gold and silver jump within seconds and the
first minutes usually set the direction (same direction after 60 minutes in 38 of 41 releases this year). Nobody knows
the direction in advance, so we place **both** a buy stop just above and a sell stop just below the price a minute
before the release; the side the market takes is our trade, the other order is cancelled. A fixed stop, no target,
and out 15 minutes after the release — the follow-through after that is a coin flip.

## 1 · The rules (1.0, frozen)

| # | Step | Rule |
|---|---|---|
| 1 | **Releases** | Every Fed rate decision, US CPI and US jobs report: the News Risk Engine's HIGH events for gold and silver (doc 62). Time = the official calendar time (`news/calendar.json` coming, `news/reactions.json` past). |
| 2 | **ATR** | A = 15M ATR(14, Wilder) from the 15-minute candles (built from 1M) of the 120 quarter hours before the release. |
| 3 | **Levels** | From the close of the minute before the release (P): buy stop P + 0.25 A, sell stop P − 0.25 A. One cancels the other. Live 10 minutes. |
| 4 | **Fill** | At the level, or that minute's open if it opened beyond it, plus slippage. A minute that reaches both levels takes the side **against that minute's close** (the losing side — the research's conservative rule, kept on paper so paper = test). |
| 5 | **Stop** | 1.5 A from the fill; never moves. Counted hit on the fill minute if that minute reached it. |
| 6 | **Target** | None. |
| 7 | **Exit** | The stop, or the close of the 15th minute after the release (time exit). Fed: always before the press conference (+30). |
| 8 | **Size / costs** | Paper 0.40 lots gold, 13 silver. Fee 0.01 % a fill; slippage $3 a fill gold, $3 × price / 3,800 silver. |

Example (10 Dec 2026, Fed 00:30 IST): 00:29 close 3,789.82, A 8.36 → buy 3,791.91 / sell 3,787.73. The decision
minute fell to 3,752: sell filled 3,784.73 (with $3 slippage), SL 3,797.27; out 00:45 at 3,730.57 → **+3.28R**.

## 2 · Evidence (research, pre-registered)

| | trades | result | note |
|---|---|---|---|
| Gold, Jan – Dec 2026 | 29 (30 with the 6 Nov jobs report the research list missed) | +15.6R (+14.6R) | no-news control −0.62R a trade; both halves +; $6 slippage +0.18R a trade |
| Silver development (Feb – Jul) | 17 | +13.5R | |
| Silver sealed (Aug – Dec), one look | 11 | +7.6R | |
| MCX gold (CPI + jobs, Aug – Dec) | 7 | +9.3R | |

**Random-direction control (doc 81 §2; added 10 Dec after the owner's rule check):** the same entry minute, stop
distance, exit and costs, side by coin flip, 2,000 runs. Gold: rule +15.6R vs random median +5.3R, **random ≥ rule in
10.8 % of runs — not significant at 5 %**. Silver: +21.1R vs +5.9R, random ≥ rule 1.9 % — significant. A coin flip
itself makes money here: news moves are large against a 1.5 ATR stop with no target (a long-volatility payoff). So part
of the result is that payoff, not the bracket's direction; on gold the direction part is not proven
(`results/random_control.json`, `scripts/random_control.py`).

Other families failed: trading the break of the first 5/15 minutes (move already over), next-morning fade/follow.
Live baselines (`strategies/baselines/news-bracket_1.0_{xau,xag}.json`, the live engine's own code): gold 30 trades
+14.57R, silver 29 trades +21.32R. Parity: the live engine gives the research's 29 gold trades exactly (test).

**Not known from 1-minute data (why paper first):** in 12 of 29 gold trades the release minute reached both levels —
the test assumed the losing side every time; the bar-close side gives +1.22R a trade. And the real fill cost at the
release second. Both are measured from 10 Dec by the order-book recorder (§4) and the paper record.

## 3 · What Sentinel does (paper, from 10 Dec 2026 00:00 IST)

Owner, 10 Dec 11:28 IST: "Please fill one trade as paper trade of yesterday news" → the paper record starts at
10 Dec 00:00 IST, so the 10 Dec 00:30 Fed decision (+3.28R gold, +3.56R silver) is its first trade. That release was
also in the research (in-sample): judge the paper record with and without it. Baselines end at 10 Dec 00:00
(gold 29 trades +11.29R, silver 28 trades +17.75R).


- Engine `alerts/newsbr.py` (pure; recomputed each pass), loop `alerts/__main__.py pass_newsbr`, gold + silver.
- One Telegram card per release and market (doc 86): **armed** 5 min before (A, distance, SL distance, the levels at
  the price now) → **IN THE TRADE** at the fill (short card with grade + bias) → **time exit now** at +15 → **result**;
  **no trade** silently if neither level is hit in 10 minutes.
- Strategies page, baseline, session table, story (doc 102), trade tag `newsbr` (SentinelSetup::NewsBracket).
- **Auto: not automatable in 1.0** (`entry: none`). The auto job's hard **spike** gate and the **chasing** gate refuse a
  market entry at a release by design. Automation needs two resting stop ENTRY orders sent a minute before (when the
  gates pass in a quiet minute), cancel-the-other on fill, the SL attached at once, a "both filled" guard, and the
  existing clock exit. CoinDCX support for a standalone stop entry is to be confirmed (owner's go for a tiny test).

## 4 · What we record on every paper and real trade (owner, 10 Dec: "for future analysis")

Already stored automatically on each card row (`alerts/<market>/fired.jsonl`, `setup_biases`, the tracker):

| Group | Fields |
|---|---|
| The release | type, official time, calendar verdict (verified / conflict), each line's **forecast and previous** (`release`) |
| The levels | ATR, the pre-release close, buy / sell levels, slippage used, fill vs level, **both levels in one minute** (`newsbr_facts`) |
| The trade | side, fill time and price, SL, exit time / price / kind, net pts, R, $, **best R (MFE) and worst R (MAE)** (`path`) |
| The market | the full bias at the fill — every timeframe's label and volatility, grade, liquidity lines (doc 106) |
| The decision | Left / Took, setup tag, reply notes, and for real trades the fill, fees, wallet and journal link (docs 60, 66) |
| The book | CoinDCX order book (20 levels) every 0.5 s from −5 to +15 min around every scheduled release, each live CoinDCX market the release is tier 1–2 for (`storage/bot-sentinel/news/book/`, job below) |

Actual released numbers: the News Risk Engine already stores them (`sentinel_news_actuals`, entered with
`python -m bots.tradegenome_sentinel.news actual --key <event> --title <line> --value <v>`; the review shows them). They
are entered by hand today; an automatic official-source reader and the surprise (actual − forecast) on the card are TODO. For real trades (doc 101 §5): send → ack → fill times, paper fill vs real fill,
and a reason code for every difference. Derivable later from the minutes, so not stored: moves at +1/+5/+60/+240 min,
the 2 h drift and range before the release.

**Order-book recorder:** job `sentinel@news-book` (`news/book.py`, `python -m bots.tradegenome_sentinel.news book`):
reads the news calendar, records each release, re-reads the calendar every 10 minutes. Public endpoint (`account/client.py
ORDERBOOK`), no key, no orders. From 10 Dec 2026 it replaced the research folder's one-off recorder.

## 5 · Judging

After **30 closed paper trades (gold + silver)** compare with the baseline (doc 49): mean R, the both-sides minutes
(real order from the book vs the conservative assumption), and the real slippage from the book. Changing any rule is a
new version (doc 81).
