# Learnings — EMA 5/9 hammer (29 Nov) and EMA20 reclaim (30 Nov) studies

Owner, 30 Nov 2026: "Keep every finding and learning." One place for what these two studies taught, with the
evidence behind each line. Newest last. Exploratory findings are marked (E).

## A · About scalping on CoinDCX (both studies)

1. **Fees decide 1–5M scalps.** A trade that lasts one candle cannot pay a 0.02–0.12 % round trip. The hammer's EMA
   exit fired within one candle (median hold 1 candle), fees took 30–65 % of gross on metals and > 100 % on crypto.
   The EMA20 reclaim held 30–50 min and fees took only 8–17 % — the stop's distance, not the timeframe, sets this.
2. **Most popular retail patterns are coin flips here before fees.** Hammer at EMA after a 5/9 cross: 5,914 trades,
   every feature bucket ≈ 0 ATR gross. EMA20 reclaim alone: gross PF 0.78–1.15 on six markets.
3. **Crypto (BTC, ETH) loses everywhere** at 1–5M with these patterns: fee 0.059 % a fill (unconfirmed) is too heavy.
4. **An island is luck.** Gold 3M hammer (gross PF 2.2) vanished at 2M/4M and depended on 3 trades. Always check
   neighbouring timeframes / lengths and "without the best 3".
5. **Sessions split on small samples flip.** Crude: Asia +9.69 in development, −0.86 sealed; New York the reverse.
   Never drop a session on < ~100 trades per cell.

## B · About method

6. **The random control must mirror the risk, not the rule.** Mirroring to the hammer's other end gave the random
   side a tiny stop and near target and flattered it. Use same entry, coin-flip side, same risk size.
7. **Pre-register, then a one-shot sealed test is honest and decisive.** Crude v0.2 looked good on development
   (PF 1.22) and failed sealed (PF 0.98). Win rate held (38.3 → 37.5 %); the margin above fees did not.
8. **Walk-forward with rank correlation tells structure from noise.** Exit rankings agreed between halves
   (Spearman 0.55–0.78) → exit lessons are structure. Filters like "IST 05–15h" and "EMA gap" were top on one half and
   faded on the other → noise.
9. **R-average vs points can disagree** (small-risk trades produce large R). Report both; with fixed lots money =
   points, with fixed risk per trade money = R.

## C · About this entry (EMA20 reclaim, pullback, break) — crude, 5M

10. **A trend filter is the only entry filter that helped**: price beyond a rising/falling 5M EMA50 lifted gross R on
    all four CME-type markets (gold, silver, crude, natgas), not on crypto. Only crude cleared fees.
11. (E) **55 % of losers are wrong from the start** (never +0.5R, median stop after 14 min). Exits cannot fix them.
12. (E) **21 % of losers had been ≥ +1R** (median best +1.38R at 31 min) before the stop.
13. (E) **Winners dip ≈ −0.5R first, then run ≈ +5R over ≈ 4 hours.** So break-even moves, half booking, time stops
    and tight trails all *lowered* results in both halves; a wide target (3–5R) raised them. Expected R before fees by
    target: 1R +0.06, 2R +0.19, 3R +0.30, 4R +0.34, 5R +0.18.
14. (E) **Buy dips inside a move, not turns.** Winners had a 2-hour move into the reclaim of 1.31 ATR in their
    direction; losers 0.79–0.84. A filter "prior 2 h run ≥ 0.5–1.0 ATR" helped in both halves.
15. (E) **Candidate v0.3** (crude): v0.2 + prior run ≥ 0.75 ATR + 4R, no protection: 189 trades, 31 % won,
    PF 1.64 (gross 1.88), +33.2 pts, DD −5.5, PF 1.80 / 1.42 by half, 7 of 8 months positive. Found on all data →
    needs data nobody has seen.

## D · Drill results (30 Nov, `DRILL_PLAN.md`)

16. **v0.3 does NOT replicate (pre-registered FAIL).** On gold, silver, natgas, BTC, ETH (development): better than
    v0.2 on 4 of 5, but PF ≥ 1.10 on **0 of 5**. Gold got much worse (0.85 → 0.48).
17. **The two parts of v0.3 behave differently across markets.** The wide target (let winners run) lifts gross PF on
    natgas, BTC, ETH — a fairly general property of this entry. The 2-hour prior-run filter does not travel (hurts gold
    and silver) → probably crude-specific, maybe luck. Crude v0.3 should be treated as partly overfit.
