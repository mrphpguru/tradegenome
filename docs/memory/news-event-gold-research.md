---
name: news-event-gold-research
description: 10 Dec 2026 first look at a news-event (FOMC/CPI/jobs) strategy for gold — 9–10 Dec FOMC whipsaw mapped; pre-release bracket +0.45R/trade in-sample but all profit Jun–Dec and slippage-bound; formal study awaits owner yes
metadata:
  type: project
---
Owner 10 Dec 2026 (new "strategy general" thread): last night's gold move was huge — analyse the event and plan a strategy.

**Event:** FOMC 9 Dec 14:00 ET = 00:30 IST 10 Dec. Fed hiked 0.25 to 4.00–4.25% (expected, 12–0, dots two more hikes). Gold (CoinDCX XAUUSDT): 3790 → 3721.6 by 00:47 (−$68), Warsh presser 01:00 whipsaw 3731↔3809↔3746, 02:00–02:30 rally to 3857.6 (+$136 off low), then faded back to 3757 by 07:30 IST.

**Exploratory, in-sample (scratchpad scripts, not in repo):** 41 US releases Jan–Dec 2026 from news/reactions.json release times. Direction of first 5 min = direction at +60 min in 38/41, at +4 h 32/41; after 15 min more follow-through is a coin flip (18/41). Pre-release 2 h drift does not predict (21/41). Whipsaws like 10 Dec: 4/41.
Bracket (stop orders ±$5 from the close 1 min before release, stop $20, exit +30 min), FOMC/CPI/jobs only: 30 trades, 17 won, +$308 at $3 slippage per fill (~+0.45R a trade); same clock on non-news days −$5.7 a trade (control). Silver (%-scaled) also positive. Weak points: Jan–May −$66, Jun–Dec +$383 (regime); breaks even near $6 slippage per fill (real release-second fills unknown); CPI weak, jobs + FOMC carry it; parameters picked on this data.

**Plan offered (awaiting owner yes):** pre-registered study on exp/news-event worktree (vol-scaled distances, exit before the FOMC presser, walk-forward, random control, silver/MCX gold replication, also test "break of first 5-min range" entry and next-morning fade); measure real fills; then paper via the News Risk Engine calendar with the shared signal card + full bias reading. Related: [[news-risk-engine]], [[strategy-research-lessons]].
