# 79 · Trading view as a decision coach: the cockpit (plan, no code)

Status: **plan for the owner, 18 Nov 2026. Nothing is built.** Owner: "I want Trading view to be a self-decision
coach that helps me, as a senior trader would, take the final decision. Plan it as a senior trader and data
scientist: plan the cockpit. No code."

Builds on doc 32 (Trading / Analysis view, valid zones), doc 37 (page layout), doc 73 (trade deck, 📏 Size, phone
header), doc 76 (session analysis), doc 60 (trade decisions on Telegram) and doc 24 (entry / exit timeframe selector).
It follows the frozen Decision Spine: **Day → Focus → Trust → Trigger → Self**
(`docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`).

---

## 1 · What the coach is, and what it is not

**It is** a senior trader beside you. Before you click, it does four things:
- it asks the questions in the right order;
- it checks the chart against **your own written plan** (your playbook);
- it shows **your own record** in this kind of trade;
- it tells you plainly whether your rules are met. If they are not, it says what is still missing.

**It is not** a signal service:
- It never says "buy" or "sell", and never forecasts.
- It never places an order. Sentinel never places entry orders.
- **The final click is always yours.** The coach's job is to make that click honest: planned, sized and recorded.

**Honest starting point (data):**
- No 1M–15M setup in our tests has a proven edge yet:
  - EMA5 is thin on gold and failed on silver;
  - SBR / Stage A was too rare to judge and is now removed;
  - "valid" rejection candles did not improve results (doc 32 §6).
- So a checklist is **not** an edge by itself. At first the cockpit is worth two things:
  1. **discipline**: no chasing, no unplanned trades, a stop always set, a daily limit kept;
  2. **measurement**: every decision is recorded, so within weeks *your data* shows which checks actually matter for
     you.

The edge is found in that loop, not assumed.

---

## 2 · The cockpit on one screen (Trading view, phone first)

```
┌──────────────────────────────────────────────────────────────┐
│ GOLD · 3M   🕘 London/NY overlap · 2h10 left    📰 none 2h   │
│ Today: 1 trade · +0.9R · 0 losses in a row · limit −3R        │
├──────────────────────────────────────────────────────────────┤
│  VERDICT   ⏳ WAIT — 3 of 5 steps met                         │
│  Missing: 3M CHoCH down after the sweep                      │
│  Ready if a 3M candle closes below 3861.20                   │
├──────────────────────────────────────────────────────────────┤
│ 1 DAY     ✅ 1H down · 15M down · ATR normal (1.0×) · no news │
│ 2 FOCUS   ✅ Sell side. Target liquidity: PDL 3842.10 (2.1 ATR)│
│ 3 TRUST   ✅ 1H high 3872.40 swept 17:51 (wick through, close │
│             back inside) · ⏳ 3M CHoCH down not yet           │
│ 4 TRIGGER ⏳ Plan: sell on close below 3861.20 or FVG retest  │
│             SL 3874.00 (above sweep wick) · TP 3842.10 · 2.0R │
│             Size: 0.40 (risk ₹1,500)                          │
│ 5 SELF    ✅ Your record, sweep + CHoCH 3M, sell, overlap:    │
│             14 trades · 57 % won · +0.31R avg (small sample)  │
│             ⚠ 2nd trade after a win: your avg here −0.2R (n=9)│
├──────────────────────────────────────────────────────────────┤
│  [ Take it → size + SL ]          [ Skip · why? ]            │
└──────────────────────────────────────────────────────────────┘
```

On the chart itself, only what the five lines name is drawn:
- the liquidity being targeted;
- the swept level, with its wick;
- the CHoCH / MSS line;
- the FVG to retest;
- entry, SL and TP boxes.

Everything else stays in Analysis view.

---

## 3 · The five beats in detail

Each beat has hard checks and soft checks.
- A **hard** check that fails gives the verdict **STAND ASIDE**.
- A **soft** check that fails shows amber with a reason, and never blocks.

You choose which checks are hard in ⚙ Coach (§5). The defaults are below.

