# EMA5 0.5 · "flip to the other side" test · gold · 2026-11-01

**RESEARCH ONLY: development data only (19 Feb – 24 Jun 2026 IST); validation and holdout stay sealed. Not in
Sentinel. Never an order.** Script: `scripts/ema5_snapback_05_flip.py`. Results: `results_0_5/flip.csv` (all runs),
`results_0_5/flip.json` (the trades of gap 0 · 10/10 · flip).

## 1. The owner's idea (ref.png, 2026-11-01)

On 31 Oct the 01:24 IST **buy** (3893.62) was open when a very clean **sell** setup formed at 01:51: a gap at 01:36,
a 100 % return candle at 01:45 and a confirm at 01:48. The rule ("one trade at a time") skipped the sell, and the buy
then hit its stop at 02:12 (−10.78 pts). Owner: *"what i want if that happens flip the trade on sale side"*.

**The example by itself** (recorder data, a sealed-period date, so it only checks the rule, not the result):

| | Rule 0.5 (skip) | Flip |
|---|---:|---:|
| Buy 01:24 @ 3893.62 | stop 3883.62 at 02:12 → **−10.78** | closed at the sell's entry 3890.51 at 01:51 → **−3.89** |
| Sell 01:51 @ 3890.51 (stop 3900.51 / target 3880.51) | not taken | low 3882.66 before the close; still open at the weekend close 3884.99 (02:29) → **≈ +4.74 open** |
| Total | **−10.78** | **≈ +0.85** (sell unresolved) |

Here the flip clearly helps. The question is whether it helps **in general**.

## 2. What was tested (fixed before the run)

All runs use the same rule 0.5 signals (gap → return ≥ 45 % → confirm ≥ 0.35 → entry at the next open, cancel 0.25),
the same 1M exit walk (stop and target in one minute = stop), and a fee of 0.01 % per fill on every close (a flip
close too), at 0.40 lots. The only thing that changes is **what happens when a setup comes while a trade is open**:

