---
name: nifty-edge-scan
description: "5 Dec 2026: NIFTY edge scan (72 pre-registered cells, 2021-26 1M) found NO confirmed edge; overnight drift shortlisted then failed confirmation; intraday NIFTY drifts down on average"
metadata:
  type: project
---

After 7 failed pattern studies the owner asked "what mistake we are doing … a rule which can [work] over the time".
Agreed new approach: measure what the market repeats first, rules second. NIFTY edge scan (branch `exp/nifty-edge-scan`,
folder `research_nifty_edge_scan_2026-12-05`): 72 fixed cells, discovery 20 Aug 2021 → 5 Feb 2024 (bar t ≥ 3, net of
costs, beats all-days), confirmation 6 Feb 2024 → 31 Jul 2026 read once for the shortlist.

Result: 1 shortlisted (hold overnight, +7.9 bps, t 3.4) → FAILED confirmation (+2.9 bps, t 1.2, last third negative).
Descriptive: NIFTY rose overnight (+9.8 bps) and fell intraday (−4.6 bps) in discovery; expiry days weaker (t 2.1);
gaps, opening range, slots, intraday momentum, after-big-days: flat. Confirmation half still UNREAD for every cell
except overnight → two near-misses (expiry-day short, day after a +0.8…+1.5 % day) can be pre-registered and tested once.

**Why:** with the pattern studies, strong evidence that simple intraday price rules have no automatable edge here.
**How to apply:** next proposals = daily trend following across many markets; NIFTY option premium once chain history
is long enough; don't re-scan the same cells. Related: [[smc-ob-ote-research]], [[strategy-research-lessons]].
