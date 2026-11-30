---
name: feedback-auto-trade-as-tested
description: RULE 30 Nov 2026: an automated strategy trades exactly as tested — its own entry, exit and filters; Sentinel takes the trade and follows it by the strategy's own management, never the panel's generic plan
metadata:
  type: feedback
---

Owner, 30 Nov 2026 (choosing between the strategies' tested exits and the auto trade panel's "Running the trade"
defaults: target 2R, book half, trail B, time stop 90 min, SL to entry before news): "the strategies as tested. This
must always be as tested as we are automating the strategy, so entry, exit and other filters remain the same. When
Sentinel takes a trade it follows the trade."

**Why:** a strategy's results (e.g. FVG crude 59 % won, +10.2R) come from its own entry, exit and filters; changing
any of them trades a different, untested strategy.

**How to apply:** the auto job sends the strategy's own entry (EMA5/EMA buy/Trendline market, FVG resting limit), its
own SL and its own exit (fixed 1R target for EMA5 and FVG; the strategy's own trail where it trails, e.g. EMA buy 15M →
trail job style "rule"). The panel's "Running the trade" rules are never applied to an automated strategy. Panel gates
that would filter setups differently from the test need the owner's classification (see docs/AiBot/TradeGenomeSentinel/
99_AUTO_TRADE_EXECUTION.md §17); account-safety checks (margin, daily loss, open trades, book busy, data, spread) stay.
A new exit or filter = a new strategy version through the lifecycle ([[strategy-lifecycle]]). Related: [[feedback-experiment-isolation-deletion]].