| Policy | When a new setup is ready while a trade is open |
|---|---|
| **skip** | ignore the new setup (today's rule 0.5) |
| **flip** | opposite side: close the open trade at the new entry open and take the new trade; same side: ignore |
| **flip_if_losing** | as flip, but only if the open trade is losing at that moment (the ref.png case) |
| **exit_only** | opposite side: close the open trade, take nothing (added after the first run, see §4) |
| **renew** | any new setup closes the open trade and is taken (same side = a fresh stop / target) |
| **all** | every setup is its own trade, several can be open at once (reference) |

Grid: exits **stop 10 / target 10** and **stop 10 / target 7** × minimum gap **0** (the agreed rule) and **1** (best
gap from the grid, §10.15). Check first: the 0.5 rule reproduces the nine owner charts (26 / 26 entries), and the
**skip** row reproduces the known 0.5 result exactly (999 trades, −$482.26).

## 3. Results (development data, 4 months)

### Gap 0 (the agreed rule)

| Exit | Policy | Trades | Win % | Net $ | PF | Max drawdown $ | Sells $ | Buys $ |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| 10 / 10 | **skip** | 999 | 48.7 | **−482.26** | 0.79 | 517 | −96.83 | −385.43 |
| 10 / 10 | flip | 1,306 | 43.6 | −572.92 | 0.77 | 614 | −114.24 | −458.69 |
| 10 / 10 | flip_if_losing | 1,243 | 43.4 | −520.31 | 0.79 | 559 | −93.76 | −426.55 |
| 10 / 10 | exit_only | 1,083 | 43.5 | −521.35 | 0.76 | 549 | −106.41 | −414.94 |
| 10 / 10 | renew | 1,462 | 43.8 | −623.81 | 0.76 | 660 | −146.27 | −477.54 |
| 10 / 10 | all | 1,462 | 49.3 | −627.37 | 0.81 | 658 | −62.73 | −564.63 |
| 10 / 7 | **skip** | 1,101 | 56.8 | −566.19 | 0.73 | 611 | −151.09 | −415.09 |
| 10 / 7 | flip | 1,341 | 52.0 | −581.00 | 0.74 | 644 | −153.26 | −427.74 |
| 10 / 7 | flip_if_losing | 1,332 | 52.3 | −571.42 | 0.75 | 635 | −147.87 | −423.55 |
| 10 / 7 | exit_only | 1,162 | 52.2 | **−526.82** | 0.74 | 578 | −139.97 | −386.85 |
| 10 / 7 | renew | 1,462 | 51.2 | −631.23 | 0.73 | 694 | −185.77 | −445.46 |
| 10 / 7 | all | 1,462 | 57.7 | −656.18 | 0.76 | 713 | −140.34 | −515.84 |

### Gap 1

| Exit | Policy | Trades | Win % | Net $ | PF | Max drawdown $ | Sells $ | Buys $ |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| 10 / 10 | **skip** | 547 | 50.3 | **−193.72** | 0.84 | 250 | **+15.84** | −209.55 |
| 10 / 10 | flip | 597 | 46.6 | −307.63 | 0.76 | 368 | −39.61 | −268.03 |
| 10 / 10 | flip_if_losing | 588 | 47.5 | −252.85 | 0.80 | 313 | −8.50 | −244.35 |
| 10 / 10 | exit_only | 551 | 47.6 | −239.77 | 0.79 | 296 | +1.81 | −241.57 |
| 10 / 10 | renew | 609 | 46.1 | −320.21 | 0.76 | 380 | −41.15 | −279.06 |
| 10 / 10 | all | 609 | 49.1 | −273.45 | 0.80 | 334 | −23.97 | −249.48 |
| 10 / 7 | **skip** | 568 | 57.8 | −255.22 | 0.76 | 310 | −47.85 | −207.37 |
| 10 / 7 | flip | 600 | 55.2 | −304.88 | 0.72 | 356 | −73.21 | −231.67 |
| 10 / 7 | flip_if_losing | 599 | 55.3 | −304.81 | 0.72 | 356 | −70.76 | −234.06 |
| 10 / 7 | exit_only | 571 | 55.7 | −271.78 | 0.74 | 323 | −56.28 | −215.50 |
| 10 / 7 | renew | 609 | 54.7 | −307.64 | 0.72 | 359 | −74.75 | −232.89 |
| 10 / 7 | all | 609 | 57.5 | −285.46 | 0.75 | 338 | −65.57 | −219.89 |

**Flip is worse than skip in all 4 combinations** (by $15 to $114). Flip-if-losing is also worse in all 4. The one
"better" row is exit_only at 10 / 7, gap 0 (−$526.82 against −$566.19). It is worse in the other three
combinations, so it is not a robust improvement.

## 4. Why the flip does not help: the two halves of a flip

Each flip does two things: it **closes the open trade early**, and it **opens a new trade the other way**. They were
measured separately (gap 0 and gap 1, 10 / 10):

| Run | Flips | Closed trades at the flip | Same trades if held | Held trades that would have won | New (flipped-in) trades | New trades won |
|---|---:|---:|---:|---:|---:|---:|
| gap 0 · flip | 331 | −$579.54 | −$599.47 | 106 / 331 (32 %) | **−$69.99** | 150 / 331 (45 %) |
| gap 0 · flip_if_losing | 265 | −$561.79 | −$598.80 | 70 / 265 (26 %) | **−$34.87** | 121 / 265 (46 %) |
| gap 1 · flip | 51 | −$86.28 | −$47.49 | 22 / 51 (43 %) | **−$65.38** | 19 / 51 (37 %) |
| gap 1 · flip_if_losing | 41 | −$91.12 | −$75.70 | 13 / 41 (32 %) | **−$37.58** | 17 / 41 (41 %) |

What this shows:
1. **The owner's reading is right on the first half.** When an opposite setup forms, the open trade usually goes on
   to lose: only 26–32 % of those trades would have won at gap 0. Closing them early saved about $20–37 at gap 0.
   At gap 1 the opposite setups are rarer, and closing early cost money.
2. **The second half loses.** The new trade the other way won only 37–46 %. At 10 / 10 with fees it needs about
   54 % to break even (a win nets ≈ +9.2, a loss ≈ −10.8). A strong opposite setup inside a running move is often just a pullback, and price then
   resumes the first trade's direction.
3. **Knock-on effect:** a flip or an early exit frees the "one trade" slot, so more later setups are taken (999 →
   1,306 trades at gap 0). Those extra trades lose at the same rate as all the others.

## 5. Conclusion

- The ref.png case is real and the flip wins there (−10.78 → ≈ +0.85). Over 4 months of development data it does not
  generalise: flipping is worse in every tested combination. The best flip variant (flip_if_losing) still loses
  $5–59 more than skip.
- The useful by-product: **an opposite setup is a warning sign for the open trade** (only about 3 in 10 of those
  trades go on to win). That could be used as an **exit** signal, but the exit-only test is mixed (better at 10 / 7,
  gap 0; worse in the other three), so it is not an improvement yet.
- Nothing changes in Sentinel. The live signals keep rule 0.5 with skip; a skipped opposite setup is still messaged
  (marked "overlap"), so the owner sees it and can decide by hand.

## 6. Possible next steps (owner decision; none run)

1. **Exit-only, tighter:** close only when the opposite setup's return candle is very strong (e.g. body ≥ 80 %, like
   the 100 % candle in ref.png), not on every opposite setup.
2. **Flip only for sells:** sells are the stronger side all along (gap 1 skip: sells +$15.84, buys −$209.55). Test
   "a sell setup flips an open buy; a buy setup never flips a sell".
3. Any change that looks better on development data needs a pre-registered validation run before it goes near
   Sentinel.

