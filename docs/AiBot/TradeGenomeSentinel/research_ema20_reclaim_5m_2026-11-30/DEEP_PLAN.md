# Crude v0.2 deep study: winners that turned into losers, then exit × filter combinations (30 Nov 2026)

Owner, 30 Nov 2026: "Not satisfied, we need to think hard. Analyse all win trades converted into loss. Try to learn.
Try different permutations and combinations." Written before the run. **EXPLORATORY** — all crude data to 27 Nov
has been read by earlier tests.

## Part 1 · Trade paths (MFE / MAE)

Every v0.2 entry (crude, 5M, EMA20 reclaim + EMA50 trend), all data 1 Apr → 27 Nov, each walked minute by minute
for up to 24 market hours with no target and only the original stop. Per trade: the best move in R before the stop
(MFE), the worst against (MAE) before the best, the time to the best, whether +0.5 / +1 / +1.5 / +2 / +3R came
before the stop. **"Converted" loser** = the v0.2 trade (2R target) lost, but price had first gone ≥ +1R (and,
separately, ≥ +0.5R) in its favour. Compare converted losers vs clean losers vs winners on entry features (session,
hour, risk in ATR, risk × cost, C0 body, distance to EMA20 / EMA50, EMA50 slope, 1H trend, prior swing, candles from
reclaim to entry) and on the path (how fast the move came, when it turned).

## Part 2 · Exit × filter grid with walk-forward

Each entry is scored on its own (overlaps allowed) for the grid; finalists are re-run one trade at a time.

| Factor | Values |
|---|---|
| Target | 1 / 1.5 / 2 / 2.5 / 3 / 4R / none |
| Break-even move | none / at +1 / +1.5 / +2R |
| Trail | none / under each closed 5M candle from +1 / +1.5 / +2R / 1R or 1.5R behind best from +1.5 / +2R |
| Book half | none / 50 % at +1R / +1.5R (rest to the target or trail) |
| Time stop | none / 1 h / 2 h / 4 h |
| Entry filter | none / risk ≥ 4 × cost / drop the session(s) a fold marks weak / one feature from Part 1 |

**Folds:** A = 1 Apr – 1 Aug, B = 1 Aug – 27 Nov. Pick the best on A, report it on B; pick on B, report on A.
Also the rank correlation of every combination's result between A and B: near 0 = the differences are noise.
A combination is a candidate only if it is positive in both folds, beats the same-risk random control, survives
without its best 3 trades, and its neighbours (one step on each factor) are positive too.
