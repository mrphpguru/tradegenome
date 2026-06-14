# Strategy Creation as a Research Protocol — from the Trader's Chair (no code)

> **Status: FROZEN — canonical Pillar 3 creation specification.** No further UX
> redesigns unless a critical flaw is found; implementation follows this document.
> Pillar 3. This is **not** a strategy builder. It is a
> **capital-allocation decision system** worn as a wizard. I trade NIFTY,
> BANKNIFTY and MCX Natural Gas; I also read option-chain OI. The job here is not
> "help me make rules." The job is: **help me decide whether a strategy deserves
> my money — and stop me from lying to myself before it does.**
>
> No implementation, no tables, no framework talk. Designed from the chair.

## The Pillar 3 Law

> **A strategy is not complete until the trader has defined:**
> 1. **Why** it should work (the edge / inefficiency)
> 2. **Where** it should work (the regime)
> 3. **When** it should fail (the kill-switches)
> 4. **How much** capital it deserves (the size)

This is law, not preference. The wizard **cannot lock a strategy** (Step 7) until
all four are answered. A strategy missing any one of these is not a strategy —
it's a hunch with a name, and hunches with names are what blow up accounts. The
four map exactly to four screens below: **0.5 (why), 0.7 (where), 0.2 (when it
fails), 0.3 (how much).**

## The one idea that changes everything: pre-registration

Serious research states its hypothesis **and its failure conditions before
seeing results.** Retail does the exact opposite: tweak the rules until the
backtest looks gorgeous (curve-fitting), deploy with no exit plan, then hold a
loser out of hope and ego. That sequence is how accounts die.

So this wizard forces the professional order:

```
   DECLARE (before any evidence)              THEN          FACE (after evidence)
   • why I'm doing this                                     • claim vs actual
   • WHY it should work (the edge)                          • did this kind of edge actually pay?
   • how often it should trade                              • expected vs actual frequency
   • how long trades should last                            • expected vs actual holding period
   • WHERE it should work (regime)                          • PF by regime — was my read right?
   • what would make me KILL it                             • did it breach my kill-switches?
   • how much I'd risk if it passed                         • confidence vs reality
   • how confident I am right now                           • → the capital decision
```

You commit your thesis, your kill-switches, your size and your conviction **up
front, when the data can't flatter you.** Later, the evidence engine holds you to
exactly what you wrote. That single discipline is the entire value. Everything
below serves it.

Every screen in this document is judged by four questions:

1. **What trader question does it answer?**
2. **What capital decision becomes possible after it?**
3. **What mistake does it prevent?**
4. **How much money is lost if it's wrong?**

A screen that fails all four does not exist.

## The Strategy Thesis — the permanent spine

Everything the trader declares before the rules — plus the predicted failure
reason captured just before lock — is bound into **one first-class, permanent
object: the Strategy Thesis.** It is not metadata; it is the contract the whole
evidence engine audits against.

Composed of:

| Field | Captured at | The belief it pins down |
|---|---|---|
| **Intent** | Step 0 | why I'm even doing this |
| **Edge thesis** | 0.5 | the inefficiency I'm exploiting |
| **Frequency expectation** | 0.1 | how often it should trade |
| **Holding expectation** | 0.6 | how long a trade should live |
| **Regime expectation** | 0.7 | where it should work / must not |
| **Failure criteria** | 0.2 | the kill-switches |
| **Capital plan** | 0.3 | what it deserves if it passes |
| **Confidence** | 0.4 | my conviction before any data |
| **Predicted failure** | 6.5 | what I'll blame if it bleeds (the Fingerprint) |

The Thesis is **written once, frozen at lock, never silently edited** — then it
**travels with the strategy and is shown, read-only, everywhere the strategy
appears:**

| Surface | What the pinned Thesis does there |
|---|---|
| Strategy Detail | reminds me what I believed and why this exists |
| Backtest | every metric is read *against* the thesis (claim, frequency, regime) |
| Forward Test | live behavior is judged vs declared frequency / holding / regime |
| Compare | strategies rank by *edge type and regime*, not just P&L |
| Journal Review | the verdict confronts belief-vs-reality; the fingerprint confronts blame-vs-cause |

Why it's load-bearing: **without the thesis in view, traders forget what they
originally believed and quietly move the goalposts.** A backtest with the
original thesis pinned beside it cannot be rationalized away. The Thesis is the
contract; the evidence engine is the auditor; every downstream surface scores the
strategy *against its own thesis* — which is the only reason the product can say
"you were wrong" instead of merely "here's a number."

---

## 1. Revised user journey

A trader doesn't "build a strategy." He runs a **research study on a claim** and
then **allocates capital**. The journey mirrors how a desk PM actually works:

