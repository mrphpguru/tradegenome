# EMA buy on reverse — research report (2026-11-01)

Owner 2026-11-01: "now we have to work on a buy strategy, totally separate from the previous one; name it EMA buy on
reverse; set some rules on your best thoughts based on data". Gold, 3M candles, EMA(5); **development data only**
(19 Feb – 24 Jun 2026 IST). Validation, holdout and the live recordings after 10 Oct were not read for any buy rule.
Costs as EMA5: 0.40 lots, 0.01 % fee per fill, 1M walk, stop and target in the same minute = the stop, one buy at a time.
Scripts `scripts/explore.py`, `explore2.py`, `explore3.py`; results `results/explore*.csv`.

## 1 · Starting point

The EMA5 research showed that buying the snap-back up to the EMA loses in every setting (EMA5 REPORT_FLIP §7–8). After
a run below the EMA, a return up to it usually fails. So every candidate here waits for **proof that the selling
failed**, not for a return to the EMA. Each round was written down in the script before it ran.

## 2 · Five buy shapes (development, one buy at a time)

| Shape | What triggers the buy | Stop | Trades | Won | Net (1R) | Net (10/10) |
|---|---|---|---:|---:|---:|---:|
| **A · failed sell** | an EMA5 0.6 sell setup hits its stop (setup high + 1): buy at that level | the sell's entry price | 124 | 52.4 % | **−$14** | −$116 |
| D · broken pullback | while a sell is armed, a candle closes 0.25 above the last gap high: buy next open | pullback low − 1 | 508 | 49.2 % | −$225 | −$209 |
| B · reclaim (strict) | ≥ 3 candles fully below the EMA, green candle ≥ 50 % body above, next closes 0.35 higher | run low − 1 | 13 | 69.2 % | +$17 | +$7 |
| B2 · reclaim (closes) | the same after ≥ 3 / ≥ 5 closes below the EMA | run low − 1 | 255 / 150 | 44 / 41 % | −$186 / −$157 | −$242 / −$160 |
| E · higher low | after ≥ 3 closes below, reclaim, a pullback that holds above the low, a close above the reclaim high | pullback low − 1 | 802 | 46.4 % | −$405 | −$379 |

Strict B fires 13 times in 4 months, too few to mean anything.

## 3 · Why everything loses here: the market fell

| Month | Feb | Mar | Apr | May | Jun |
|---|---:|---:|---:|---:|---:|
| Gold (month open → close) | +8.3 % | −11.3 % | −1.4 % | −1.9 % | −11.8 % |

Development is almost all a falling market (−24 % from March to June). **Every buy shape made money in February**, the
only rising month, and lost afterwards. On this data the entry shape matters less than the trend.

## 4 · One trend filter (round 3)

Buy only when the last closed 1H candle closed above its 1H EMA(20). Same shapes and exits.

| Shape | No filter (1R) | With the 1H uptrend filter (1R) |
|---|---:|---:|
| **A · failed sell** | −$14 (124) | **−$6 (63 trades, 50.8 %, PF 0.96)** |
| D · broken pullback | −$225 (508) | −$51 (228) |
| B2 · reclaim | −$186 (255) | −$175 (111) |
| E · higher low | −$405 (802) | −$224 (339) |

The filter halves the trades and cuts the losses, but no shape turns positive on development.

## 5 · Proposed rule 0.1 (for the owner's decision)

**EMA buy on reverse 0.1: buy when the sellers fail.**

1. Run the EMA5 0.6 sell watch (gap 1, body 45 %, cancel 0.25, confirm 0.35). This only detects the setup; the buy
   strategy is separate and has its own trades.
2. A sell setup is ready and its entry candle opens. The "sell entry" price is that open, and the "sell stop" is the
   setup's highest high + 1.
