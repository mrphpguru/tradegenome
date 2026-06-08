# TradeGenome Trader Lifecycle Roadmap

## Vision

TradeGenome is not a trading platform.

TradeGenome is an Execution Intelligence Platform that helps traders:

* Prepare better
* Execute better
* Learn faster
* Eliminate mistakes
* Build repeatable profitability

The goal is to create a digital trading coach that evaluates every decision a trader makes.

---

# Phase 1 — Core Trading Foundation

Status: In Progress

## Objective

Create a complete execution lifecycle.

## Modules

### Strategy Management

* Strategy
* Strategy Version
* Rules
* Entry Criteria
* Exit Criteria

### Execution Management

* Strategy Execution
* Trade Legs
* Entry Tracking
* Exit Tracking
* Position Sizing

### Journal System

* Trade Notes
* Pre-trade Notes
* Post-trade Notes

### Evidence System

* Screenshots
* Charts
* Documents
* Videos

### Analytics

* Win Rate
* Profit Factor
* Expectancy
* Drawdown

### AI Insights

* Trade Review
* Mistake Detection
* Behavioral Analysis

## Success Criteria

Trader can record and review every trade.

---

# Phase 2 — Market Preparation Engine

## Objective

Capture trader thinking before market opens.

## New Module

Daily Market Preparation

### Data Collected

#### News Summary

* Global Markets
* Economic Events
* RBI News
* FII/DII Activity
* Sector News
* Commodity News

#### Market Bias

Options:

* Bullish
* Bearish
* Neutral

Confidence:

* 20%
* 40%
* 60%
* 80%
* 100%

#### Key Levels

* Support
* Resistance
* Previous Day High
* Previous Day Low
* Weekly High
* Weekly Low

#### Watchlist

* Nifty
* Bank Nifty
* Natural Gas
* Crude Oil
* Gold
* Silver

### Database

daily_market_preparations

### Success Criteria

Every trading day starts with a documented plan.

---

# Phase 3 — Derivatives Intelligence

## Objective

Understand market positioning.

## Modules

### Option Chain Analysis

Capture:

* CE OI
* PE OI
* CE Change OI
* PE Change OI
* Max Pain

### PCR Analysis

Track:

* Daily PCR
* Historical PCR

### Open Interest Analysis

Detect:

* Long Build-up
* Short Build-up
* Long Unwinding
* Short Covering

### AI Output

Generate:

* Market Sentiment
* Important Strikes
* Expected Range

## Success Criteria

Trader understands where smart money is positioned.

---

# Phase 4 — Liquidity Mapping Engine

## Objective

Identify where price is likely to move.

## Concepts

### Liquidity Pools

* Previous Day High
* Previous Day Low
* Weekly High
* Weekly Low

### ICT Concepts

* Fair Value Gap
* Order Block
* Breaker Block
* Market Structure Shift

### Market Profile

* Value Area High
* Value Area Low
* Point of Control

### Volume Analysis

* High Volume Node
* Low Volume Node

## Success Criteria

Trader identifies probable targets before entering.

---

# Phase 5 — Trade Planning Engine

## Objective

Create scenario-based trading plans.

### Scenario A

Bullish

Conditions:

* Bias Bullish
* OI Bullish
* Price Above Support

### Scenario B

Bearish

Conditions:

* Bias Bearish
* OI Bearish
* Structure Weak

### Scenario C

No Trade

Conditions:

* Low Conviction
* Choppy Market

### Store

* Entry
* Stop Loss
* Target
* Risk Reward

## Success Criteria

Trader never enters without a plan.

---

# Phase 6 — Execution Intelligence

## Objective

Track execution quality.

## Pre-Trade Checklist

### Checklist Items

* Bias Confirmed
* Trend Confirmed
* Liquidity Identified
* Risk Calculated
* Position Size Valid

### Score

0–100

## During Trade

Track:

* Entry Time
* Exit Time
* MFE
* MAE
* R Multiple

## Success Criteria

Every trade has measurable execution quality.

---

