---
name: one-sentinel
description: Owner 28 Dec 2026 - builder strategies on paper or live get the same Sentinel page, alerts and activity as the hand-written ones; never a second screen
metadata:
  type: feedback
---
Owner, 28 Dec 2026 12:58 IST: when a strategy goes on paper or live, the Sentinel engine takes care of it, with every
alert and activity the older strategies have. "Sentinel and tradegenome is a single project we can not have same
things multiplace."

**Why:** builder strategies ran on Sentinel's paper runner but were missing from Sentinel › Strategies, and I had
drawn a separate screen for them (mockup 133).

**How to apply:** extend `/strategies` (doc 49 §3a), the alert cards and the shared runner `alerts/irpaper.py`.
Points 1 (a message for each leg) and 2 (every strategy on the page, ₹, MCX) approved 13:13 IST and built. Point 3
(open trades live) is still a discussion; one strategy list, same extras for all and RSI 52/32 on the shared runner
are proposed, not approved. RSI 52/32 keeps running on its own program until he says yes.
14:14 IST: "Yes agree we will have one strategy for all" (one Strategies page, market as a filter, type as a label, a trade is a
list of legs). He then asked for ONE story a layman understands for every strategy, RSI 52/32 too; a trade is over only when
every leg is closed. Mockup 134 waits for his yes, no code before it. 14:41 IST: he picks the candle time himself
(1m, 5m, 15m, 1H, 4H, 1D), in every view, and wants Analysis and Trading drawn with the Story (134 v2).
14:50 IST: a separate page confused him ("The design is totally diff from our current sentinel design"). **Always start from the
real page and add to it; read it fully first.** 14:51: the coach must cover every open trade and guide him: what is open,
how it is doing, what can end it, whether he must do anything. 14:52: switch trades from the coach or the market page.
134 v3 is drawn on the real Today and chart pages. 15:11 IST: "First link builder strategy to coach so that conch guide us in home
screen" = the go for Today; he never tapped the card, so the chart and Story parts are our reading and wait for his look. Built the same day for Today (`coach/trades.py`, doc 83). The coach card and the market list on
the chart read the same list (home service `/api/coach/trades`, `coach.js`). The Story too: `story.js`
`moneyHtml` (each leg, all legs, day by day with each week's total; 📖 opens the open trade's story) and the builder's Story page
(`story-player.js byDay`). The month total and the average beside the backtest: `record_line` in `coach/trades.py`, always with
the number of trades.
See [[alert-cards-rule]], [[mcx-option-selling]].
- **Links to a trade (28 Dec):** a builder trade lives on the journal (port 80). Browsers drop ":80", so every page link goes through `AppLinks.rehost`, which knows this; never write `new URL(u).port` yourself. State: 7cc6782c live 28 Dec 15:40 IST, the chart part shows after the owner restarts the charts.
- **Every strategy event in both lists (28 Dec, owner 15:58 IST: "must appear in What happened, finally all alerts"):** built, rule and sources in 86_ALERT_CARDS.md §5. A new kind of event = a message through `fire(card=)` or a row in `alerts/strategy_news.py`, never a third list.
- **Off paper with an open trade (28 Dec, owner 16:11 IST: yes):** the trade goes on to its own end, no new start; `irpaper.ending`, stage "ending" in stages.json. Archived = the same; deleted = nothing is followed.
- 28 Dec 16:43 IST (owner "Ok Build it"): Today stays short with any number of strategies (mockup 135, rules in doc 83 §3). A new strategy needs nothing on the page: builder rules come from stages.json, hand-written ones from registry.json (`coach/trades.py older()`). Never add a list there that grows.
- 28 Dec 17:54 IST (owner "Build it as shown", mockup 136): Markets lists NSE, MCX and Crypto; every market has one Strategies page on the home server (`home/desk.py`, `/strategies?market=`). It reads the same rows as Today; **never work a strategy number out in a page request or ask a chart for it**: put it in the background refresh. A new market or strategy appears by itself.
- 28 Dec 18:40 IST: a page draws after its own answer and lets slower parts fill in; never `await` the list of every strategy before the first paint. The home server's pages go through `server.LastAnswer`.
- 28 Dec 18:27 IST (owner): a count on any page ("1 open", "2 closed today") must open exactly what it counts.
- **29 Dec 2026 12:29 IST (owner): research never disturbs Sentinel.** The builder and its Story are for R&D (many tries); once a version is on paper or live, Sentinel takes care of everything. No code before he agrees to the broad plan (docs/TODO.md 29 Dec 12:35). He also wants our own product opinion, not only a yes to what he says (12:30 IST).