```
 ① WHY            ② PRE-REGISTER THE STUDY            ③ SPECIFY            ④ PROVE             ⑤ ALLOCATE
 intent     →     frequency · failure criteria   →   the exact     →     backtest +     →    against what
 (why am I        · capital plan · confidence         rules that          forward on          I pre-registered
  even doing                                          can be tested        my data & costs    → trade / kill /
  this?)          "commit before you peek"                                                     size up / down
```

The crucial shape: **stages ① and ② happen before a single rule is written.**
You declare intent and your kill-criteria first, *then* encode rules, *then* the
machine renders a verdict against your own pre-registered standard. The wizard is
the front half (① ② ③ → lock); the evidence engine (Backtest + FT-1) is the back
half (④ ⑤), and it scores the strategy *against your declarations*, not against
some generic "good/bad."

What I am trying to prove: **that a claim deserves my capital — or that it
doesn't — before I find out with real lots.** The fastest honest path from idea →
evidence → deployment, with my own discipline baked in so I can't fudge it later.

---

## 2. Revised wizard steps

Each step: the trader question, the capital decision it unlocks, the mistake it
prevents, the money at risk if it's wrong, and why it exists.

### STEP 0 — Intent · "Why am I even building this?"
- **Trader question:** what job is this strategy for? (Validate a YouTube claim ·
  my own idea · **improve** an existing one · **replace a losing** one · an
  OI-based setup · a NatGas setup · a NIFTY setup.)
- **Capital decision unlocked:** whether this even belongs in my book, and how
  skeptically to treat it. "Replace a losing strategy" is an emotional, dangerous
  intent — that's often revenge and sunk cost talking, and the system should know
  it to lean *harder* on the evidence later.
- **Mistake prevented:** building with no purpose, so there's no way to judge
  success. A strategy without a "why" can never "fail" — and one that can't fail
  is one you'll never kill.
- **Money if wrong:** the slow bleed of running a strategy nobody can decide to
  stop.
- **Why it exists:** intent sets the lens. Validating a stranger's claim deserves
  maximum skepticism; improving my own working edge deserves a different bar. The
  machine must treat them differently.

### STEP 0.1 — Expected trade frequency · "How often should this fire?"
- **Trader question:** scalping (dozens/day) · intraday (a few/day) · swing
  (few/week) · positional (few/month)?
- **Capital decision unlocked:** is the cost model survivable? A scalper pays
  brokerage+STT+slippage hundreds of times — that's the line that turned our NIFTY
  system from +1.25% gross to −25% net. Frequency *is* a cost decision.
- **Mistake prevented:** deploying a high-frequency idea that math-kills itself on
  costs; and — bigger — having **no benchmark to catch frequency drift.** If I
  expect 30 trades/day and forward shows 3, the regime changed or the rule is
  broken. The wizard records the expectation now so it can flag the drift later.
- **Money if wrong:** costs silently eat a "winning" system; or a dead strategy
  keeps running because nobody noticed it stopped trading.
- **Why it exists:** expected-vs-actual frequency is one of the earliest, cheapest
  "this isn't the thing I tested anymore" alarms.

### STEP 0.2 — Failure criteria · "What would convince me this is NOT working?"
- **Trader question:** my kill-switches, written before I'm attached. Examples:
  *max drawdown > 15% · win rate < 40% · profit factor < 1.1 · **net return below
  an FD (~7% risk-free)** · forward deviates from backtest by more than X.*
- **Capital decision unlocked:** the **stop-trading** decision, pre-committed. I
  decide when I'll pull the plug *now*, while I'm rational — not at 2am during a
  NatGas spike with a margin call pending.
- **Mistake prevented:** the single most expensive retail mistake — holding a
  loser because you never defined "loser." And the opportunity-cost blindness of
  running risk capital for sub-FD returns.
- **Money if wrong:** unbounded. No kill-criteria = ride a strategy to ruin.
- **Why it exists:** a strategy you can't define failure for is a strategy you
  can't stop. Pre-registered kill-switches turn "should I quit?" from an emotional
  question into a checklist the evidence answers for me.

### STEP 0.3 — Capital plan · "If it passes, how much would I actually risk?"
- **Trader question:** observation only · paper trade · ₹50,000 · ₹1 lakh · ₹5
  lakh · a % of the portfolio.
- **Capital decision unlocked:** the **deploy size**, ladder-committed before
  excitement inflates it. It also pre-commits the path: nothing goes from idea to
  ₹5L in one jump — observation → paper → small → scale.
- **Mistake prevented:** over-sizing a fresh, unproven edge because the backtest
  looked pretty; and the reverse — never scaling a genuinely good one because
  there was no plan.