## 7. Follow-up: sells-only flip (owner 2026-11-01: "yes test sells only flip")

Same data, signals and exits. Two added policies (§6 idea 2, fixed before the run):

| Policy | When a new setup is ready while a trade is open |
|---|---|
| **flip_sell** | a **sell** setup during an open **buy**: close the buy at the sell's entry open, take the sell; every other case: skip |
| **flip_sell_if_losing** | as flip_sell, only while the open buy is losing at that open (the ref.png case) |

### Results

| Gap | Exit | skip $ | flip (both sides) $ | **flip_sell** $ | **flip_sell_if_losing** $ | Flips |
|---|---|---:|---:|---:|---:|---:|
| 0 | 10 / 10 | −482.26 | −572.92 | **−471.10** | **−441.28** | 118 / 103 |
| 0 | 10 / 7 | −566.19 | −581.00 | **−534.19** | **−535.68** | 96 / 94 |
| 1 | 10 / 10 | −193.72 | −307.63 | −259.25 | −214.55 | 27 / 21 |
| 1 | 10 / 7 | −255.22 | −304.88 | −277.98 | −277.98 | 14 / 14 |

Detail of the best row (gap 0, 10 / 10, flip_sell_if_losing): 1,098 trades, 47.2 % won, PF 0.81, max drawdown $493
(skip: 999 trades, 48.7 %, PF 0.79, $517).

### The two halves again

| Run | Buys closed by the flip | Same buys if held | Held buys that would have won | New sells | New sells: avg net per trade (± 1 standard error) |
|---|---:|---:|---:|---:|---:|
| gap 0 · 10/10 · flip_sell | −$223.05 | −$220.08 | 37 / 118 (31 %) | 118, 55.9 % won, +$11.95 | +0.25 pts ± 0.92 |
| gap 0 · 10/10 · flip_sell_if_losing | −$232.43 | −$242.48 | 26 / 103 (25 %) | 103, 58.3 % won, +$29.55 | +0.72 pts ± 0.98 |
| gap 0 · 10/7 · flip_sell | −$219.09 | −$256.69 | 24 / 96 (25 %) | 96, 63.5 % won, −$5.07 | −0.13 pts ± 0.84 |
| gap 1 · 10/10 · flip_sell | −$45.12 | −$22.25 | 12 / 27 (44 %) | 27, 37.0 % won, −$38.25 | −3.54 pts ± 1.89 |

### What it means

1. **Sells-only is the first flip variant that beats skip**, but only at gap 0 (the agreed rule): by $11 to $41 over
   4 months (10/10: −$482 → −$441 at best; 10/7: −$566 → −$534). At gap 1 it is worse in both exits.
2. **The direction matters, as the owner expected.** At gap 0 a buy-into-sell flip is close to break-even (the new
   sells average +0.25 / +0.72 pts and win 56–58 %). A sell-into-buy flip loses (the both-sides flip was −$70 on its
   new trades, §4). An open buy facing a sell setup goes on to win only 25–31 % of the time.
3. **It is not proven.** The new sells' average (+0.72 pts) is smaller than its own noise (± 0.98 pts) on about 100
   trades, and the whole gain ($11–41) is small next to a $440–570 loss. It does not hold at gap 1 either. On this
   evidence it is a lean, not an edge.
4. **The strategy still loses with or without it.** The main loss is the buys (−$359 of the −$441 in the best row).

### Recommendation

- Keep Sentinel unchanged (rule 0.5, skip). A sell setup during an open buy is already messaged (marked "overlap"),
  so the owner can flip by hand and see how it goes live.
- If it is kept as a candidate: pre-register **"gap 0 · flip_sell_if_losing"** as a single variant (no more tuning)
  and judge it on the validation period in one run, together with the larger question of whether buys should be
  taken at all (sells-only trading at gap 1 was the only setup near break-even, §10.15).

## 8. Deep study: every way to handle an opposite setup (owner 2026-11-01)

Owner: *"if buy flip clear lose, analyse all the way: buy flip, or not wait, close the trade, save money, or your
idea — think deep with data in all possible ways"*. Script `scripts/ema5_snapback_05_conflict.py`; results
`results_0_5/conflict_events.csv` (Part A), `conflict_policies.csv` (Part B), `conflict_tighten.csv` (Part C).

### 8.1 Part A · the moments themselves (gap 0, stop 10 / target 10; 243 moments in 4 months)

Every trade of today's rule during which a setup on the other side became ready (the first one). For each: what the
open trade did if held, what closing it right then gives, and what the new trade did on its own.

| Open trade · new setup | Moments | Held trade won | Close now vs hold | Close now was better | New trade won | New trade avg | Flip vs hold |
|---|---:|---:|---:|---:|---:|---:|---:|
| **buy open · sell setup** | 123 | 30 % | **+$10.47** | 70 % | 56 % | +0.29 pts | **+$24.63** |
| **sell open · buy setup** | 120 | 36 % | **−$23.07** | 64 % | 43 % | −2.27 pts | **−$132.16** |