# Phase 7 — Behavioral Intelligence

## Objective

Understand trader psychology.

### Emotions

Before Trade

* Fear
* Confidence
* FOMO
* Greed

During Trade

* Anxiety
* Hope
* Frustration

After Trade

* Satisfaction
* Regret
* Revenge

### AI Detection

Detect:

* Overtrading
* Revenge Trading
* FOMO Entries
* Early Exit
* Late Exit

## Success Criteria

Behavior patterns become measurable.

---

# Phase 8 — AI Trade Review

## Objective

Automate professional trade reviews.

### Compare

Plan vs Actual

Example

Plan:
Bullish

Execution:
Short Position

AI Finding:
Bias Violation

### Risk Review

Planned Risk:
₹1000

Actual Risk:
₹2500

AI Finding:
Risk Violation

### Output

* Strengths
* Weaknesses
* Mistakes
* Suggestions

## Success Criteria

AI acts like a trading mentor.

---

# Phase 9 — Daily Trading Scorecard

## Objective

Measure process quality.

### Categories

Preparation
Execution
Risk Management
Discipline
Psychology

### Final Score

0–100

### Example

Preparation      9/10
Execution        8/10
Risk             10/10
Discipline       6/10
Psychology       7/10

Overall          80%

## Success Criteria

Focus shifts from P&L to process quality.

---

# Phase 10 — Weekly AI Coach

## Objective

Provide long-term improvement.

### Weekly Report

Trades Taken
Win Rate
Profit Factor
Expectancy
Average R

### AI Analysis

Best Setup
Worst Setup

Most Expensive Mistake

Most Profitable Behavior

### Recommendations

Remove Weak Strategies

Increase High-Performance Setups

Reduce Mistakes

## Success Criteria

Trader improves every week.

---

# Phase 11 — Strategy Genome Engine

## Objective

Discover what actually works.

### Analyze

Strategy
Market Condition
Time of Day
Day of Week
Volatility

### AI Findings

Best Conditions

Worst Conditions

Most Profitable Setup

Least Profitable Setup

## Success Criteria

Trader knows exactly when to trade.

---

# Phase 12 — Trader Digital Twin

Ultimate Vision

AI learns:

* How trader thinks
* How trader behaves
* What mistakes repeat
* Which setups work

The system becomes a personal trading coach.

Input:
Market + Trader Behavior

Output:
Real-Time Guidance

Examples:

"Skip this trade. Similar trades lose 73% of the time."

"Your last 5 revenge trades lost money."

"Your highest expectancy setup is currently active."

This becomes the core TradeGenome moat.

---
---

# Part II — Reconciliation & Execution Plan

> Added 2026-06-06. The 12 phases above are the **north star**. This part
> maps them to what is actually built today, reframes them around the way
> a trader actually lives a day ("all in one place"), groups them by what
> they depend on, and proposes the smallest valuable next slice.
> The vision does not change. The order and the framing do.

## 1. The honest gap map (vision → today)

The platform today is strong on the **back half** of the loop (capture,
review, learn) and has **nothing on the front half** (prepare, plan).
That asymmetry is the single most important fact for planning.