- **Money if wrong:** the gap between "what I'd size in hindsight" and "what I
  sized in excitement" — usually a blown position on trade one.
- **Why it exists:** position sizing is where edges become P&L or disasters.
  Deciding it before the dopamine hits is the whole game.

### STEP 0.4 — Pre-test confidence · "How sure am I, before any data?"
- **Trader question:** a simple 1–10 (or low/medium/high) conviction, captured
  *before* testing.
- **Capital decision unlocked:** nothing immediately — but later, **Confidence vs
  Reality** is the most honest mirror a trader owns. If I'm 9/10 confident and the
  evidence says "Not Supported," that's not about the strategy — that's about *me*,
  and it's the difference between a trader who improves and one who keeps repeating.
- **Mistake prevented:** uncalibrated overconfidence, the #1 retail killer. You
  can't fix a bias you never measured.
- **Money if wrong:** every future trade, because miscalibration compounds.
- **Why it exists:** the wizard isn't just grading strategies — it's grading my
  judgement. Tracking conviction-vs-outcome over many strategies is how I get
  better, not just luckier.

### STEP 0.5 — Edge thesis · "WHY should this actually work?" (the most important screen)
- **Trader question:** what market inefficiency am I exploiting? *Trend
  persistence · mean reversion · short covering · long buildup · long unwinding ·
  short buildup · OI migration · volatility expansion · volatility contraction ·
  seasonal effect · fundamental event · liquidity imbalance · other.*
- **Capital decision unlocked:** whether this is a real **edge** or a coincidence.
  If I can't name the inefficiency, I don't have an edge — I have a curve-fit that
  worked in-sample and will evaporate live. A causal "why" is what lets a strategy
  survive a regime change; a pattern with no mechanism does not.
- **Mistake prevented:** funding coincidences (the classic overfit). And the
  slower, costlier one: never learning **which kind of edge actually pays *me*.**
- **Money if wrong:** you keep deploying a category of edge that has never worked
  for you, because you never tracked the category.
- **Why it exists:** this is the seed of TradeGenome's compounding intelligence
  (see "What the machine learns", below). The OI-based theses — short covering
  (price↑ OI↓), long buildup (price↑ OI↑), long unwinding (price↓ OI↓), short
  buildup (price↓ OI↑), OI migration — are the exact price+OI states every F&O
  trader reads, and tie straight into Pillar 2's OI engine. Naming the edge is
  also the honesty test: a strategy whose only "why" is "the backtest looked good"
  is the one most likely to be a fluke.

### STEP 0.6 — Expected holding period · "How long should a trade live?"
- **Trader question:** minutes · hours · 1 day · several days · weeks.
- **Capital decision unlocked:** the correct **risk and margin model**. A "scalp"
  that's actually held for hours carries event and gap risk I never sized for —
  an intraday NatGas position dragged into the evening EIA print, or MIS-sized
  exposure that should have been NRML. Holding period decides what events I'm
  exposed to.
- **Mistake prevented:** behavioral drift hiding in plain sight. *Expected 15 min,
  actual 3 hours* means the exit isn't firing as imagined and the system is
  catching different moves than designed — a scalp quietly mutating into a swing
  is a **risk-model failure**, not a happy accident.
- **Money if wrong:** carrying overnight/gap/event risk on a strategy I sized and
  margined as intraday.
- **Why it exists:** expected-vs-actual holding is a *second, independent*
  behavioral alarm next to frequency. Together they tell me, fast, whether the
  live strategy is still the one I tested.

### STEP 0.7 — Regime expectation · "WHERE should this work — and where must it NOT?"
- **Trader question:** the regimes I believe it works in, and the ones to **avoid**
  — *trending up · trending down · range-bound · volatile · low-volatility.*
- **Capital decision unlocked:** the highest-leverage one of all — a **regime
  filter.** No edge works everywhere; a strategy that claims to is a red flag. If
  I pre-state "trend yes, range no" and the evidence returns PF 1.4 in trend / 0.5
  in range, the move is obvious and profitable: *only trade it in trend.* That can
  turn a mediocre all-weather system into a genuinely good filtered one.
- **Mistake prevented:** running a strategy through the regime that kills it
  (mean-reversion into a trend; trend-following into chop) — and never diagnosing
  it because I never declared where it was supposed to work.
- **Money if wrong:** you bleed in the wrong regime indefinitely, blaming the
  strategy when the real fix was a filter.