The same at stop 10 / target 7: buy open +$32.64 (close) / +$23.19 (flip); sell open −$20.75 (close) /
−$105.38 (flip). At gap 1 every column is negative in both directions.

**Your question: "the buy flip clearly loses, so don't flip, just close the sell and save money?"** The data says
**no**:
- Closing a sell when a buy setup appears **loses** $23 (10/10) and $21 (10/7) compared with holding it, and also
  at gap 1 (−$14 / −$8).
- Closing was the better choice 64 % of the time, yet it still loses on average. The cause: when a buy setup forms,
  the open sell is usually already 2–5 points down, so closing saves only the last few points. Meanwhile 36 % of
  those sells still go on to hit the target (+9.2). Closing them throws away +9.2 each, and that outweighs the
  small savings.
- By open points (sell open · buy setup, gap 0, 10/10): only the "−5 … −2 down" group shows a saving (+$19.65 on 51
  moments). Every other group loses. It does not repeat at 10/7 (+$2.44) or at gap 1 (−$4.70), so it is noise.

**Why the buy flip loses so clearly:** the buy taken against an open sell wins only 43 % at 10/10 (break-even needs
about 54 %) and averages −2.27 pts. It is worst when the sell is already more than 5 points down (27 % won,
−5.49 pts): that buy setup forms inside a strong fall and fails. A buy setup forming inside a fall is the weakest
setup in the whole strategy.

**The other direction (buy open, sell setup) is the mirror:** the open buy usually goes on to lose (30 % won), the
new sell wins 56 %, and both closing and flipping gain a little. That is what you saw in ref.png, and it is real at
gap 0, but small.

**Setup strength does not explain it.** Grouped by the new return candle's body share (45–60 / 60–80 / ≥ 80 %),
the best group changes from one exit to the other (10/10: the weakest candles best; 10/7: the strongest candles
best). There is no consistent "strong setup → act" rule in the data.

### 8.2 Part B · 25 full policies × 4 settings, with the knock-on effects

Action on an opposite setup, chosen separately for an open buy and an open sell (ignore / exit / exit-if-losing /
flip / flip-if-losing). Gain against today's rule in $ over 4 months, and in how many of the 4 settings it is better
(and better in both halves of the period). Selected rows (all 25 in the CSV):

| When a buy is open | When a sell is open | gap 0 · 10/10 | gap 0 · 10/7 | gap 1 · 10/10 | gap 1 · 10/7 | Better in | Both halves better in |
|---|---|---:|---:|---:|---:|---:|---:|
| flip if losing | ignore | +56.28 | +30.51 | −28.92 | −22.76 | 2 of 4 | 0 |
| exit if losing | exit if losing | +11.16 | +44.94 | −25.74 | −16.56 | 2 of 4 | 1 |
| exit if losing | ignore | −7.66 | +44.36 | −16.84 | −6.57 | 1 of 4 | 1 |
| **ignore (today)** | **ignore (today)** | 0 | 0 | 0 | 0 | — | — |
| ignore | **exit** (close the sell) | +12.58 | −10.97 | −6.84 | −3.65 | 1 of 4 | 0 |
| ignore | exit if losing | +14.93 | −10.97 | −1.35 | −3.65 | 1 of 4 | 0 |
| flip | flip (both ways) | −90.66 | −14.81 | −113.91 | −49.66 | 0 of 4 | 0 |
| ignore | **flip** (into the buy) | −153.04 | −97.62 | −41.32 | −26.64 | 0 of 4 | 0 |

- **Flipping into a buy is the worst choice of all 25, in every setting.** That result is solid.
- **Closing the sell on a buy setup saves nothing** (better in 1 of 4 settings; total −$9).
- **No policy beats today's rule in all 4 settings**, and none is better in both halves of more than one setting.
  The best total (+$35, "flip a losing buy into the sell") comes entirely from gap 0 and is negative at gap 1.
  With 100 runs on one data set, a +$30–60 best row is about what chance alone produces.

### 8.3 Part C · my idea: keep the trade, tighten its stop

On an opposite setup, keep the open trade (it can still win) but move its stop to k = 2 / 3 / 5 points beyond the
price at that moment (only if tighter). For an open buy, an open sell, or both:

| Tighten | gap 0 · 10/10 | gap 0 · 10/7 | gap 1 · 10/10 | gap 1 · 10/7 |
|---|---:|---:|---:|---:|
| sells only, 2 pts | **+41.14** | +16.46 | −19.65 | −9.19 |
| both, 3 pts | +30.63 | +27.74 | −38.21 | −15.93 |
| both, 2 pts | +2.17 | +37.70 | −29.78 | −12.70 |
| both, 5 pts | +17.68 | +26.88 | −26.78 | −2.83 |

