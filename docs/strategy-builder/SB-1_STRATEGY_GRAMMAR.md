# SB-1 · Universal Strategy Grammar

> **Status: FROZEN 2026-07-14.** The language is closed — no more architecture/primitive
> discussion. The core is: five-layer ontology + exactly two axis-additions
> (`AGGREGATE`/space, `SET`/time). Validated against 50 strategies (§11) and complete
> multi-phase systems (§12); no further primitive is required. The **frozen order** here is
> the serialized graph (the IR); it does not change without a deliberate recorded reversal.
> Conceptual foundation for the Universal Strategy Builder (convert *any* trading idea into
> a testable strategy).
> **Started / Frozen:** 2026-07-14. **Owner discussion:** dev2@quantamo.net + CTO thread.
> **Next doc:** `SB-2_STRATEGY_BUILDER_UX.md` — how a trader produces this language without
> ever meeting it (§13).
> **Read this before** designing the strategy-builder UI, the backtest expression
> engine, or any `strategies` schema. This doc is the *language design*; the builder
> UI and backtest engine are downstream of it.
>
> **Not yet reconciled with:** SI-1 (Strategy Intelligence Workspace), the frozen
> Decision Spine (Trigger beat = live condition eval — same engine), MSC / option-chain
> warehouse (point-in-time option data for historical evaluation). Those reconciliations
> are open items (§8).

---

## 0 · The problem we're solving

We are **not** building a template-based strategy builder (pick "EMA crossover", fill
blanks). We are building a **universal** builder: a trader takes *any* idea — from
YouTube, a book, a mentor, X/Telegram, personal observation — and turns it into a
testable, backtestable, forward-testable strategy, regardless of market (stocks,
futures, options, forex, crypto, commodities), instrument, or style.

Example ideas that must all be expressible in one system:

- Gold liquidity-sweep concept
- Hero-Zero options in Nifty
- 1-minute SMC only between 14:30–15:15
- Sell ATM Call + Put at 14:00, exit 15:00
- Buy only after yesterday's high breaks
- Trade only on monthly expiry
- RSI combined with ICT concepts
- VWAP combined with option OI

**The question is not** "what are all the strategies in the world?" (infinite, no useful
list). **The question is** "what is the smallest set of universal building blocks every
possible strategy is composed from?"

The moment we stopped looking for *categories of strategies* and started looking for the
*grammar all strategies are sentences in*, the problem became tractable.

---

## 1 · The core reframe — a grammar, not a taxonomy

Every trading idea ever spoken is a sentence of this shape:

> **WHEN** `<conditions over data>` **DO** `<action on an instrument>`
> **SIZED** `<risk>` **UNTIL** `<exit conditions>`

If the builder can express that sentence, it can express any idea. So the task is to
enumerate the *parts of the sentence*, not the ideas.

The four human-facing buckets (how traders think):

1. **WHEN?** — Conditions
2. **DO WHAT?** — Actions
3. **HOW MUCH?** — Risk & Position
4. **WHEN TO STOP?** — Exit

Key structural fact established later: buckets 3 and 4 are **not** peers of 1 and 2.
HOW MUCH is a *modifier of an Action* (sizing is an attribute of an order). WHEN TO STOP
is *another Condition → Action pair* (a condition that fires a closing action). So:

> **Four buckets for the human, two verbs for the engine (Condition, Action).**

Keep all four as UI sections (traders think that way); build the engine as two verbs and
reuse the condition machinery for entry, exit, sizing gates, and management.

---

## 2 · The five-layer ontology

The substrate under the grammar. Conditions and actions don't operate on abstract "data"
— they operate on **Objects** (nouns the trader can point at). This is the model:

```
1. Objects        (nouns)      Market:  Instrument, OptionLeg, Session, Time
                               Account: Position, Order, Portfolio, Watchlist
2. Signals        (properties) Price, RSI, OI, IV, Greek, Qty, P&L, Time ... → TYPED
3. Expressions    (values)     nestable trees of Signals + operators + references
4. Conditions     (WHEN)       boolean test over expressions; AND / OR / NOT / SEQUENCE
5. Actions        (DO)         enter / exit / adjust an Order/Position; carries sizing

   Strategy = a graph of Condition → Action pairs over Objects.
```

### 2.1 Objects split into two kinds — and the split matters

| Kind | Examples | Trader does | Powers |
|---|---|---|---|
| **Market** (observe) | Instrument, OptionLeg, Session, Time | read only | "what is the world doing" |
| **Account** (own/control) | Position, Order, Portfolio, Watchlist | read **and** mutate | "what is my state" |

Account objects are what enable **portfolio-level and risk rules** — "don't enter if 3
positions already open", "exit all if `Portfolio P&L < -2%`", "size down if exposure > X".
Without treating Position/Portfolio as first-class *observable* objects, HOW MUCH and
WHEN TO STOP can only ever be per-trade, never portfolio-aware. Most template builders die
exactly here. **Account objects also already carry state across time** — this becomes
important in §7.

### 2.2 Signals are typed accessors, NOT objects

`RSI` is not a thing that exists — it's a *function that reads a typed value off an
Object*. Same for Price, OI, IV, Greeks, Qty, P&L. The Signal layer is the **only
extensibility seam**: adding RSI / a greek / max-pain / a custom formula = *register one
Signal*, never a new object, never a new strategy type, never touch the engine.