- **Why it exists:** this is where TradeGenome becomes unique. I pre-register a
  belief about market structure; the engine renders **PF-by-regime**; the verdict
  tells me my read was **right** or **completely wrong**. That calibrates my
  *market judgement* — the deepest edge a trader can sharpen. *(Design note:
  capturing the belief is free today; the per-regime payoff wires the existing
  RegimeClassifier into the backtest — a near-term engine step, not a new pillar.)*

### STEP 1 — The claim · "What's promised, and who's promising it?"
- **Trader question:** name, source (me / friend / influencer + link), the
  claimed edge, claimed win rate, claimed PF, notes.
- **Decision unlocked:** is the claim even specific enough to test?
- **Mistake prevented:** trusting a vague promise ("it just works"). Stored as a
  **hypothesis to be confronted**, never as a rule.
- **Money if wrong:** a meaningless verdict downstream.
- **Why:** the claim is the thing the evidence will publicly disprove or support.

### STEP 2 — Market scope · "What does it trade, and can I even get the data?"
- **Trader question:** instrument (NIFTY / BANKNIFTY / NATURALGAS / …), timeframe,
  long/short/both.
- **Decision unlocked:** can I test this at all — and is it the right instrument?
  A NIFTY edge is not a NatGas edge; NatGas gaps and trends far harder.
- **Mistake prevented:** false confidence on the wrong market; testing where I
  have no candles.
- **Money if wrong:** building conviction on an instrument I can't actually trade
  or test.

### STEP 3 — What it watches · "What does the setup actually look at?"
- **Trader question:** indicators the engine can truly compute — EMA, SMA, RSI,
  VWAP, ATR.
- **Decision unlocked:** can the machine *see* what this strategy needs? If the
  core signal (Supertrend, an OI shift, an opening-range box) isn't supported, a
  test would be a different strategy wearing the same name.
- **Mistake prevented:** a faithful-looking test of the wrong thing.
- **Money if wrong:** deploying confidence earned by testing something else.

### STEP 4 — Entry · "When exactly does it get IN?"
- **Trader question:** the exact trigger — conditions, AND/OR, nesting — read back
  in plain English.
- **Decision unlocked:** is this precisely my entry, not roughly?
- **Mistake prevented:** the small entry error that, over hundreds of trades, *is*
  the P&L.

### STEP 5 — Exit & stop · "When does it get OUT, and WHERE IS MY STOP?"
- **Trader question:** target, **stop**, time, or signal exit.
- **Decision unlocked:** my **max loss per trade** — am I OK with it?
- **Mistake prevented:** the account-ender. A **NatGas strategy with no stop is a
  margin call waiting for an EIA Thursday** — the screen must make "no stop" a
  loud, deliberate, scary confirmation, hardest on commodities.
- **Money if wrong:** unbounded. The highest-money-risk screen in the product.

### STEP 6 — Honesty check · "Can TradeGenome run this exactly, or am I fooling myself?"
- **Trader question:** is the test faithful? Expressibility %, unsupported
  indicators/operators, undefined references, "no stop" warnings.
- **Decision unlocked:** is the verdict I'm about to trust *trustworthy*?
- **Mistake prevented:** the worst kind — confident decisions on a garbage-in test.

### STEP 6.5 — Strategy Fingerprint · "If this bleeds for 3 months, what will I blame?"
- **Trader question:** predict the failure mode *now* — before any money, before
  any evidence: *regime changed · costs too high · frequency too high · frequency
  too low · stops too tight · stops too wide · trend disappeared · OI behavior
  changed · volatility collapsed · volatility expanded · execution problem · I
  don't know.*
- **Capital decision unlocked:** none today — and that is exactly the point. This
  is a pure *behavioral* capture whose payoff is across many studies, not this one.
- **Mistake prevented:** the most universal trader self-deception — blaming "the
  market" or "the regime" when the real killer was costs, over-trading, or a broken
  exit. You cannot fix a misattribution you never wrote down.
- **Money if wrong (the long game):** you repeat the *same real mistake* for years
  because you keep blaming the wrong cause.
- **Why it exists:** behavioral gold for Pillar 1. After 100 studies the machine
  compares **predicted failure reason vs actual failure reason** — *"you blamed
  'regime changed' 60% of the time; it was actually costs 45% of the time."* That
  gap — *how I explain failure* vs *why strategies actually fail* — is the single
  most valuable thing a trader can learn about himself. It is captured here,
  pre-lock, while I'm honest and have no result yet to rationalize against. It
  completes the Strategy Thesis.

### STEP 7 — Lock & prove · "Freeze it. Now show me the money against what I declared."
- **Trader question:** commit these exact rules and run the evidence.
- **Decision unlocked:** would I trade this? — answered by the backtest verdict
  **scored against my Step 0 failure criteria, frequency, and confidence.**