The same pattern again: gains of $15–40 at gap 0, losses at gap 1. Tightening helps a sell as much as closing it
hurts. A sell facing a buy setup is better kept alive with a small stop than closed, but still not reliably.

### 8.4 What it all says

1. **Settled: never flip into a buy.** It loses in every setting, both halves, every way it was cut.
2. **Closing a sell when a buy setup appears does not save money.** About a third of those sells still win, and
   closing them early costs more than it saves on the losers.
3. **Everything else (closing or flipping a losing buy, tightening stops) helps only at gap 0 and turns into a loss
   at gap 1.** Gap 0 takes many weak setups, so trades often meet an opposite setup while already losing; any early
   exit trims those. At gap 1 the moves are cleaner, and holding is better.
4. **The size of the prize is small.** The best conflict rule moves the result by $30–60 out of a $480–570 loss over
   4 months. The loss comes from the entries (buys lose $350–500 at gap 0 and $200–270 at gap 1 under every one of the 25 policies), not from how conflicts are handled.
   No conflict rule turns the strategy positive.

### 8.5 Recommendation

- Sentinel stays unchanged. A setup during an open trade is already messaged (marked "overlap"), so you see it and
  decide by hand. The data's one firm rule for that moment: **don't flip into the buy**.
- The bigger lever is the buy side itself, not conflict handling. Next research step, if you agree: a
  pre-registered **sells-only** version at gap 1 (the only near-break-even row so far, §10.15), judged once on the
  validation period. The conflict question mostly disappears with it, because sells-only never has an open buy.

## 9. Validation run: sells only, gap 1 (owner go 2026-11-01: "yes test sells only gap 1 on validation")

### 9.1 Pre-registration (written before the validation data was read)

- **Period:** validation, 24 Jun – 17 Aug 2026 IST (entries in it), opened for this one test by the owner. **The
  holdout (from 17 Aug) stays sealed.**
- **Rule (fixed, no tuning):** rule 0.5 (doc 47 §10.14) with minimum gap **1**, body ≥ 45 %, cancel 0.25, confirm
  0.35. The watch runs on both sides exactly as in the rule; **only sell setups are traded**, one trade at a time.
  Entry at the open of the candle after the confirm candle.
- **Primary exit:** stop 10 / target 10. **Secondary (reported, not judged):** stop 10 / target 7.
- **Costs:** 0.01 % per fill, no slippage; 1M walk, both levels in one minute = the stop; 0.40 lots.
- **Pass line (primary):** net result after fees **> $0** with **at least 30 trades**. Anything else = fail. A pass
  means "worth a forward test", not "proven"; a fail means the sells-only idea is recorded as not confirmed.
- **Reference:** the same rule on the development period, from the same script (run in the same pass).
- Script: `scripts/ema5_snapback_05_validation.py` (one run, no reruns with changes).

### 9.2 Result: **FAIL** (one run, as registered; results `results_0_5/validation_sells_gap1.json`)

| Period · exit | Trades | Won | Net $ | Avg per trade | PF | Max drawdown | Worst losing streak | By month ($) |
|---|---:|---:|---:|---:|---:|---:|---:|---|
| **validation · 10/10 (primary)** | **108** | **52.8 %** | **−11.58** | −0.27 pts | 0.95 | $69.77 | 5 | Jun +14.52 · Jul −11.57 · Aug −14.53 |
| validation · 10/7 | 111 | 58.6 % | −38.56 | −0.87 pts | 0.81 | $75.00 | 5 | Jun +14.92 · Jul −37.01 · Aug −16.46 |
| development · 10/10 (reference) | 303 | 53.8 % | −22.41 | −0.18 pts | 0.96 | $106.15 | 6 | Feb +24 · Mar +11 · Apr −53 · May −24 · Jun +20 |
| development · 10/7 (reference) | 303 | 61.4 % | −61.61 | −0.51 pts | 0.88 | $132.47 | 4 | Feb +8 · Mar +1 · Apr −63 · May −43 · Jun +36 |

The pass line was net > $0 with at least 30 trades. 108 trades at −$11.58 is a **fail**.

What it shows:
1. **The validation result matches development.** PF 0.95 against 0.96, and the win rate 52.8 % against 53.8 %. The
   sells-only rule behaves the same on unseen data. It does not break; it is just not profitable.
2. **It is close to break-even, just short.** At 10/10 with fees, break-even is about 54 % won; it wins 53–54 %. The
   average trade is −0.2 to −0.3 pts, while the fee alone is about 0.7–0.8 pts per trade (0.01 % on each side at a gold price of 3,300–4,000). Before fees, the setup
   makes roughly +0.5 pts a trade, and the fee takes all of it. That +0.5 is smaller than its own noise
   (about ±1 pt on 108 trades), so it is not a proven edge either.
3. **Sells-only traded alone made −$22 on development**, not the +$15.84 the sells showed inside the both-sides run
   (§10.15). Without buys blocking the slot, it takes more sells, and the extra ones were weaker.
