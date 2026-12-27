# 79 · Decision coach: Trading view as a cockpit for every strategy (plan, no code)

Status: **plan, 18 Nov 2026. Nothing is built.** Owner: "I want Trading view to be a self-decision coach that helps me,
as a senior trader would, take the final decision. Plan it as a senior trader and data scientist."

**Split agreed on 18 Nov:** the coach is **not a strategy**. Strategies find setups (EMA5, EMA buy 15M, EMA200
trendline, FVG after CHoCH, and later Sweep + shift, doc 80). The coach checks **you** against **your trading rules**
before you take one.
- The strategy answers "is there a setup?"
- The coach answers "should *I* take it, now, at this size?"

**Mockup** (sample numbers, nothing built): `mockups/79_coach_cockpit_mockup.html`. Its screens: cockpit, take it, my
trading rules, Telegram, the Strategies-page card, weekly coach.

Builds on doc 32 (Trading / Analysis view), doc 37 (layout), doc 73 (trade deck, 📏 Size), doc 60 (Took / Left),
doc 61 (SL with PIN), doc 64 (trail), doc 65 (two wallets), doc 66 (setup tag) and doc 76 (sessions). It follows the
frozen Decision Spine: **Day → Focus → Trust → Trigger → Self**.

**Mockups:** [79](mockups/79_coach_cockpit_mockup.html) decision coach (partly). Owner's words: [mockup list](mockups/README.md).

---

## 1 · What the coach is, and what it is not

**It is** a senior trader beside you. For any setup from a strategy you allow on that instrument:
- it asks the questions in the right order;
- it checks your rules;
- it gives the three numbers (stop, target, reward : risk) and your size;
- it shows your own record;
- it tells you plainly what is still missing.

**It is not** a signal service:
- It never says "buy", "sell" or "will", and never forecasts.
- It never places an order.
- **The final click is always yours.**

**Data honesty:** no 1M–15M strategy here has a proven edge yet. So at first the coach is worth two things:
- **discipline:** planned, sized, stop set, limits kept, no chasing;
- **measurement:** every decision is logged, so your own data shows what helps you.

---

## 2 · The cockpit (Trading view, phone first)

```
┌──────────────────────────────────────────────────────────────┐
│ GOLD · 3M   🕘 LDN/NY overlap · 2h10 left    📰 none in 2 h   │
│ Today: 1 trade · +0.9R · 0 losses in a row · limit −3R · 4    │
├──────────────────────────────────────────────────────────────┤
│ Setup: EMA5 sell · live strategy · allowed on gold ✓          │
│ VERDICT  ✅ READY: your rules are met. The decision is yours.  │
├──────────────────────────────────────────────────────────────┤
│ 1 DAY     ✅ 15M down · 1H down · ATR normal · no news         │
│ 2 FOCUS   ✅ Sell, with the 15M · next liquidity PDL 3842.10   │
│ 3 TRUST   ✅ the strategy's own steps (EMA5: gap → return →    │
│             confirm 17:57), drawn on the chart                │
│ 4 TRIGGER ✅ Entry 3861.20 · SL 3874.60 · TP 3847.80 (1R)      │
│             Size 0.317 · risk ₹375 (0.75 % INR wallet)        │
│ 5 SELF    ✅ Your EMA5 record: 34 · 56 % · +0.02R (small)      │
├──────────────────────────────────────────────────────────────┤
│  STOP 3874.60   TARGET 3847.80   R:R 1.0 (strategy's tested)  │
│  [ Take it → size + SL ]            [ Skip · why? ]           │
└──────────────────────────────────────────────────────────────┘
```

- The chart shows only the setup's own marks, the liquidity used for FOCUS, and the entry / stop / target boxes.
- With no setup open, the cockpit shows "no setup from your allowed strategies", with the nearest liquidity and the day
  facts.
- With two setups at once, it shows one card each, newest first.

## 3 · The five beats

**Hard** checks block READY and give **STAND ASIDE**. **Soft** checks show amber with a reason and never block. You
choose which checks are hard in ⚙ My trading rules.