### 1 · DAY: what kind of day is it?

| Check | Source (exists today) | Default |
|---|---|---|
| Context bias: 1H and 15M up / down / range | regime / bias-0.1, MTF rows (doc 72) | **Hard:** don't trade against the 15M |
| Session, and your record in it | session catalog (doc 75), journal by session (doc 76) | Soft: amber where your record is negative (n ≥ 20) |
| Volatility vs normal: ATR(15M) today ÷ its 20-day median | candles | Soft: amber when below 0.6× or above 2× |
| News within the window | News Risk Engine (doc 62) | **Hard:** none 15 min before or after a high-impact event |
| Spread / feed health | feed watch | **Hard:** no stale feed |

### 2 · FOCUS: where is price going, and which side am I on?

- **One side only:** the bias side from DAY.
- **Target liquidity:** the nearest untaken level on that side (PDH / PDL, 1H / 4H highs and lows, equal highs and
  lows), from lq-0.5, which Trading view already shows.
- **Room to target**, in ATR and in R. Soft check: less than 1.5 ATR of room is amber.
- If there is no clear side (range, mixed bias), FOCUS says **"no side today on this timeframe"**. That is a valid
  answer, and it ends in STAND ASIDE.

### 3 · TRUST: did the market show its hand at a level?

The setup grammar is a set of steps, each one named and timestamped on the chart:

1. **Sweep:** a wick through the opposite liquidity, then a close back inside on the entry timeframe. A touch alone is
   not a sweep.
2. **Shift:** a CHoCH or MSS on the entry timeframe in the bias direction, after the sweep. BOS is optional.
3. **Zone:** the FVG (or OB) the shift left behind, for a retest entry.

You choose which steps your playbook needs: for example "sweep + CHoCH", "CHoCH + FVG retest", "MSS only". The coach
checks only those steps, never a hidden extra rule.

### 4 · TRIGGER: the exact trade, before you take it

- **Entry type:**
  - on the close of the shift candle; or
  - a limit at the FVG retest (middle or edge, your setting).
- **Stop:** beyond the sweep wick plus a buffer (ATR-based, per market), so it is never a round fixed number.
- **Target:** the FOCUS liquidity, or a fixed R, or a trail. This is your exit setting from ⚙.
- **R:R:** **hard** at your minimum. The default is 1.5, from the risk policy in the instrument profiles.
- **Size:** 📏 Size works it out for your risk, on CoinDCX's lot step (doc 73). It is shown in the card, not in a
  separate tool.
- **Chasing guard:** if price is already more than 0.3R past the planned entry, the coach shows **"late: you would be
  chasing"**. Soft by default; hard if you choose.
- While waiting, it shows **"Ready if …"**, the exact candle close that would complete the setup, as EMA5's forming
  message does. You know what you are waiting for and don't need to stare at the chart.

### 5 · SELF: am I the right trader for this trade, right now?

- **Today:**
  - trades taken against your daily maximum (hard, default 4);
  - day P&L against your daily stop (hard, default −3R);
  - losses in a row (hard after 2: a 15-minute cool-off);
  - time since the last trade.
- **Your record in this exact situation:** playbook × side × session, then your last 20 trades. Each shows n, win %,
  average R and money. The sample size is always shown. Below 10 trades it says "not enough of your trades yet".
- **Your known patterns**, once the data shows them. Examples: "after a loss your next trade averages −0.4R (n=23)";
  "trades you took on a WAIT verdict: −0.3R (n=12)". This uses the same descriptive, cohort-only language as the
  TradeGenome analytics: no judgement words.
- **Three questions on the "Take it" sheet** (one tap each, recorded):
  1. Is this in my playbook?
  2. Am I fine losing 1R on it?
  3. Am I calm, not chasing or revenge trading?

### Verdict

