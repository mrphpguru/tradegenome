# Asia sweep FVG · pre-registration 0.2 (written after gold development, before any other data)

## What development said (gold 19 Feb – 24 Jun 2026, `results/xau_development.json`)

Rule 0.1 (FVG edge, 5 min, break-even at 1R) **failed its development line**: 65 trades, +4.3R, PF 1.12, beats 74.7 %
of same-risk random runs (needed 90 %), −4.5R without its best 3 days, first half of development negative. By the
pre-registration it is not taken further: validation and holdout were **not** read for 0.1.

Of the 12 pre-set variations, one family was positive in **both halves** with positive neighbours: **entry at the FVG
middle, break-even off** (3 / 5 / 10 min: +15.1 / +19.9 / +13.0R). Break-even cost more than it saved whenever the
entry was the middle (lesson 10 again).

## Rule 0.2 (frozen now)

Rule 0.1 with two changes only: **limit at the FVG middle** (not its near edge) and **no break-even move** (SL stays
past the sweep extreme until TP 3R, SL or the 04:00 NY time exit). Fill window stays 5 min. Everything else unchanged.

Development (in-sample, chosen from 12 cells, so optimistic): 60 trades, 42 % won, +19.9R, PF 1.50, +11.1R without the
best 3, beats 93.9 % of random. TP 2R / 4R neighbours: +4.0R / +17.8R.

## One look each, pass line (all must hold)

1. Gold validation 24 Jun – 17 Aug 2026: net R > 0.
2. Gold holdout 17 Aug – 10 Nov 2026: net R > 0.
3. Silver development 19 Feb – 1 Aug and silver sealed 1 Aug – 10 Nov: net R > 0 in each (silver ticks).

If it passes: present to the owner as a paper candidate (doc 81 §4 needs his go to go live). If not: report and stop.