| Beat | What the coach checks | Source (exists today) | Default |
|---|---|---|---|
| **1 · DAY** | 15M / 1H bias; session and your record in it; ATR today vs its 20-day median; news window; feed health | regime labels / bias (doc 72), session catalog (doc 75), News Risk Engine (doc 62), feed watch | **Hard:** news ±15 min, stale feed. Soft: weak session (n ≥ 20), ATR below 0.6× or above 2× |
| **2 · FOCUS** | The setup's side against the 15M bias; room to the next liquidity on that side (ATR, R) | lq-0.5 liquidity (Trading view) | **Hard:** against the 15M bias, unless you allow counter-trend. Soft: room under 1.5 ATR |
| **3 · TRUST** | The **strategy's own steps**, named and timestamped (EMA5: gap / return / confirm; FVG after CHoCH: CHoCH / FVG / touch; Sweep + shift: sweep / shift / FVG) | each strategy's live engine, as its alerts | Not a coach rule: the strategy decides |
| **4 · TRIGGER** | Entry, stop and target from the strategy; R:R; size from your wallet and risk %; chasing (price already > 0.3R past the entry) | the strategy's levels, 📏 Size (doc 73), wallet sync (doc 65) | **Hard:** R:R below your minimum (see §4.4 for fixed-R strategies). Soft: chasing |
| **5 · SELF** | Trades today; day P&L vs your daily stop; losses in a row → cool-off; your record (this strategy × instrument × side × session); your known patterns | journal + setup tags (doc 66), decision log (§6) | **Hard:** 4 trades a day, −3R a day, 15-min cool-off after 2 losses |

**Verdict:**

| Verdict | Meaning |
|---|---|
| ✅ READY | Every hard check passes, and the strategy's setup is ready. |
| ⏳ WAIT | The strategy is still forming ("ready if a 3M close ≤ …"); the coach shows what is missing. |
| ⛔ STAND ASIDE | A hard rule fails: which one, in one line. |

The verdict describes **your rules and the strategy's steps**, never the market.

## 4 · Trade plan and risk management (owner 18 Nov: "risk management is most important")

Every READY setup comes with **one complete trade plan**: stop, target, management and size. Every part is labelled
with its source: *strategy (tested)*, *your default*, or *exchange rule*. The coach never improvises a number.

### 4.1 · Where the plan comes from (in this order)

1. **The strategy's tested plan:** the default, because the backtest measured exactly this. For example, "EMA5 0.6 ·
   tested · Full".
2. **Your default plan:** for a strategy without its own exits, or a manual setup:
   - stop = structure (beyond the last swing or sweep wick + 0.1 × ATR(15M));
   - target = next liquidity;
   - manage = book 50 % at 1R, stop to entry, trail the rest.
3. **Never on the spot.** A different exit for a strategy is either a tested alternative (§4.3), chosen in My trading
   rules and versioned, or a new strategy version.

### 4.2 · Stop: structure, never moved to fit

- Each strategy has its own structure stop:
  - EMA5: the setup's highest high + 1 (rule 0.6);
  - Sweep + shift: beyond the sweep wick;
  - FVG after CHoCH: beyond the start of the move;
  - EMA buy: the setup low − 1.
- The coach **checks** the stop and **never tightens it** to improve R:R or size. A stop inside the structure is a
  random loss.
- **Stop too wide:** more than 3 × ATR(15M) (your setting) gives a warning or STAND ASIDE. EMA buy already skips
  stops wider than 4 ATR.

### 4.3 · Target and management: three standard exit plans

| Plan | How it runs | Strategies today |
|---|---|---|
| **Full** | All out at the target | EMA5 (1R), FVG after CHoCH (1R) |
| **Partial + trail** | Book 50 % at the first target (1R or the first liquidity), stop to entry, trail the rest | doc 64's 💰 book 50 % + trail (live) |
| **Trail only** | Stop to entry at +1R, then trail behind swings or in R steps | EMA buy 15M, EMA200 trendline F1 |

**The plans are compared with evidence, not opinion.**
- `trail/replay.py` already replays every rule's past trades under each management style.
- The coach shows that comparison per strategy × instrument.
- Real example: EMA5 on gold, 640 trades from 9 Jan to 10 Nov 2026 (`storage/bot-sentinel/trail/replay.json`):

  | Exit plan | Average R a trade |
  |---|---:|
  | Full 1R (the tested rule) | −0.016 |
  | 50 % + R-steps trail | −0.009 |
  | Trail only (R steps, no target) | −0.002 |
  | 50 % + candle trail | −0.039 |

  **Every plan is about flat.** Management does not create an edge that the entry lacks. The coach shows this plainly
  instead of suggesting that trailing saves a strategy.