- **Mistake prevented:** moving the goalposts after seeing results.
- **Completion gate (the Pillar 3 Law):** Lock is **disabled** until *why* (0.5),
  *where* (0.7), *when it fails* (0.2) and *how much* (0.3) are all answered. An
  incomplete study is a hunch with a name, and the wizard will not let it become a
  deployable strategy.
- **Why:** locking is what makes the pre-registration mean something.

### What the machine learns across studies (the compounding payoff — Pillars 1 & 2)

The edge thesis (0.5), holding period (0.6) and regime belief (0.7) aren't just
per-strategy fields — they're **tags that let TradeGenome aggregate evidence
across every study I ever run.** One strategy tells me about one idea. A hundred
tagged studies tell me about *myself*:

```
   After 100 studies, sorted by edge thesis (net, after cost):
     OI migration / short covering ...... +26%   ← this is where MY money is made
     Trend persistence .................. +18%
     Volatility breakout ................  +3%
     Mean reversion ..................... − 7%   ← stop testing these. I'm bad at them.
```

```
   Regime belief vs reality, across my trend strategies:
     I said "works in trends" →  reality PF 1.4 in trend   ✓ my read is good
     I said "avoid range"     →  reality PF 0.5 in range   ✓ I was right to avoid it
```

```
   How I explain failure vs why strategies actually fail (the Fingerprint, n=100):
     I blamed "regime changed" ....... 60% of the time
     It was actually "costs" ......... 45% of the time   ← my blind spot, in numbers
     I blamed "execution" ............  5%;  actually 18% ← I under-rate my own slippage
```

