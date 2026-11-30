# Drill plan (30 Nov 2026): replicate v0.3 on other markets, entry quality, cost stress

Owner, 30 Nov 2026: "Keep every finding and learning. Now drill more." Written before the runs.

## 1 · Replication on the five markets that did not shape v0.3 (pre-registered test)

v0.3 was found on crude. Run the **same frozen rule** — v0.2 entries (EMA20 reclaim + pullback + break + EMA50
trend) + prior 2 h run ≥ 0.75 ATR in the trade's direction + target 4R, no break-even, no trail, one trade at a time —
on gold, silver, natural gas, bitcoin, ether, **development periods only** (as before; their sealed data stay sealed),
5M, each market's own costs. Compare with v0.2 (2R, no prior filter) on the same data.

**Pass (the idea replicates) — both:**
1. v0.3's net PF is higher than v0.2's on at least **4 of 5** markets;
2. v0.3's net PF ≥ 1.10 on at least **3 of 5** markets.

Also reported: gross PF (crypto fees are heavy), trades, win %, net, drawdown, random control, without best 3, and
the neighbours prior ≥ 0.5 / 1.0 ATR and 3R / 5R.

## 2 · Cost stress (crude, all data to 27 Nov)

v0.3 with slippage 2 × and 3 × the profile's (0.02, 0.03 a fill), and with entry one tick worse.

## 3 · The "wrong from the start" entries (crude, EXPLORATORY)

Losers that never reached +0.5R vs the rest, on features known at entry: room to the target (distance to the
highest high / lowest low of the last 1 / 4 / 24 h, in R), the break candle (range, close location, and the 1M
volume of the break vs the 20-candle average), entry distance beyond the marked level, place in the IST day's range,
15M and 1H EMA trend, pullback depth (C1/C2 extreme vs EMA20), minutes from C0 close to entry. Any idea found is
checked in both halves (Apr–Jul / Aug–Nov) before it is called a finding.
