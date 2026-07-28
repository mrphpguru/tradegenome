# Market Domain Model — Final Architecture Sign-off

> **Date:** 2026-07-28 · **Subject:** the model as revised by `MARKET_DOMAIN_MODEL_SIGNOFF.md`
> **Posture:** adversarial. Approve or reject.
>
> **Outcome: 0 reversals · 3 blocking additions · 4 recorded gaps · 9 approvals.**
>
> **The meaningful signal:** the previous review produced *reversals* (Reference Series, Option
> Chain). This one produces *additions*. When successive adversarial reviews stop overturning
> decisions and start filling gaps, the foundation has converged. That is the strongest evidence
> available that the model is ready to freeze.

---

## 0 · Verdict summary

| # | Decision | Verdict |
|---|---|---|
| F1 | **Market Services layer** | ⚠ **Add — blocking.** Real, missing, and Replay breaks without it |
| F2 | **`kind` alone as the discriminator** | ⚠ **Revise — blocking.** Needs capabilities alongside taxonomy |
| F3 | Three-tier structure (Core → Read → App) | ⚠ Revise — six concerns, and Providers are peripheral, not basal |
| F4 | **Market Domain boundary** | ⚠ **State explicitly — blocking.** Undefined today |
| F5 | Watchlist as a market read model | ❌ Reject — it is user state, not market state |
| F6 | Instrument as universal atom | ✅ Approve |
| F7 | One fact, one owner | ✅ Approve |
| F8 | Asset global / venue-free | ✅ Approve |
| F9 | Settlement Reference explicit, non-polymorphic | ✅ Approve |
| F10 | Option Chain as first-class Read Model | ✅ Approve |
| F11 | Product as Reference Data | ✅ Approve |
| F12 | Identity universal, collection by policy | ✅ Approve |
| F13 | Observation scoped to cross-sectional facts | ✅ Approve |
| F14 | Derived facts versioned and disposable | ✅ Approve |
| F15 | **Event / push semantics** | ⚠ Record — non-blocking, decide before Alerts |

---

## 1 · F1 — Market Services: the layer is real. Add it.

### The concepts are not homogeneous — sort them first

The listed concepts do not all belong in one place. Sorting them is the first useful act:

| Concept | Actually is |
|---|---|
| Trading calendar | **Reference Data** — rows, not behaviour. Already classified. Not a service |
| Session resolution | Service — function of (venue, calendar, instant) |
| Front / next / far month | Service — returns an **Instrument** |
| Nearest expiry · weekly vs monthly | Service — function of (product, calendar, as-of) |
| ATM strike · ITM / OTM | Service — function of (instrument set, reference price) |
| Continuous contract construction | Service that **produces a Projection** |
| Contract rolling | Service — the rule; the output is a Projection |
| Corporate action adjustment | Service — applied on read over raw facts |

So: one item was misfiled as a service (calendar), two produce projections, the rest are pure
functions returning domain types.

### Why they cannot live in applications

We have already run this experiment and lost. Three chain-capture providers each implemented spot
resolution independently; one had wrong symbology; NIFTY, BANKNIFTY and SENSEX carried a null spot
for an entire session while the same number was being fetched correctly two rows away.

**"Front month" is the same shape of risk, with worse consequences.** If Market Structure, Strategy
Lab, Option Structure and Morning Brief each resolve it, they will disagree at exactly the moment it
matters — expiry week — and every downstream number will be quietly inconsistent. Shared market
intelligence must be shared, or it drifts.

### Why they are not Read Models

A read model answers a trader's question. `OptionChain` is a thing a trader asks for. **"Front-month
resolution" is not a question — it is the rule behind one.** Read models *consume* these services;
they are not the same layer.

### Placement — inside the domain, not above it

These encode market rules (expiry conventions, roll rules, moneyness). That is domain knowledge.
In DDD terms they are **Domain Services**: behaviour that belongs to no single entity.