18. **Cost stress (crude):** v0.3 keeps PF 1.34 at 3 × slippage + 1 tick worse entry; v0.2 drops to 0.95. Wide
    targets make a rule far less sensitive to costs — another reason they matter in scalping.
19. (E) **"Wrong from the start" entries are mostly unpredictable at entry** (room to recent highs/lows, place in
    the day, break candle, pullback depth, risk size, minutes to entry: no pattern holding in both halves). That is
    what the stop is for. Only two features agree in both halves: **with the 15M EMA50 trend** (+0.31 / +0.20 R a
    trade vs −0.09 / −0.09 against) and **not right after a candle closing at its extreme in our direction**
    (chasing: −0.03 / −0.10 R).
20. **Big picture:** the edge that shows up comes from **trend** (EMA50 on 5M, maybe 15M) and from **letting
    winners run**, not from the reclaim/pullback pattern itself. This entry behaves like a trend-following trade and
    should be designed as one.

## E · Trade management on crude (30 Nov, `MANAGE_PLAN.md`, EXPLORATORY, both halves)

21. **Moving to break-even does not pay on this entry — in any form tested.** Touch, 5M-close confirmed, soft
    (stop to −0.5 / −0.25R), timed (after 30–120 min), at +1 / +1.5 / +2R: every one gives up 1.4–2.3 × more R on
    winners than it saves on losers (e.g. BE at +1R: +95R saved, −139R given up). Same for the 5M structure trail and
    for booking ⅓ or ½ at +2R. Reason: winners first dip ≈ −0.5R and only run later.
22. **What does cut stop hits without hurting winners:** (a) **no progress** — if the trade has not reached +0.5R
    after 30 min, move the stop to −0.5R (or exit after 60 min); (b) **early invalidation** — exit if one of the first
    2 five-minute candles closes back beyond EMA20. On v0.3 4R: full stops 69 % → 62 % of trades, PF 1.64 → 1.82,
    worst DD −5.5 → −4.8, better in both halves (A 1.80 → 1.89, B 1.42 → 1.71).
23. **The no-progress rule is direction-specific; the EMA20 early exit is not.** With no-progress alone the random
    control stays beaten (0.5 % of random runs as good); adding the EMA20 exit lets the random side improve too
    (13 %), so its gain is a generic "cut losers fast", not information about direction.
24. **Timing matters:** no-progress at 20 min is too early (kills winners: PF 1.56); 30–60 min is a plateau (1.70–1.82).

## F · Wait, then enter (30 Nov, `WAIT_PLAN.md`, EXPLORATORY, both halves)

25. **Owner's idea works: waiting for the market to prove the trade halves the stop-outs.** Entering only after price
    moves +0.75R beyond the break (stop and target prices unchanged): v0.3 setups 111 trades, 52 % won (was 31 %),
    PF 2.02 (A 2.20 / B 1.77, was 1.80 / 1.42), worst DD −3.7 (was −5.5), full stops 48 % (was 69 %); all 126
    "wrong from the start" setups never fill, ~1 of 106 4R winners is missed.
26. **It does not add money, it makes the same money with ~40 % fewer trades:** net +34.3 vs +33.2 (v0.3), +32.9 vs
    +33.7 (v0.2). Each avoided −1R loss is paid for by a larger loss on the trades that do fill (same stop, higher
    entry → −0.64 vs −0.40 a loss) and smaller wins. Fewer trades = less fee/slippage exposure and an easier ride.
27. **Keep the target at the original price.** Re-measuring the target as 4R of the bigger risk puts it beyond where
    winners go: every variant got worse (e.g. +0.75R: PF 1.62 → 1.04 on all setups).
28. **Waiting by price beats waiting by time.** +0.25 → +0.5 → +0.75 → +1.0R is a smooth plateau (PF 1.65 → 1.74 →
    2.02 → 1.90); waiting 10–20 minutes misses fast winners (~35 of 106) and is unstable between halves; the
    break-retest misses ~43 winners that never come back. A 5M close beyond the break is in between (PF 1.77, 1.88
    with the no-progress rule).

## G · Open (next ideas, not run)

- Pre-registered cross-market test of "with the 15M EMA50 trend" + wide target (the one feature consistent in both
  crude halves).
- Redesign as trend following: trade only inside an established 15M / 1H trend, enter on the 5M reclaim, exit with
  a wide target or a higher-timeframe trail.
- Crude's only clean data now = live recordings from 30 Nov on.