- You pick each strategy's plan in My trading rules, only from **measured** options. The choice is versioned.
- The card shows the steps, for example "① SL 3874.60 ② at 3847.80 book 50 %, SL → entry ③ trail 3M swings". During the
  trade, the position card and Telegram follow them, using the existing book-50 % and trail flows (doc 64).

### 4.4 · Reward : risk, fitted to the plan

- **Full** plan: target distance ÷ stop distance.
- **Partial** plan: the worst case after the first booking (rest stopped at entry: +0.5R at 1R) and the trail's
  replay average.
- **Your R:R ≥ 1.5 rule applies to plans whose target is liquidity** (owner, 18 Nov: option (a)). Fixed-R plans show
  their tested numbers in amber.
- **Size does not fix R:R.** R:R is distance ÷ distance, the same at any quantity. A smaller size only makes the loss
  smaller. Low R:R has three answers only:
  - a better entry the strategy has tested (e.g. its FVG-retest limit: "a limit at 3864.00 gives 2.0R");
  - skip;
  - take it off-plan, which is logged as off-plan.

### 4.5 · Size: fixed risk, quantity follows the stop

**Quantity = risk ÷ stop distance.** A far stop gives a smaller quantity, and the money at risk stays the same.

The coach then applies these limits in order, and **shows which one decided the quantity**:

| # | Limit | Default (your setting) | When it bites |
|---|---|---|---|
| 1 | Risk per trade | 0.5–1 % of that instrument's wallet | always: the starting quantity |
| 2 | **Total open risk** | all open trades together ≤ 2 % of the account, each counted at its **current** stop (a stop at entry counts 0) | quantity reduced to fit, or STAND ASIDE |
| 3 | **Correlated group** | same-direction trades in one group ≤ 1.5 %. Groups: metals (gold, silver), energy (crude, natural gas), crypto (BTC, ETH); a new instrument is given a group when it is added | gold sell + silver sell count as one bet |
| 4 | Margin / notional | order value within the wallet's free margin and your leverage cap | quantity reduced |
| 5 | Exchange rules | rounded **down** to the lot step; min quantity / min notional (e.g. the ₹612 refusal of 7 Nov) | below the minimum: "skip, or this needs ₹X risk". Your risk is never raised quietly |
| 6 | Partial plan | both halves must meet the lot step and minimum | otherwise "Full exit only at this size" |

### 4.6 · Account brakes (protect the account before any one trade)

| Brake | Default (your setting) |
|---|---|
| Daily stop | −3R, or a money amount: no new READY until tomorrow (IST) |
| Losses in a row | 2 → 15-min cool-off; 3 → the next 2 trades at **half risk** |
| **Weekly drawdown** | −6R in a week → **half risk** until the week ends or the equity is back above the brake point |
| Monthly drawdown | −10 % of the account → STAND ASIDE on everything; review with the coach report first |
| No averaging down | adding to a position is flagged unless its first stop is already at entry or better |
| One idea, one risk | the same setup on gold and silver at once counts as one risk (limit 3) |

Brakes only **reduce or block**; nothing ever increases risk on its own. Every brake event is logged and appears in
the weekly report ("the weekly brake saved …").

---

## 5 · Around the click

- **Take it:**
  1. The three numbers.
  2. The size, rounded down to CoinDCX's lot step for that instrument.
  3. Three one-tap questions: in my rules? fine losing 1R? calm, not chasing?
  4. You place the order yourself.
  5. If no SL is on the position 2 minutes after the fill, Telegram sends the 🛡 Set SL button (PIN, doc 61).
  6. Then hands off: stop, target or trailing rule only.
- **Skip:** one-tap reasons (against my read · too late · not clean · tired / tilted · news · other). A skipped READY
  setup is still followed on paper.
- **In trade:** the position card (doc 73) adds "plan vs now":
  - SL and TP in place;
  - distance in R;
  - the management rule in force;
  - an early exit asks for a reason.
- **After the trade:** a 10-second review on Telegram: plan followed Y / N, grade A / B / C, one feeling.

## 6 · ⚙ My trading rules (saved on the server, versioned)

