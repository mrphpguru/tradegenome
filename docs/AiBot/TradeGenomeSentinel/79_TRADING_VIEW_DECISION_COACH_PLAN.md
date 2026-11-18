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
| **4 · TRIGGER** | Entry, stop and target from the strategy; R:R; size from your wallet and risk %; chasing (price already > 0.3R past the entry) | the strategy's levels, 📏 Size (doc 73), wallet sync (doc 65) | **Hard:** R:R below your minimum (see §8 for fixed-R strategies). Soft: chasing |
| **5 · SELF** | Trades today; day P&L vs your daily stop; losses in a row → cool-off; your record (this strategy × instrument × side × session); your known patterns | journal + setup tags (doc 66), decision log (§6) | **Hard:** 4 trades a day, −3R a day, 15-min cool-off after 2 losses |

**Verdict:**

| Verdict | Meaning |
|---|---|
| ✅ READY | Every hard check passes, and the strategy's setup is ready. |
| ⏳ WAIT | The strategy is still forming ("ready if a 3M close ≤ …"); the coach shows what is missing. |
| ⛔ STAND ASIDE | A hard rule fails: which one, in one line. |

The verdict describes **your rules and the strategy's steps**, never the market.

## 4 · Around the click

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

## 5 · ⚙ My trading rules (saved on the server, versioned)

| Group | Settings |
|---|---|
| **Wallet and risk per instrument** | INR / USDT wallet and risk % (0.5–1 %) for each instrument. A **Default** row is used by every new instrument until you change it. |
| **Allowed strategies per instrument** | E.g. gold: EMA5, EMA buy 15M, EMA200 trendline; silver: EMA5; natgas / crude: FVG after CHoCH. A strategy appears here once it is live on that instrument (Strategies page). |
| **Hard limits** | Against the 15M bias · news ± N min · R:R minimum · daily stop (R) · max trades a day · cool-off after N losses · chasing limit. Each can be hard / soft / off. |
| **Counter-trend** | Never / allowed with a warning. |
| **Telegram** | Coach lines inside the strategies' READY messages · SL missing · result review · weekly `/coach`. |

**One set of rules for every instrument, current and future.** Prices, ATR, tick and lot step come from each
instrument's profile. A change makes a new version of your rules, and every decision links to the version in force.

## 6 · Data loop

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

## 7 · Build phases (each shown to you before code)

| Phase | What | Works with |
|---|---|---|
| **C1 · Read-only cockpit** | The 5 beats + verdict + the three numbers + size, in Trading view. My trading rules saved on the server. | Today's live strategies: EMA5 (gold, silver), EMA buy 15M and EMA200 trendline (gold), FVG after CHoCH (natgas, crude) |
| **C2 · Take / Skip + log** | Decision log, Take-it sheet, skip reasons, SL-in-2-minutes guard, after-trade review | The same |
| **C3 · Your record** | Personal cohorts in SELF, weekly `/coach`, the Coach card | 2–4 weeks of logs |
| **C4 · Telegram READY + coach** | The strategies' READY messages carry your size, your rules' verdict and Took / Left | C1 |
| **Later** | Sweep + shift joins as one more allowed strategy, after its research and your decision (doc 80) | doc 80 |

## 8 · Owner answers (18 Nov) and the open point

**Answers:**
- **Show:** liquidity, sweeps, CHoCH / MSS and FVG. These are the strategy's marks and the coach's liquidity.
- **CHoCH vs MSS per instrument:** moved to the Sweep + shift research (doc 80).
- **Hard checks:** the defaults are kept.
- **The three numbers before every entry**, with a stop that is never fixed points.
- **Size** from a 0.5–1 % risk, with the **wallet set per instrument**.
- **Common to every instrument**, current and future.
- **Counter-trend:** an option.
- **Telegram READY:** yes.

**Open point (needs your choice before C1):**
- EMA5 and FVG after CHoCH use a tested **1R target**. So your **R:R ≥ 1.5** rule would block every one of their
  setups. Options:
  - (a) apply the minimum only to strategies that target liquidity, and show fixed-R strategies' own tested R:R in
    amber;
  - (b) apply it to all strategies, which means no EMA5 / FVG trades;
  - (c) a minimum per strategy.
- **Suggested: (a).** A strategy's exit is part of what was tested, so changing it is a new strategy version, not a
  coach rule.

## 9 · Guardrails

- The coach never places, changes or closes an order. It only opens the existing PIN flows.
- It never says buy / sell / will; verdicts describe your rules and the strategy's steps.
- Sample sizes always shown; losses never hidden.
- Display never changes any strategy's engine.
- Analysis view stays as it is. Trading view becomes the cockpit.
