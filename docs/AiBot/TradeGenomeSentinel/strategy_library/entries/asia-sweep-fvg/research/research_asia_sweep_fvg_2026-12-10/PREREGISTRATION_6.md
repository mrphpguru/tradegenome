# Asia sweep FVG · pre-registration 6: the stop (owner 11 Dec 2026, "analyse each losing trade")

Written after the loss study (`scripts/loss_study.py`, `results/loss_study.json`) and before running anything below.

## What the losing trades showed (rule 0.1, gold 19 Feb – 10 Nov, 105 losers of 138)
- 38 were wrong from the start (never +0.3R; stopped after a median 9.5 min) — 11 of them later reached the 3R target.
- 32 went +0.3 to +1R, then hit the stop (median 24.5 min) — 8 later reached the target.
- 32 reached +1R and closed at break-even — 4 later reached the target.
- Of 71 full stops, **45 later reached +1R and 24 later reached the 3R target** before 04:00 NY: the stop sits where the
  next sweep goes (just past the sweep extreme + 0.10).
- No trade fact (box size, box/ATR, stop size, stop/ATR, sweep depth, entry inside the box, entry time, wait, 15M ATR)
  pointed the same way in both development and the later months with any size.

## Test (rule 0.1 entries; 24 cells; development chooses, later months + silver confirm)

| Part | Choices |
|---|---|
| SL buffer past the sweep extreme | 0.10 pt (as written) · 0.25 · 0.5 · 1.0 × 15M ATR(14) at the fill |
| Target | 3R of the new (wider) risk · the original price (3 × the as-written risk), lesson 11 |
| Re-entry | none · one more trade the same session after a full stop (next valid setup, either side) |
| Break-even | stop locking +0.1R after costs at +1R (best of step 5) · none |

Minimum stop rule, fees, slippage, window as before. Candidate line, family rule (buffer × target), confirm line: as
PREREGISTRATION_5 (≥ 40 trades, PF ≥ 1.3, both halves, without best 3, ≥ 70 % neighbours, ≥ 90 % random; then gold
24 Jun – 10 Nov net > 0 & PF ≥ 1.1, silver net > 0).