They sit **within the Market Domain boundary**, above Core Entities, below Read Models. Read Models
are built *from* Core + Market Services. Applications may call them directly but must never
reimplement them.

### Two invariants that make the layer safe — and one is critical

> **MS-1 · Market Services are pure.** Deterministic functions of (Core Domain + Reference Data +
> as-of). No I/O, no provider access, no user state, no persistence.

> **MS-2 · Every Market Service takes an explicit `as_of`. None reads the clock.**

**MS-2 is the one that would have cost years.** "Front month" on 2026-07-27 is JUL; on 2026-07-29 it
is AUG. A service that reads `now()` internally is correct in production and **silently wrong in
Replay, in every backtest, and in every historical analysis**. Because it would still return
*plausible* answers, the defect would not surface as an error — it would surface as strategies that
backtest well and fail live.

This is the single most valuable finding in this review. Any service that reads the clock is a latent
correctness bug in every historical consumer.

**Verdict: ⚠ Add — blocking.**

---

## 2 · F2 — Taxonomy *and* capability. Both.

### The challenge is well-founded

`kind` alone is insufficient, and the reason is extensibility arithmetic:

> A `kind` switch is a **closed set**. Adding `bond` touches every switch in the platform.
> A capability check is **open**. Adding `has_coupon` touches only the consumers that care.

Over ten years with ETFs, bonds, mutual funds, crypto, forex, rates and asset classes not yet
invented, that difference compounds into the dominant maintenance cost.

### But capability alone is worse

Capabilities lose meaning. `has_oi + has_expiry + has_strike` does not tell you the thing is an
option, and option-ness determines the **pricing model** (Black-76 for options on futures,
Black-Scholes with a forward for index options — a distinction already load-bearing in this
codebase). Reconstructing taxonomy from capability bits is strictly worse than keeping taxonomy.

### Recommendation: both, with a rule about which is used where

| Use `kind` for | Use `capability` for |
|---|---|
| Pricing-model selection | "Can I ask for depth / OI / coupon?" |
| Expiry & settlement semantics | Fact-stream availability |
| Display, grouping, taxonomy | Strategy-compiler validation |
| Structural validation (an option must have a strike) | Screener/scanner filtering |

> **CAP-1 · Engines branch on capability, never on `kind`.**
> `kind` is for meaning; capability is for access.

### Two properties that make capabilities correct

1. **Capability is derived from `kind` + Product + Venue — not from `kind` alone.** A future has OI
   on NSE; a venue that publishes no OI yields a future without that capability. Capability is a
   property of *this instrument at this venue*, which `kind` cannot express.

2. **Capability is declared, not discovered.** A consumer that infers "no depth" from an empty query
   cannot distinguish *"this instrument never has depth"* from *"we haven't collected it"* from
   *"the feed is down"*. Three different situations, three different responses.

That yields a clean three-way separation the platform currently lacks:

| Question | Answered by |
|---|---|
| *Can* this instrument have depth? | **Capability** (market truth) |
| *Do* we collect its depth? | **Collection Policy** (our choice) |
| *Did* we actually receive it? | **Fact presence + Observation** (reality) |

Conflating these is how "NIFTY has no spot" looked identical to "spot capture is broken" for a full
session.

**Verdict: ⚠ Revise — blocking.**

---

## 3 · F3 — Dependency architecture

The proposed linear stack is close but wrong in one important way: **it places Providers at the
bottom, which implies Core depends on them.** It does not, and must never. Providers are a
peripheral adapter, not a foundation.