```
Object    →  Signal(property)  →  Value   →  used in Condition/Action
Nifty        Price                24350      Price(Nifty) > 24300
Nifty        RSI(5m)              62.4       RSI(Nifty,5m) crosses 60
ATM Call     OI                   ...        OI(ATM Call) rising
Position     P&L                  -1.2%      P&L(Position) < -1%
Time         now                  14:00      Time = 14:00
```

### 2.3 Types/units on Signals — what makes the builder safe

Every Signal returns a **typed** value. This is what turns an infinite freeform builder
from "broken sandbox" into "guided but unlimited".

| Signal | Type |
|---|---|
| Price, High, VWAP, a level | **PriceType** (comparable to each other) |
| RSI | **Oscillator (0–100)** |
| P&L | **Currency / %** |
| Time | **Timestamp** |
| OI, Volume | **Count** |

Types do three jobs: (1) valid **operators** per type (`crosses` for an oscillator,
`breaks` for a level, `<` for currency); (2) valid **references** (comparing `Price(Nifty)`
only offers other PriceType things as RHS); (3) a **guided-but-unlimited** builder — it
constrains *shape*, never *content*. Without types you have a formula editor that lets
users build silently-misbehaving garbage.

### 2.4 Expressions nest — it's a tree, not a flat list

Both sides of a condition are expressions: `Price(Nifty) > High(Nifty, yesterday)`.
`RSI(Nifty, 5m)` can itself be an argument. Canonical form is a **recursive expression
node**; a strategy is a graph of them. This is what lets any idea compose to arbitrary
depth (e.g. "RSI + ICT" = two conditions joined by AND).

---

## 3 · Completeness analysis — is this ontology universal?

We stress-tested the model against every domain (stocks, options, futures, forex, crypto,
HFT, discretionary, quant, SMC/ICT, portfolio, AI). **Verdict: complete for one class —
*single-object, memoryless, discrete-trigger* logic** — which is most of retail
(every crossover, threshold, time-based options play, single-instrument entry/exit).
But four structural things break it, and they break exactly the ambition domains
(ICT/SMC, options-chain, portfolio, adaptive/AI).

### 3.1 Concrete counterexamples that CANNOT be expressed (as stated)

| Domain | Strategy | Why it breaks | Missing |
|---|---|---|---|
| Options | PCR, max-pain, "sell the 16-delta strike", "sell 3 most liquid OTM strikes" | `OI(ATM Call)` reads *one* object. PCR = `Σ put OI / Σ call OI` over a *variable set*; max-pain = `argmax` over strikes; "16-delta" = selection by property. No sum/argmax/rank/filter over a collection. | **Collections** |
| Equities | "Go long *any* NSE-500 stock that broke yesterday's high" | Instrument isn't named — it's *selected* by exists/filter over a universe. Instrument is a fixed noun; dynamic universes don't exist. | **Collections** |
| ICT / SMC | "Mark the last down-candle before the impulse (order block); long when price *returns to that candle's range*" | Must **capture** an object at T₁ and **reference it** at T₂. Sequences test *fixed* references; no way to bind "the thing that just happened". | **State/binding** |
| Discretionary | Martingale — "double size after each consecutive loss, reset on win, cap 4×" | Needs a persistent, strategy-owned counter that mutates across bars and isn't a property of any market/account object. | **Local state** |
| Portfolio | Risk parity — "hold inverse-vol weights, rebalance monthly to target" | Action isn't trigger-based; it's "solve for target weights, trade the delta". Declarative objective, not if-then. | **Objective actions** |
| Options/futures | Delta-neutral hedge — "keep net delta within ±50" | Continuous maintenance objective. **Partially** rescuable as a band rule ("when \|delta\|>50 flatten") — degrades gracefully. | Objective (approx) |
| Execution | TWAP / iceberg — "buy 5,000 evenly across the last hour" | The Action is instantaneous; this is one decision unfolding over time. | **Temporal actions** |
| HFT / MM | "Quote both sides, skew by inventory, pull quotes if queue position degrades" | *Logic* is expressible; meaningless without latency, queue position, fill prob, impact — none modeled. | **Execution physics** (boundary) |
| AI / adaptive | RL agent that retrains weekly on its own P&L | *Inference* fits (`Prediction(model)>0.6` is a Signal). The **learning loop** (strategy rewriting its own params) has no representation. | **State / adaptivity** |

### 3.2 The precise completeness statement

You *can* pre-bake a `PCR(Nifty)`, an `order_block()`, a `max_pain()` Signal — and then
any *single* counterexample becomes expressible. So the model is:

> **Complete up to a vendor-curated Signal library — extensible by *us*, not universal
> for the *user*.**

That's the gap vs the stated goal. A trader can't compose "sum OI over strikes where
IV>30% and delta<0.2" from a fixed Signal list — only we can, by shipping a Signal per
idea. **Collections + binding are what move us from "vendor-extensible" to
"user-universal".** Without them we've built a nicer template system; with them we have
the real thing.

### 3.3 Two boundaries that are NOT gaps to fix

- **Execution physics** (latency, queue position, fill probability, market impact,
  adverse selection). HFT/MM *decision logic* is expressible; the physics belong to the
  **execution/backtest engine**, not the strategy grammar. State this as an explicit
  boundary or an HFT "representation" is hollow and the backtest can't be trusted.
- **Irreducible discretion** ("…if it feels right"). Not a defect to engineer away — the
  honest line between a strategy builder and a human. We capture the *specifiable* subset
  of a discretionary idea; the gestalt residue is out of scope by design. Being clear
  about this is a feature: we *convert* discretion into the testable part, we don't pretend
  to replace judgment.

