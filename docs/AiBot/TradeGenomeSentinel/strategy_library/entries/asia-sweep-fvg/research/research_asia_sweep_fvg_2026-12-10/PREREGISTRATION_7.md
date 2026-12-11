# Asia sweep FVG · pre-registration 7: the second sweep (owner 11 Dec 2026 13:09 IST "Ok do")

Idea from the loss study: 24 of 71 full stops later reached the 3R target, 45 reached +1R. The direction was often right,
the first entry was early: the first stop sits where the next sweep goes. So **skip the first setup** and trade only
after it would have been stopped.

## Rule 2S
1. Run rule 0.1 as a **virtual** first trade (not taken): box 16–20 NY, sweep, 1M shift + FVG, limit at the near edge
   within 5 min, SL sweep extreme + 0.10, TP 3R, BE at +1R (stop at entry).
2. Only if that virtual trade hits its **full stop** (the second sweep), look from the next minute for a new setup on the
   **same side**: price makes its extreme beyond the first, then a 1M shift + FVG, limit, SL past the new extreme.
3. One real trade per session; window 20:00–24:00 NY; time exit 04:00; fees + slippage; minimum stop 3× cost.

## Cells (8): entry edge / middle × BE lock +0.1R / none × SL buffer 0.10 pt / +0.25 × 15M ATR
Candidate line: ≥ 25 trades in development (fewer trades by design), net > 0, PF ≥ 1.3, both halves > 0, > 0 without the
best 3, beats ≥ 90 % of same-risk coin flips, ≥ 70 % of one-step neighbours positive. Up to 2 chosen, written down, then one
look: gold 24 Jun – 10 Nov net > 0 and PF ≥ 1.1; silver all net > 0.

## Result (development, `results/second_dev.json`): FAIL — 15–19 trades per cell, best +5.8R, beats ≤ 79 % of random; none chosen.