| Roadmap phase | Built today? | What exists / what's missing |
|---|---|---|
| 1 · Core Trading Foundation | **Mostly ✅** | Strategy/Version, StrategyExecution/TradeLeg, Journal, Evidence, Analytics (win rate, profit factor, expectancy, drawdown = AN-1), Insights (AN-2), Reviews (UX-2 + REF-1A replay). AI Insights today are **rule/analytics-based and descriptive**, not the FastAPI AI sidecar (not built). |
| 2 · Market Preparation | **❌ Missing** | No `daily_market_preparations`. The entire morning is absent. **Highest-value gap.** |
| 3 · Derivatives Intelligence (OI/PCR/Max Pain) | ❌ Missing | Needs an **external data feed**. Heavier. |
| 4 · Liquidity Mapping (ICT, Market Profile) | ❌ Missing | Data-intensive + niche. Heaviest. |
| 5 · Trade Planning (scenarios A/B/C) | ❌ Missing | Builds directly on Phase 2; cheap once prep exists. |
| 6 · Execution Intelligence | **⚠️ Partial** | `realized_r`, `planned_entry/stop/target/quantity` exist; REF-1A started Plan-vs-Outcome. **Pre-trade checklist + score missing. MFE/MAE missing** (needs intraday price). |
| 7 · Behavioral Intelligence | **⚠️ Partial** | `BehavioralSignal` domain + review emotions (`ReviewEmotion`) exist. **AI auto-detection (overtrading/revenge) not built** — and collides with the descriptive-only invariant (see §5). |
| 8 · AI Trade Review (violations) | **⚠️ Partial** | Plan-vs-Outcome surface shipped (descriptive). "Bias Violation / Risk Violation" judgmental output **not built** — collides with §5. |
| 9 · Daily Scorecard | ❌ Missing | Fully buildable now on existing data. Process-quality, not P&L — fits the ethos perfectly. |
| 10 · Weekly AI Coach | **⚠️ Partial** | AN-1 already computes the metrics. Missing: the **weekly packaging + recommendations**. |
| 11 · Strategy Genome | **⚠️ Partial** | AN-1 already does **cohort splits** (the invariant: cohorts, never correlation coefficients). Genome = extend those cohorts by condition/time/volatility. |
| 12 · Digital Twin (predictive guidance) | ❌ Far future | Gated on (a) **months of your own data**, (b) the FastAPI/ML sidecar, (c) a deliberate descriptive→prescriptive product decision (§5). |

## 2. The reframe: a loop, not 12 modules

You said it exactly: *"I want all in one place so I can see the complete
picture of what I have to do."* That is not 12 screens. It is **one daily
loop** with four moments:

```text
        ┌─────────────────────────────────────────────┐
        │                                             │
   MORNING ──────► LIVE ──────► EVENING ──────► PERIODIC
   (prepare)     (execute)     (review)        (coach)
   Phases 2-5    Phase 6       Phases 1,8,9    Phases 10-12
        ▲                                             │
        └──────────── calendar = memory ─────────────┘
              (CAL-1A already binds days together)
```

- **Morning — "What's my plan today?"** → Phases 2, 3, 4, 5. *None built.*
- **Live — "Am I following my plan?"** → Phase 6 (checklist, capture). *Capture built; checklist/score not.*
- **Evening — "What happened / did I follow it / what to learn?"** → Phases 1, 7, 8, 9. *Review built (REF-1A); scorecard not.*
- **Periodic — "How do I improve over weeks?"** → Phases 10, 11, 12. *Metrics built; packaging + genome + twin not.*

The "one place" is a **Today cockpit** (`/admin/today`) that renders this
loop top-to-bottom for the current day, with the existing calendar as the
across-days memory. Most pieces to stitch already exist; the missing
spine is the **morning** and the **scorecard**.

## 3. Dependency tiers (this is what determines order)

The phases are not equally expensive. They split into three tiers, and the
cheap tier delivers most of the "complete picture" feeling:

- **Tier A — Self-reported / manual capture (pure Laravel, no external deps, ships fast):**
  market prep (2), scenario plans (5), pre-trade checklist (6a), emotions (7a),
  daily scorecard (9). *This tier alone completes the daily loop.*
- **Tier B — External market data (needs a feed + ongoing cost + reliability):**
  option chain / PCR / OI (3), liquidity / market profile (4), MFE/MAE (6b).
  *Decide a data provider before starting.*
- **Tier C — AI / ML (needs the FastAPI sidecar + accumulated personal data):**
  auto behavioral detection (7b), AI violation review (8), weekly coach text (10),
  strategy genome (11), digital twin (12). *Gated on data volume, not just code.*

Build **A fully, B selectively, C last.** Tier C's quality is a function of
how many of *your own* trades exist — code can't shortcut that.

## 4. Proposed execution plan

### Arc 1 — Daily Operating Loop (Tier A) ← do this next