---

## 4 · The four missing primitives → resolved to TWO core additions

We then asked: are these four *fundamental language primitives*, or higher-level features
buildable on the existing model? The organizing lens that collapsed the question:

> **The base model handles exactly one situation: "one object, right now."** Everything it
> can't do departs along one of two axes:
> - **Space** — reasoning over *many objects at once* (the chain, a universe, all positions).
> - **Time** — reasoning with *memory of the past* (a captured level, a counter, progress).

| Primitive | Axis | Fundamental? | Cost |
|---|---|---|---|
| 1 · Collections & Quantifiers | **Space** | **Yes — core** | 1 type + 1 expression form |
| 2 · State & Binding | **Time** | **Yes — core** | 1 object + 1 action |
| 3 · Objective / Target actions | Space, applied | **No — derives from #1** | 1 flag on Action |
| 4 · Temporal / Scheduled actions | Time, applied | **No — derives from #2** | library only |

### 4.1 Collections & Quantifiers — fundamental, but tiny

A scalar expression language genuinely can't fake aggregation over a variable set. Must be
core. But don't add 8 operators (map/filter/reduce/sum/max/rank/exists/forall) — they
decompose into a kernel of three, two of which already exist:

- **filter** = a predicate → *that's a Condition*, reused.
- **map** = a projection → *that's an Expression/Signal*, reused.
- **reduce (fold)** = the one genuinely new operation.

**Smallest change:** add one value **type** (`Collection`) + one **expression form** —
a comprehension/aggregate:

```
AGGREGATE(op, source, project, where)
   PCR = AGGREGATE(sum, Nifty.chain, OI, isPut)
       / AGGREGATE(sum, Nifty.chain, OI, isCall)
```

`where` is a Condition; `project` is an Expression — the new node **reuses the two
most-developed layers** and adds only the fold. Derived for free: `exists = count>0`,
`forall = count(¬p)=0`, `argmax`/`top-k` = fold with a ranking op. Naturally-plural
Objects (chain, watchlist, open positions) become **collection-valued Objects**. Dynamic
screeners fall out: `filter(NSE500, brokeYesterdayHigh)` → a Collection the Action targets
`forEach`. **The one ripple:** an Action's target may be a Collection, not just one Object.

### 4.2 State & Binding — fundamental, but ONE mechanism (not two)

Memory changes computational class (combinational → sequential); can't be faked. Must be
core. Key discovery: **binding and persistent state are the same primitive**, and Account
objects (`Position`, `Portfolio`) *already* persist state — we're just letting the strategy
declare its own.

**Smallest change:** one new Object kind — a strategy-scoped **`Variable`** (typed memory
cell) — + one new Action verb, **`SET`** (assign):

- **Binding** ("the swept high"): `SET sweptHigh = High(Nifty)` at T₁; read at T₂. A
  let-binding is just write-then-read.
- **Persistent state** (martingale, consecutive losses): `SET losses = losses + 1`.

Reads come **free** (a Variable is an Object; Signals already read Objects). The only new
thing is the write; `SET` generalizes what Actions already do (entering *writes* to
`Position`) to strategy-declared cells. **Mandatory design attribute:** a **scope** —
trade-scoped variables die on close; strategy-scoped persist. Get this in the schema or
ship subtle bugs.

### 4.3 Objective / Target actions — derivable, ~free