4. **Target 7 is worse than 10 in both periods.** It wins more often but does not cover the larger stop.
5. **No single month decides it:** +$15 in late June, then −$12 and −$15. Losing months come in runs (Apr–May on
   development, Jul–Aug on validation), which looks like a market-regime effect rather than chance per trade.

### 9.3 Conclusion

- **EMA5 0.5 sells-only at gap 1 is recorded as "not confirmed on validation".** Together with §10.15–10.18 and §8:
  every tested EMA5 0.5 variant loses after fees on development, and the one candidate taken to validation lost
  there too, by a similar small amount.
- The only remaining angle with any sign of life is **cost**: the rule is about +0.5 pts a trade before fees. It
  could only pay with lower costs (maker fees / limit entries) or a larger target with the same win rate, and both
  of those would be new hypotheses needing a fresh test period. The holdout stays sealed for that.
- **Sentinel is unchanged.** The live signals keep running as the owner's live test (rule 0.5, both sides,
  switches on the page). The validation period has now been used once for EMA5; any further EMA5 change can no
  longer be judged on it.

## 10. Candle stop (1 point beyond the candle) vs fixed stop 10 (owner 2026-11-01)

Owner: *"check or confirm: candle 1 point up / down, or fixed SL 10 — which saves money when wrong"*. Development
data only (validation was used once in §9; the holdout stays sealed). Script `scripts/ema5_snapback_05_stops.py`,
results `results_0_5/stops.csv`. Stops (sell; buy mirrored): **fixed 10** · **return+1** = the return candle's high
+ 1 · **setup+1** = the highest high from the first gap candle to the confirm candle + 1 · **return+1 ≤ 10** = return+1
but never wider than 10.

### 10.1 Same setups, target 10: what the candle stop saves when wrong, and what it costs

| Setting | Stop | Typical risk | Fixed-10 losers: loss each | Saved on losers | Fixed-10 winners knocked out | Cost on winners | **Net vs fixed 10** |
|---|---|---:|---:|---:|---:|---:|---:|
| gap 0 · both | return+1 | 6.3 pts | −7.12 instead of −10.94 | +$1,130 | 163 / 721 (23 %) | −$949 | **+$181** |
| gap 0 · both | setup+1 | 10.1 pts | −9.19 instead of −10.94 | +$518 | 60 / 721 (8 %) | −$387 | **+$132** |
| gap 0 · sells | return+1 | 6.3 pts | −7.14 | +$524 | 88 / 399 (22 %) | −$517 | +$8 |
| gap 0 · sells | setup+1 | 9.7 pts | −8.56 | +$328 | 35 / 399 (9 %) | −$225 | **+$103** |
| gap 1 · both | return+1 | 7.4 pts | −7.39 | +$440 | 57 / 299 (19 %) | −$331 | **+$110** |
| gap 1 · both | setup+1 | 12.6 pts | −9.38 | +$193 | 11 / 299 (4 %) | −$76 | **+$118** |
| gap 1 · sells | return+1 | 7.6 pts | −7.50 | +$196 | 26 / 165 (16 %) | −$153 | +$43 |
| gap 1 · sells | setup+1 | 12.5 pts | −8.69 | +$128 | 5 / 165 (3 %) | −$34 | **+$93** |

(Matched: every setup counted on its own, so "when wrong" is exactly the same trades for each stop. "return+1 ≤ 10"
is worse than return+1 everywhere: the wide-candle cases are where the candle stop helps.)

**Confirmed: the candle stop saves money when the trade is wrong, and it is worth more than it costs in all 8 rows.**
- **return+1 (tight):** a wrong trade costs about 7–7.5 pts instead of 10.94, saving about $1.40 per loss at 0.40 lots.
  The price: 16–23 % of the trades that win with fixed 10 get stopped first.
