# MARKET DOMAIN MODEL

> **Status:** proposed foundation · **Date:** 2026-07-28
> **Scope:** the domain model for every TradeGenome engine — Market Data, Strategy Lab, Replay,
> AI Coach, Market Structure, Liquidity, Options, Global Markets.
>
> Written from a blank sheet. The only retained assumption is that market data arrives from one or
> more providers. No existing table, service or pipeline is preserved or optimised for.
>
> **The test applied to every concept below:**
> *Does this exist in the real financial market, or only because of how we acquire and store data?*
> Concepts that failed this test are named explicitly in §3 rather than quietly dropped.

---

## 1 · Method — walking the market before the software

The model was derived by enumerating what is actually traded and published across five very
different markets, then asking what generalises.

| Venue | A real thing | What it teaches |
|---|---|---|
| NSE cash | `RELIANCE` equity share | A cash-traded instrument with a book and corporate actions |
| NSE | `NIFTY 50` | **Not tradeable.** A computed, published statistic |
| NSE F&O | `NIFTY 28JUL26 FUT` | Cash-settled, derives value from a *published index* |
| NSE F&O | `NIFTY 28JUL26 24000 CE` | European, cash-settled, settles against the **index** |
| MCX | `CRUDEOIL 19AUG26 FUT` | Dated commodity contract, lot in barrels |
| MCX | `CRUDEOIL 19AUG26 CE` | **Settles against the FUTURE, not a spot price** |
| CME | `ESZ6` | Product `ES` → contract `ESZ6`; specs live at product level |
| CME | `ESZ6-ESH7` calendar spread | A *tradeable* instrument with two legs |
| Binance | `BTC/USDT` spot | A **pair** — references two assets, not one underlying |
| Binance | `BTCUSDT` perpetual | No expiry; has a funding rate; settles against a composite index |
| OTC | `EUR/USD` spot | **No venue, no expiry, no exchange.** Still a real instrument |

Three facts from that table break the conventional "underlying → spot/future/option" model, and they
drive everything below:

1. **NIFTY 50 cannot be bought.** It is published, not traded.
2. **An MCX option's underlying is a futures contract**, while an NSE index option's underlying is a
   published number. "Underlying" therefore points at different *kinds* of thing.
3. **EUR/USD and BTC/USDT reference two assets each.** A single `underlying_id` cannot express them.

---

## 2 · Core domain entities

Seven entities. Every one is a term the market itself uses.

### 2.1 Asset

**What it is:** the economic thing that exists independently of any venue — crude oil, gold, the
Indian large-cap equity market, Reliance Industries as a company, the euro, bitcoin.

**Why it exists in the domain:** it is the only stable identity across venues. `GOLD` on MCX and
`GC` on COMEX are the same economic asset expressed as two contracts. Without Asset, every
cross-market question becomes string matching.

**Crucially: Asset is global and venue-free.** It is referenced by instruments, never a parent of them.

| Field | Note |
|---|---|
| `asset_class` | equity · index_basket · commodity · currency · crypto · rate |
| `symbol`, `name` | canonical, venue-independent |
| `issuer` / `country` | nullable — meaningless for crude oil, essential for an equity |

### 2.2 Venue

**What it is:** where a contract trades and clears — NSE, BSE, MCX, NSE-IX, CME, COMEX, Binance, or
`OTC` for interbank forex.

**Why:** it determines counterparty, calendar, clearing and regulation. It is not optional dressing —
the *same* contract spec at two venues is two instruments with different liquidity and hours.

`OTC` is a first-class venue value, not a null. Spot forex has no exchange and the model must say so
positively rather than by absence.

### 2.3 Product (contract series)

**What it is:** a family of contracts sharing one specification — "NIFTY Weekly Options", "CRUDEOIL
Futures", "BTC/USDT Perpetual", "Reliance Equity".

**Why it exists in the domain — and this is the level most models omit:** exchanges publish
**contract specifications** at exactly this level, not per contract. CME publishes specs for `ES`
and lists `ESZ6`, `ESH7`. NSE publishes "Contract Specifications" for NIFTY options and lists ~1,900
strikes. Tick size, lot size, settlement method, exercise style, expiry rule and session hours are
identical for every contract in the family and change per family.