```
                        ┌──────────────────────────────┐
                        │       APPLICATIONS           │
                        │  UI · API · Agents · Spine   │
                        └──────────────┬───────────────┘
                                       ▼
                        ┌──────────────────────────────┐
                        │        READ MODELS           │
                        │ OptionChain · OrderBook      │
                        │ LatestState · Breadth · Heat │
                        └──────────────┬───────────────┘
                                       ▼
                        ┌──────────────────────────────┐
                        │      MARKET SERVICES         │  pure · as-of
                        │ frontMonth · ATM · roll ·    │
                        │ session · adjust · moneyness │
                        └──────────────┬───────────────┘
                                       ▼
   ┌───────────────┐     ┌──────────────────────────────┐
   │ ACQUISITION   │────▶│        CORE DOMAIN           │
   │ Observation   │write│ Asset · Instrument · Fact ·  │
   │ ProviderMap   │     │ SettlementRef · AssetRef     │
   └───────┬───────┘     └──────────────┬───────────────┘
           │                            ▼
           ▼                 ┌──────────────────────────┐
   ┌───────────────┐         │     REFERENCE DATA       │
   │  PROVIDERS    │         │ Venue · Product ·        │
   │ SmartAPI·Kotak│         │ Calendar · CorpActions   │
   │ Fyers · Dhan  │         └──────────────────────────┘
   └───────┬───────┘
           ▼
   ┌───────────────┐
   │INFRASTRUCTURE │  persistence · transport · scheduling
   └───────────────┘
```

**The Core is the centre, not the base.** Acquisition writes into it; nothing in the Core knows
acquisition exists.

| Layer | Responsibility | May depend on | Must never depend on |
|---|---|---|---|
| **Applications** | user intent, composition across contexts | Read Models, Market Services | Core internals, Providers, Infrastructure |
| **Read Models** | trader-facing shapes | Market Services, Core, Reference | Applications, Providers, Acquisition |
| **Market Services** | reusable market rules | Core, Reference | Read Models, Applications, Providers, **the clock**, **I/O** |
| **Core Domain** | what exists and what happened | Reference Data only | **everything above and outward** |
| **Reference Data** | venue, spec, calendar, actions | — | everything |
| **Acquisition** | observations → facts | Core, Reference, Providers | Read Models, Applications |
| **Providers** | broker adapters + symbology | Infrastructure | Core, Read Models, Applications |
| **Infrastructure** | persistence, transport | — | domain concepts |

### The four boundary guarantees, verified

| Guarantee | Enforced by |
|---|---|
| Core depends on nothing above it | Core references only Reference Data |
| Read Models never leak into Core | Core has no chain, no watchlist, no "latest" |
| Application logic never pollutes Core | Core holds no user, no preference, no intent |
| Provider concepts never escape infrastructure | Symbology exists only in ProviderInstrumentMap |

**Verdict: ⚠ Revise — six concerns, Providers peripheral.**

---

## 4 · F4 · F5 — The Market Domain boundary

This was correctly identified as the most important question. **The boundary is currently undefined,
and an undefined boundary is how a domain becomes the whole application.**

### Inside the Market Domain

Asset · Instrument · Market Fact · Settlement Reference · Asset Reference · Venue · Product ·
Trading Calendar · Corporate Actions · Market Services · market Read Models (OptionChain, OrderBook,
LatestState, Breadth, Sector, HeatMap).

**The test:** *is it true regardless of who is looking?* NIFTY's open interest is true for everyone.
My position in NIFTY is not.

### Outside — separate bounded contexts

| Context | Owns | Relationship to Market Domain |
|---|---|---|
| **Trading / Execution** | Orders, Fills, Executions | references Instrument by id |
| **Portfolio** | Holdings, P&L, allocation | Instrument + LatestState for MTM |
| **Risk** | Exposure, margin, portfolio greeks | Instrument + Product specs + projections |
| **Strategy** | Strategy, versions, compiler, backtests | Instrument + facts + Market Services |
| **Journal / Reflection** | entries, reviews, evidence | Execution ids, not market data |
| **Behavioral Analytics** | patterns over *the user's own* executions | Execution context, Instrument for labels |
| **AI Coach** | coaching over several contexts | composes; owns none |
| **Identity / Preferences** | user, settings, **watchlists** | holds instrument references |

### F5 — Watchlist is user state. Rejected from the Market Domain.