Goal: the trader can run a whole day inside TradeGenome and see it in one
place. No external data, no AI, derive-on-read, honors every current
invariant.

| Slice | New surface | Storage | Reuses |
|---|---|---|---|
| **DL-1 · Morning Prep** | `/admin/today` prep card | `daily_market_preparations` (1 table) | new `app/Domain/Preparation/` |
| **DL-2 · Scenario Plan** | prep sub-section (A/B/C + entry/stop/target/RR) | same table or `trade_plans` | planned_* fields, Strategy |
| **DL-3 · Pre-Trade Checklist** | open-execution checklist + 0–100 readiness | small `execution_checklists` | StrategyExecution, planned_* |
| **DL-4 · Daily Scorecard** | derive-on-read score card | **no table** (derive) | prep completeness + checklist + review + followed-plan + journaling |
| **DL-5 · Today Cockpit** | `/admin/today` stitches prep → live → review → score | none | CAL-1A day data, REF-1A replay |

Done when: log in in the morning, write the plan, trade against a
checklist during the day, review in the evening (REF-1A), and see a single
**process** scorecard — all on one page, with the calendar as history.

### Arc 2 — Market Context (Tier B, after a data provider is chosen)

IMP-2 contract-note import (already designed) → option chain/PCR/OI (3) →
liquidity map (4) → MFE/MAE on executions (6b). Each is additive and feeds
the morning prep + the plan-vs-outcome surface.

### Arc 3 — Coaching layer (Tier C, gated on data)

Weekly report packaging (10, on AN-1) → strategy genome cohorts (11,
extend AN-1) → AI sidecar for auto behavioral detection (7b) and AI review
(8) → digital twin (12).

## 5. The one decision that shapes everything: descriptive vs prescriptive

The product today is built on a **hard, test-enforced invariant**:
analytics and insights are **descriptive, never causal / predictive /
judgmental**. There are forbidden-vocabulary guards that fail the build on
words like *should, avoid, aggressive, better, worse, streak, revenge,
overtraded*.

Several late roadmap phases are explicitly the opposite:

- Phase 8: *"Bias Violation", "Risk Violation"* — judgmental.
- Phase 12: *"Skip this trade. Similar trades lose 73% of the time."* — predictive.

Both can be true, but only as a **deliberate, separated decision**, not by
accident. Recommended resolution:

1. Keep the **descriptive core** exactly as is (calendar, analytics,
   insights, REF-1A) — it's the trust foundation.
2. When Tier C arrives, add a **clearly-labelled Coach surface** that is
   *allowed* to be prescriptive, under its own rules: always shows sample
   size `n`, always probabilistic with confidence, never hides the gate
   ("not enough data yet"). A prediction without `n` is forbidden.
3. Accept that Phase 12's "73%" needs **a large personal sample** — it is
   gated by months of your trading, not by engineering. Plan for it; don't
   pull it forward.

This keeps the moat (the twin) without poisoning the descriptive layer
people will learn to trust first.

## 6. Immediate next step

