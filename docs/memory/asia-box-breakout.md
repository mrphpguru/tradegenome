---
name: asia-box-breakout
description: Asia box breakout 1.0 (gold, doc 105): researched 8 Dec, LIVE ON PAPER from 9 Dec; automatable (entry market) with the auto job closing at 16:00 London (built 8 Dec, owner yes)
metadata:
  type: project
---

8 Dec 2026, one thread with the owner: Asia sweep → London reversal FAILED (sweep direction = coin flip; 33/43 stopped);
owner: "why hurry to delete, make a strategy we can relate every day" → daily map (44 breakout runs / 6 fake-outs in 90
days) → breakout family → one rule (06:00 London box, stop order at box ± 0.1 ATR, only with the 15M EMA200, SL 1.5 ATR
inside the box, no target, out 16:00 London). Gold: all data 124 trades +51.9R (+$216 @0.4), validation +11.5R/23,
holdout +12.4R/50 (each one look, pre-registered); silver sealed −12.2R → gold only. Sells +55.8R, buys −3.9R (falling
gold year). Engine `alerts/asiabo.py` (exact parity with research), card per London day, registry `asia-box-breakout`,
baseline 124 trades, trade tag `asiabo` (SentinelSetup::AsiaBox). Research moved to the library entry; exp branch deleted.

**Why:** owner wants strategies he can relate to every day, built from what the data shows, with honest tests.
**How to apply:** judge paper after ~30 trades (doc 49). Auto: registry `entry: market`; the signal carries
`exit_at_ms` and `auto/execute.py _time_exit` (from the 15 s reconciler) sends the full exit at 16:00 London, not while
STOPPED (doc 105 §4). The panel cell starts OFF: owner sets DRY then One-click. The owner also prefers plain-language explanations and not proposing deletion early
([[strategy-research-lessons]], [[feedback-auto-trade-as-tested]], [[strategy-lifecycle]]).