3. **Filter:** the last closed 1H candle closed above its 1H EMA(20).
4. **Entry:** price trades up to the sell stop before falling 1 × risk below the sell entry. Buy at the sell stop (or
   at the minute's open if it opened above).
5. **Stop:** the sell's entry price. **Target:** 1 × risk. One buy at a time.

Development: 63 trades, 50.8 % won, −$6, PF 0.96, about break-even after fees. Of the five shapes it lost least,
both with and without the filter, and it doesn't fight the sell strategy: it trades exactly when a sell is wrong.

**Honest read: no buy edge on development.** Development is the wrong market to judge a buy rule. The rule needs
rising markets, and the untouched data for buy rules (validation 24 Jun – 17 Aug and holdout 17 Aug – 10 Oct, with
August +9.9 %) has them. Caveat: we already know August rose, so a pass there is weaker evidence than it looks. The
cleanest test is live paper on the /strategies page.

## 6 · One-time test on validation + holdout (owner 2026-11-01: option 2, "no implementation on Sentinel, only testing in the experiment environment, only report")

### 6.1 Pre-registration (written before the data was read)

- **Period:** entries from 24 Jun 2026 00:00 IST (validation start) to the end of the stored data (10 Oct 2026),
  validation and holdout together, plus each period on its own. No buy rule has read this data. **One run, no reruns
  with changes.**
- **Rule (fixed):** EMA buy on reverse 0.1 exactly as in §5. The 1H uptrend filter is on, the stop is the sell's
  entry price, the target is 1 × risk, one buy at a time.
- **Pass line:** net after fees **> $0** with **at least 30 trades** over the whole test period. Anything else = fail.
  A pass means "worth a live paper test", not "proven". Known bias: August rose 9.9 %, so a pass is weaker evidence.
- **Reported, not judged:** the same entry without the filter, and both versions with a fixed stop 10 / target 10.
- **Check:** the development run from the same script must equal §4 (63 trades, −$6.44).
- Script: `scripts/test_val_hold.py`, results `results/test_val_hold.json`.

### 6.2 Result: **PASS** (one run, as registered; `results/test_val_hold.json`)

The development check matched §4 exactly (63 trades, −$6.44).

| Period | Version | Trades | Won | Net | Per trade | PF | Max DD | By month |
|---|---|---:|---:|---:|---:|---:|---:|---|
| **Validation + holdout (judged)** | **1H filter · 1R** | **57** | **56.1 %** | **+$15.13** | +0.66 pts | **1.14** | $26.86 | Jun −1 · Jul +9 · Aug +21 · Sep +7 · Oct −21 |
| validation only | 1H filter · 1R | 30 | 60.0 % | +$15.28 | +1.27 | 1.30 | $26.86 | |
| holdout only | 1H filter · 1R | 27 | 51.9 % | −$0.15 | −0.01 | 1.00 | $23.26 | Aug +14 · Sep +7 · Oct −21 |
| validation + holdout | no filter · 1R | 96 | 59.4 % | +$45.81 | +1.19 | 1.27 | $36.18 | Jul +11 · Aug +20 · Sep +34 · Oct −17 |
| validation + holdout | 1H filter · 10/10 | 57 | 49.1 % | −$23.47 | −1.03 | 0.81 | $30.93 | |
| validation + holdout | no filter · 10/10 | 96 | 51.0 % | −$24.70 | −0.64 | 0.88 | $37.10 | |
| development (reference) | 1H filter · 1R | 63 | 50.8 % | −$6.44 | −0.26 | 0.96 | $54.77 | |
| development (reference) | no filter · 1R | 124 | 52.4 % | −$13.94 | −0.28 | 0.96 | $86.20 | |

### 6.3 What it says

- **The registered rule passes:** +$15.13 on 57 trades (PF 1.14), above the line of > $0 with ≥ 30 trades. That is
  small: about 0.66 pts per trade. Validation made all of it (+$15.28); the holdout alone was flat (−$0.15).
- **It works in rising or sideways markets and loses in falling ones,** as expected for a buy rule. Development
  (falling) was about break-even; July–September (gold up, then mixed) positive; early October negative.
- **The 1H filter didn't help here:** without it, the same entry made +$45.81 on 96 trades (PF 1.27), and in
  development the filter only cut the loss by trading less. The filter stays in the rule because it was registered,
  but there's no evidence that it adds anything.
- **The 1R target matters:** with a fixed stop 10 / target 10, every version loses. The stop at the sellers' failure
  point (the sell's entry, median ≈ 12 pts away) and a target the same size is what makes it work.
- **Trust:** a pass, but a small one on 57 trades. We knew beforehand that August rose. All gold history up to
  10 Oct has now been used for this rule, so any further evidence has to come from new data (recordings after 10 Oct,
  or live paper).

## 7 · Deeper work (owner 2026-11-01: "not satisfied with the result, need to put more brain")

### 7.1 Diagnosis on gold (all 228 failed sells, 19 Feb – 10 Oct, in-sample: to understand, not to prove)

Script `scripts/deep.py diagnose` / `combos`; output `results/deep_gold_diagnose.txt`, `deep_gold_combos.txt`. Each
failed sell is measured at the moment price reaches the sell stop. Outcome = buy on the touch, stop the sell's entry,
target 1R, in R after fees. The two halves are the falling Feb–Jun and the mixed or rising Jun–Oct.

| Factor | Better | Worse | Both halves? |
|---|---|---|---|
| Level near the EMA (< 0.5R above the last closed 3M EMA) | +0.12R | ≥ 0.5R: −0.08R | yes |
| 1H trend **down** at the trigger | +0.16R | 1H up: −0.10R | yes (so the 0.1 filter was backwards) |
| Sell failed slowly (> 45 min) | +0.17R | faster: −0.05 to −0.17R | yes |
| Trigger 3M candle closes above the level | +0.21R | −0.15R | yes, **but look-ahead**: unknown at the touch. Used fairly (buy the touch, exit if that candle closes back below) it costs more winners than it saves: −0.05R. Dropped. |
| Entry touch / 3M close / retest; target 1 / 1.5 / 2R | no robust difference | | |
| Session, stop size | mixed | | no |

Variants, one buy at a time (gold, in-sample):

| Version | Trades | Won | Avg R | PF | Feb–Jun | Jun–Oct |
|---|---:|---:|---:|---:|---:|---:|
| 0.1 (touch · 1R · 1H up) | 119 | 47.9 % | −0.129 | 0.77 | −0.238 | +0.006 |
| touch · 1R, no filter | 209 | 55.0 % | +0.011 | 1.02 | −0.077 | +0.124 |
| **touch · 1R · near EMA** | **101** | **59.4 %** | **+0.110** | **1.25** | **+0.036** | **+0.202** |
| near EMA · 1H down | 52 | | +0.074 (acc. exit) | | | |

### 7.2 Rule 0.2 (fixed before the silver / natural gas test)

**EMA buy on reverse 0.2: buy when the sellers fail near the EMA.**

1. EMA5 0.6 sell watch on 3M (gap > 1, body ≥ 45 %, cancel 0.25, confirm 0.35); the sell entry p = the open of the
   candle after the confirm candle; the sell stop S = setup high + 1. On other markets the point values scale by the
   market's median price / 4200.
2. Price reaches S before p − (S − p).
3. **Near the EMA:** S is less than 0.5 × (S − p) above the EMA(5) of the last closed 3M candle.
4. **Buy** at S (the minute's open if it opened above). **Stop** p. **Target** 1 × risk. One buy at a time.
5. No higher-timeframe filter.

Gold in-sample: 101 trades, 59.4 % won, +0.110R a trade, PF 1.25, positive in both halves.

### 7.3 Pre-registration: silver and natural gas (never read for this rule)

- **Silver** (CoinDCX XAG-USDT 1M, from 1 Feb 2026, after a warm-up from 19 Jan, to 30 Oct) is the **primary** test.
  **Pass:** average net R > 0 with at least 30 trades.
- **Natural gas** (CoinDCX NATGAS-USDT 1M, from 8 Apr to 20 Oct) is a different market, a transfer check. Reported
  with the same line.
- Costs: 0.01 % per fill on both (assumed equal to gold). Same code path as the gold run (`deep.py`); one run each,
  no reruns with changes. The gold run from the same command must equal §7.1 (101 trades, +0.110R).

### 7.4 Result: **FAIL on both** (one run each, as registered; `results/test_rule02_silver_natgas.json`)

The gold check matched §7.1 exactly (101 trades, +0.110R).

| Market | Rule 0.2 | Won | Avg R | Total | PF | Same entry without "near EMA" |
|---|---:|---:|---:|---:|---:|---|
| Gold (in-sample) | 101 | 59.4 % | +0.110 | +11.1R | 1.25 | 209 · +0.011R |
| **Silver** (primary, clean) | **171** | **45.0 %** | **−0.147** | **−25.1R** | **0.74** | 455 · −0.157R |
| **Natural gas** (transfer, clean) | **107** | **43.9 %** | **−0.179** | **−19.1R** | **0.70** | 297 · −0.189R |

Silver by month (R): Feb −5.9 · Mar −4.8 · Apr +3.3 · May −10.0 · Jun −6.8 · Jul −2.0 · Aug +0.7 · Sep +1.2 · Oct −0.9.
Natural gas: Apr −1.5 · May −13.2 · Jun +0.1 · Jul +4.5 · Aug +3.7 · Sep −11.3 · Oct −1.4.

### 7.5 Conclusion

- **"Buy when the sell fails" is not a general market behaviour.** On silver and natural gas the basic entry loses
  about 0.16–0.19R a trade, with or without the near-EMA condition. The gold edge (+0.11R) is most likely what you get
  when you search one market's data hard enough. The 0.1 pass (§6) was small and is now explained the same way.
- What held on gold: buying when price is already stretched above the EMA is bad, and the 1H uptrend filter worked
  backwards. Neither creates an edge elsewhere.
- **Recommendation:** stop mining 3M "reverse" buys on this data, because more searching will only find more luck.
  Better sources for a buy idea: (a) the owner's own buy examples marked on charts, as was done for EMA5, written as a
  rule and tested on silver and natural gas; or (b) a different timeframe (15M / 1H trend continuation), designed
  first and tested on all three markets at once.

## 8 · New design: multi-timeframe trend buy (5M · 15M · 1H) (owner 2026-11-01: "go with option 2, design 5 min 15M 1H buy")

### 8.1 Design and pre-registration (written before any data was read for it)

The idea is the textbook one: buy a pullback inside an uptrend once the short timeframe turns back up. Each timeframe
has one job: 1H gives the direction, 15M finds the pullback, 5M times the entry. Candles are built from 1M minutes,
aligned to UTC, and every value is read from **closed** candles only.

1. **1H trend (direction):** the last closed 1H candle closed above its EMA(20), **and** that EMA(20) is higher than
   it was 3 closed 1H candles ago.
2. **15M pullback (where):** a 15M candle closes with its **low at or below its EMA(20)** while its **close stays above
   its EMA(50)**: price dipped to value, but the 15M structure held. This arms the watch for the next 30 minutes
   (six 5M candles). The pullback low is the lowest low since that 15M candle opened.
3. **5M trigger (when):** while armed, a 5M candle **closes above the highest high of the previous three 5M candles**
   and above the 15M EMA(20), and the 1H condition still holds. A 5M close below the 15M EMA(50) ends the watch.
4. **Entry:** the next 5M candle's open (the first recorded minute).
5. **Stop:** the pullback low − 0.025 % of price. No trade if the risk is under 0.10 % of price (stops that small are
   noise next to the fees).
6. **Target:** **1.5 × risk (primary)**; 1R and 2R are reported. One trade at a time. Both levels in one minute = the
   stop; the entry minute counts in full.
7. Costs: 0.01 % per fill. Results in R.

**Markets and periods (all at once):** gold 19 Feb – 10 Oct, silver 1 Feb – 30 Oct, natural gas 8 Apr – 20 Oct 2026.
**Pass line (primary, 1.5R):** average net R **> 0 on all three markets**, each with **≥ 30 trades**. Anything
else = fail. Also reported: the same entries without the 1H condition (control), each market's two halves, and month
by month. One run, no reruns with changes. Script `scripts/mtf_buy.py`, results `results/mtf_buy.json`.

### 8.2 Result: **FAIL** on all three markets (one run, as registered; `results/mtf_buy.json`)

| Market | Target | Trades | Won | Avg R | Total | PF | Halves (avg R) | Without the 1H condition |
|---|---|---:|---:|---:|---:|---:|---|---|
| Gold | **1.5R** | 267 | 33.3 % | **−0.245** | −65.3R | 0.66 | −0.26 / −0.22 | 344 · −0.140R |
| Silver | **1.5R** | 345 | 33.0 % | **−0.218** | −75.2R | 0.69 | −0.19 / −0.26 | 461 · −0.115R |
| Natural gas | **1.5R** | 248 | 36.3 % | **−0.147** | −36.6R | 0.78 | −0.09 / −0.19 | 324 · −0.069R |
| Gold / silver / gas | 1R | 324 / 420 / 316 | 44–46 % | −0.20 / −0.14 / −0.13 | | 0.67–0.77 | | |
| Gold / silver / gas | 2R | 238 / 308 / 220 | 27–32 % | −0.23 / −0.23 / −0.10 | | 0.70–0.86 | | |

Almost every month is negative on every market. The median stop is 0.28 % (gold), 0.59 % (silver) and 0.45 % (gas)
of price, so the fees cost about 0.03–0.07R a trade. **The loss is mostly in the entry, not the fees.**

### 8.3 What the three buy studies say together

1. **Every intraday buy design so far loses on all three markets:** 3M failed-sell (§7), and 5M/15M/1H trend
   pullback (§8). It doesn't matter whether the buy is a reversal or a continuation.
2. **The 1H uptrend condition makes buys worse every time** (§6, §7, §8). On 3M–15M these markets tend to turn
   against short-term moves rather than follow them.
3. **Buying a short-term breakout (5M close above the last 3 highs) is negative before fees.** That's the same
   behaviour the working EMA5 sell uses: it *fades* a run away from the EMA. On these timeframes, fading
   extensions has done better than following them.
4. Hypothesis for a future buy (not tested, so the owner decides): a **buy that fades weakness** (price stretched
   below value, then a failed breakdown), designed on one market and tested once on the other two, or built from the
   owner's own marked buy charts.

## 9 · Back to basics: the working sell rule, mirrored for buys (owner 2026-11-01: "forget everything, come to basics … just reverse it for buy, give report, we will refine from there")

Script `scripts/mirror.py`, results `results/mirror.json`. The buy is the exact mirror of EMA5 0.6, run through the
live engine's own code (`alerts/ema5.py`):

1. Gap: a candle whose **high is more than 1 point below** the EMA(5) arms a buy (any number of gap candles).
2. Return: the first **green** candle with **≥ 45 % of its body above** the EMA. Less: keep waiting.
3. Cancel while waiting: a close **≥ 0.25 below** the last gap candle's **low**.
4. Confirm: the next candle closes **≥ 0.35 above** the return candle's close; otherwise the setup ends.
5. Entry at the next candle's open. **Stop = the lowest low** from the first gap candle to the confirm candle **− 1**
   (void if not below the entry). **Target 1 × risk.** One trade at a time.

Gold is the stored history plus the live recordings to today. Silver and natural gas use their history with the
point values scaled by price. Fees 0.01 % per fill, gold $ at 0.40 lots. This is a description of all the data, not a
pre-registered test.

### 9.1 Gold: buy mirror vs the sell

| Period | BUY mirror | SELL 0.6 |
|---|---|---|
| Development 19 Feb – 24 Jun | 271 · 46.1 % · −$262.29 · PF 0.73 | 287 · 55.1 % · +$127.76 · PF 1.04 |
| Validation 24 Jun – 17 Aug | 94 · 56.4 % · **+$19.19** · PF 1.09 | 105 · 52.4 % · +$20.70 · PF 0.92 |
| Holdout 17 Aug – 10 Oct | 116 · 45.7 % · −$75.78 · PF 0.70 | 102 · 54.9 % · +$17.32 · PF 1.02 |
| Forward (recordings 13 Oct – 1 Nov) | 31 · 35.5 % · −$67.24 · PF 0.47 | 35 · 68.6 % · +$25.00 · PF 1.76 |
| **All** | **512 · 47.3 % · −$386.12 · −0.137R · PF 0.76** | **529 · 55.4 % · +$190.78 · +0.020R · PF 1.04** |

Median stop: buy 0.26 %, sell 0.24 % of price, so the two are the same size.

| Month (IST) | BUY mirror | SELL 0.6 |
|---|---|---|
| Feb (from 19th) | 16 · 43.8 % · +$14.83 | 27 · 63.0 % · −$5.62 |
| Mar | 86 · 45.3 % · −$106.55 | 90 · 55.6 % · +$101.61 |
| Apr | 62 · 46.8 % · −$52.48 | 71 · 50.7 % · −$9.33 |
| May | 60 · 51.7 % · −$22.02 | 66 · 50.0 % · −$19.04 |
| Jun | 62 · 41.9 % · −$115.24 | 49 · 69.4 % · +$91.74 |
| Jul | 52 · 55.8 % · **+$16.24** | 59 · 50.8 % · +$14.33 |
| Aug | 61 · 54.1 % · **+$4.06** | 57 · 45.6 % · −$25.83 |
| Sep | 66 · 39.4 % · −$85.76 | 62 · 61.3 % · +$39.85 |
| Oct (to 1 Nov) | 47 · 46.8 % · −$39.20 | 48 · 60.4 % · +$3.08 |

### 9.2 Silver and natural gas (the same rules, scaled)

| Market | BUY mirror | SELL 0.6 |
|---|---|---|
| Silver 1 Feb – 30 Oct | 862 · 45.1 % · −0.149R · PF 0.74 (positive months: Feb) | 956 · 51.9 % · −0.017R · PF 0.97 (Apr, Jun, Oct positive) |
| Natural gas 8 Apr – 20 Oct | 575 · 50.8 % · −0.068R · PF 0.88 (Apr–Jun positive, Jul–Oct negative) | 546 · 45.8 % · −0.150R · PF 0.75 |

### 9.3 What the mirror shows (the starting point for refining)

- **On gold, the mirrored buy loses (−0.14R a trade) while the sell is about break-even to small positive.** The rule
  is not symmetric on gold: snap-backs up to the EMA from below fail more often than snap-backs down from above.
- **The buy works only in rising months** (Feb, Jul, Aug and validation as a whole), as expected for a buy; it loses
  heavily in falling months (Mar, Jun, Sep). Its win rate swings between 39 % and 56 % with the market.
- **Silver: the buy loses like gold's** (−0.15R); the sell is near break-even. **Natural gas is the reverse**: the buy
  is the better side (−0.07R, positive Apr–Jun) and the sell loses (−0.15R).
- Things to refine from here (owner's choice; each one needs a fresh test design): the buy's own **gap**, **body %**
  and **confirm** sizes (the sell's values were tuned on sell charts); its **stop and target** (the sell study §10
  was sell-only); and **when to switch it on** (a market-direction condition, since the buy works only in rising months).

## 10 · The mirrored buy on 3M, 4M, 5M and 15M (owner 2026-11-01: "check buy only on 4 min, 5 min, 15 min charts and compare with 3 min")

Script `scripts/tf_compare.py`, results `results/tf_compare.json`. The same rule and point values (§9) on each
timeframe, through the live engine's code with its candle step set to the timeframe; only candles with every minute
recorded. 3M reproduces §9 exactly (512 trades, −$386.12). A description of all the data, not a test.

### 10.1 Gold (19 Feb – 1 Nov, 0.40 lots, after fees)

| TF | Trades | Won | Avg R | Net | PF | Median stop | Dev | Val | Holdout | Forward |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 3M | 512 | 47.3 % | −0.137 | −$386.12 | 0.76 | 0.26 % | −$262 | +$19 | −$76 | −$67 |
| 4M | 445 | 46.3 % | −0.148 | −$396.74 | 0.74 | 0.29 % | −$228 | −$89 | +$14 | −$94 |
| 5M | 378 | 46.6 % | −0.135 | −$347.84 | 0.76 | 0.32 % | −$176 | −$6 | −$85 | −$81 |
| **15M** | **142** | **48.6 %** | **−0.072** | **−$136.92** | **0.87** | 0.48 % | −$62 | +$25 | −$77 | −$22 |

| Month | 3M | 4M | 5M | 15M |
|---|---:|---:|---:|---:|
| Feb | +$15 (16) | +$14 (10) | +$40 (15) | +$25 (6) |
| Mar | −$107 (86) | −$146 (77) | +$1 (67) | −$118 (11) |
| Apr | −$52 (62) | −$34 (60) | −$85 (57) | +$31 (19) |
| May | −$22 (60) | −$23 (41) | −$93 (42) | +$4 (18) |
| Jun | −$115 (62) | −$43 (52) | −$65 (42) | +$5 (25) |
| Jul | +$16 (52) | −$73 (55) | −$11 (37) | +$2 (13) |
| Aug | +$4 (61) | +$36 (55) | +$1 (41) | −$7 (15) |
| Sep | −$86 (66) | −$49 (55) | −$79 (42) | −$83 (21) |
| Oct | −$39 (47) | −$78 (40) | −$57 (35) | +$4 (14) |

### 10.2 Silver and natural gas (avg R per trade, PF)

| TF | Silver | Natural gas |
|---|---|---|
| 3M | 862 · −0.149R · 0.74 | 575 · −0.068R · 0.88 |
| 4M | 689 · −0.135R · 0.76 | 470 · **+0.013R** · 1.02 |
| 5M | 597 · −0.193R · 0.68 | 377 · **+0.020R** · 1.04 |
| 15M | 233 · **−0.035R** · 0.93 | 176 · −0.035R · 0.93 |

### 10.3 What it shows

- **No timeframe makes the mirrored buy profitable on gold.** 3M, 4M and 5M all lose about the same, −0.14R a trade.
- **15M is clearly the least bad** on gold (−0.07R, PF 0.87) and on silver (−0.04R). On gold it is positive in 6 of 9
  months; two months (Mar −$118, Sep −$83) make most of the loss. It trades about 4 times a week instead of 15.
- **Natural gas on 4M / 5M is the only place at or slightly above zero** (+0.01 to +0.02R), too small to mean much.
- The point values (gap 1, confirm 0.35, buffer 1) were made for 3M gold candles. On 15M candles they are relatively
  tiny, so 15M is effectively a looser rule. Refining 15M with values in proportion to the candle size is the natural
  next step if the owner wants to continue there.

## 11 · Timeframe × Fibonacci EMA grid (owner 2026-11-01: "do test month wise on diff time frame and diff EMA like Fibonacci series")

Script `scripts/fib_grid.py`, results `results/fib_grid.json`. The mirrored buy (§9) on 3M / 4M / 5M / 15M × EMA 3 /
5 / 8 / 13 / 21 / 34; everything else unchanged. Gold 19 Feb – 1 Nov; silver and natural gas as the cross-check.

### 11.1 Average R per trade (trades) · gold | silver | natural gas

| | EMA 3 | EMA 5 | EMA 8 | EMA 13 | EMA 21 | EMA 34 |
|---|---|---|---|---|---|---|
| 3M | −0.44 · −0.32 · −0.13 | −0.14 · −0.15 · −0.07 | −0.21 · −0.12 · −0.05 | −0.17 · −0.11 · −0.06 | −0.13 · −0.12 · −0.08 | −0.16 · −0.14 · −0.07 |
| 4M | −0.29 · −0.22 · −0.01 | −0.15 · −0.14 · +0.01 | −0.09 · −0.11 · −0.07 | −0.13 · −0.12 · −0.06 | −0.11 · −0.11 · −0.09 | −0.14 · −0.13 · −0.07 |
| 5M | −0.32 · −0.14 · −0.12 | −0.14 · −0.19 · +0.02 | −0.09 · −0.14 · −0.05 | −0.05 · −0.17 · −0.06 | −0.11 · −0.10 · −0.05 | −0.06 · −0.13 · −0.04 |
| 15M | −0.43 · −0.10 · −0.15 | −0.07 · −0.04 · −0.04 | −0.12 · **+0.01** · −0.02 | −0.07 · −0.05 · −0.07 | −0.05 · **+0.03** · −0.03 | **+0.08 · −0.07 · +0.06** |

Gold net $ and positive months: the best are **15M EMA34 +$176.23 (110 trades, 55.5 %, PF 1.17, 7 of 9 months
positive)**, 15M EMA13 −$21 (3/9), 5M EMA34 −$77 (4/9), 5M EMA13 −$115 (4/9). Every 3M, 4M and EMA-3 combination
loses heavily.

Gold 15M EMA34 by month: Feb +51 · Mar −9 · Apr +17 · May +37 · Jun +76 · Jul +29 · Aug +10 · Sep −45 · Oct +11.

### 11.2 What it shows

- **A clear pattern: slower is better.** Losses shrink as the timeframe goes up (3M → 15M) and, mostly, as the EMA gets
  longer. 3M is negative with every EMA on all three markets; EMA 3 is the worst everywhere.
- **15M is the only row near zero on all three markets.** Its average across the six EMAs is about −0.04R on silver
  and gas, the best of any row.
- **15M EMA34 is the only combination positive on gold, and it is positive on natural gas too** (+0.06R), but it is
  **negative on silver** (−0.07R). It's one cell of 24, so some of its result is luck from picking the best cell.
- Takeaway for refining: the buy side belongs on **15M with a slow EMA (21–34)**, not on 3M. A next test would fix
  one 15M rule (EMA 21 or 34, point values scaled to 15M candles) and check it once on fresh data (the live
  recordings from here on).

### 11.3 Correction: natural gas re-run with exact results (see §12.5)
Natural gas avg R, exact (was rounded), for EMA 5 / 13 / 21 / 34:
- 3M: −0.046 / −0.057 / −0.084 / −0.069
- 4M: +0.020 / −0.051 / −0.087 / −0.062
- 5M: +0.003 / −0.076 / −0.043 / −0.028
- 15M: −0.034 / −0.083 / −0.040 / **+0.029**

Silver changed by 0.004R or less; gold is unchanged. The picture is the same: natural gas is close to zero
everywhere. 15M EMA34 is still the only cell positive on both gold and natural gas, but natural gas is now
+0.029R, not +0.064R. `results/fib_grid.json` holds the corrected run.

## 12 · 15M EMA34 buy: the losing trades, deep (owner 2026-11-01: "analyse each trade; first the losing trades: can we manage them, can we save them by an early exit, is there any pattern")

Script `scripts/loss_study.py` → `results/loss_study.json` and `results/loss_study_trades.csv` (one row per trade
with every feature). The trades are exactly §11's 15M EMA34 gold trades: **110 trades, 61 won, 49 lost, +0.079R,
+$176.23**. Each trade's path is walked minute by minute. The exit variants run on the same entries.

### 12.1 What the losing trades look like

| | gold | silver | natural gas |
|---|---|---|---|
| losers that never reached +0.25R | **24 / 49** | 39 / 82 | 17 / 52 |
| losers that reached +0.5R first | 14 / 49 | 23 / 82 | 19 / 52 |
| winners that went −0.5R or worse first | **25 / 61** | 34 / 75 | 21 / 58 |

- **Half the losers never work at all.** They go sideways or down from the entry and grind to the stop. The median
  time to the stop is about 6 hours, the same as the median time to the target for winners.
- **Winners look the same early on.** 41 % of the winners first dip half a stop or more. 52 % of the winners have
  their first 15M close below the entry (losers: 67 %). 62 % of the winners close below the EMA at some point
  (losers: 47 of 49).
- So for the first hours a losing trade and a winning trade look almost alike. This holds on all three markets.

### 12.2 Can an early exit save them? (gold, the same 110 entries)

| management | won % | avg R | net $ | losers saved (ΔR) | winners hurt (ΔR) |
|---|---:|---:|---:|---|---|
| **baseline: setup stop, 1R target** | 55.5 | **+0.079** | **+176** | — | — |
| stop → entry after +0.5R | 34.5 | −0.003 | +80 | 14 (+14.0) | 23 (−23.0) |
| stop → entry after +0.75R | 48.2 | +0.025 | +85 | 2 (+2.0) | 8 (−8.0) |
| stop → entry + 0.25R after +0.75R | 57.3 | 0.000 | +48 | 2 (+2.5) | 15 (−11.2) |
| exit on a 15M close below the EMA | 28.2 | −0.027 | −47 | 47 (+33.0) | 38 (−44.6) |
| exit on a 15M close below the EMA − 0.25R | 36.4 | −0.030 | −70 | 41 (+20.5) | 23 (−32.5) |
| exit on any 15M close below the entry | 9.1 | −0.069 | −114 | 48 (+40.6) | 51 (−56.9) |
| exit if the 1st 15M candle closes below the entry | 26.4 | +0.001 | +57 | 33 (+27.8) | 32 (−36.4) |
| exit if one of the first 2 candles closes < entry − 0.25R | 46.4 | +0.042 | +94 | 14 (+9.0) | 10 (−13.1) |
| exit on a 15M close below the confirm candle's low | 27.3 | +0.022 | −15 | 47 (+33.1) | 31 (−39.3) |
| time stop 1h / 2h / 4h | 44 / 44 / 52 | −0.032 / −0.042 / +0.027 | −31 / −60 / +24 | | |
| tighter stop 0.5R (target unchanged) | 32.7 | −0.039 | −133 | 49 (+24.5) | 25 (−37.5) |
| tighter stop 0.75R (target unchanged) | 48.2 | +0.063 | +157 | 49 (+12.2) | 8 (−14.0) |

Cross-check, avg R (gold | silver | natural gas). None of the variants is better than the baseline on all three markets:
- baseline: +0.079 | −0.066 | +0.029;
- stop → entry + 0.25R after +0.75R: 0.000 | −0.033 | +0.043;
- time stop 4h: +0.027 | −0.127 | +0.059;
- tighter stop 0.75R: +0.063 | −0.159 | +0.004;
- first 2 candles < entry − 0.25R: +0.042 | −0.052 | +0.029.

**Verdict: no exit rule saves the losers without costing more on the winners.** Every early exit that cuts losers
also cuts about as many winners. This follows from 12.1: the two look alike until late in the trade. The setup stop
and the 1R target are already the best management of the ones tested.

### 12.3 Is there a pattern at entry? (tertiles of ~37 trades, descriptive)

On gold the losers cluster in these groups:
- **1H above its EMA20:** 47 % won, −0.10R (45 trades). With 1H below: 62 %, +0.20R (65).
- **EMA flat or rising:** −0.11R. With the EMA falling: +0.16 to +0.20R.
- **Europe and US sessions:** −0.06R / −0.01R. Asia: +0.27R (40 trades).
- **Fridays:** −0.15R (25 trades).
- Stop size (points or ATR), confirm-candle size and gap depth: no difference.

The first two read as "the buy works as a snap-back inside a falling market, not in an uptrend". That matches §8,
where the 1H filter made the result worse. **But none of it holds on the other markets:**
- on silver, "1H down + falling EMA" is the worst group (−0.16R vs +0.01R) and the EMA slope makes no difference;
- on natural gas it is average (+0.01R vs +0.10R);
- the session ranking flips: silver's best session is Asia (Europe −0.24R), natural gas's is Europe (+0.18R, Asia −0.12R);
- weekdays are noise.

With ~37 trades per group on a sample that has been read many times, the gold patterns are most likely chance.

### 12.4 Conclusions
1. The losses come from trades that never work, not from good trades turning bad. The rule can't see which is which
   at entry or in the first hours, and the stop and the target are already about as good as exits get.
2. There is no robust entry pattern. The gold groups (1H down, falling EMA, Asia, not Friday) don't carry over to
   silver or natural gas. Adding them as filters would fit the past, not improve the rule.
3. If the owner still wants to try a filter, "1H below its EMA20 + falling EMA" is the only one that makes sense as
   a trading idea (buy a snap-back inside a downtrend). It would have to be fixed now and judged only on new live
   data, because every stored month has now been used.

### 12.5 Correction to §9–11 (natural gas)
`mirror.py` took each trade's result from the engine's `net_pts`, which is rounded to 0.01 points. Natural gas
stops are only about 0.03 points, so that rounding distorted the R values. The 15M EMA34 cell was +0.064R; exact,
it is **+0.029R** (58 / 110 won). Silver moves by 0.002R or less, and gold is unaffected (gold $ were always exact).
`mirror.py` now computes the exact result, and §11 has been re-run (see 11.3).

## 13 · 15M EMA34 buy: the winning trades, deep (owner 2026-11-01: "now analyse the winning trades")

Script `scripts/win_study.py` → `results/win_study.json`. The same 110 gold entries are held fixed, so the
comparisons are like for like. "Best before stop" = the highest price reached before the original stop is hit
(5-day horizon), in R.

### 13.1 What the winners look like (gold, 61 winners)
- **They run far past the 1R target.** Median best before the stop: **2.13R**. 14 winners stall at 1–1.5R; 10 reach
  1.5–2R; 13 reach 2–3R; **23 reach 3R or more** (best 13R).
- On silver and natural gas, 25 winners each (of 75 and 58) reach ≥ 3R.
- **They take time.** Median 6 hours to the target (quartiles 3h and 16.5h). Only 7 hit it within 1 hour, 20 within
  4 hours, and 12 take more than a day.
- **They dip first.** 13 dip less than 0.15R before the target, 7 dip 0.15–0.25R, 11 dip 0.25–0.4R, 12 dip
  0.4–0.6R, and **18 dip 0.6R or more**.

### 13.2 Bigger target, trail, or half at 1R? (avg R: gold | silver | natural gas)

| exit | gold won % | gold total R | gold | silver | natural gas |
|---|---:|---:|---:|---:|---:|
| **1R target (baseline)** | 55.5 | +8.7 | **+0.079** | −0.066 | +0.029 |
| 1.5R target | 42.7 | +4.2 | +0.038 | +0.013 | +0.066 |
| 2R target | 34.5 | +0.7 | +0.006 | −0.085 | +0.093 |
| 3R target | 22.2 | −15.3 | −0.141 | −0.278 | −0.007 |
| half at 1R, half at 2R (stop → entry at 1R) | 55.5 | +10.2 | +0.093 | −0.076 | +0.048 |
| half at 1R, half trailed to a 15M close below the EMA | 55.5 | +11.9 | +0.109 | −0.060 | +0.011 |
| half at 1R, half trailed under the last 3 candles' low | 55.5 | +14.0 | +0.127 | −0.059 | +0.017 |
| all: at 1R stop → entry, trail to a 15M close below the EMA | 47.3 | +15.2 | +0.138 | −0.054 | −0.008 |
| **all: at 1R stop → entry, trail under the last 3 candles' low** | 55.5 | **+19.3** | **+0.175** | −0.051 | +0.004 |

- **On gold, trailing after 1R instead of exiting more than doubles the result** (+0.079 → +0.175R; total R
  +8.7 → +19.3). The same trades still win, because once 1R is reached the stop never sits below the entry, and
  the 23 big runners now pay more than 1R.
- **Silver** improves a little with a trail (−0.066 → −0.051R) but stays negative.
- **Natural gas** gets worse with a trail (+0.029 → +0.004R) but better with a fixed 2R (+0.093R), which silver
  hates (−0.085R).
- So no exit is best on all three markets. The trail is the one with a clear reason behind it (13.1: winners run
  past 2R), and it helps on 2 of 3 markets.

### 13.3 A limit buy below the open (catch the winners' dip)
Limit at open − 0.15 / 0.25 / 0.4R, live for 2 / 4 / 8 candles, cancelled if the target comes first; stop and target
levels unchanged. Total R against the original risk (baseline: gold +8.7, silver −10.4, natural gas +3.2):
- **Best on gold:** −0.25R for 8 candles, **+8.3R**. That is about the baseline: it fills only 28 of the 61 winners
  but 33 of the 49 losers.
- **The deeper the limit, the more winners it misses.** At −0.4R it fills only 6–13 of the 61 winners.
- **Silver mostly gets worse:** from −0.6 down to −15.1R, with one break-even case (+0.1R).
- **Verdict:** a limit entry gives up as many winners as it improves. Losers always come back to the limit;
  the winners that run straight away don't. Keep the market entry at the open.

### 13.4 Conclusions
1. The winners leave money on the table: half of them go past 2R, a third past 3R. The 1R target banks the
   win-rate but caps those runners.
2. **The one change worth carrying forward is the exit: at 1R move the stop to the entry and trail it under the
   last three 15M candles' low.** On gold: +0.175R vs +0.079R, the same 55.5 % won. Better on silver, slightly worse
   on natural gas. It's one of nine exits compared on data that has been read many times, so it must be fixed now
   and judged on new live data.
3. The entry (at the next open after the confirm) stays. A limit below the open doesn't help.

## 14 · The 1R exit vs the trail, on a chart and month by month (owner 2026-11-01: "show trail exit on chart for current month with clear profit diff analysis if exit early if continue")

Script `scripts/chart_trail.py` → `results/chart_trail_2026-10-01.html`. Same entries under both exits. Trail = at 1R
the stop moves to the entry, then after every 15M candle it moves up to the lowest low of the last three (never down).

| month | trades | 1R exit | trail | trail − 1R |
|---|---:|---:|---:|---:|
| 2026-02 | 4 | +$51.03 | +$57.89 | +$6.86 |
| 2026-03 | 14 | −$8.85 | +$33.32 | **+$42.17** |
| 2026-04 | 13 | +$16.93 | +$47.11 | **+$30.18** |
| 2026-05 | 9 | +$37.38 | +$79.80 | **+$42.42** |
| 2026-06 | 14 | +$75.82 | +$68.96 | −$6.86 |
| 2026-07 | 15 | +$28.61 | +$28.16 | −$0.45 |
| 2026-08 | 15 | +$9.77 | +$43.88 | **+$34.11** |
| 2026-09 | 13 | −$45.20 | −$51.44 | −$6.24 |
| 2026-10 | 13 | +$10.72 | +$5.03 | −$5.69 |
| **all** | **110** | **+$176.21** | **+$312.71** | **+$136.50** |

- **October: the trail was worse (−$5.70).** 7 trades reached 1R:
  - the trail paid more on 3: 08 Oct +16.42 pts, 26 Oct +13.64, 01 Oct +1.01;
  - it paid less on 4: 02 Oct −25.85, 06 Oct −12.96, 16 Oct −5.79, 06 Oct −0.70.
  - October's winners mostly stalled just above 1R and fell back to the trail stop.
- **Over all months the trail is better in 5 of 9 and +$136.50 overall.** Its losing months cost little (−$0.45 to
  −$6.86). Its winning months gain a lot (+$30 to +$42), because a few runners pay 3–13R.
- **The pattern:** exiting at 1R wins slightly more often; continuing wins less often but by much larger amounts.
  Over one month the trail can easily trail the 1R exit; over the long run, the big runners decide it.
- This is the same data that chose the trail (§13), so the clean judgement is still new live data.

## 15 · A cap on oversized stops (owner 2026-11-01: "yes test the stop cap, we can not give the whole month's $")

Script `scripts/cap_study.py` → `results/cap_study.json`.
- **Two ways:** *skip* = no trade when the setup stop is more than the cap below the entry; *cap* = take it with the
  stop at the cap (target 1 × the capped risk).
- **Caps** in points (40/50/60/75) and in ATR (4/5/6/8 × the mean 15M range of the 14 candles to the confirm).
- **Both exits.** Each variant picks its own trades one at a time.
- **$ are gold-equivalent** (silver and natural gas points × 4200 / median price × 0.40 lots), so all three
  markets read on one scale.
- Gold setup stops: median 28.8 pts, 75 % ≤ 39.3, 90 % ≤ 56.5, max 105.5.

### 15.1 Main results

| variant | market | trades | won % | net $ | worst trade | worst month | max drawdown | months + |
|---|---|---:|---:|---:|---:|---:|---:|---|
| 1R · no cap | gold | 110 | 55.5 | +176 | −40 | −45 | 119 | 7/9 |
| 1R · **skip > 4 ATR** | gold | 87 | 58.6 | +115 | −24 | **−21** | **75** | 6/9 |
| trail · no cap | gold | 111 | 55.0 | +293 | −40 | −51 | 126 | 8/9 |
| trail · **skip > 4 ATR** | gold | 87 | 55.2 | +284 | −24 | **−12** | **79** | 7/9 |
| trail · skip > 5 ATR | gold | 102 | 56.9 | +345 | −26 | −2 | 111 | 7/9 |
| 1R · no cap | silver | 157 | 47.8 | −267 | −209 | −336 | 603 | 3/9 |
| 1R · **skip > 4 ATR** | silver | 124 | 53.2 | **+353** | −77 | −201 | 278 | 5/9 |
| trail · no cap | silver | 156 | 46.2 | −161 | −209 | −339 | 583 | 3/9 |
| trail · **skip > 4 ATR** | silver | 123 | 48.8 | **+336** | −77 | −207 | 244 | 6/9 |
| 1R · no cap | natural gas | 110 | 52.7 | −39 | −78 | −194 | 273 | 4/7 |
| 1R · **skip > 4 ATR** | natural gas | 74 | 52.7 | **+129** | −50 | **−18** | **70** | 5/7 |
| trail · no cap | natural gas | 110 | 50.0 | −150 | −78 | −202 | 273 | 4/7 |
| trail · **skip > 4 ATR** | natural gas | 74 | 50.0 | **+98** | −50 | **−22** | **92** | 5/7 |

### 15.2 Reading
- **Capping (a tighter stop on the same trade) does not work.** Gold drops to +$14 – +$153 with 1R, silver gets
  worse, and only natural gas improves. It is the same finding as §12: a setup needs its room, and a tighter stop
  just turns winners into losers.
- **Skipping the setups whose stop is more than 4 × ATR is the one variant that helps on all three markets.**
  - The worst month shrinks everywhere: gold −51 → −12 (trail), silver −339 → −207, natural gas −202 → −22.
  - The drawdown roughly halves or better.
  - Silver and natural gas turn from losing to winning.
  - Gold's total stays about the same with the trail (+$284 vs +$293) and is lower with 1R (+$115 vs +$176).
  - About 1 setup in 5 is skipped (gold 110 → 87).
- **Point caps are noisy.** Skipping above 40 / 50 / 60 / 75 pts goes up and down with no order. One skipped trade
  changes which later setups get taken. An ATR cap scales with the day's volatility and carries across markets.
- **Why it makes sense:** a stop more than 4 × the normal candle range means the setup low came from a spike (11 Sep:
  a one-candle drop to ~4294 gave a 99-pt stop). Such a trade risks several normal trades' worth on one setup.
- **Caution:** this is the best of 32 variants on data read many times. Its consistency across three markets, in
  both exits and above all on the worst month, is what makes it worth carrying forward. It must still be judged on
  new live data.

### 15.3 Rule as it now stands (candidate, not tested on fresh data)
15M candles, EMA(34), the mirrored 0.6 setup (gap > 1 below the EMA, green return ≥ 45 % above, cancel 0.25,
confirm 0.35), entry at the next open, stop = setup low − 1, **skip if the stop is more than 4 × ATR(14, 15M)
below the entry**, exit at 1R → stop to entry → trail under the last three 15M candles' low.

## 16 · Skip > 4 ATR on the chart, trade by trade (owner 2026-11-01: "show skip 4 ATR on chart with all data with our current setup comparison … how it is good")

Script `scripts/chart_cap.py` → `results/chart_cap_all.html` (month picker, both variants with the trail exit, a
running-total pane). A = current, B = skip when the stop is more than 4 × ATR.

| gold, all data | A current | B skip > 4 ATR |
|---|---:|---:|
| trades | 111 | 87 |
| won | 61 (55 %) | 48 (55 %) |
| **net $** | **+$293.47** | **+$284.15** |
| worst trade | −$39.96 | −$23.60 |
| **worst month** | **−$51.42** | **−$12.23** |
| **biggest drop from a high** | **$126.04** | **$78.56** |
| months positive | 8/9 | 7/9 |

By month (B − A): Feb −4, Mar +10, Apr +34, May −44, Jun −12, Jul −40, Aug −5, **Sep +51**, Oct +1. B is better in
4 of 9 months.

Where the −$9.32 comes from:
- B skips **41 of A's trades**. Those 41 made +$80.46 for A: 22 winners +$431.25, 19 losers −$350.79.
- Because those trades don't block it, B takes 18 setups A couldn't: +$62.16.
- One setup only A takes: −$8.98.

**Correction to §15.2.** It said the skip removes "about 1 setup in 5" and that these are "spike-low" setups. On
gold, B skips 41 of A's 111 trades and takes 18 others instead, so the net count drops 111 → 87. Most skipped trades
are not spikes:
- the median skipped stop is 43.8 pts, and only 16 of the 41 have a stop over 50 pts;
- many have a normal-size stop (22–35 pts) that counts as large because the market's candles were small that day.

So on gold the 4-ATR skip does **not** pick out bad trades: the skipped trades were profitable. What it removes is
the trades with the biggest $ swings, winners and losers alike. The result is the same money with a much smoother
ride: the worst month −$51 → −$12, the biggest drop $126 → $79 (September: −$51 → −$1).

On silver and natural gas (§15) it did more than smooth: both turned from losses to gains. That cross-market gain is
the stronger argument for it. On gold alone, it's a risk control, not a profit improvement.

## 17 · Final rule chart with every skipped setup and its reason (owner 2026-11-01: "keep 4 ATR skip, show final rule chart … see the skipped trades due to this so I can understand the reasons")

**Owner decision 2026-11-01: keep the 4-ATR skip.** Final candidate rule = §15.3. Script `scripts/chart_final.py`
→ `results/chart_final_all.html`, which opens on October with a month picker.

**Gold, 19 Feb – now: 87 trades, 48 won, +$284.15.**
- The rule skipped **46 setups** for a stop > 4 × ATR. Taken each on its own (with the trail exit), 26 would have won
  and 20 lost, **+$162.78** together. Taking them would also have blocked some of the 87 trades.
- 22 more setups came while a trade was open.

**Why the stops were wide** (descriptive, not part of the rule):
- *spike*: one candle ≥ 2.5 × ATR made the setup low (11 Sep: 5.2 × ATR candle, 99-pt stop);
- *quiet*: the stop is ≤ 35 pts but the candles were small (8 Sep: 22 pts with ATR 3.8 = 5.9 ×);
- *deep*: price slid far under the EMA before the return.

For each skipped setup the chart shows the 14 candles the ATR is measured on, the candle that made the setup low,
the 4-ATR limit next to the real stop, the calculation (stop ÷ ATR), and an outline of the trade it would have been
with its result.

By month, trades taken / $ / skipped (if taken):
- Feb 5 / +53.92 / 2 · +41.97
- Mar 9 / +43.59 / 6 · −25.17
- Apr 13 / +80.72 / 7 · +20.47
- May 7 / +16.63 / 5 · +57.53
- Jun 10 / +56.66 / 8 · +73.90
- Jul 12 / −12.23 / 3 · +40.40
- Aug 12 / +39.30 / 6 · −0.62
- Sep 9 / −0.81 / 4 · −50.61
- Oct 10 / +6.37 / 5 · +4.91

As §16 found, the skip mainly trims the biggest swings rather than picking out losers. That's why the owner kept it:
the smaller worst month and drawdown.

## 18 · Final rule + a break-even stop (owner 2026-11-01: "yes do and test and compare how it helps to increase the profit")

Script `scripts/be_study.py` → `results/be_study.json`. Final rule (§17) plus: once price is X above the entry, before
1R, the stop moves to the entry (BE+2 = entry + 2 pts). Each variant picks its own trades. "Saved" / "cut" compare the
same entries with the final rule. $ are gold-equivalent.

| variant | gold trades | won % | gold net $ | avg win / loss (pts) | losers saved ($) | winners cut ($) | gold max DD | silver $ | natural gas $ |
|---|---:|---:|---:|---|---|---|---:|---:|---:|
| **final rule** | 87 | 55.2 | **+284.16** | 36.81 / −27.09 | — | — | 78.56 | **+335.82** | +98.44 |
| BE after +15 pts | 95 | 42.1 | +125.92 | 30.04 / −16.13 | 6 (+86) | 13 (−292) | 70.44 | +122.53 | +99.10 |
| BE after +20 pts | 90 | 50.0 | +203.41 | 30.69 / −19.39 | 5 (+76) | 6 (−194) | 70.44 | +190.15 | +87.16 |
| BE after +25 pts | 88 | 54.5 | +303.23 | 36.34 / −24.65 | 2 (+28) | 1 (−35) | 66.04 | +223.16 | +108.63 |
| BE after +30 pts | 87 | 54.0 | +248.81 | 35.73 / −26.43 | 0 | 1 (−35) | 78.56 | +68.52 | +184.80 |
| BE+2 after +20 pts | 90 | 64.4 | +163.22 | 21.88 / −26.91 | 7 (+81) | 9 (−240) | 72.49 | +191.00 | +108.19 |
| BE+2 after +25 pts | 88 | 60.2 | +276.62 | 31.57 / −28.05 | 4 (+32) | 2 (−65) | 65.69 | +219.22 | +125.65 |
| BE after +0.5R | 93 | 38.7 | +208.07 | 37.66 / −14.66 | 9 (+95) | 17 (−233) | 63.56 | +332.65 | +107.54 |
| BE after +0.6R | 91 | 45.1 | +265.44 | 38.27 / −18.11 | 5 (+64) | 11 (−127) | **47.28** | **+371.92** | **+135.16** |
| BE after +0.75R | 89 | 50.6 | +231.76 | 35.75 / −23.40 | 1 (+13) | 5 (−77) | 66.04 | +289.20 | +176.70 |
| BE after +2 ATR | 90 | 48.9 | +271.64 | 37.16 / −20.79 | 3 (+43) | 7 (−93) | 66.04 | +319.76 | +117.98 |
| BE after +3 ATR | 88 | 53.4 | +249.18 | 35.77 / −25.81 | 0 | 2 (−37) | 78.56 | +258.92 | +113.77 |

### Reading
- **A break-even stop does not raise profit.**
  - It saves the losers that were up first, but it stops out more winners: they come back to the entry before they
    run, and the cut winners are often the big trail runners.
  - At +15 / +20 pts (the owner's idea from the 20–29-pt losers) gold falls to +$126 / +$203. It saves 5–6 losers
    (+$76–86) but cuts 6–13 winners (−$194–292). Silver falls too.
- **+25 pts** is the only variant above the final rule on gold (+$303, +$19). It comes from 3 break-even exits; silver
  is worse (+$223 vs +$336). That's noise.
- **+0.6R** is the only one that helps the other two markets: silver +$372, natural gas +$135. On gold it costs $19
  (+$265) but cuts the biggest drop from $79 to $47. Like the 4-ATR skip, it's a risk control, not a profit gain.
- **Verdict: keep the final rule without a break-even.** If a smaller drawdown matters more than the last $19 on
  gold, BE after +0.6R is the candidate. It is one of 12 variants, so it would need confirming on live data.

## 19 · The buy rule 1.0 mirrored for sells (owner 2026-11-01: "create same rule test for sell side, I think it gives good result, just test in experiment")

Script `scripts/sell_mirror.py` → `results/sell_mirror.json`.
- **The rule and pass line were fixed before the run.** The exact mirror: 15M EMA34, gap low > 1 above the EMA, red
  return ≥ 45 % below, cancel 0.25, confirm 0.35, stop = setup high + 1, skip if the stop is > 4 × ATR, at 1R stop →
  entry then trail at the highest high of the last 3 candles.
- **Pass line:** average R > 0 on gold and on silver or natural gas, ≥ 30 trades each.
- $ are gold-equivalent.

| | gold | silver | natural gas |
|---|---|---|---|
| **SELL rule (skip + trail)** | 101 · 46.5 % · **+0.043R** · **−$19.50** · worst month −$44 · DD $89 | 127 · 48 % · +0.035R · +$179 | 82 · 47.6 % · −0.002R · +$61 |
| SELL 1R target + skip | 101 · 53.5 % · +0.032R · −$30 | 128 · 54.7 % · +0.061R · +$239 | 82 · 52.4 % · +0.019R · +$76 |
| SELL trail, no skip | 122 · +0.038R · −$8 · DD $253 | 161 · +0.025R · −$28 | 113 · −0.002R · −$28 |
| SELL 1R, no skip | 123 · +0.040R · +$11 | 162 · +0.034R · +$94 | 114 · −0.042R · −$38 |
| BUY rule 1.0 (reference) | 87 · 55.2 % · **+0.268R** · **+$284** · worst month −$12 | 123 · −0.006R · +$336 | 74 · +0.033R · +$98 |
| BUY + SELL together | 188 · +0.147R · +$265 · worst month −$17 · DD $86 | 250 · +$515 | 156 · +$160 |

Gold sell rule by period: development 55 trades −$23.51 · validation 20 +$17.86 · **holdout 20 −$33.13** · forward
(live recordings) 6 +$19.28.

Gold by month (sell): Feb −44 · Mar +64 · Apr −22 · May +4 · Jun −25 · Jul +20 · Aug −7 · Sep −16 · Oct +6. Positive
in 4 of 9 months.

**Verdict: PASS by the letter, but not a real result.**
- The average R is just above zero on gold (+0.043) and silver (+0.035).
- **In money, gold loses $19.50.** The bigger-stop trades lose more dollars than the small-stop trades win.
- The holdout period loses $33. Only 4 of 9 months are positive.
- The pass line should have been set in money as well as R. That is a lesson for the next pre-registration.
- The sell is far weaker than the buy (+0.268R). Adding it to the buy on gold lowers the total (+$265 vs +$284) and
  doesn't smooth the ride (worst month −$17 vs −$12).
- For comparison, the live gold sell (EMA5 0.6 on 3M) made +$166 over the same history. **The 15M mirror is not a
  better sell. Keep the EMA5 sell on Sentinel, and do not add this one.**
- Silver is the one market where the sell side earns (+$179 to +$239). That alone is not enough to act on.