| Verdict | When |
|---|---|
| ✅ **READY** | Every check that is on in your playbook passes. Shows the trade: entry, SL, TP, R:R, size. |
| ⏳ **WAIT** | The direction and day are fine, but a TRUST or TRIGGER step is still missing. Shows what is missing and "Ready if …". |
| ⛔ **STAND ASIDE** | A hard check fails (news, daily stop, against bias, R:R too low, no side). Says which one, in one line. |

The verdict describes **your rules**, not the market: "Your plan's conditions are met", never "gold will fall".

---

## 4 · Around the click

- **Take it:**
  1. The size sheet opens, prefilled.
  2. You answer the three SELF questions.
  3. The decision is recorded with a snapshot of all five beats.
  4. After the fill, the coach checks that an SL is set within 2 minutes. If not, it alerts on Telegram, using the
     existing 🛡 SL with PIN (doc 61).
- **Skip:** one-tap reasons: against my read · too late · not clean · tired / tilted · news · other. A skipped READY
  setup is still followed to its outcome on paper, so you learn whether your skips save or cost you.
- **In trade:** the position card (doc 73) adds "plan vs now":
  - SL and TP in place;
  - distance in R;
  - the management rule in force (fixed, or trail doc 64);
  - a "don't touch" reminder.
  
  An early exit asks for a one-tap reason (fear, news, target changed, structure broke).
- **After the trade:** a 30-second review on Telegram (doc 60 buttons):
  - followed the plan? Y / N;
  - grade A / B / C;
  - one emotion tag.
  
  This feeds SELF.

---

## 5 · ⚙ Coach settings: "My playbook"

This replaces the per-browser selector for the coach. A playbook is **saved on the server per market and versioned**,
so every decision links to the exact rules in force.

| Group | Settings |
|---|---|
| Timeframes | context (15M / 1H), entry (1M / 3M / 5M / 15M), exit / management (fixed target · next liquidity · trail on 3M / 5M / 15M swings) |
| Setup steps | sweep · CHoCH · MSS · BOS · FVG retest · OB retest, each required / optional / off; structure version (struct-0.1 default) |
| Entry | on close · FVG middle · FVG edge; chasing limit (R) |
| Risk | risk per trade (₹ / USDT / % of wallet), min R:R, daily max trades, daily stop (R), cool-off after N losses |
| Filters | sessions allowed, news window, ATR band, counter-bias allowed yes / no |
| Hard or soft | per check |
| Presets | "Sweep + CHoCH 3M" (the default you described), "EMA5 sell 3M" and "FVG after CHoCH" (the existing engines show their own READY), "Custom" |

A change to a playbook makes a **new version**, with its own record. This is the strategy lifecycle rule, applied to
your own trading.

---

## 6 · The data-science loop (how the coach learns *your* edge)

1. **Decision log:** a new table, one row per moment the verdict changed or you acted. It holds:
   - market, playbook version and verdict;
   - each check with its value;
   - your action (took / skipped / none), with reasons and answers;
   - the trade it linked to (journal, doc 66 tag);
   - the outcome, for taken trades **and** for skipped or unseen READY setups, followed on paper.
2. **Weekly coach report** on Telegram (`/coach`) and a "Coach" card on the Strategies page:
   - **Plan adherence:** % of trades taken on READY.
   - **Cost of rule breaks:** average R of trades taken on WAIT / STAND ASIDE, against READY.
   - **Skip quality:** R of the READY setups you skipped.
   - **By check:** outcome with the check passed vs failed, for each of your checks. These are cohort splits with n
     shown, never correlation scores.
   - **By session, by time since your last trade, by trade number in the day.**
3. **Evidence rules:**
   - No percentage below n = 10; "small sample" below 30.
   - A check is only called **useful** after a pre-registered forward test, as in our research (doc 48). The same data
     never both suggests a rule and proves it.
   - A random-entry baseline (same times, random side) sits beside your numbers, so luck is visible.
4. **Backtest your playbook** in a research branch (exp/ + worktree, as always): the "Sweep + CHoCH 3M" rule on
   history for gold, silver, natgas and crude. Then baseline, paper and live on the Strategies page. Your READY
   setups then have an expected value too, not just a checklist.
