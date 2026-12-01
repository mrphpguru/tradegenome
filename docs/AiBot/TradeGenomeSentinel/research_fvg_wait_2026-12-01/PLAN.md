# FVG after CHoCH: how long should a pending limit wait? (1 Dec 2026, EXPLORATORY)

Owner, 1 Dec 2026 (crude 07:48 IST setup: limit 82.86 never filled, price ran through the 1R target to 84.11 while
the card still said "open"): "We have to do in-detail research how long we wait. With basic price-action knowledge
this setup is nullified now."

Written before the run. The live rule (doc 58, rule A, every signal its own trade as the all-session alerts) cancels
a pending limit only at 05:30 IST or on a 15M close beyond the start of the move. Question: which extra "void" rule
removes the bad late fills without removing the good ones?

Data: crude and natural gas, CoinDCX 1M (cache + live recorder), 1 Apr → 30 Nov 2026, through the live engine's own
`book()` (alerts/ngfvg.py) — no re-implementation. All of it has been seen before → exploratory; judged on both
halves (Apr–Jul, Aug–Nov) and both markets.

For every filled setup: minutes from the limit being placed to the fill, how far price went away from the limit
(in R) before the fill, and whether it touched the 1R target before the fill. Void rules compared (each only removes
fills, never changes a trade): target touched before the fill · moved ≥ 0.5 / 0.75 / 1R away before the fill ·
not filled within 15 / 30 / 60 / 120 / 240 minutes. Reported: fills kept, win %, net R, net R removed, per half and
market.