Per the active phase brief (`docs/task.md`: *use the product, fix real
friction, don't overbuild*), the honest reading is: **Arc 1 is not
"more infrastructure" — it is the missing half of the core loop.** The
friction is real and observable right now: *you can review a trade, but
you have nowhere to plan your day and no single place to see it.*

Smallest first slice: **DL-1 (Morning Prep) + DL-5 (Today cockpit shell)**
— one table, one domain, one route — so the loop is *visibly* whole even
before the checklist and scorecard land. Everything else in Arc 1 hangs
off that spine.

## 7. Data collection — where every dashboard tile comes from

The "complete-picture dashboard" is an **assembly surface**. It does not
hold data; it renders data that arrives through four different pipes. The
plan is mostly a question of *which pipe feeds which tile*.

### The four collection mechanisms

| | Mechanism | What it feeds | Cost / effort | Status |
|---|---|---|---|---|
| **M1** | **Manual entry** (forms you fill) | morning prep, bias, key levels, watchlist, scenarios, pre-trade checklist, emotions, review, lessons | free; needs daily discipline | review/journal exist; prep/checklist not built |
| **M2** | **Broker import** (after the fact) | executions, fills, P&L | low; you upload | **Kotak Neo CSV shipped (IMP-1)**; contract-note PDF designed (IMP-2); live API later |
| **M3** | **Market-data feed** (automatic) | option chain, CE/PE OI, change in OI, PCR, max pain, quotes, prior-day/weekly levels, volatility | needs a provider + API key + ₹ + reliability work | **not built — the only genuinely external dependency** |
| **M4** | **Derived / computed** (no collection) | win rate, profit factor, expectancy, drawdown, R, daily scorecard, calendar memory, weekly metrics | free | AN-1/AN-2/CAL-1A already compute these |

### The dashboard, tile by tile, by pipe

| Dashboard tile | Pipe | Buildable now? |
|---|---|---|
| Today's plan (bias, confidence, levels, watchlist) | M1 | ✅ once DL-1 ships |
| Scenario plans A/B/C (entry/stop/target/RR) | M1 | ✅ DL-2 |
| Pre-trade checklist + readiness score | M1 | ✅ DL-3 |
| Today's executions / legs | M2 | ✅ CSV today, API later |
| **Market context (OI / PCR / max pain / range)** | **M3** | ❌ needs a feed |
| **Live open positions / running P&L** | **M3** (or M2 API) | ❌ needs live data |
| Evening review + lessons | M1 | ✅ exists |
| Daily scorecard (process quality) | M4 | ✅ DL-4 |
| Calendar memory / process streak | M4 | ✅ exists |
| Periodic coach (weekly metrics) | M4 | ✅ exists |

**The key reading:** 8 of 10 tiles are M1/M2/M4 — buildable now with no
external dependency. Only **2 tiles (market context, live positions)** need
M3. So the complete-picture dashboard can ship now with those two tiles in
a **manual-entry v1** (you type the 4–5 numbers that matter: bias, PCR,
key levels), and automate them later. The dashboard renders progressively
and gates missing tiles with the existing "not captured yet" pattern — it
never looks broken.

### The M3 decision (the only hard one): how market data gets collected

Full option-chain/OI is **not** realistically manual. When we automate it,
the options for an Indian MCX/NSE retail trader are:

> **Correction (2026-06-07, verified vs the official Kotak Neo API docs):** Kotak Neo covers
> fills **and LIVE market data** (Quotes API + NEO Websocket — LTP / current-day OHLC / depth),
> but **NOT historical candle time-series.** So "one integration covers fills + *live* data"
> holds; **historical** candles (backtests, MFE/MAE on past trades) still need SmartAPI
> Historical Data (key-gated) or a third-party vendor.

| Source | Cost | Notes |
|---|---|---|
| **Kotak Neo API** | free w/ account | Fills + **live** market data (Quotes + websocket). **No historical candles.** |
| Dhan / Upstox / Angel One SmartAPI | free tiers | Good algo APIs, option chain + websocket; **historical candles** (key-gated) |
| Zerodha Kite Connect | ~₹2000/mo | Most mature, paid |
| Data vendors (TrueData, GDFL) | paid | Dedicated feeds, heavier |
| NSE public option-chain JSON | "free" | Rate-limited, fragile, ToS-grey — **not recommended** for a product |

Recommendation: **manual-first for M3 now, Kotak Neo API when automation is
justified.** Because you already trade on Kotak Neo, that single API later
upgrades *both* M2 (live fills, no CSV re-upload) and M3 (option chain /
quotes) at once — but it's a real integration (OAuth, rate limits,
websocket, reliability) and should not be pulled ahead of proven friction.

### Sequenced data-collection plan

1. **Now (zero external deps):** build M1 prep/checklist + M4 scorecard +
   the cockpit. Executions via existing M2 CSV. Market context = manual
   key fields. → **complete picture, day one.**
2. **When CSV re-upload becomes the friction:** Kotak Neo API for M2 (live
   executions, no re-keying).