I placed Watchlist among market read models in the previous review. **That was wrong.** A watchlist is
*mine*. It fails the who-is-looking test outright. It belongs to the Identity/Preferences context and
holds instrument references.

The distinction is not pedantic: if Watchlist sits inside the Market Domain, the Market Domain
acquires a user, and once it has a user there is no principled line left. **This is precisely how a
market domain becomes the whole application.**

`Breadth`, `HeatMap` and `Sector` remain market read models — they are true for everyone. "Heat map
**of my watchlist**" is an application-layer composition across two contexts, not a market concept.

### The interaction rules

> **B-1** The Market Domain is **upstream**. Every other context depends on it; it depends on none.
> **B-2** Other contexts reference market things by **Instrument id only** — never by embedded copy,
> never by symbol string.
> **B-3** Cross-context composition happens in **Applications**, never inside the Market Domain.
> **B-4** **The Market Domain must never learn about a user.** No user id, no account, no preference,
> no permission. This is the guard rail; everything else follows from it.

The Decision Spine (Day → Focus → Trust → Trigger → Self) is product composition and lives in
Applications — it must not leak downward.

**Verdict: ⚠ State explicitly — blocking. F5 ❌ Reject.**

---

## 5 · Subsystem validation

`Core` = entities consumed · `MS` = Market Services · `RM` = Read Models

| Subsystem | Core | MS | RM | Exception |
|---|---|---|---|---|
| Market Data | Instrument, Fact | session, calendar | — | — |
| **Replay** | Instrument, Fact (as-of) | frontMonth, adjust, session — **all as-of** | OptionChain, LatestState | **stress-tests MS-2** |
| Strategy Lab | Instrument, Asset, Fact | continuous, roll, frontMonth, ATM | bars, OptionChain | research vs execution series |
| **Strategy Compiler** | Instrument refs | vocabulary of services | OptionChain | **needs declared capability to validate** |
| Market Structure | Instrument, Fact | continuous, session | — | — |
| Liquidity | Instrument, Fact | session | OrderBook, LatestState | `has_depth` capability |
| **Option Structure** | option Instruments, SettlementRef | ATM, ITM/OTM, nearest expiry, weekly/monthly | **OptionChain** | heaviest MS consumer — validates the layer |
| Behavioral Analytics | Instrument (labels) | — | — | mostly **Execution context** |
| AI Coach | — | — | many | composes contexts |
| Morning Brief | Instrument | frontMonth | Breadth, LatestState, OptionChain, HeatMap | — |
| Scanner | Instrument | ATM, frontMonth | **LatestState** | capability-based filtering |
| **Alerts** | Fact arrival | — | LatestState | **needs push semantics → F15** |
| Portfolio | Instrument | — | LatestState | Portfolio context |
| **Risk** | Instrument, SettlementRef, Product | greeks, adjust | LatestState | **spread leg decomposition — gap** |
| Execution | Instrument, Product | session, tradeable capability | LatestState | Trading context |
| Research | all | all | all | — |
| **Future AI agents** | — | — | named RMs + MS | benefits most from a **small, stable, named** vocabulary |

**Two subsystems justify the additions.** Option Structure alone would require Market Services;
Strategy Compiler alone would require declared capabilities. Neither is a hypothetical.

**One structural exception found:** Alerts (see F15). Two recorded gaps: spread legs, order-flow
sourcing.

---

## 6 · F15 — The model is entirely pull-shaped

**The gap:** every layer above answers *questions asked*. Nothing expresses *"tell me when"*.

Alerts, live Market Structure signals, real-time risk breaches and future autonomous agents are all
push-shaped. With no domain concept for it, each will bolt on its own polling loop over
`LatestState` — which works at ten instruments and collapses at ten thousand.

**Not blocking**, because a natural hook already exists: an **Observation** is precisely "new facts
arrived, here is what changed". Promoting it to a domain event is additive, not structural.