| Group | Settings |
|---|---|
| **Wallet and risk per instrument** | INR / USDT wallet and risk % (0.5–1 %) for each instrument. A **Default** row is used by every new instrument until you change it. |
| **Allowed strategies per instrument** | E.g. gold: EMA5, EMA buy 15M, EMA200 trendline; silver: EMA5; natgas / crude: FVG after CHoCH. A strategy appears here once it is live on that instrument (Strategies page). |
| **Hard limits** | Against the 15M bias · news ± N min · R:R minimum · daily stop (R) · max trades a day · cool-off after N losses · chasing limit. Each can be hard / soft / off. |
| **Counter-trend** | Never / allowed with a warning. |
| **Exit plan per strategy** | Full / Partial + trail / Trail only, from the measured options (§4.3). Your default plan for strategies without one. |
| **Risk limits** | Total open risk, correlated-group risk, leverage cap, stop-too-wide (ATR), and the brakes of §4.6. |
| **Telegram** | Coach lines inside the strategies' READY messages · SL missing · result review · weekly `/coach`. |

**One set of rules for every instrument, current and future.** Prices, ATR, tick and lot step come from each
instrument's profile. A change makes a new version of your rules, and every decision links to the version in force.

## 7 · Data loop

1. **Decision log** (new table, by Laravel migration):
   - when: every READY / WAIT / STAND ASIDE change and every action;
   - each check with its value;
   - the strategy and instrument;
   - your answers and reasons;
   - the linked journal trade;
   - the outcome, for taken trades **and** for skipped READY setups, followed on paper.
2. **Weekly coach** (`/coach` on Telegram and a Coach card beside the strategies):
   - plan adherence: % of trades taken on READY;
   - cost of rule breaks: trades taken on WAIT / STAND ASIDE;
   - skip quality;
   - by strategy, by session, by trade number in the day, after a loss;
   - the three questions: "yes" vs "no".
3. **Evidence rules:**
   - No % below n = 10; "small sample" below 30.
   - Cohort splits only, no correlation scores.
   - Descriptive words only, with a vocabulary guard test.
   - A personal pattern is only called proven by a later forward check, never by the data that showed it.
4. **What the coach does not compare:** strategy variants such as CHoCH vs MSS. That is each strategy's research and its
   Strategies-page card (doc 80).

## 8 · Build phases (each shown to you before code)

| Phase | What | Works with |
|---|---|---|
| **C1 · Read-only cockpit** | The 5 beats + verdict + **the trade plan** (stop, target, management, size with every limit of §4.5–4.6), in Trading view. My trading rules saved on the server. | Today's live strategies: EMA5 (gold, silver), EMA buy 15M and EMA200 trendline (gold), FVG after CHoCH (natgas, crude) |
| **C2 · Take / Skip + log** | Decision log, Take-it sheet, skip reasons, SL-in-2-minutes guard, after-trade review | The same |
| **C3 · Your record** | Personal cohorts in SELF, weekly `/coach`, the Coach card | 2–4 weeks of logs |
| **C4 · Telegram READY + coach** | The strategies' READY messages carry your size, your rules' verdict and Took / Left | C1 |
| **Later** | Sweep + shift joins as one more allowed strategy, after its research and your decision (doc 80) | doc 80 |

## 9 · Owner answers (18 Nov) and the open point

**Answers:**
- **Show:** liquidity, sweeps, CHoCH / MSS and FVG. These are the strategy's marks and the coach's liquidity.
- **CHoCH vs MSS per instrument:** moved to the Sweep + shift research (doc 80).
- **Hard checks:** the defaults are kept.
- **The three numbers before every entry**, with a stop that is never fixed points.
- **Size** from a 0.5–1 % risk, with the **wallet set per instrument**.
- **Common to every instrument**, current and future.
- **Counter-trend:** an option.
- **Telegram READY:** yes.

**The open point is resolved (owner, 18 Nov):** the R:R minimum applies to plans whose target is liquidity. Fixed-R
plans (EMA5, FVG after CHoCH) show their tested R:R in amber (§4.4).

**Agreed on 18 Nov:**
- the trade plan per strategy (tested plan first, your default otherwise);
- structure stops;
- three exit plans compared on replay evidence;
- size by fixed risk with the limits and brakes of §4.5–4.6.

## 10 · Guardrails

- The coach never places, changes or closes an order. It only opens the existing PIN flows.
- It never says buy / sell / will; verdicts describe your rules and the strategy's steps.
- Sample sizes always shown; losses never hidden.
- Display never changes any strategy's engine.
- Analysis view stays as it is. Trading view becomes the cockpit.
