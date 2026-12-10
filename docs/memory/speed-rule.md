---
name: speed-rule
description: RULE 10 Dec 2026 (owner) — every change keeps Sentinel fast as strategies grow to 100+; read before touching live code
metadata:
  type: feedback
---
Owner, 10 Dec 2026: "every agent must follow the rule so that the final product will be super fast". Doc 110 §7.

1. No heavy work inside a chart viewer, page, home or any request. A request only reads stored answers.
2. One history owner per market (the compute worker, doc 96 step 2 / doc 110 §2). No second copy of history.
3. One shared strategy runner on candle close (doc 110 §3). A new strategy is an add-on, never a new process or chart.
4. Numbers (Strategies page, stats, reviews) are recomputed only when a trade opens or closes or a backtest ends.
5. Backtests and other heavy jobs go in the queue at low priority, off the live path.
6. Public visitors never reach the T40: they read published results on a separate site.
7. A page never waits for another process: it reads a cache refreshed in the background (as `/api/markets` does with
   `status/bias.ViewsCache`); every outgoing call has a timeout. Budgets: page answer < 1 s worst, viewer ≤ 2.6 GB.
8. Measure before and after every change to live code (CPU s/min, RSS, page time); write the numbers in the commit or
   doc. The Feed Guard speed watch [[speed-watch]] flags breaches.

**Why:** 10 Dec the T40 crawled (swap 4.8 GB, pages 6–10 s) because history-wide work ran inside viewers; the owner
plans to add 1–4 strategies a week.
**How to apply:** check these 8 points in every plan and review; a breach is a bug to fix, not a TODO.
