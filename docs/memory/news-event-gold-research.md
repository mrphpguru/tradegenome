---
name: news-event-gold-research
description: News bracket 1.0 (doc 107) LIVE ON PAPER gold + silver from 10 Dec 2026 12:00 IST; research in strategy_library/entries/news-bracket; order-book recorder running; auto not built (resting stop entries)
metadata:
  type: project
---
Owner 10 Dec 2026 (new "strategy general" thread): last night's gold move was huge — analyse the event and plan a strategy.

**Event:** FOMC 9 Dec 14:00 ET = 00:30 IST 10 Dec. Fed hiked 0.25 to 4.00–4.25% (expected, 12–0, dots two more hikes). Gold (CoinDCX XAUUSDT): 3790 → 3721.6 by 00:47 (−$68), Warsh presser 01:00 whipsaw 3731↔3809↔3746, 02:00–02:30 rally to 3857.6 (+$136 off low), then faded back to 3757 by 07:30 IST.

**Exploratory, in-sample (scratchpad scripts, not in repo):** 41 US releases Jan–Dec 2026 from news/reactions.json release times. Direction of first 5 min = direction at +60 min in 38/41, at +4 h 32/41; after 15 min more follow-through is a coin flip (18/41). Pre-release 2 h drift does not predict (21/41). Whipsaws like 10 Dec: 4/41.
Bracket (stop orders ±$5 from the close 1 min before release, stop $20, exit +30 min), FOMC/CPI/jobs only: 30 trades, 17 won, +$308 at $3 slippage per fill (~+0.45R a trade); same clock on non-news days −$5.7 a trade (control). Silver (%-scaled) also positive. Weak points: Jan–May −$66, Jun–Dec +$383 (regime); breaks even near $6 slippage per fill (real release-second fills unknown); CPI weak, jobs + FOMC carry it; parameters picked on this data.

**Plan offered (awaiting owner yes):** pre-registered study on exp/news-event worktree (vol-scaled distances, exit before the FOMC presser, walk-forward, random control, silver/MCX gold replication, also test "break of first 5-min range" entry and next-morning fade); measure real fills; then paper via the News Risk Engine calendar with the shared signal card + full bias reading. Related: [[news-risk-engine]], [[strategy-research-lessons]].

**10 Dec 09:12 IST owner "Please do in details as we will paper testing and live automate" → formal study done** on
`exp/news-event` (worktree `~/sentinel/tg-news-event`, folder `research_news_event_2026-12-10`, prereg 887b7a02, results
73e608d6; page http://127.0.0.1:8760/x/research_news_event_2026-12-10/results/index.html). 34 variants: A bracket 8/18
pass, B range-breakout and C next-morning all fail. Finalist: ±0.25×ATR(15M) OCO stop entries 1 min before release,
stop 1.5 ATR, out +15 min (Fed before presser). Gold 29 tr +15.6R (+0.54R, control −0.62R, both halves +, $6 slip
+0.18R, ≈+$104 @0.4 lot); silver dev +13.5R/17, **silver sealed one-shot +7.6R/11**; MCX gold +9.3R/7. Unknowns: 12/29
release minutes touched both sides (assumed loser); real fill cost. Read-only `news-book-recorder` systemd USER unit
(transient — gone after reboot; restart: `systemd-run --user --unit=news-book-recorder --working-directory=<scripts>
~/sentinel/tradegenome/bots/.venv/bin/python book_recorder.py --until 2027-01-31`) records CoinDCX order book −5→+15 min
around every release into data/book/. Auto blockers: hard spike + chasing gates refuse market entries at releases →
needs resting stop ENTRY orders at t0−60 s (CoinDCX standalone stop entry unconfirmed). Waiting on owner: build paper
strategy `news-bracket` (gold + silver).

**10 Dec 09:52 IST owner "Ok let's create a event strategy make it live follow the rule" → LIVE ON PAPER** (doc 107 is
the main record now): engine `alerts/newsbr.py` (gold + silver), registry `news-bracket` (`entry: none` = auto
fail-closed), baselines gold 30 tr +14.57R / silver 29 tr +21.32R, trade tag `newsbr`. Research moved to
`strategy_library/entries/news-bracket/research/news_event_2026-12-10`; exp branch + worktree deleted. Recorder unit
now runs from that folder in the live tree. Owner also asked what to record per trade → doc 107 §4 (actual numbers /
surprise still missing). Next: watch CPI 10 Dec 19:00 IST cards; judge at 30 trades.