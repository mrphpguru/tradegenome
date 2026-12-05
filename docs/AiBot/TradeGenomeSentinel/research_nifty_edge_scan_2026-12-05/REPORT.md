# NIFTY edge scan — report (2026-12-05)

As pre-registered (`PREREGISTRATION.md`, commit fcb4b623, before any result). Script `scripts/scan.py`, numbers
`results/scan.json`. Data: NIFTY 50 index 1M, 1,209 full days, 20 Aug 2021 → 31 Jul 2026 (export sha256
3ffc5069896e…); discovery 604 days (to 5 Feb 2024), confirmation 605 days. Nothing after 1 Aug 2026 read.

One fix before any result: special Saturday sessions (e.g. 20 Jan 2024) have no weekday cell (the registration lists
Mon–Fri); they still count in the other cells. Discovery-only sanity check before the run: 72 cells, as registered.

## Verdict: no confirmed edge

- **72 cells searched in discovery; 1 shortlisted** (t ≥ 3, net > 0, n ≥ 60): **hold NIFTY overnight** (previous
  close → open, long): +7.9 bps a night after costs, t 3.41, 64 % of nights up.
- **Confirmation: FAILED.** Same cell on the 605 unseen days: +2.9 bps, t 1.19, 55 % up; the three sub-periods +1,655,
  +201, **−135** bps (the effect faded to nothing in the latest third). Not a rule.
- Nothing else reached the bar. The next best were mostly the same overnight effect split by weekday or trend
  (Tuesday nights t 3.71 but not distinct from all nights, vs-all t 1.7).

## What NIFTY does (discovery half; descriptive, not rules)

1. **NIFTY rose overnight and fell during the day.** Close → open averaged +9.8 bps gross, open → close −4.6 bps. Most
   index gains come from the gap, not from the session. For intraday trading this is a headwind for buyers: the
   average 09:15 → 15:30 move was down.
2. **Weekly expiry days were weaker** (short open → close +12.8 bps net, t 2.1) and **Thursday** (the old expiry day)
   likewise: suggestive, not significant after searching 72 cells.
3. **After a +0.8 … +1.5 % day, the next close was higher** (+24.8 bps, t 2.9, 85 days): below the bar.
4. **Opening-range breakouts, gaps, the 30-minute slots, intraday momentum, after big down days: nothing** near the bar.
   The first 30 minutes, the last 30 minutes and every slot between are statistically flat.

## What this means for the research programme

- Simple, repeatable intraday edges in NIFTY (time of day, gaps, opening range, expiry, after big days) are **not
  there at a strength that survives costs and a fair test**. Together with the seven pattern studies, this is strong
  evidence that intraday price rules on liquid index / commodity markets are not where an automatable edge is.
- The one real regularity (overnight drift) is the index's own long-term rise arriving at the open; it is beta, not an
  edge, and it weakened in 2024–26.
- Two near-misses could get their **own pre-registration**: expiry-day weakness, and the day after a +0.8…+1.5 % day.
  The confirmation half was read only for the shortlisted cell, so it is still unread for these two; each would be
  tested on it once.
- The next direction proposed to the owner: **daily trend following across many markets** (decades of public evidence,
  holds days–weeks, costs small) and the **NIFTY option premium** once enough chain history exists.