**Decide before Alerts is built, not after.**

---

## 7 · Trade-off: purity vs usability — the Chief Architect's position

Three places where the two diverge. In all three I choose usability, and I want the reasoning on record.

| Decision | Pure | Chosen | Why |
|---|---|---|---|
| Index as Instrument | separate Reference Series | `kind = index` | Purity taxed four of eight engines with a union type. Every broker and every trader already calls it an instrument |
| Option Chain | a projection only | first-class Read Model | Purity was *correct about storage* and *wrong about the domain*. Traders, brokers and strategies all think in chains |
| kind + capability | one discriminator | both | Purity says one classification axis. Reality has two questions — *what is it* and *what can I ask of it* — and they have different answers |

> **The principle:** a domain model is not judged by how accurately it describes the market. It is
> judged by whether the systems built on it become simpler. Purity that every engine pays for at
> every call site is not purity — it is a tax collected forever.

Where purity *was* kept, it was kept because it makes consumers simpler, not despite it: one fact one
owner, explicit settlement references, as-of purity in services, and the user-free Market Domain.

---

## 8 · Recorded gaps — accepted, not solved

| Gap | Impact | When it must be resolved |
|---|---|---|
| **Bond cashflow schedules** | coupons, accrual, day-count are a fact *type* the model lacks | before any fixed-income work |
| **Spread leg semantics** | Risk cannot decompose a multi-leg position | before the first spread is traded |
| **Order-flow tape** | no Indian broker supplies aggressor-tagged trades | before Order Flow Engine is scoped |
| **Push / event semantics** (F15) | Alerts and agents will each invent polling | before Alerts is built |

All four are **additive**. None requires revisiting Core.

---

## 9 · Sign-off

### Would I freeze this architecture and allow implementation to begin?

## **Yes — conditional on three additions.**

**Blocking, all additive:**

1. **Market Services layer**, with invariants MS-1 (pure) and MS-2 (explicit as-of, never the clock).
2. **Capability model alongside `kind`**, with CAP-1 (engines branch on capability), capability
   derived from kind + product + venue, and the three-way separation of *can* / *do we collect* /
   *did we receive*.
3. **Bounded-context boundary stated explicitly**, with B-1…B-4 and Watchlist moved out.

### Why I believe this foundation holds for ten years

**The convergence evidence.** Three adversarial reviews. The first produced a new model; the second
produced two reversals; this one produced zero. When successive hostile reviews stop overturning
decisions and start filling gaps, the structure has converged. Nothing in this review required
revisiting Asset, Instrument, Market Fact, ownership, or the boundary between market truth and
derived truth.

**The core is small and market-true.** Four entities and two relationships. Everything volatile —
trader concepts, engine logic, provider quirks, collection choices — lives above or outside it.
Products change, engines change, providers change, traders' mental models change. Assets,
instruments and facts do not.

**Extension is additive by construction.** Every future need identified — bonds, spreads, order flow,
push semantics, new venues, new asset classes — lands as a new capability, a new service, a new read
model or a new provider adapter. **None requires changing Core.** That is the actual test of a
foundation, and it passes.

**The failure modes are known and guarded.** The three ways this could rot are: the Market Domain
acquiring a user (guarded by B-4), engines reimplementing market rules (guarded by Market Services),
and provider symbology leaking (guarded by the single-mapping rule). Each has a named invariant, and
each is testable.

**What would force a redesign?** Only a fact type that belongs to no instrument and no asset — I
could not construct one across equities, indices, commodities, forex, crypto, rates or fixed income.
Bonds came closest and are an additive extension, not a contradiction.

### The honest caveat

Freezing the *model* is not freezing the *implementation*. This model says nothing about storage
engines, partitioning, or how 15 million strike rows are physically held. Those decisions remain
open and will be genuinely hard — but they are decisions the model permits us to defer, which is
precisely what a good foundation is for.

**Recommendation: apply the three additions, then freeze.**