- **setup+1 (the setup's high + 1):** usually about as wide as 10 (sometimes wider), but placed where the setup is
  proven wrong. It knocks out only 3–9 % of winners, and some fixed-10 losers turn into winners (26–86 per row)
  because the stop sits above the real swing high instead of at an arbitrary 10. **The best net in most rows.**

### 10.2 The rule as traded (one trade at a time), net $ over 4 months of development

| Setting | fixed 10 · target 10 | return+1 · target 10 | return+1 · 2 × risk | setup+1 · target 10 | setup+1 · 1 × risk |
|---|---:|---:|---:|---:|---:|
| gap 0 · both | −482.26 | −308.17 | −232.83 | −270.56 | −323.17 |
| gap 0 · sells only | −96.42 | −78.87 | +23.07 | **+19.51** | **+82.03** |
| gap 1 · both | −193.72 | −121.03 | −69.98 | −51.91 | −170.90 |
| gap 1 · sells only | −22.41 | +17.42 | +87.25 | **+66.32** (PF 1.11) | **+140.44** (PF 1.19) |

- Every candle stop beats fixed 10 at target 10, in all four settings.
- With sells only, the candle stops turn the result positive. Best: gap 1 · setup+1 · target 1 × risk, **+$140.44 on
  286 trades** (55.6 % won, PF 1.19). Next: setup+1 with target 10, +$66.32 (60.5 % won, PF 1.11).

### 10.3 How much to trust it

- **The stop effect itself is solid:** a better net in all 8 matched rows, both sides, both gaps, and the same as the
  earlier exit test (§10.16 of doc 47: best sells = gap 1 · setup stop · 1R).
- **The positive totals are not proven.** They are development data only, and the best of 10 stop × target choices
  per setting, so luck flatters the best row. Validation is already used for EMA5 (§9). The only clean test left
  is the **holdout (from 17 Aug), one run**.
- If the owner wants that run, pre-register **one** rule before opening it: rule 0.5 · gap 1 · sells only ·
  **stop = setup high + 1** · target 10 (keeps the owner's fixed target; PF 1.11 here), with 1 × risk as the
  secondary.

## 11. Holdout run: sells only, gap 1, setup-high stop (owner go 2026-11-01: "first go with A")

### 11.1 Pre-registration (written before the holdout data was read)

- **Period:** holdout, entries from **17 Aug 2026 00:00 IST** to the end of the stored gold data (10 Oct 2026). This is
  the last unseen gold data for EMA5; after this run nothing unseen is left. **One run, no reruns with changes.**
- **Rule (fixed, no tuning):** rule 0.5 (doc 47 §10.14) with minimum gap **1**, body ≥ 45 %, cancel 0.25, confirm
  0.35. The watch runs on both sides exactly as in the rule; **only sell setups are traded**, one trade at a time.
  Entry at the open of the candle after the confirm candle.
- **Primary exit:** stop = **the highest high from the first gap candle to the confirm candle + 1 point**; target
  **10 points**. A setup whose stop is not above the entry is not traded (as in §10).
- **Secondary (reported, not judged):** same stop, target = 1 × risk.
- **Shown for reference only:** fixed stop 10 / target 10 on the same period.
- **Costs:** 0.01 % per fill, no slippage; 1M walk, both levels in one minute = the stop; 0.40 lots.
- **Pass line (primary):** net result after fees **> $0** with **at least 30 trades**. Anything else = fail. A pass
  means "worth a forward test on the live market", not "proven"; a fail means EMA5 is recorded as having no
  confirmed edge on gold.
- **Reference:** the same rule on the development period, from the same script (run in the same pass; it must equal
  §10.2: 299 trades, +$66.32).
- Script: `scripts/ema5_snapback_05_holdout.py`.

### 11.2 Result: **FAIL** (one run, as registered; results `results_0_5/holdout_sells_gap1_setupstop.json`)

Development check matched §10.2 exactly (299 trades, +$66.32), so the script ran the registered rule.

| Period | Exit | Trades | Won | Net | Avg pts | PF | Max DD | By month |
|---|---|---:|---:|---:|---:|---:|---:|---|
| development | **primary** setup+1 / 10 | 299 | 60.5 % | +$66.32 | +0.55 | 1.11 | $67.93 | Feb +20 · Mar +58 · Apr −5 · May −32 · Jun +25 |
| development | secondary setup+1 / 1R | 286 | 55.6 % | +$140.44 | +1.23 | 1.19 | $62.33 | |
| development | reference fixed 10/10 | 303 | 53.8 % | −$22.41 | −0.18 | 0.96 | $106.15 | |
| **holdout** | **primary** setup+1 / 10 | **106** | **52.8 %** | **−$33.24** | −0.78 | **0.86** | $39.11 | Aug −32 · Sep +16 · Oct −17 |
| holdout | secondary setup+1 / 1R | 102 | 53.9 % | +$10.84 | +0.27 | 1.05 | $26.74 | Aug +2 · Sep +31 · Oct −22 |
| holdout | reference fixed 10/10 | 108 | 49.1 % | −$45.84 | −1.06 | 0.81 | $48.07 | Aug −44 · Sep +14 · Oct −16 |

### 11.3 Conclusion

- **The primary rule fails** (−$33.24 on 106 trades, against a pass line of > $0). The win rate fell from 60.5 % to
  52.8 %; break-even with a 10-point target and a ~12.5-point stop needs about 57 %.
- **The stop finding holds:** on unseen data the setup-high stop again beat fixed 10 (−$33 vs −$46; 1R +$11 vs
  −$46). The stop limits the damage; it doesn't create an edge.
- The secondary (1R) is slightly positive (+$10.84, PF 1.05, about 0.27 pts per trade). That's within noise, and it
  was not the judged rule, so it's no evidence of an edge.
- **EMA5 snap-back is recorded as having no confirmed edge on gold.** Development, validation and holdout are all
  used. Any further check has to be a forward test on new live data (the live Sentinel signals), not another
  backtest on this data.

## 12. Option B month by month over all gold data (owner 2026-11-01: "run option B for all data and give report comperative month wise")

All three periods are used (§9, §11), so this describes the whole history (19 Feb – 10 Oct 2026); it's not a test.
One trade at a time, run continuously across the whole period; fee 0.01 % per fill; 0.40 lots; months by entry
date (UTC). Script `scripts/ema5_snapback_05_monthly.py`, results `results_0_5/monthly.csv`.

- **Live now:** both sides · gap 0 · fixed stop 10 / target 10 (the Sentinel settings today)
- **B · 10:** sells only · gap 1 · stop = setup high + 1 / target 10
- **B · 1R:** sells only · gap 1 · stop = setup high + 1 / target 1 × risk
- **Sells 10/10:** sells only · gap 1 · fixed stop 10 / target 10 (the §9 validation rule)

### 12.1 Net $ per month (trades · win %)

| Month | Period | Live now | B · 10 | B · 1R | Sells 10/10 |
|---|---|---:|---:|---:|---:|
| Feb (from 19th) | dev | +$6 (73 · 56 %) | +$20 (29 · 69 %) | −$6 (27 · 63 %) | +$24 (29 · 66 %) |
| Mar | dev | −$99 (287 · 51 %) | **+$58** (94 · 67 %) | **+$105** (91 · 56 %) | +$11 (96 · 56 %) |
| Apr | dev | −$188 (233 · 45 %) | −$5 (76 · 57 %) | $0 (69 · 52 %) | −$53 (78 · 46 %) |
| May | dev | −$87 (236 · 50 %) | −$32 (66 · 52 %) | −$19 (66 · 50 %) | −$24 (66 · 50 %) |
| Jun | dev / val | −$113 (227 · 48 %) | +$49 (51 · 65 %) | **+$94** (50 · 70 %) | +$35 (51 · 63 %) |
| Jul | val | **+$23** (200 · 56 %) | +$6 (60 · 52 %) | +$10 (60 · 50 %) | −$12 (60 · 52 %) |
| Aug | val / hold | −$75 (212 · 50 %) | −$58 (61 · 44 %) | −$21 (56 · 46 %) | −$63 (64 · 42 %) |
| Sep | hold | −$39 (217 · 52 %) | +$16 (62 · 58 %) | +$31 (61 · 59 %) | +$14 (63 · 57 %) |
| Oct (to 10th) | hold | $0 (59 · 54 %) | −$17 (13 · 39 %) | −$22 (13 · 39 %) | −$16 (13 · 39 %) |
| **Months positive** | | **2 of 9** (+Oct flat) | **5 of 9** | **4 of 9** (+Apr flat) | **4 of 9** |

### 12.2 Totals by period and overall

| Period | Live now | B · 10 | B · 1R | Sells 10/10 |
|---|---:|---:|---:|---:|
| Development (19 Feb – 24 Jun) | −$482 (999 · PF 0.79) | +$66 (299 · PF 1.11) | +$140 (286 · PF 1.19) | −$22 (303 · PF 0.96) |
| Validation (24 Jun – 17 Aug) | +$13 (361 · PF 1.02) | +$4 (107 · PF 1.02) | +$21 (105 · PF 1.10) | −$16 (109 · PF 0.93) |
| Holdout (17 Aug – 10 Oct) | −$102 (384 · PF 0.88) | −$33 (106 · PF 0.86) | +$11 (102 · PF 1.05) | −$46 (108 · PF 0.81) |
| **All, 7.7 months** | **−$572** (1,744 · 50.4 % · PF 0.85) | **+$37** (512 · 57.0 % · PF 1.04) | **+$172** (493 · 54.6 % · PF 1.15) | −$84 (520 · 52.5 % · PF 0.92) |
| **Worst drawdown** | **$634** | $69 | $71 | $131 |

(The sells 10/10 validation figure is −$15.93 here vs −$11.58 in §9: §9 started fresh at the period start; here a
trade open across the boundary blocks the next one.)

### 12.3 What the months say

- **The live settings lose almost every month** (6 of 9 negative, Oct flat, −$572 overall, drawdown $634). This is mostly
  the buys and gap 0 (§7–8).
- **Option B removes nearly all the loss:** a third of the trades and a drawdown about 1/9 as deep. B · 10 is
  roughly flat over 7.7 months (+$37, ~0.18 pts per trade); B · 1R is the best line (+$172) and is the only one
  positive in all three periods, but most of its profit comes from March and June (+$199 together).
- **Weak months are shared:** April–May and August are negative for every rule. That points to the market
  (direction/volatility), not the settings.
- **Honest read:** B · 1R was picked on development data (§10). Its later periods are small positives (+$21, +$11,
  PF 1.05–1.10), about the size of noise. Option B is a much **safer live experiment** than the current settings,
  not a proven edge.