Without Product, those attributes are copied onto ~1,900 instrument rows and drift. With it,
"which contracts should exist?" becomes a derivable rule (weekly Thursdays; monthly last Thursday)
rather than a scraped list.

| Field | Example |
|---|---|
| `kind` | cash · future · option · perpetual · spread |
| `tick_size`, `contract_size` | 0.05 · 75 |
| `settlement` | cash · physical |
| `exercise_style` | european · american · n/a |
| `expiry_rule` | weekly_thursday · monthly_last_thursday · none |
| `session_schedule` | reference to the venue calendar this family trades on |
| `settles_against` | **the reference target** — see §2.5 |

### 2.4 Instrument

**What it is:** one specific, tradeable contract. `NIFTY 28JUL26 24000 CE`. `RELIANCE-EQ`.
`ESZ6`. `BTCUSDT-PERP`. `EUR/USD`.

**The atom of the model.** Every market fact that is *about something* is about an instrument.

| Field | Note |
|---|---|
| `product_id` | inherits the whole spec |
| `expiry_date` | null for cash, equity, spot pairs, perpetuals |
| `strike`, `option_type` | null unless an option |
| `asset_refs` | **one or more** — see §2.6 |
| `listed_on`, `delisted_on` | lifecycle, not deletion |

Instrument identity is **immutable and dated**. `NIFTY 28JUL26 FUT` means one thing forever.

### 2.5 Reference Series

**What it is:** a published or computed value that is *not tradeable* — NIFTY 50, India VIX, the
BTC composite index a perpetual settles against, RBI's USD/INR reference rate, SOFR.

**Why it must be separate from Instrument — the single most important distinction in this model:**

A tradeable instrument has a **book**: bid, ask, depth, trades, volume, and (for derivatives) open
interest. A reference series has **a value and nothing else**.

If NIFTY 50 is modelled as an Instrument, then "instruments have depth and OI" becomes false for a
whole class, and every consumer must null-check its way around it. That is the special-casing this
model exists to eliminate. Separating them makes both statements unconditionally true:

> Every tradeable instrument has a book. Every reference series has a value series. Neither has the other's facts.

This also retires the word **"spot"**, which is an implementation-era term conflating two genuinely
different things:

| "Spot" of… | Actually is |
|---|---|
| RELIANCE | a **tradeable instrument** (the equity) |
| BTC/USDT | a **tradeable instrument** (the spot pair) |
| EUR/USD | a **tradeable instrument** (the OTC pair) |
| NIFTY 50 | a **reference series** (published, untradeable) |

Three of those four have a book. One never can. "Spot" hides that.

### 2.6 Asset Reference (instrument → asset, with a role)

**What it is:** the link from an instrument to the asset(s) it concerns, **with a role**.

**Why a role, and why plural:** a single `underlying_id` cannot express a currency pair.

| Instrument | Asset references |
|---|---|
| `RELIANCE-EQ` | base = Reliance |
| `EUR/USD` | base = EUR, **quote = USD** |
| `BTC/USDT` | base = BTC, quote = USDT |
| `NIFTY 28JUL26 FUT` | base = NIFTY-50 basket |
| `ESZ6-ESH7` spread | leg assets, ordered |

### 2.7 Settlement Reference (what a derivative derives from)

**What it is:** the explicit statement of what a derivative settles against. It is **polymorphic**:
the target is either another **Instrument** or a **Reference Series**.

**Why this is not optional:**

| Contract | Settles against | Kind of target |
|---|---|---|
| `NIFTY 28JUL26 24000 CE` | NIFTY 50 index value | **Reference Series** |
| `CRUDEOIL 19AUG26 CE` | `CRUDEOIL 19AUG26 FUT` | **Instrument** |
| `BTCUSDT-PERP` | Binance BTC composite index | **Reference Series** |
| `RELIANCE 31JUL26 FUT` | Reliance equity (physical delivery) | **Instrument** |

Collapsing these into "the underlying" loses information that is **already load-bearing in pricing**:
an option on a future is Black-76; an option on a cash index is Black-Scholes with a forward. It also
determines expiry alignment and margining. The distinction is real, and it must be modelled.

---

## 3 · Challenges to the proposed model

The proposed model was `Exchange → Segment → Underlying → Instrument`, with the option chain as its
own capture entity. Seven objections, each with a concrete market that breaks it.