Decomposes into: **target** = a computed Signal (risk-parity weights =
`invVol(i) / AGGREGATE(sum, holdings, invVol)` — *consumes #1*) + **rebalance** = trade
`target − current`. So "maintain target weights" = schedule/band **Condition** → **Action**
that trades the difference. The only thing the Action lacks is sizing to an **absolute
target** vs a **relative delta** — one mode flag on the quantity parameter. Continuous
hedge degrades to a band rule (what everyone trades anyway). A mean-variance solver is
"just" a heavy Signal — the open-ended Signal layer needs no language support. **No new
construct.**

### 4.4 Temporal / Scheduled actions — derivable, library only

The rule engine *already* re-evaluates every bar — recurring action is the *default*.
TWAP = "every 6 min, buy 500" = schedule **Condition** → existing **Action** + a
**Variable** tracking slices-remaining so it stops. A schedule ("every 6 min", "2 days
pre-expiry", "monthly") is a Condition over the `Time` object — a richer Time Signal,
**library** not core. Iceberg = "on fill, place next slice" = Order-event Condition +
remaining-qty Variable. Once #2 exists, **zero** core change; TWAP/iceberg become
shippable *templates a user composes*.

---

## 5 · The resulting minimal core

```
CORE ADDITIONS (2):
  Space →  Collection type  +  AGGREGATE node   (filter = Condition, map = Expression, +fold)
  Time  →  Variable object  +  SET action        (read = Signal, +write)

DERIVED, NOT CORE (2):
  Objective actions  =  #1  +  absolute-vs-delta size flag on Action
  Temporal actions   =  #2  +  schedule Conditions (Time-Signal library)
```

The two additions aren't arbitrary: **fold** ("collapse many into one") and **assignment**
("carry one across time") are precisely the two operations a combinational scalar language
provably lacks. **Space and time.** Add them and the model is universal for decision logic;
the other two primitives were combinations wearing costumes.

### 5.1 Halting guardrail (state now, before schema)

Mutable state can open the door to non-termination. Keep the core **provably halting per
bar**: comprehensions iterate over *finite* collections only (no `while`); Variables update
by *per-bar assignment* (no unbounded recursion). Full expressiveness, no accidental
Turing-completeness — critical for a backtest engine that must never hang and should stay
statically analyzable.

---

## 6 · The full ontology, final form

```
1. Objects
     Market:  Instrument, OptionLeg, Session, Time
     Account: Position, Order, Portfolio, Watchlist
     Strategy-owned: Variable            ← ADDED (§4.2)
     (naturally-plural objects are Collection-valued)   ← §4.1

2. Signals (typed accessors)   Price, RSI, OI, IV, Greek, Qty, P&L, Time, custom...
     reading a Variable is just a Signal

3. Expressions (nestable, typed)
     scalar operators  +  AGGREGATE(op, source, project, where)   ← ADDED (§4.1)

4. Conditions (WHEN)   boolean over expressions; AND / OR / NOT / SEQUENCE
     (a schedule is a Condition over Time — library)

5. Actions (DO)   Enter / Exit / Adjust  +  SET (assign to Variable)   ← ADDED (§4.2)
     quantity mode: relative-delta | absolute-target                   ← ADDED (§4.3)
     target: one Object | a Collection (forEach)                       ← §4.1 ripple

Strategy = a graph of Condition → Action pairs over Objects.
```

Everything a user builds serializes to this graph (JSON). That JSON is what we backtest,
forward-test, and optimize. **Optimization = exposing numeric params of nodes as sweepable
ranges** — no separate paradigm.

Data-model implication: a `Signal` registry, an `operator` registry, and a **recursive
expression/condition node** structure — NOT a `strategies` table with 40 columns.

---

## 7 · Where this maps in the product

- **Decision Spine (frozen):** the **Trigger** beat = "live condition evaluation". Same
  Condition engine as the builder — build once, use in both. Reconcile so the builder isn't
  a third parallel model of "strategy".
- **SI-1 Strategy Intelligence Workspace** (shipped): existing "strategy" concept. Must
  reconcile the grammar's `Strategy` (a Condition→Action graph) with SI-1's model so we
  don't fork the definition.
- **Option-chain historical evaluation:** Conditions over the chain (PCR, max-pain,
  16-delta) require **point-in-time** option data to evaluate historically. Per MSC /
  MD-2 / SA-3, continuous option-chain history is the known constraint (Gate 0 / capture
  continuity). *This is where a universal builder quietly dies* — the grammar is sound but
  useless for option-chain strategies without the warehouse. Sequencing must respect this.

---

## 8 · Open decisions (settle before schema)

1. **Signal library: closed or open?** Closed = curated registry (ships faster, sound
   backtests). Open = user-authored custom-formula Signals (more universal, inherits an
   expression-language eval + validation burden). **Recommendation:** closed registry now,
   custom-formula Signal as a *later object type* — same mechanism, deferred.
2. **Variable scoping:** two scopes (trade / strategy) or a richer lifetime model? Two
   covers every *idea* in §11. **Revised by §12:** complete *systems* show scope is really
   "a Variable is **owned by an Object**; its lifetime = its owner's lifetime" — and the
   object containment hierarchy (`Leg ⊂ Position ⊂ Portfolio`) then supplies state-machine
   nesting/concurrency for free. Trade and strategy are just the two *common* owners, not a
   hard cap. **Recommendation:** model scope as object-ownership; ship trade + strategy
   owners first, but don't bake "exactly two" into the schema.
3. **Reconciliation with SI-1 + Decision Spine Trigger beat** — one `Strategy` definition,
   not three. (Open.)
4. **Point-in-time option-chain data** for historical evaluation of chain Conditions —
   depends on capture continuity (MSC-0 / Gate 0). (Open, external dependency.)
5. **Execution-engine fidelity boundary** — explicitly document that the grammar models
   *decision logic only*; fill/latency/impact live in the backtest engine. HFT is
   representable but not trustworthy without that engine. (Open.)

---

## 9 · Next steps

1. **Reconcile** this grammar against SI-1 and the Decision Spine Trigger beat (§8.3) —
   before any schema, so `Strategy` has one definition.
2. **Draft the data model** — Object/Signal/operator registries + the recursive
   `expression`/`condition` node + `Variable` + Action (with size-mode & collection-target).
   Show how a serialized strategy graph backtests.
3. **Scope the v1 core** = the *memoryless, single-object* slice (most of retail, real
   value) — but design the schema so Collections (§4.1) and Variables (§4.2) are **not a
   rewrite** later.
4. **Builder UI** (downstream): a rule-graph / block canvas — Condition blocks
   (`data source, operator, reference, params`), logic connectors (AND/OR/NOT/SEQUENCE),
   Action blocks. One reusable Condition-block component rendered thousands of ways.

---

## 10 · One-paragraph summary (the thing to remember)

Stop modeling *strategies*; model the **grammar** they're sentences in:
`WHEN <conditions over Objects> DO <action> SIZED <risk> UNTIL <exit>`. Four buckets for
the human (When/Do/How-much/When-to-stop), **two verbs for the engine (Condition, Action)**
over a five-layer ontology (Object → Signal → Expression → Condition → Action). The naive
core is complete only for "one object, right now" — universal for the *user* requires
exactly **two more primitives**, one per missing axis: **Collections/AGGREGATE (space)**
and **Variable/SET (time)**. Objective and temporal actions are *compositions* over those,
not new primitives. Two explicit boundaries stay out of the grammar forever: **execution
physics** (belongs to the backtest engine) and **irreducible human discretion** (belongs
to the trader).

---

## 11 · Validation corpus — 50 strategies compiled (proof-of-completeness)

Empirical companion to §3's counterexample analysis. Every row compiles to the grammar;
the primitive tags show which of the two axis-additions it exercises. **Doubles as the
acceptance test suite** — each row is one integration test for the eventual engine.

Notation: `AGG(op,source,project,where)` = Collections/§4.1 `[AGG]` · `SET v=expr` =
Variable/§4.2 `[VAR]` · `[obj]` = absolute-target Action flag/§4.3 · `[sched]` =
schedule-Condition/§4.4 · `[★]` = touches a declared boundary (§3.3).

### A · Indicator / price-action — pure base
| # | Strategy | Compiled | Tags |
|---|---|---|---|
| 1 | RSI crossover | `WHEN RSI(I,14) crosses 30↑ DO Enter(long) UNTIL RSI crosses 70↓` | base |
| 2 | EMA 9/21 cross | `WHEN EMA(9) crosses EMA(21)↑ DO Enter(long) UNTIL cross↓` | base |
| 3 | MACD signal cross | `WHEN MACD crosses Signal↑ DO Enter(long) UNTIL cross↓` | base |
| 4 | Bollinger reversion | `WHEN Price<LowerBand(20,2) DO Enter(long) UNTIL Price≥MA(20)` | base |
| 5 | VWAP reclaim | `WHEN Price crosses VWAP↑ DO Enter(long) UNTIL Price<VWAP` | base |
| 6 | Yday-high breakout | `WHEN Price breaks High(yesterday) DO Enter(long) UNTIL SL/target` | base |
| 7 | Opening-range breakout | `WHEN Time>09:30 ∧ Price breaks High(session 09:15–30) DO Enter` | base+[sched] |
| 8 | Supertrend flip | `WHEN Supertrend flips green DO Enter(long) UNTIL flip red` | base |
| 9 | Donchian | `WHEN Price breaks High(20) DO Enter(long) UNTIL Price<Low(10)` | base |
| 10 | RSI divergence | `SEQUENCE[SET pLow/rLow; Price lowerLow ∧ RSI higherLow] DO Enter` | base+**[VAR]** |

### B · Structure / SMC / ICT — SEQUENCE + binding
| # | Strategy | Compiled | Tags |
|---|---|---|---|
| 11 | Order block | `SEQUENCE[SET ob=range(down-candle before impulse); Price→ob] DO Enter(long)` | **[VAR]** |
| 12 | Liquidity sweep | `SEQUENCE[SET liq=High(yday); sweep liq then reclaim] DO Enter(short)` | **[VAR]** |
| 13 | Fair-value gap | `WHEN gap→SET fvg; Price returns to fvg DO Enter` | **[VAR]** |
| 14 | Break of structure | `SEQUENCE[SET swing; Price breaks swing] DO Enter` | **[VAR]** |
| 15 | Displacement+FVG | `SEQUENCE[displacement; SET fvg; retrace] DO Enter` | **[VAR]** |
| 16 | Turtle soup | `SEQUENCE[SET lvl=Low(20); break then reclaim] DO Enter(long)` | **[VAR]** |
| 17 | Judas swing | `WHEN Session=London-open ∧ SEQUENCE[fake push; reversal past SET origin] DO Enter` | **[VAR]**+[sched] |
| 18 | ICT Silver Bullet | `WHEN Time∈[10–11] ∧ SEQUENCE[SET fvg; entry] DO Enter` | **[VAR]**+[sched] |

### C · Options — OptionLeg objects + AGG for chain facts
| # | Strategy | Compiled | Tags |
|---|---|---|---|
| 19 | Hero-Zero | `WHEN expiry ∧ Time=14:00 DO Enter(ATM CE+PE, sell) UNTIL Time=15:00` | base+[sched] |
| 20 | Iron condor | `Enter({sell 16Δ CE, buy 30Δ CE, sell 16Δ PE, buy 30Δ PE}) UNTIL Δ-band/expiry` | **[AGG]** |
| 21 | Short straddle | `WHEN Time=t DO Enter(ATM CE+PE,sell) UNTIL PnL≤-X ∨ expiry` | base |
| 22 | Short strangle | `Enter(select CE where Delta≈0.16, sell)+(PE …)` | **[AGG]** |
| 23 | Calendar spread | `Enter(sell near-ATM, buy far-ATM)` (leg keyed by expiry) | base |
| 24 | Butterfly | `Enter({buy ITM, sell 2×ATM, buy OTM})` | base |
| 25 | Gamma scalp | `Enter(long straddle); WHEN |NetDelta|>50 DO Adjust→flatten` | [obj] band |
| 26 | PCR signal | `WHEN AGG(sum,chain,OI,isPut)/AGG(sum,chain,OI,isCall)>1.3 DO Enter(long)` | **[AGG]** |
| 27 | Max-pain pin | `SET mp=AGG(argmin,strikes,pain); WHEN near-expiry DO sell at mp` | **[AGG]**+[VAR] |
| 28 | 16-delta strangle | `Enter(AGG(select,chain,strike, Delta≈0.16 …))` | **[AGG]** |
| 29 | Ratio spread | `Enter(buy 1 ATM, sell 2 OTM)` | base |
| 30 | Covered call | `WHEN hold stock ∧ IV(30Δ CE) high DO Enter(sell 30Δ CE)` | base+[AGG] |

### D · Portfolio / systematic — AGG + objective sizing
| # | Strategy | Compiled | Tags |
|---|---|---|---|
| 31 | Risk parity | `WHEN monthly DO Enter each i→ invVol(i)/AGG(sum,holdings,invVol) [target]` | **[AGG]**+[obj]+[sched] |
| 32 | Vol targeting | `size so AGG(realizedVol,returns)=targetVol; daily [target]` | **[AGG]**+[obj] |
| 33 | Momentum rotation | `WHEN monthly DO Enter AGG(top-5,universe,Return(12m)); Exit rest` | **[AGG]**+[sched] |
| 34 | Mean-rev basket | `Enter AGG(bottom-k,universe,z); Exit AGG(top-k,…)` | **[AGG]** |
| 35 | Pairs trading | `SET spread=A-β·B; WHEN z>2 DO Enter(short A/long B) UNTIL z<0.5` | **[VAR]** |
| 36 | Stat-arb (N pairs) | `forEach pair∈AGG(select,pairs,cointegrated): run #35` | **[AGG]**+[VAR] |
| 37 | Index arbitrage | `WHEN fut-cash>carry+band DO Enter(sell fut, buy basket)` | base+[AGG] |
| 38 | DCA | `WHEN weekly DO Enter(buy fixed₹) [no exit]` | [sched] |
| 39 | Threshold rebalance | `WHEN |weight(i)-target(i)|>5% DO Adjust i→target [target]` | [obj]+[AGG] |
| 40 | Sector rotation | `WHEN monthly DO Enter AGG(top-k,sectors,momentum) [target]` | **[AGG]**+[obj]+[sched] |

### E · Money-management / behavioral — time-axis
| # | Strategy | Compiled | Tags |
|---|---|---|---|
| 41 | Martingale | `WHEN loss DO SET n+=1; qty=base·2ⁿ; WHEN win DO SET n=0` | **[VAR]** |
| 42 | Anti-martingale | `WHEN win DO SET n+=1 … scale up; reset on loss` | **[VAR]** |
| 43 | Grid | `forEach L∈ladder: restingOrder; WHEN L fills DO SET filled+=1, place TP` | **[AGG]**+[VAR] |
| 44 | Pyramiding | `WHEN in-profit ∧ Price breaks SET lastAdd DO add; SET lastAdd=Price` | **[VAR]** |
| 45 | Kelly sizing | `qty=Kelly(AGG over own trade history) [target]` | **[AGG]**+[obj]+[VAR] |

### F · Execution / HFT / AI — where boundaries appear
| # | Strategy | Compiled | Verdict |
|---|---|---|---|
| 46 | TWAP | `WHEN every(6min) ∧ SET done<total DO Enter(slice); SET done+=slice` | ✅ derived [VAR]+[sched] |
| 47 | Iceberg | `SET rem=total; WHEN slice fills DO Enter(next); SET rem-=slice` | ✅ derived [VAR] |
| 48 | HFT market making | logic compiles; **fill/queue/latency do not** | ⚠️ **[★] execution physics** |
| 49 | AI/ML signal | `WHEN Prediction(model,features)>0.6 DO Enter(long)` (inference=Signal) | ✅ base (heavy Signal) |
| 50 | Online RL | policy weights as Variables, per-bar `SET w=w+α·reward·∇` compiles; **structure self-modification does not** | ⚠️ **[★] adaptivity** |

### Scorecard
| Family | base | AGG | VAR | obj | sched | new primitive? |
|---|:--:|:--:|:--:|:--:|:--:|:--:|
| A · Indicator/price | ● | | ○ | | ○ | **none** |
| B · SMC/ICT | ● | | ● | | ○ | **none** |
| C · Options | ● | ● | ○ | ○ | ● | **none** |
| D · Portfolio | ● | ● | ○ | ● | ● | **none** |
| E · Money-mgmt | | ○ | ● | ○ | | **none** |
| F · Exec/HFT/AI | ● | | ● | | ● | **none** (2 hit boundaries) |

**Verdict:** all 50 compile; **zero require a primitive beyond `AGGREGATE` and `SET`.** The
families sort cleanly onto the space (AGG) and time (VAR) axes — evidence the axis-analysis
of §4 was structural, not lucky. Only #48 (execution physics) and #50 (structure
self-modification) touch a boundary, and both are the *correct* boundary, not a gap. Several
strategies lean on *heavy Signals* (β/cointegration, pattern detectors, ML inference) — the
closed-vs-open Signal-registry decision (§8.1), which determines *user*-universality, is the
real remaining lever, not any missing primitive.

---

## 12 · Complete trading systems — is a State-Machine primitive required?

§11 proved individual *ideas* compile. A real *system* has phases, waiting states, retries,
adjustments, position management, and multiple execution paths. Does that force an explicit
**Workflow / State-Machine** primitive?

**Verdict: No. A state machine is not a primitive — it is a *reading* of the model we
already have.** Adding one would encode, as a special construct, a pattern the general
model already expresses — violating minimality (§5). Proof follows.

### 12.1 The reduction

A finite state machine is `(S, Σ, δ, s₀)`. It maps onto the existing model with **no new
construct**:

| FSM element | Grammar element | From |
|---|---|---|
| current state `s` | a `phase` **Variable** | §4.2 |
| input alphabet `Σ` | Signals read each bar | §2.2 |
| transition `δ` | guarded rules `WHEN phase==sᵢ ∧ cond DO SET phase=sⱼ, action` | §2.4 + §4.2 |
| transition table | **the Strategy graph itself** (a graph of Condition→Action pairs) | §2 |
| initial `s₀` | `SET phase = INIT` | §4.2 |

The punchline: **§2 already defined a Strategy as "a graph of Condition→Action pairs over
Objects."** Add a `phase` Variable to guard those pairs and that graph *is literally a state
machine's transition table.* The state machine was always there — Variables just made the
state register nameable.

### 12.2 Concurrency, hierarchy, orthogonality — statecharts fall out of Collections × Variables

The only things a raw FSM lacks are the statechart extensions (Harel). Each reduces to the
existing model:

- **Concurrency** (N independent lifecycles at once) = a **Collection** of state-bearing
  objects, each carrying its own `phase` Variable. (§4.1 × §4.2)
- **Hierarchy / nesting** (a supervisor state machine over child machines) = Variables on
  **contained objects** — the object graph `Leg ⊂ Position ⊂ Portfolio` provides the levels
  for free.
- **Orthogonality** (an object simultaneously in two independent states) = **two Variables
  on one object** (e.g. `pnlPhase` and `timePhase`).

So statecharts' two hard features both reduce to "multiple Variables attached to objects in
a containment hierarchy." No StateChart primitive adds any *capability* — only *notation*.

### 12.3 Four complete systems, modeled

**System 1 — Breakout with retry + scale + multi-exit** (phases, waiting, retry, scaling,
branching). `phase ∈ {SCANNING, ARMED, ENTERED, MANAGING, DONE}` (trade-scope), `attempts`.
```
SCANNING : WHEN structure forms          → SET level=High(swing); SET phase=ARMED
ARMED    : WHEN Price breaks level        → Enter(long, ½); SET phase=ENTERED     ← waiting state
         : WHEN Price < level−X           → SET attempts+=1;
                                            SET phase = attempts<3 ? SCANNING : DONE   ← retry loop
ENTERED  : WHEN Price > level+1R           → Enter(add ½); SET phase=MANAGING       ← scale-in
MANAGING : WHEN Price ≥ target             → Exit(all); SET phase=DONE     ┐
         : WHEN Price ≤ trailStop          → Exit(all); SET phase=DONE     ├ multiple exit paths
         : WHEN Time=15:15                 → Exit(all); SET phase=DONE     ┘
```

**System 2 — Iron condor with adjustment sub-process** (management, sub-process that loops
back, multiple paths). `phase ∈ {MONITORING, ADJUSTING, CLOSED}`, `adjustCount`.
```
(entry)    : Enter(4 legs); SET phase=MONITORING
MONITORING : WHEN PnL ≥ 50% credit         → Exit(all); SET phase=CLOSED    (profit)
           : WHEN short-CE tested          → SET side=CE; SET phase=ADJUSTING
           : WHEN short-PE tested          → SET side=PE; SET phase=ADJUSTING
           : WHEN PnL ≤ −2×credit          → Exit(all); SET phase=CLOSED    (max loss)
           : WHEN Time=expiry              → Exit(all); SET phase=CLOSED
ADJUSTING  : WHEN adjustCount<2 DO roll(side) out; SET adjustCount+=1; SET phase=MONITORING  ← sub-process returns
           : WHEN adjustCount≥2            → Exit(all); SET phase=CLOSED
```

**System 3 — Grid (proves concurrency)** — N independent per-level machines + one
supervisor. Each level object `L` carries `L.phase ∈ {RESTING, WORKING, CLOSED}`
(trade-scope); the supervisor is strategy-scope.
```
setup      : forEach L ∈ ladder(low,high,step): place order(L); SET L.phase=RESTING
per-level  : WHEN L.order fills  → place TP(L+step); SET L.phase=WORKING     ┐ quantified forEach L —
           : WHEN L.TP fills     → place order(L); SET L.phase=RESTING       ┘ N concurrent state machines
supervisor : WHEN Portfolio.PnL ≤ kill → forEach L: cancel+flatten; SET global=HALTED   ← parent level
```
Concurrency = Collection of objects each with its own phase. Hierarchy = the strategy-scope
supervisor over the trade-scope levels. Both from Collections × Variables — no statechart.

**System 4 — Pairs with two-level hierarchy** — portfolio regime gating a pair machine.
`regime ∈ {RISK_ON, HALTED}` (strategy-scope), `pairPhase ∈ {FLAT, SCALING, HOLDING}`
(trade-scope).
```
portfolio : WHEN drawdown > max         → SET regime=HALTED          ← supervisor
pair (guarded by regime==RISK_ON):
  FLAT    : WHEN z(spread) > 2           → Enter(⅓); SET pairPhase=SCALING
  SCALING : WHEN z > 2.5 → add ⅓ ; WHEN z > 3 → add ⅓; SET pairPhase=HOLDING
  HOLDING : WHEN z < 0.5 → Exit(all); SET pairPhase=FLAT   (converged)
          : WHEN z > 4   → Exit(all); SET pairPhase=FLAT   (stop)
```

### 12.4 Two semantic rules the state-machine reading requires (record with §5.1)

Guarded-rule state machines stay deterministic and terminating only under two rules — the
control-flow analogue of the §5.1 halting guardrail:

1. **One transition per machine per bar.** From a given `phase`, at most one outgoing
   transition fires per evaluation; **ties broken by declared rule order** (priority). This
   is what makes "multiple execution paths" deterministic instead of a race.
2. **Bounded evaluation.** Guards evaluate once per bar over finite Collections; no
   transition may re-trigger itself within the same bar. Guarantees every machine advances
   ≤1 step/bar → the whole system provably halts per bar and stays statically analyzable
   (unreachable-state / conflicting-transition checks are decidable).

### 12.5 Recommendation — no core primitive, optional authoring sugar

- **Core language: add nothing.** A state machine = `phase` Variable + guarded
  Condition→SET rules. Proven above.
- **Authoring layer: offer an optional "phases" view** — a structured way to *declare*
  states and transitions that **compiles down** to a `phase` Variable + guarded rules, with
  static checks (exhaustiveness, unreachable states, conflicting transitions). This is pure
  DSL/UI sugar with **zero new runtime semantics** — the same move as TWAP-as-template
  (§4.4). Expressible ≠ ergonomic: raw guarded-rule soup is error-prone to author by hand,
  so give humans structured control flow that lowers to the same graph. The *language* stays
  minimal; the *authoring experience* gets safety.

**Bottom line:** the Strategy graph, once it has Variables (state) and Collections
(concurrency), is *already* a communicating hierarchical state machine. A Workflow/State
Machine primitive would be redundant notation, not new capability — so it stays out of the
core and becomes optional compile-down sugar.

---

## 13 · The freeze — the language is the foundation (the IR), not a feature

**As of 2026-07-14 the language is frozen.** No more architecture or primitive discussion.
What this unlocks is the reason the whole exercise mattered: the serialized Strategy graph
(§6) is an **intermediate representation (IR)**, and *every* TradeGenome strategy feature is
now just a **producer** or a **consumer** of that one IR — not a separate product.

```
                 PRODUCERS  (create the IR)              CONSUMERS  (execute / read the IR)
   ┌───────────────────────────────────┐        ┌────────────────────────────────────────┐
   │  Visual strategy builder           │        │  Backtesting                           │
   │  Natural-language strategy import  │  ───▶  │  Forward testing (paper)               │
   │  AI strategy generation            │  the   │  Live execution                        │
   │  Import from a shared strategy     │  same  │  Strategy sharing / marketplace        │
   └───────────────────────────────────┘  IR    │  Journaling (link fills → the rule)    │
                                                 │  AI coaching (reason over the graph)   │
                                                 │  Optimization (sweep node params)      │
                                                 └────────────────────────────────────────┘
```

**Why this is a stronger foundation than per-domain builders.** Separate builders for
options / SMC / indicators / portfolios would each need their own backtester, their own
share format, their own optimizer, their own journal linkage — N products, N× the surface,
and no idea can cross domains ("RSI + ICT" would be impossible). One IR means:

- **Build the IR + one producer + one consumer first; everything else is incremental.**
  The IR schema (the JSON graph) is therefore *the actual first deliverable* — it is the
  contract every feature above depends on. Ship it wrong and every producer/consumer
  inherits the mistake.
- **Optimization is not a separate paradigm** — it is a producer that varies node params
  (§6) and a consumer (backtest) that scores them.
- **AI generation and NL import are just producers** that emit the IR — the model's job is
  "trading idea → IR graph," and the *same* validators/backtester catch its mistakes.
- **Coaching and journaling become derive-on-read consumers** — they read the graph and the
  fills stamped against each rule; no parallel data model (fits the OV-1 / analytics
  derive-on-read invariant).

### 13.1 The next document — `SB-2 · Strategy Builder UX`

Not another language doc. The one design law it must uphold, from which all six of the
owner's questions derive:

> **The trader never meets the language.** They speak trading; the builder compiles to the
> IR silently. Every primitive must have a *trader-native gesture* that produces it, and the
> primitive's name (Collection, Variable, AGGREGATE, SET, phase) must never appear on screen.

The six UX questions, each = "hide a primitive behind a gesture":

| Trader question | What it's really asking | The gesture (primitive stays hidden) |
|---|---|---|
| Create a Collection without knowing what one is | hide **`AGGREGATE`/§4.1** | pick a *thing* ("the option chain", "my watchlist", "all my positions") + a filter chip ("only the ones where…") |
| "Remember a level" without making a variable | hide **`SET`/§4.2** | the verb carries it — "when price **returns to** the level it **swept**"; UI binds "the swept level" silently |
| Build Hero-Zero in <2 min | onboarding speed | recipes as *editable starting points* that **decompile into blocks**, never black boxes (4 taps: instrument · time-in · sell · time-out) |
| Express ICT naturally | trader vocabulary | domain blocks ("order block", "FVG") that are pre-composed `SEQUENCE`+`SET` macros — the vocabulary layer maps trader-speak → IR |
| Debug a strategy | trust | step through bars; watch the `phase` and each Condition light up; a "why didn't this fire?" inspector on the graph |
| Visualize execution | trust | replay entries/exits on the chart + the state timeline — **reuse REF-1A Replay/Reflection Workspace**, don't build a new surface |

**Reuse note (CTO):** the debug/visualize surfaces should extend REF-1A (already a typed
narrative timeline of fills/evidence/signals) rather than spawn a parallel viewer; and SB-2
must reconcile its "strategy" with SI-1 + the Decision-Spine Trigger beat (§8.3) before any
schema. SB-2 is a *product-validation UX* doc (wireframe/North-Star driven), consistent with
how DL-1 / MK-1 wireframes were run — not an engine doc.