5. **The coach's language adapts to the evidence, never the other way round:**
   - With no data, it only checks rules.
   - With your data, it adds your record.
   - Only a proven playbook earns the word "expected".

---

## 7 · Build phases (each one shown to you before any code)

| Phase | What | Needs |
|---|---|---|
| **C0 · Decisions** | Your answers to §8 | You |
| **C1 · Read-only cockpit** | The 5 beats + verdict + "Ready if …" in Trading view, from facts we already have (bias, liquidity, struct-0.1 breaks, FVG zones, news, journal, lots). Playbook v1 saved on the server. Phone and desktop. | No new engine |
| **C2 · Take / Skip + log** | Decision log, the Take-it sheet (size, 3 questions), skip reasons, the SL-in-2-minutes guard, the after-trade review on Telegram | A new table (Laravel migration) |
| **C3 · Your record in SELF** | Personal cohorts in the card, the weekly `/coach` report, the Coach card on the Strategies page | 2–4 weeks of logged decisions |
| **C4 · Playbook research** | Pre-registered backtest of "Sweep + CHoCH 3M" on the four markets → baseline, paper, live (strategy lifecycle) | Research branch |
| **C5 · Optional alerts** | Telegram "READY on your playbook", the same way as EMA5's ready messages | C1 stable |

C1 and C2 together make the screen you asked for. C3 onward makes it smarter with your own data.

---

## 8 · Owner answers (18 Nov 2026)

1. **Show:** liquidity, sweeps, CHoCH / MSS and FVG. **Entry:** on the close, or on the FVG retest. The owner wants to
   see **which works on which instrument: CHoCH or MSS**.
2. **Test both** shifts (CHoCH, MSS), both entries (close, FVG retest) and both contexts (15M, 15M + 1H). The result is
   the "which works where" matrix:
   - 8 variants × every instrument;
   - backtest, paper and your trades;
   - a random baseline in every cell;
   - pre-registered in a research branch.
   
   Picking a winner per instrument stays the owner's decision, recorded as a playbook version.
3. **Hard checks:** the defaults are kept. They are: against the 15M bias · news ±15 min · R:R < 1.5 · daily stop −3R ·
   4 trades a day · cool-off after 2 losses.
4. **The three numbers before every entry:**
   - stop just beyond the sweep's wick (never fixed points);
   - target at the next liquidity on the other side;
   - R:R at least 1.5, otherwise skip.
   
   Size so the stop costs a fixed 0.5–1 % of the account. Place the SL straight away (Telegram PIN if needed), then
   hands off: stop, target or trailing rule only. **The wallet and risk % can be set per instrument**, with a Default
   row for new instruments.
5. **Common to every instrument**, current and future: one playbook definition, with each instrument's own ATR, tick,
   lot step and wallet.
6. **Counter-trend:** a setting (never / allowed with a warning).
7. **Telegram:** yes. Forming ("ready if …"), READY with the three numbers and Took / Left, SL missing, the result with a
   review, and the weekly `/coach` report.

**Mockup (sample numbers, nothing built):** `mockups/79_coach_cockpit_mockup.html`. It has six screens:
- the cockpit in READY / WAIT / STAND ASIDE;
- the Take-it sheet;
- ⚙ My playbook, with wallet and risk per instrument;
- the Telegram messages;
- which works where;
- the weekly coach report.

**Next step:** the C1 plan in detail (data each beat reads, the playbook store, the verdict rules), shown to the
owner before any code. The C4 research (the 8 variants × instruments) can start in parallel in a research branch.

## 9 · Guardrails (do not change without a new owner decision)

- The coach never places, changes or closes an order. It only opens the existing PIN flows.
- It never says buy / sell / will. Verdicts describe your rules. Descriptive language only, with a vocabulary guard
  test, as in the analytics layer.
- Sample sizes are always visible; there are no hidden filters; losses are never hidden.
- Display never changes the engines. New rules are new versions beside the old ones.
- Analysis view stays as it is for full research. Trading view becomes the cockpit.