### 3.1 Nesting makes an asset venue-local *(fatal for global markets)*

If Underlying sits inside Exchange→Segment, then MCX `GOLD` and COMEX `GC` are two unrelated
underlyings. So are Binance `BTC` and Coinbase `BTC`, and NSE `NIFTY` vs NSE-IX `GIFT NIFTY`.
Cross-market correlation — the reason to onboard global venues at all — degrades to string matching.

**Fix:** Asset is global; Instrument is venue-bound and *references* both.

### 3.2 "Segment" is an NSE administrative term, not a market universal

`nse_cm` / `nse_fo` / `cds` are real Indian clearing divisions, exposed by Indian brokers. CME has
product groups. Binance has none. OTC forex has none. Forcing them into "segments" invents fake
segments — the same modelling error relocated.

**Fix:** Venue + Product. Specs and calendars live where exchanges actually publish them.

### 3.3 "Underlying" does two different jobs

It is used both as a *grouping label* ("all NIFTY things") and a *settlement reference* ("what this
option is priced off"). On MCX those diverge: the option's underlying is a **futures contract**,
while its grouping asset is crude oil.

**Fix:** Asset (grouping) and Settlement Reference (pricing) are separate relationships.

### 3.4 An index is not an instrument

`NIFTY 50` has no bid, no ask, no depth, no OI, and no volume. Modelling it beside `RELIANCE-EQ`
guarantees null columns and consumer-side special-casing.

**Fix:** Reference Series (§2.5).

### 3.5 "Spot / Future / Option" are not levels — they are product kinds

Treating them as storage levels produces the encoding this codebase already suffers
(`contract_expiry=''` meaning spot). "Spot only / Futures only / Perpetual only" then read as
missing levels rather than as what they are: **the set of products that happen to exist**.

**Fix:** `Product.kind`. Sparsity is automatic — a product that doesn't exist has no row.

### 3.6 The Option Chain is an acquisition artefact, not a market entity

This is the proposal's own test turned on itself. Exchanges do not publish "a chain". They publish
quotes and OI **per contract**. Brokers assemble chains because it suits an API response and a UI
screen. If our API returned one strike per call, the concept would never have occurred to us.

What *is* real and worth keeping is **simultaneity** — that these N observations were taken at one
instant, which matters enormously when comparing OI across strikes.

**Fix:** facts belong to option **instruments**; simultaneity is preserved by an **Observation**
(§6.2). The chain becomes a *query*: "all option instruments of product P, expiry E, as observed at
instant T". This is strictly more capable — per-strike OI history ("show me the 24000 CE through the
day") falls out for free, where the chain-shaped model has to be mined for it.

### 3.7 "Current / Next Future" are roles, not instruments

`NIFTY 28JUL26 FUT` is the instrument. "Current" is a *time-varying label* that moves to AUG on
expiry. Modelling it as an instrument produces a price series that silently jumps at every roll,
quietly corrupting any backtest spanning one.

**Fix:** front/next/far are **derived roles** (a function of expiry and as-of date). A continuous
series is a **derived series** with an explicit, re-derivable roll rule.

---

## 4 · Relationships

```
                    ┌──────────────┐
                    │    Asset     │  global · venue-free
                    └──────┬───────┘
                           │ referenced by (role: base | quote | leg)
                           ▼
   ┌─────────┐      ┌──────────────┐      ┌──────────────────┐
   │  Venue  │─────▶│   Product    │─────▶│    Instrument    │
   │ NSE·MCX │lists │ contract spec│ has  │ one contract     │
   │ CME·OTC │      │ tick·lot·exp │ many │ dated·immutable  │
   └─────────┘      └──────┬───────┘      └────────┬─────────┘
                           │ settles_against       │ owns
                           ▼                       ▼
              ┌────────────────────────┐   ┌──────────────────┐
              │ Instrument │ RefSeries │   │   Market Facts   │
              └────────────────────────┘   │ quote·trade·oi·  │
                                           │ bar·settlement   │
              ┌──────────────────┐         └──────────────────┘
              │ Reference Series │──owns──▶ value series (no book)
              │ NIFTY50·VIX·SOFR │
              └──────────────────┘
```

**Reading the diagram:** Asset is referenced, never a parent. Venue lists Products. Product
specifies and instantiates Instruments. Facts hang off Instruments and Reference Series — nowhere else.

---

## 5 · Instrument taxonomy

`Product.kind` is the discriminator. Five values cover every market examined.

| kind | expiry | strike | book | OI | Examples |
|---|---|---|---|---|---|
| `cash` | — | — | ✅ | — | RELIANCE-EQ · BTC/USDT · EUR/USD |
| `future` | ✅ | — | ✅ | ✅ | NIFTY 28JUL26 FUT · ESZ6 · GOLD 05AUG26 |
| `option` | ✅ | ✅ | ✅ | ✅ | NIFTY 24000 CE · CRUDEOIL 6000 PE |
| `perpetual` | — | — | ✅ | ✅ | BTCUSDT-PERP (+ funding-rate series) |
| `spread` | ✅ | — | ✅ | ✅ | ESZ6-ESH7 calendar |

Note `cash` covers equity, crypto spot pair and OTC forex pair **without special-casing**: all three
are simply tradeable contracts with no expiry. Their differences (venue, settlement, asset roles)
are expressed by fields already present, not by new types.

`perpetual` is not a special case of future — it genuinely has no expiry and carries a funding rate.
Modelling it as "a future with null expiry" would make expiry-null mean two things.

---

## 6 · Market facts and ownership

### 6.1 The ownership rule

> **A fact belongs to exactly one entity: the thing the fact is about.**

That single rule is what the current implementation violates (a future's open interest stored on an
option-chain snapshot), and it is sufficient to prevent the whole class of error.

| Fact | Owner | Applies to |
|---|---|---|
| Quote (ltp, bid, ask) | Instrument | all tradeable |
| Depth (book levels) | Instrument | all tradeable |
| Trade print | Instrument | all tradeable, where the venue publishes it |
| Volume | Instrument | all tradeable |
| **Open interest** | Instrument | **derivatives only** — future, option, perpetual |
| Bar / OHLCV | Instrument | all tradeable, per granularity |
| Circuit / price band | Instrument | where the venue imposes one |
| Settlement price | Instrument | dated contracts, once per session |
| Funding rate | Reference Series | perpetuals |
| **Index / benchmark value** | **Reference Series** | never an instrument |
| Corporate action | Asset (applied to instruments) | equities |
| Expiry / roll | Instrument lifecycle | dated contracts |

### 6.2 Observation — provenance, not market structure

An **Observation** records that a set of facts was received together, from one provider, at one
instant. It is honestly labelled as *provenance*: it exists because we acquire data, not because the
market has batches.

It earns its place for one reason: **simultaneity is a genuine analytical property**. Comparing open
interest across 400 strikes is only valid if they were observed together. The observation id makes
that guarantee explicit and queryable, instead of inferring it from timestamp proximity.

| Field | Note |
|---|---|
| `provider`, `received_at`, `venue_time` | provenance + latency |
| `scope` | what was requested (product+expiry, instrument set) |
| `completeness` | observed vs expected members |

Every fact carries `observation_id`.

### 6.3 Time

Every fact instant is **UTC**, stored in a type that does not reinterpret itself by session timezone.
Local market time is a presentation concern derived from the venue.

Two distinct instants are recorded and never conflated: **venue time** (when it happened in the
market) and **received time** (when we learned of it). Their difference is latency, which is a
data-quality signal.

---

## 7 · Option chain model

The chain is a **projection**, not a stored entity:

```
chain(product, expiry, at T) =
    all instruments where product = P and expiry = E
    joined to their latest fact at or before T
    from a single observation where simultaneity is required
```

**What this buys, concretely:**

| Question | Chain-as-entity | Chain-as-projection |
|---|---|---|
| Board right now | direct read | direct read |
| 24000 CE's OI through the day | mine the cross-section | direct instrument read |
| When did the 24000 CE become the max-OI strike | reconstruct per snapshot | direct |
| Greeks per leg over time | not addressable | direct |
| Was this board simultaneous? | assumed | **guaranteed by observation** |

The acquisition call still returns a whole board in one response — nothing about that changes. What
changes is that the response is **unpacked into per-instrument facts sharing one observation id**,
rather than stored in the shape the API happened to use.

---

## 8 · Provider abstraction

Providers are an **infrastructure concern that must not appear in the domain**.

```
Provider ──▶ ProviderInstrumentMap ──▶ Instrument
   │            (token · symbol · segment · venue-code)
   └──▶ Observation ──▶ Facts
```

**Rules:**

1. **Broker symbology exists in exactly one place** — `ProviderInstrumentMap`. Never in domain logic,
   queries, or config.
2. **No domain concept may be named after a provider**, nor branch on one.
3. **Providers are interchangeable per fact type.** SmartAPI may supply bars while Kotak supplies
   depth for the same instrument. Precedence is policy (§9), expressed as configuration.
4. **Disagreement is expected and resolved by grade**, not by last-write-wins. An exchange settlement
   price outranks a broker's last traded price; a live tick outranks a repaired bar.
5. **Provider capability is data**, not code: which fact types a provider can supply, for which
   venues, at what depth and cadence.

Adding Dhan or Upstox is: one adapter + mapping rows. No domain change.

---

## 9 · Collection policy

**Named honestly: this is not a market concept.** The market does not care what we collect. It is
operational policy, and it is kept rigorously separate from market truth.

It exists because of one hard constraint: **identity is cheap, collection is not.**

> NIFTY alone lists ~1,900 option contracts across four weekly expiries. Indian F&O across a
> reasonable watch set is >100,000 instruments. Every instrument should have an **identity**.
> Almost none should have a tick-by-tick **fact stream**.

**Collection Policy** binds `(instrument or product) × fact type` to a cadence, history depth,
retention and provider precedence.

| Aspect | Example |
|---|---|
| scope | product-level ("all NIFTY weekly options") or instrument-level |
| fact types | bars@1m · quotes@1m · depth@5m · oi@1m |
| history depth | 5 years · forward-only |
| retention | permanent · fine-for-90d-then-aggregate |
| provider precedence | ordered list per fact type |

**Prospective-only facts.** Some facts cannot be acquired retroactively at any price — intraday open
interest, market depth, and per-contract history for expired derivatives (broker scrip masters drop
expired tokens). The policy must mark these, because for them *not collecting today is a permanent
loss*, whereas for bars it is merely a backfill.

---

## 10 · Derived facts

Anything computed from base facts. **Never a source of truth; always reproducible; always disposable.**

| Derived | From | Note |
|---|---|---|
| Higher-timeframe bars | 1-minute bars | 1m is the SSOT; never hand-maintained |
| Continuous series | dated contracts + roll rule | re-derivable when the rule changes |
| front / next / far | expiry + as-of date | a role, never stored as identity |
| Greeks, IV | option quote + reference value + rate | model-versioned |
| Basis | future quote − reference value | trivially derived; never stored |
| Max pain, PCR, walls | option OI cross-section | must state its reference (index vs future) |
| Structure facts | bars | versioned detector output |
| Breadth | constituent quotes | needs dated constituent membership |
| Adjusted prices | raw prices + corporate actions | **applied on read; raw is never mutated** |

**Every derived fact carries the version of the logic and inputs that produced it**, so a re-tuned
model never silently rewrites history.

---

## 11 · Consumer model

Every engine reads the domain through one contract and never reaches past it.

```
Market Data · Strategy Lab · Replay · AI Coach · Market Structure
Liquidity · Options · Morning Brief · Order Flow · Global Markets
                        │
                        ▼
        ┌───────────────────────────────┐
        │       Domain Read Contract    │
        │  instruments · facts · derived│
        └───────────────────────────────┘
                        │
        ┌───────────────┴───────────────┐
        ▼                               ▼
  Base facts (immutable)        Derived facts (reproducible)
```

**A consumer asks for an instrument and a fact type over a time range.** It never names a provider,
never sees a broker token, never branches on venue, and never distinguishes "spot" from "future" —
it asks for the instrument it means.

Consequences worth stating:

- **Replay** asks for facts as-of an instant. Because facts carry venue time and observation, replay
  is reconstruction, not approximation.
- **Strategy Lab** asks for a *research series* (continuous or cash) while execution-linked analysis
  asks for the **actual contract traded**. The model expresses both; the consumer chooses.
- **Market Structure** consumes option instrument facts sharing an observation — the chain projection.
- **Global Markets** is not a separate engine. It is the same consumers reading instruments whose
  venue happens to be COMEX or Binance.

---

## 12 · Domain invariants

Rules that must never be violated. Each maps to a real failure already observed or clearly foreseeable.

1. **A fact belongs to exactly one entity — the thing it is about.** No fact is stored on a
   convenient neighbour.
2. **Every fact instant is UTC**, in a representation that cannot be reinterpreted by a session
   timezone. Local time is derived for display only.
3. **Instrument identity is immutable and dated.** Roles (front month, ATM) are derived, never stored
   as identity.
4. **Provider identity never escapes the provider plane.** No domain entity, field or query names a
   broker.
5. **Reference series never carry book facts; tradeable instruments never carry a published value
   they do not have.** Capability follows from product kind.
6. **A derivative's settlement reference is explicit** — an instrument or a reference series, never
   implied.
7. **Derived facts are reproducible** from base facts plus a recorded version, and may be discarded
   and rebuilt at any time.
8. **Raw prices are never mutated.** Corporate-action adjustment is applied on read from a dated
   factor set.
9. **Simultaneity is recorded, never inferred.** Cross-instrument comparison requires a shared
   observation.
10. **Sparsity is normal.** The absence of a product is not a gap, an error, or a null to fill.
11. **No entity may exist because a provider's response shape requires it.** If the API changed
    tomorrow and the concept would vanish, it is not domain.

---

## 13 · The model tested against every required shape

No special cases. Each row is expressed with the same seven entities.

| Shape | Worked example |
|---|---|
| **Spot only** | Asset `Reliance` → NSE → Product `equity` → `RELIANCE-EQ`. No derivatives, no reference series |
| **Futures only** | Asset `Natural Gas` → MCX → Product `futures` → dated contracts. **No cash instrument exists** |
| **Options only** | Product `option` settling against a Reference Series, with no listed future |
| **Spot + Futures** | Asset `Reliance` → two products at NSE; future settles against the equity **instrument** |
| **Spot + Futures + Options** | Asset `NIFTY-50 basket`; `NIFTY 50` is a **Reference Series**; futures and options settle against it |
| **Futures + Options** | Asset `Crude oil` → MCX; the option settles against the **futures instrument** — expressible only because §2.7 is polymorphic |
| **Spot + Perpetual** | Asset `BTC`+`USDT` → Binance → `BTC/USDT` (cash) and `BTCUSDT-PERP`; funding rate is a Reference Series |
| **Perpetual only** | An exchange listing only the perpetual. Nothing missing — the other products simply don't exist |
| **Forex** | Assets `EUR`,`USD` → Venue `OTC` → Product `cash` → `EUR/USD` with base+quote asset roles |
| **Cross-venue** | Asset `Gold` → MCX `GOLD 05AUG26` **and** COMEX `GCQ6`. One asset, two venues, correlation available by construction |
| **Global index** | Asset `S&P 500 basket`; `SPX` is a Reference Series; CME lists Product `ES`; `ESZ6` is an instrument |

---

## 14 · What this model deliberately does not contain

Named so their absence is a decision, not an oversight:

- **"Spot"** — replaced by cash instrument *or* reference series (§2.5)
- **"Segment"** — an Indian administrative term; replaced by Venue + Product (§3.2)
- **"Option chain" as an entity** — a projection (§7)
- **"Current / next future" as instruments** — derived roles (§3.7)
- **"Capture" / "sync" / "feed"** — acquisition vocabulary, not domain; lives in the provider plane
- **A separate global-markets model** — global venues are ordinary Venue rows

---

## 15 · Open questions for decision

1. **Multi-leg instruments.** CME calendar spreads are directly tradeable. The model admits them via
   `kind=spread` with ordered legs, but leg semantics are unspecified. Defer until a spread is
   actually traded — the model does not preclude it.
2. **Trade prints with aggressor side.** Modelled as an instrument fact, but **no Indian broker
   supplies a true trade tape**. Order-flow consumers will receive inferred, not observed, delta
   until a vendor is licensed. This is a sourcing limit, not a model limit — but scope must respect it.
3. **Reference-series granularity.** Index values arrive as ticks or as bars depending on provider.
   Whether to model reference values as a value series or reuse the bar structure is an open call.
4. **Asset identity across corporate events.** When a company demerges, does the asset split? Affects
   long-horizon equity history. Needs a rule before equities are onboarded at scale.
