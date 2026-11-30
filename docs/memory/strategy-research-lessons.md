---
name: strategy-research-lessons
description: "RULES learned 29–30 Nov from the hammer + EMA20 reclaim studies: how to research any new strategy here (fees, controls, islands, walk-forward, replication, let winners run)"
metadata:
  type: feedback
---

Owner 30 Nov 2026: "Keep every finding and learning." Full list with evidence: `research_ema20_reclaim_5m_2026-11-30/LEARNINGS.md`
on `exp/ema20-reclaim-5m`. The lessons that apply to EVERY new strategy:

1. **Check fees first.** On CoinDCX a 1–5M trade lasting one candle cannot pay the round trip; report "fees as % of gross" and hold time for every run. Crypto fee 0.059 %/fill kills 1–5M scalps.
2. **Random control = same entry, coin-flip side, SAME RISK size** (mirroring the rule flatters the control).
3. **An island is luck:** always check neighbouring timeframes / lengths and "net without the best 3 trades".
4. **Never act on session splits under ~100 trades a cell** (crude Asia flipped from best to worst).
5. **Pre-register, then one-shot sealed test**; a dev pass often fails sealed (crude v0.2 1.22 → 0.98).
6. **Walk-forward + rank correlation** between halves separates structure (exit rankings agreed 0.55–0.78) from noise (filters that top one half and fade on the other).
7. **Replicate on markets that did not shape the rule** before believing a filter (crude prior-run filter failed on 5 other markets).
8. **Path study before exit tuning:** most losers are wrong from the start (no exit saves them); winners dip ~0.5R then run far, so break-even / half booking / time stops / tight trails usually hurt — test wide targets first. Wide targets also make a rule far less sensitive to slippage.
9. **The edge in these patterns came from trend + letting winners run**, not from the candle pattern itself.
10. **Break-even is usually the wrong tool; a no-progress deadline is the right one.** On crude every BE/trail/partial variant gave up 1.4–2.3× more on winners than it saved; "not +0.5R after 30 min → stop to −0.5R" helped in both halves. Report R saved vs R given up for every management rule.
11. **Confirmation entry (wait for +0.5–0.75R beyond the trigger, same stop and target price) cuts stop-outs ~70 % → ~50 % and raises PF, but makes about the same money with fewer trades.** Test it for every new entry; never re-measure the target from the later entry.
12. **Lessons found on one market's heavily-studied data do not stack into a new rule.** Trend Rider (doc 100) combined the crude lessons and failed on all 4 CME markets — even on crude (30 Nov). Treat single-market exploratory findings as hypotheses only.

**Why:** two studies (29–30 Nov) spent 2 days learning these the hard way. **How to apply:** put 1–8 into every new pre-registration. Related: [[ema-5-9-hammer-research]], [[ema20-reclaim-5m-research]], [[feedback-experiment-isolation-deletion]].