This is the gold. It tells me **which kind of edge actually pays me** (so I stop
wasting capital on categories I'm bad at), **whether my market read is calibrated**
(so I trust myself appropriately), and it feeds straight into **Pillar 1**
(journal & learning — my behavioral profile) and **Pillar 2** (OI intelligence —
which OI states convert to P&L *for me*). A single strategy is a trade. A hundred
tagged studies is self-knowledge — and self-knowledge is the only edge that
compounds.

---

## 3. Desktop wireframes

**STEP 0 — Intent**
```
┌ New study — why are you doing this? ─────────────────────────────────┐
│ (•) Validate a claim I heard      ( ) Improve a strategy I run        │
│ ( ) Test my own idea              ( ) Replace a strategy that's losing│
│ ( ) OI / option-chain setup       ( ) NatGas setup   ( ) NIFTY setup  │
│                                                                       │
│  ⓘ "Replace a losing one" — careful: that's often revenge. The        │
│     evidence will be held to a higher bar.                [ Next → ]  │
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 0.2 — Failure criteria (the kill-switches)**
```
┌ Before you test: what would make you KILL this? ─────────────────────┐
│ I will stop trading this if ANY of these happen live:                 │
│  ☑ Max drawdown exceeds        [ 15 ] %                               │
│  ☑ Win rate falls below        [ 40 ] %                               │
│  ☑ Profit factor falls below   [ 1.1 ]                                │
│  ☑ Net return is below an FD   ( ~7% risk-free — why take the risk? ) │
│  ☑ Forward deviates from backtest by more than [ 30 ] %               │
│                                                                       │
│  These become your alarms. The engine will flag a breach for you.     │
│                                                      [ Next → ]       │
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 0.3 + 0.4 — Capital plan & confidence (commit before peeking)**
```
┌ If this passes, what's your plan — and how sure are you NOW? ────────┐
│ Allocation ladder:  ( ) Observe only   ( ) Paper                      │
│                     ( ) ₹50k  (•) ₹1L   ( ) ₹5L   ( ) [  ]% of book   │
│ Expected frequency: ( ) Scalp  (•) Intraday  ( ) Swing  ( ) Positional│
│                                                                       │
│ Confidence BEFORE testing:  Low ──●────── High   ( 7 / 10 )           │
│  ⓘ We'll show you Confidence vs Reality after the evidence is in.     │
│                                                      [ Specify rules →]│
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 0.5 — Edge thesis ("why should this work?")**
```
┌ Why should this strategy work? (name the inefficiency) ──────────────┐
│ ( ) Trend persistence    ( ) Mean reversion    (•) OI migration       │
│ ( ) Short covering       ( ) Long buildup      ( ) Long unwinding     │
│ ( ) Short buildup        ( ) Volatility expansion / contraction       │
│ ( ) Seasonal (NatGas winter demand…)  ( ) Fundamental event           │
│ ( ) Liquidity imbalance  ( ) Other: [ ............ ]                  │
│  ⓘ If you can't name it, it's not an edge — it's a coincidence.       │
│                                                       [ Next → ]      │
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 0.6 + 0.7 — Holding period & regime ("how long, and where?")**
```
┌ How long should trades last, and where should this work? ────────────┐
│ Holding: ( ) minutes  (•) hours  ( ) 1 day  ( ) several days  ( ) wks │
│                                                                       │
│ Works in:   ☑ Trending up   ☑ Trending down   ☐ Range   ☐ Low-vol     │
│ AVOID in:   ☑ Range-bound                                             │
│  ⓘ We'll show you PF by regime — and tell you if your read was right. │
│                                                       [ Next → ]      │
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 5 — Exit & stop (the money screen)**
```
┌ How does the trade end — and where's your stop? ─────────────────────┐
│ Take profit (•) ATR ×[2.0]   Stop (•) ATR ×[1.5]   Time ( ) [  ] bars │
│ Signal exit (•) 2 closes below ema5                                   │
│ ⚠ NATURAL GAS WITH NO STOP = MARGIN CALL.  Stop set ✓                 │
│ Max loss/trade ≈ 1.5×ATR. Comfortable?            [ Yes, lock it ]    │
└───────────────────────────────────────────────────────────────────────┘
```

**STEP 6.5 — Strategy Fingerprint (predicted failure, captured before lock)**
```
┌ If this loses money for 3 months, what will you blame? ──────────────┐
│ ( ) Regime changed     ( ) Costs too high    ( ) Frequency too high   │
│ ( ) Frequency too low  ( ) Stops too tight   ( ) Stops too wide       │
│ (•) Trend disappeared  ( ) OI behavior changed                        │
│ ( ) Volatility collapsed / expanded  ( ) Execution problem  ( ) I don't know│
│  ⓘ We'll compare what you predicted with what actually killed it.     │
│                                                       [ Lock → ]       │
└───────────────────────────────────────────────────────────────────────┘
```

**The Strategy Thesis card — pinned read-only on Detail / Backtest / Forward / Compare / Journal**
```
┌ THESIS (locked 2026-06-14) ──────────────────────────────────────────┐
│ Intent: validate a claim   Edge: trend persistence   Conf: 7/10      │
│ Expect: intraday · hold hours · works in TREND, avoid RANGE          │
│ Kill if: DD>15% · net<FD7% · fwd≠backtest>30%   Plan: ₹1L            │
│ If it fails I'll blame: trend disappeared                            │
└───────────────────────────────────────────────────────────────────────┘
   (always visible beside the evidence — so I can't quietly forget what I believed)
```

**The payoff screen — "Did reality match what I declared?"** *(rendered by the
evidence engine after backtest/forward — shown here because it's why Step 0
exists)*
```
┌ EMA Triple Trend — study verdict (declared → reality) ───────────────┐
│ MY CLAIM     80–90% win    →  ACTUAL 36%             ✗ Not supported   │
│ MY EDGE      trend persist. →  trend edges pay me +18% ✓ good category │
│ MY FREQUENCY intraday ~6/d  →  ~12/d                  ⚠ faster         │
│ MY HOLDING   ~hours         →  ~8 bars (~8 min)       ✗ scalp, not swing│
│ MY REGIME    trend yes/range no → PF 1.4 trend · 0.5 range ✓ read right│
│ MY KILL-SW   DD < 15%       →  12.6%                  ✓ within         │
│              net > FD 7%    →  −12.6%                 ✗ BREACHED        │
│ MY CONF      7/10           →  reality 2/10           ✗ overconfident  │
│ MY BLAME     "trend disappeared" → ACTUAL: costs killed it ✗ misattributed│
│ MY PLAN      deploy ₹1L                                               │
│ ───────────────────────────────────────────────────────────────────  │
│ VERDICT: edge category is good & regime read was right — but THIS      │
│ build breaches net>FD and runs as a scalp, not the swing you intended.│
│ Recommended: DO NOT DEPLOY as-is. Fix: trade trend-only, widen holding.│
│ Note for your journal: you blamed the market; it was costs. (again.)   │
└───────────────────────────────────────────────────────────────────────┘
```

---

## 4. Mobile wireframes (thumb-first; I check these on the desk, on the phone)

**STEP 0 — Intent (stacked, one tap)**
```
┌─────────────────────────┐
│  Why this study?        │
│ ┌─────────────────────┐ │
│ │ Validate a claim  ◉ │ │
│ │ My own idea       ○ │ │
│ │ Improve existing  ○ │ │
│ │ Replace a loser   ○ │ │
│ │ OI setup          ○ │ │
│ │ NatGas / NIFTY    ○ │ │
│ └─────────────────────┘ │
│        [ Next → ]       │
└─────────────────────────┘
```

**STEP 0.2 — Failure criteria (toggles + steppers)**
```
┌─────────────────────────┐
│ Kill it if…             │
│ Drawdown >   [ 15 % ] ◉ │
│ Win rate <   [ 40 % ] ◉ │
│ PF <         [ 1.1  ] ◉ │
│ Net < FD 7%          ◉ │
│ Fwd≠Backtest [ 30 % ] ◉ │
│   These are your alarms │
│        [ Next → ]       │
└─────────────────────────┘
```

**Verdict (the screen I'll actually stare at)**
```
┌─────────────────────────┐
│ EMA Triple Trend        │
│ Claim 80% → 36%      ✗  │
│ Net > FD?  −12.6%    ✗  │
│ Drawdown   12.6%     ✓  │
│ Confidence 7 → 2/10  ✗  │
│ ─────────────────────── │
│  DO NOT DEPLOY          │
│  2 kill-switches hit    │
└─────────────────────────┘
```

Mobile rule from the chair: the verdict and the kill-switch breaches must fit one
screen, thumb-reachable. When I'm in a live NatGas position I am not scrolling.

---

## 5. Decision framework (evidence → the five capital decisions)

The wizard's declarations + the engine's evidence resolve to exactly one of five
actions. This is the rubric:

| Decision | Triggered when (vs *my* pre-registered criteria) |
|---|---|
| **Deploy** (at planned size) | 0 kill-switches breached · net beats FD · forward tracks backtest · frequency near expected |
| **Paper / observe only** | edge plausible but thin, or forward sample too small (low n) — prove more before real money |
| **Don't trade / kill** | any hard kill-switch breached (DD, sub-FD return, PF, forward deviation) |
| **Increase capital** | live tracks or beats backtest *over a real sample*, drawdown within tolerance, frequency stable — climb the ladder one rung |
| **Reduce / pull capital** | live deteriorates vs backtest, drawdown approaching the kill line, or frequency drift signals regime change |

Non-negotiable gates that override everything:
- **Sub-FD net return → never deploy.** If it can't beat ~7% risk-free, the risk
  and capital lock-up aren't worth it. Opportunity cost is a real cost.
- **No stop on a commodity → never deploy**, regardless of returns.
- **Forward ≠ backtest beyond my threshold → reduce or kill**, even if still
  green. Divergence means I'm no longer trading the thing I tested.
- **Edge works in only one regime → deploy *filtered*, never naked.** If PF is
  1.4 in trend and 0.5 in range, the deploy decision is "trade it in trend only,"
  not "trade it." The regime read is an allocation instruction, not trivia.
- **Holding drift (a scalp running as a swing) → reduce.** I'm carrying event/gap
  risk I never sized; cut until the exit behaves as designed.
- **Small sample → observe, don't size.** 12 forward trades is a story, not
  evidence.

The five decisions are never the machine's to *make* — only to *recommend* from
the evidence against my own declared lines. I pull the trigger.

---

## 6. Mistakes prevented at each step

| Step | The expensive mistake it stops |
|---|---|
| 0 Intent | Building with no purpose → a strategy that can never "fail" and so never gets killed |
| 0.1 Frequency | Cost-suicide scalping; missing the "it stopped trading" alarm (frequency drift) |
| 0.2 Failure criteria | Holding a loser because "loser" was never defined; running risk capital for sub-FD returns |
| 0.3 Capital plan | Over-sizing a fresh edge in excitement; never scaling a real one |
| 0.4 Confidence | Uncalibrated overconfidence — the bias you can't fix because you never measured it |
| 0.5 Edge | Funding a coincidence with no mechanism (the overfit that dies live); never learning which edge pays *me* |
| 0.6 Holding | Carrying gap/event/margin risk a "scalp" was never sized for; missing the scalp-turns-swing drift |
| 0.7 Regime | Running a strategy through the regime that kills it, and never diagnosing it because "where" was never declared |
| 1 Claim | Trusting a vague promise; conflating a claim with a rule |
| 2 Market | False confidence on the wrong instrument; testing with no data |
| 3 Watches | A faithful-looking test of a *different* strategy (dropped indicator) |
| 4 Entry | The small, repeated entry error that becomes the whole P&L |
| 5 Exit/Stop | The account-ender: an unstopped NatGas trade |
| 6 Honesty | Confident decisions on a garbage-in backtest |
| 6.5 Fingerprint | Misattributing failure (blaming "the market" for what costs/over-trading did) — and so never fixing the real flaw |
| 7 Lock | Moving the goalposts after seeing results (curve-fitting by hindsight) |

---

## 7. Trader psychology this design fights

Fifteen years says the strategy is rarely the problem — the trader is. This
wizard is built to police the specific biases that empty accounts:

- **Hindsight / curve-fitting (p-hacking):** pre-registering rules + failure
  criteria *before* the backtest kills the "tweak until pretty" loop. Step 7 locks
  the goalposts.
- **Overconfidence:** Confidence-vs-Reality (0.4) makes my own miscalibration
  visible and trackable across studies — the only way to actually fix it.
- **Sunk cost & revenge:** the "replace a losing strategy" intent (0) is flagged
  because that's often emotion; failure criteria (0.2) pre-decide the exit so ego
  can't override it later.
- **Win-rate fixation:** the wizard captures the claimed win rate but the verdict
  leads with **net-after-cost and drawdown** — because an 85%-win, negative-
  expectancy averaging system is the classic retail death, and I must see *that*,
  not the comforting hit-rate.
- **Recency / FOMO on influencer hype:** the claim is recorded as a hypothesis to
  be publicly disproven on *my* data and costs — the antidote to "this guy's last
  3 calls hit."
- **Hope as a strategy (no stop):** the exit screen makes "no stop" a loud,
  deliberate act, hardest on the widow-maker.
- **Opportunity-cost blindness:** the FD hurdle reframes "I made 6%" as "I took
  real risk to *underperform* a fixed deposit."
- **No-mechanism overfitting:** forcing a named *edge* (0.5) stops me deploying a
  pretty curve with no reason behind it — the single most common way backtests lie.
- **All-weather delusion:** the regime screen (0.7) makes me admit no edge works
  everywhere, and rewards me for declaring where it shouldn't — the humility that
  turns a losing all-weather system into a profitable filtered one.
- **Market-read miscalibration:** regime-belief-vs-reality grades my *read* of the
  market, not just my strategy — over many studies, the only way I learn whether I
  actually understand structure or just got lucky.
- **Failure misattribution (the deepest one):** the Fingerprint forces me to
  predict *why* it would fail before I can rationalize, then shows me how often I
  blame the market for what costs or over-trading actually did. Traders who can't
  diagnose their own failures repeat them forever; this measures the blind spot so
  it can shrink.

The wizard should feel like a disciplined PM preparing a research note — calm,
skeptical, pre-committed — not like software asking me to fill forms.

---

## 8. Why each step exists (one line each)

- **0 Intent** — so success/failure is even definable, and skepticism is calibrated to the source.
- **0.1 Frequency** — so costs are survivable and frequency drift is detectable.
- **0.2 Failure criteria** — so "when to quit" is decided while I'm rational.
- **0.3 Capital plan** — so size is chosen before excitement, on a ladder.
- **0.4 Confidence** — so my judgement gets graded, not just my strategy.
- **0.5 Edge** — so I'm exploiting a *reason*, not a coincidence; and so the machine learns which edges pay me.
- **0.6 Holding** — so my risk/margin model matches reality and behavioral drift is caught.
- **0.7 Regime** — so I trade it only where it works, and learn whether my market read is real.
- **1 Claim** — so there's a hypothesis to confront.
- **2 Market** — so I'm testing the right, tradeable instrument with data.
- **3 Watches** — so the test is of *this* strategy, faithfully.
- **4 Entry** — so the trigger is exact, not approximate.
- **5 Exit/Stop** — so my max loss is defined; on NatGas, so I survive.
- **6 Honesty** — so I only trust verdicts from faithful tests.
- **6.5 Fingerprint** — so my *explanation* of failure gets graded against the real cause, and my diagnosis improves.
- **7 Lock** — so the pre-registration can't be rewritten by hindsight.

**The thesis of the whole wizard:** TradeGenome doesn't help me *build* strategies.
It forces me to state, before the data can flatter me, **why** an edge should work,
**where** it should work, **when** I'll kill it, and **how much** it deserves — then
confronts all four with after-cost, regime-aware evidence and tells me whether to
put money on it, and how much. A strategy that hasn't answered those four is not
complete (the Pillar 3 Law), and the wizard won't let it become a deployable
position. That is a trader decision system. A builder is just the part you can't
avoid.

---

## Frozen — this is the canonical Pillar 3 creation spec

This document is **frozen.** No further UX redesigns unless implementation
surfaces a critical flaw. Build order, when implementation begins:

1. **Strategy Creation Wizard** (the intake → validate → lock flow)
2. **Strategy Thesis persistence** (the permanent spine, pinned everywhere)
3. **Backtest integration** (evidence scored against the thesis)
4. **Forward Test deployment integration** (live judged vs declared frequency / holding / regime)
5. **Compare workspace** (rank by edge type and regime, not just P&L)

No additional design work unless blocked by implementation.

---

*Design only. No code, no tables, no implementation — per the brief.*