3. **When manual market context becomes the friction:** extend that same
   Kotak Neo API to M3 (option chain / OI / quotes), backfilling tiles 5
   and the market-context tile.
4. **Tier C later:** M4 grows into weekly coach / genome / twin as personal
   data accumulates.

The principle: **never block the dashboard on M3.** Ship the picture with
manual + import + derived, and let automation replace manual fields tile by
tile as friction proves it's worth the integration cost.

## 8. Decision taken (2026-06-06): feed-first, no manual data job

Owner decision: **wire the broker feed first, no manual data job.** This
supersedes the "manual-first" recommendation in §6/§7 for the *data* tiles.
The connection becomes the foundation the whole cockpit hangs on.

### 8.0 Chosen feed: Angel One SmartAPI (verified working 2026-06-06)

After Kotak Neo was the first candidate, **Angel One SmartAPI credentials
were added and verified end-to-end** (login `200 SUCCESS`, profile +
`feedToken` returned, account has `nse_fo / nse_cm / mcx_fo` enabled).
SmartAPI is now the **primary feed**; Kotak Neo stays as a possible second
source / fallback.

Why SmartAPI wins for the "no manual job" goal:

- **Fully automatable login — no daily OTP.** The **TOTP secret** is stored
  in `.env` (`SMARTAPI_TOTP_SECRET`), so the server generates the 6-digit
  code itself. This eliminates the daily-OTP touch that Kotak Neo required
  (§8.2 KN-1) — the feed needs *zero* daily human interaction.
- **Trivial auth** — a single `POST /rest/auth/.../loginByPassword` with
  `{clientcode, password=MPIN, totp}` + `X-PrivateKey` header. Proven from
  ~20 lines of plain PHP.
- **Markets match** — NSE F&O, NSE cash, MCX F&O all enabled.

Consequence for the §8.3 fork: **pure Laravel (Option A) is now the default**
for the broker connection — the auth is a single HTTP call, no multi-step
OTP and no need for an official SDK. The Python sidecar drops back to where
it belongs: **Tier C (AI), built when personal data justifies it**, not
pulled forward for the feed.

Env keys in use (values gitignored, never committed):

```text
SMARTAPI_BASE          # https://apiconnect.angelbroking.com
SMARTAPI_CLIENT_ID     # X-PrivateKey (API key from the SmartAPI app)
SMARTAPI_CLIENT_CODE   # Angel client/login id
SMARTAPI_MPIN          # 6-digit MPIN
SMARTAPI_TOTP_SECRET   # base32 TOTP seed → server-generated 6-digit code
```

SmartAPI endpoints the cockpit will use (REST + one websocket):

| Need | SmartAPI surface |
|---|---|
| auth/session | `loginByPassword` → jwt + feed token; `generateTokens` (refresh) |
| executions / fills | order book, trade book |
| positions / running P&L | position book (REST), SmartWebSocketV2 (live) |
| quotes / LTP | market data `quote` / `getLTP` |
| option chain / OI | `searchScrip` + market `quote` over the option instruments (or OI feed) |
| instruments | the daily scrip-master JSON dump |

The KN-1..KN-4 slice plan in §8.2 still holds — just retargeted from Kotak
Neo to SmartAPI (call them **SA-1 auth, SA-2 execution sync, SA-3
market-data sync, SA-4 live websocket**). SA-1 loses the daily-OTP problem
entirely.

> **SA-1 shipped 2026-06-06.** `app/Domain/BrokerFeed/` — auth, encrypted
> session store, server-side TOTP, authenticated client, `broker:connect` /
> `broker:status`. Live smoke test green, 15 tests. Canonical:
> `docs/SA-1_SMARTAPI_CONNECTION.md`. **Next: SA-2 execution sync.**

### 8.1 What the feed can and cannot do (read this first)

The Kotak Neo API removes manual entry for **everything that is data**.
It cannot produce the things that are **judgement** — and those are the
product's actual value. Be deliberate about the line:

| Auto from feed (no manual job) | Inherently human (cannot come from any API) |
|---|---|
| executions, fills, order/trade book | **why** you took the trade |
| open positions, running P&L | **bias / conviction** before the move |
| option chain, CE/PE OI, change in OI | **emotion** (fear / FOMO / greed) |
| PCR, max pain | **lesson learned** / what to change |
| quotes, prior-day / weekly levels | scenario *reasoning* |

If we automate the data **and** drop the reflection, TradeGenome becomes a
broker dashboard — not execution intelligence. So "no manual job" =
**zero manual *data* entry**, but reflection stays as **fast optional taps**
(one-tap bias, pick-an-emotion, one-line lesson), never typing chores.
The feed fills the picture; the trader adds the one thing only they know.

### 8.2 The connection, in build order

A new bounded context owns the broker link. Execution sync reuses the
IMP-1 mapping (Kotak Neo row → `ExecutionGroup` → `StrategyExecution` →
`TradeLeg`); the source just changes from CSV to API.

| Slice | Does | Notes / risk |
|---|---|---|
| **KN-1 · Auth & session** | store credentials (encrypted), daily login, session-token lifecycle | Kotak Neo login is **multi-step (consumer key/secret → password → OTP/MPIN)** and the **session expires daily** → one **daily OTP** is unavoidable. This is the *only* recurring manual touch, and it's once a day, not per trade. |
| **KN-2 · Execution sync** | poll order/trade book + positions → upsert executions, **idempotent** by broker trade id | replaces CSV import; dedupe is critical so re-syncing a day doesn't double-count |
| **KN-3 · Market-data sync** | scheduled snapshots of option chain / OI / PCR / max pain / levels during market hours → snapshot tables | this is **stored**, not derived (external truth). Does **not** violate the analytics derive-on-read invariant — analytics still derives *from* these raw inputs. |
| **KN-4 · Live websocket** (later) | live quotes / positions / running P&L | heavier; REST polling first, websocket only when "live" is proven necessary |

### 8.3 The one architecture fork to decide

Kotak Neo ships an **official Python SDK** (`neo_api_client`). The
multi-step auth + websocket are fiddly to reimplement in PHP. Two paths:

- **A · Pure Laravel** — implement Kotak auth + REST + websocket in PHP
  (`Http` client, a websocket lib). One stack, full control, but we
  re-implement the tricky auth/socket ourselves.
- **B · Python sidecar as the broker worker** — stand up the FastAPI
  sidecar *now* (it was always planned for AI/Tier C), use the official
  `neo_api_client` for auth + feed, hand normalised data to Laravel via a
  small internal endpoint or the shared DB/queue. Less auth guesswork,
  official socket handling, and it **bootstraps the sidecar Tier C needs
  anyway** — at the cost of a second service and inter-service plumbing now.

**Leaning B**, precisely because the official SDK exists and the sidecar is
on the roadmap regardless — but this is the owner's call.

### 8.4 What this means for sequence

Feed-first reorders the build:

```text
KN-1 auth ─► KN-2 exec sync ─► KN-3 market data ─► cockpit assembles it
                                                    + quick reflection taps
                                                    + M4 scorecard/analytics
KN-4 live websocket and Tier C (AI) come after the picture is whole.
```

### 8.5 What we need before writing the KN-1 spec

To build against the real API (not guesses), confirm:

1. **API tier**: the **Neo Trade API** developer credentials — *consumer
   key + secret* from the Kotak developer portal (not just the Neo app
   login)? 
2. **Docs/SDK**: work from the official Kotak Neo API docs + `neo_api_client`
   Python SDK? (drives the §8.3 A/B choice)
3. **Daily login**: OK with one **daily OTP** step, or is TOTP/2FA available
   to reduce that touch?
4. **Hosting**: where the scheduler/queue runs during market hours — the
   feed needs a process alive 09:15–15:30 IST (and ~23:30 for MCX), which
   the current `database` queue driver + a always-on worker can do, but
   dev-laptop-only won't capture a full day.

