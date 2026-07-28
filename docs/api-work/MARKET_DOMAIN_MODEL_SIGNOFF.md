# Market Domain Model — Architecture Sign-off Review

> **Date:** 2026-07-28 · **Subject:** `MARKET_DOMAIN_MODEL.md`
> **Posture:** adversarial. The document under review is treated as a third-party submission to be
> rejected if weak. Consistency with it is worth nothing; correctness is worth everything.
>
> **Outcome: 2 reversals, 4 revisions, 7 approvals.** The model is sound in its spine and wrong in
> two places, both of which I introduced and both of which fail the consumer test rather than the
> theory test.

---

## 0 · Verdict summary

| # | Decision | Verdict |
|---|---|---|
| D1 | Asset is global and venue-free | ✅ Approve |
| D2 | Instrument is the atom; facts hang off it | ✅ Approve |
| D3 | **Reference Series as a separate entity** | ❌ **Reject — collapse into Instrument** |
| D4 | **Product as a Core Domain entity** | ⚠ Revise — reclassify as Reference Data |
| D5 | **Option Chain as projection only** | ⚠ Revise — storage right, status wrong |
| D6 | Venue includes `OTC` as a first-class value | ✅ Approve |
| D7 | Settlement Reference is explicit | ✅ Approve — and now non-polymorphic (see D3) |
| D8 | One fact, one owner | ✅ Approve — strongest rule in the model |
| D9 | Observation for simultaneity | ⚠ Revise — scope it, don't universalise it |
| D10 | Identity universal, collection by policy | ✅ Approve |
| D11 | front/next as derived roles | ✅ Approve |
| D12 | Derived facts versioned and disposable | ✅ Approve |
| D13 | **Single-layer domain** | ⚠ Revise — the domain needs Core + Read Model layers |
| D14 | Product kinds cover all markets | ⚠ Revise — bonds need a cashflow extension |

---

## 1 · D3 — Reference Series: REJECTED (my own design)

This was the document's headline decision. It does not survive consumer validation.

### The argument I made

NIFTY 50 has no bid, ask, depth, OI or volume. Modelling it beside `RELIANCE-EQ` makes "instruments
have a book" false for a whole class. Therefore: a separate entity.

### Why it's wrong

**The premise is right. The conclusion doesn't follow.**

Exchanges publish index **OHLC**. NSE publishes NIFTY 50 open/high/low/close per interval. So a
"reference series" has *bars* — the single most-consumed fact type in the platform. The actual
difference between an index and an equity is narrower than I claimed: **both have bars; only one has
a book.**

And we already have a mechanism for exactly that. Equities have no open interest. Options have no
dividend. Perpetuals have no expiry. **Sparse capability by `kind` is already the model's answer to
"different things carry different facts."** Reference Series introduces a *second, parallel
mechanism* for the same problem.

> Two mechanisms for one concept is worse than one mechanism applied consistently.
> Reference Series is not the elimination of a special case. It *is* the special case.

### Consumer-by-consumer validation (as requested — practical, not theoretical)

| Engine | What it asks for | Two entities | One entity |
|---|---|---|---|
| **Market Structure** | bars for NIFTY, RELIANCE, GOLD FUT | **Union type.** Must branch to fetch bars from either shape | one call |
| **Liquidity** | depth, book, spread | never asks an index — its universe is tradeable by construction | same |
| **Replay** | every fact as-of an instant | **Branch.** Timeline assembly handles two shapes | one shape |
| **Strategy Lab** | bars for the research series | **Branch.** NIFTY-index strategies vs equity strategies differ in type | one call |
| **AI Coach** | analytics output | indifferent | indifferent |
| **Behavioral Analytics** | executions → instruments | never an index | same |
| **Morning Brief** | NIFTY level, VIX, breadth, FII/DII | **Union.** Mixed list of both types on one screen | one list |
| **Option Structure** | option facts + settlement reference value | **Polymorphic resolve** — target is either type | one type |

Four of eight engines gain a branch or a union type. **The complexity is relocated, not removed —
precisely the failure the challenge predicted.**

### Three further costs I under-weighted

1. **Polymorphic `settles_against`.** With two entities, a derivative's settlement target is
   `Instrument | ReferenceSeries`. Every consumer resolving it branches. Collapsing makes it a plain
   reference to Instrument — a large, permanent simplification.
2. **Trader mental model.** A trader adds NIFTY to a watchlist beside RELIANCE and charts them
   identically. Two types force every watchlist, chart, alert, screener and scanner to union.
3. **The providers already disagree with me.** SmartAPI carries indices in its scrip master as
   `instrument_type = AMXIDX`; Kotak lists `NIFTY` on `nse_cm`. **Every broker models an index as an
   instrument.** When the market's own data feeds and the trader's mental model both say "instrument",
   insisting otherwise is theory defeating practice.

### Revised design

```
Instrument.kind ∈ cash · future · option · perpetual · spread · index · rate · fund
```

- `index` — NIFTY 50, SENSEX, India VIX, BTC composite. Bars/values, **no book, no OI**.
- `rate` — SOFR, funding rate, RBI USD/INR reference. Value series only.
- **Reference Series is deleted.** `settles_against` → always an `Instrument`.
- One guard survives, and it is correctly placed: **order routing and execution must reject a
  non-tradeable kind.** That is one check at one boundary, not a union type in eight engines.

**Trade-off, stated explicitly:** this is a deliberate loss of taxonomic purity. An index genuinely
is not a tradeable contract, and calling it an Instrument is a mild lie. We accept the lie because it
buys one abstraction across every consumer for ten years. **Purity that every engine must pay for at
every call site is not purity — it is a tax.**

---

## 2 · D4 — Product: REVISE (reclassify, don't remove)

### The question: core domain, or exchange metadata?

Tested against the "who consumes it" bar:

| Engine | Uses Product? | How |
|---|---|---|
| Replay | ❌ | instruments and facts only |
| Market Structure | ❌ | bars only |
| Liquidity | ⚠ indirect | needs tick size / lot size — reads them *through* the instrument |
| AI Coach | ❌ | — |
| Behavioral Analytics | ❌ | — |
| Option Structure | ✅ | weekly vs monthly board identity is a product-level expiry rule |
| Strategy Lab | ✅ | "sell the ATM straddle on NIFTY weeklies" is product-scoped |
| Scanner / Screener | ✅ | "all NIFTY weekly options" is a product-scoped universe |
| Risk / Execution | ⚠ indirect | contract size, settlement method — read through the instrument |

**Finding:** no engine holds a Product *as its subject*. The subject is always an instrument or a set
of instruments. Product appears as (a) a source of inherited attributes and (b) a grouping key.

### Complexity test

*If Product disappeared, what breaks?* Contract-spec consistency (tick/lot/settlement copied onto
~100k instrument rows and drifting), instrument generation ("which contracts should exist" becomes a
scrape rather than a rule), and chain identity. That is **acquisition, reference data and grouping** —
not business logic.

### Verdict

⚠ **Revise the classification, keep the entity.** Product moves from **Core Domain** to
**Reference Data**, alongside Venue and the trading calendar. It remains essential and it remains in
the model — it simply is not something the business domain reasons *about*.

Practical consequence: consumers read specs **through the instrument** (inherited), never by
navigating to a Product. Product is addressed directly only by acquisition, screeners, and chain
identity.

---

## 3 · D5 — Option Chain: REVISE (storage right, status wrong)

### Conceding the point

The challenge is correct and my §7 was too clever by half. I proved a **storage** claim and then
quietly used it to make a **domain** claim. Those are different, and I conflated them.

- Storage: the chain is a projection over per-instrument facts. **This remains ✅ approved** — it is
  strictly more capable (per-strike OI history is a direct read; simultaneity is guaranteed rather
  than assumed).
- Domain: every options trader thinks in chains. Every broker exposes chains. Every options strategy
  consumes a chain. A concept held by every trader, every provider and every consumer **is a domain
  concept**, whatever its storage shape.

### The resolution

The chain is a **first-class Domain Read Model with identity** — `(product, expiry, as-of)`. Traders
say "the 28 Jul chain"; that is an identity, not an ad-hoc query.

The distinction matters practically. As "a query you could write", every engine writes its own and
they drift. As a **named, versioned read model with a stable contract**, every engine gets the same
board with the same simultaneity guarantee.

```
Storage        per-instrument facts + observation id
                          │
Domain API     OptionChain(product, expiry, as-of)   ← first-class, named, versioned
                          │
Consumers      Option Structure · MSC · Strategy Lab · Screener · Replay
```

### The general lesson — and the model's real gap

This exposes something bigger than options. **The document had one layer where it needed two.**

Concepts that fail "is it a storage entity?" but pass "do traders think in it?":

> Option Chain · Order Book · Watchlist · Market Breadth · Sector · Heat Map · Max Pain · PCR ·
> IV Rank · Front Month · Open Positions · Market Depth Ladder

The platform serves traders, not databases. **The trader mental-model test is a genuine second
axis**, and it belongs in the model as the Read Model layer. See D13.

---

## 4 · D13 — The domain needs two layers: REVISE

The single most useful structural change this review produces.

```
┌─────────────────────────────────────────────────────────────┐
│ READ MODEL LAYER  — how traders think                       │
│ OptionChain · OrderBook · Watchlist · Breadth · Sector      │
│ HeatMap · FrontMonth · ContinuousSeries · LatestState       │
│ Named · versioned · stable contracts · no storage of its own│
└─────────────────────────────────────────────────────────────┘
                              ▲  derived from
┌─────────────────────────────────────────────────────────────┐
│ CORE DOMAIN  — what exists in the market                    │
│ Asset · Instrument · Market Fact · Settlement Reference     │
└─────────────────────────────────────────────────────────────┘
```

**Why this resolves the tension:** the Core stays small, market-true and stable for a decade. The
Read Model layer stays close to traders and is free to evolve as the product learns — without
destabilising the foundation. Both tests are honoured, neither corrupts the other.

**One read model I had missed entirely:** `LatestState` — "what is true right now for this universe".
Screeners, alerts, watchlists and heat maps all need it, and it is structurally different from a
time-range read. Naming it now prevents every one of those subsystems inventing its own.

---

## 5 · Full concept classification (as requested)

| Concept | Classification |
|---|---|
| Asset | **Core Domain Entity** |
| Instrument | **Core Domain Entity** |
| Market Fact (quote · trade · OI · bar · settlement · circuit) | **Core Domain Entity** |
| Asset Reference (base/quote/leg roles) | **Core Domain** — relationship |
| Settlement Reference | **Core Domain** — relationship |
| ~~Reference Series~~ | **Deleted** → `Instrument.kind` |
| Venue | Reference Data |
| Product (contract spec) | Reference Data *(was Core)* |
| Trading calendar / session schedule | Reference Data |
| Corporate actions | Reference Data |
| Option Chain | **Read Model** *(was Projection)* |
| Order Book · Watchlist · Breadth · Sector · Heat Map · LatestState | **Read Model** |
| Front / next / far month | Projection |
| Continuous series | Projection |
| Greeks · IV · basis · max pain · PCR · structure facts | Projection |
| Observation | **Acquisition Model** |
| Provider · ProviderInstrumentMap · provider capability | **Provider Model** |
| Collection Policy · retention · precedence · certification | **Operational Policy** |

Nothing remains in Core that no engine reasons about.

---

## 6 · Consumer validation matrix (as requested)

`●` = direct subject · `○` = indirect / inherited · `–` = not used

| Entity | Structure | Liquidity | Options | Replay | Strategy Lab | AI Coach | Behavioral | Morning Brief | Risk/Exec | Scanner |
|---|---|---|---|---|---|---|---|---|---|---|
| **Asset** | ○ | – | ○ | ○ | ● | ● | ○ | ● | ○ | ● |
| **Instrument** | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● |
| **Market Fact** | ● | ● | ● | ● | ● | ○ | ○ | ● | ● | ● |
| **Settlement Ref** | – | – | ● | – | ○ | – | – | – | ● | – |
| Venue | ○ | ○ | ○ | ○ | ○ | – | – | ○ | ● | ○ |
| Product | – | ○ | ● | – | ● | – | – | – | ○ | ● |
| Calendar | ○ | ○ | ○ | ● | ● | – | ○ | ● | ● | ○ |
| Corporate actions | ○ | – | – | ○ | ● | – | ○ | – | ● | – |
| **OptionChain** (RM) | ● | – | ● | ● | ● | – | – | ● | – | ● |
| **LatestState** (RM) | – | ● | ● | – | – | – | – | ● | – | ● |
| Continuous series (P) | ● | – | – | – | ● | – | – | – | – | ○ |
| Front/next role (P) | ○ | ○ | ● | ○ | ● | – | – | ● | ● | ● |
| Observation | ● | ● | ● | ● | – | – | – | – | – | – |
| Collection Policy | – | – | – | – | – | – | – | – | – | – |

**Reading:** `Instrument` is universal — it is correctly the atom. `Asset`, `Settlement Reference`
and `Market Fact` each have real subjects. `Collection Policy` has **no consumer at all**, which
confirms it belongs outside the domain (Operational). `Product` is mostly `○`, confirming D4.

---

## 7 · Complexity test — "if this disappeared, what breaks?"

| Entity | What breaks | Therefore |
|---|---|---|
| Instrument | everything | **Core** |
| Market Fact | everything | **Core** |
| Asset | cross-venue correlation, FX/crypto pairs, grouping | **Core** |
| Settlement Reference | option pricing model selection (Black-76 vs BS), expiry alignment, margin | **Core** |
| Venue | sessions, calendars, time handling | Reference (essential) |
| Product | spec consistency, instrument generation, chain identity | **Reference** — *acquisition + metadata* |
| ~~Reference Series~~ | **nothing** — `kind=index` covers it | **Delete** |
| Observation | cross-strike OI validity | Acquisition (scoped — see D9) |
| Collection Policy | only acquisition | **Operational** |

The test is decisive on both reversals.

---

## 8 · D9 — Observation: REVISE (scope it)

Approved in principle, but I over-applied it. Requiring an `observation_id` join on **every** fact
read is a real cost paid mostly by reads that don't need it — a 5-year daily bar series does not
benefit from batch provenance.

**Revised:** mandatory for **cross-sectional** facts, where simultaneity is the analytical
guarantee — option boards, multi-instrument depth batches, breadth snapshots. Optional for
**longitudinal** facts (bars), where provenance is adequately carried by source + revision.

---

## 9 · D14 — Market coverage validation

| Market | Works? | Notes |
|---|---|---|
| NSE Equity | ✅ | `cash` |
| NSE Index | ✅ | `index` *(post-D3)* |
| NSE Index Options | ✅ | settles against the index instrument |
| MCX Futures | ✅ | `future` |
| MCX Options | ✅ | settles against a **futures instrument** — the D7 payoff |
| CME Futures | ✅ | Product `ES` → `ESZ6` |
| Crypto Spot | ✅ | `cash`, base+quote asset roles |
| Crypto Perpetual | ✅ | `perpetual` + funding rate as `kind=rate` |
| Crypto Options | ✅ | inverse/coin-margined handled by Product contract-size semantics |
| OTC Forex | ✅ | Venue `OTC` |
| ETF | ✅ | `cash`; index tracking is optional metadata, not a settlement reference |
| Interest Rate Futures | ✅ | settles against a `rate` instrument |
| **Mutual Fund** | ⚠ | `fund` kind; daily NAV, no book. Fits — but transacts at NAV, not on a venue. Venue = `OTC`/AMC |
| **Bond** | ❌ **gap** | needs a **cashflow schedule** (coupons, accrual, day-count) and dirty/clean pricing. Not expressible today |
| Calendar Spreads | ⚠ | `spread` with ordered legs; leg semantics under-specified |
| Multi-leg | ⚠ | same |

**Two honest gaps.** Bonds need a genuine extension (cashflow schedules are a fact *type* we don't
have). Spreads need leg semantics specified before the first one is traded. Neither invalidates the
model; both should be recorded as known extensions rather than discovered later.

---

## 10 · Single abstraction test

The abstraction is: **`(instrument | instrument-set) × fact-type × time`**.

| Engine | Fits? | Exception |
|---|---|---|
| Market Structure | ✅ | — |
| Liquidity | ✅ | — |
| Option Structure | ✅ | needs *set* semantics → the OptionChain read model |
| Replay | ✅ | as-of variant of the same call |
| Strategy Lab | ✅ | role-resolved instrument (front month) |
| AI Coach | ✅ | consumes projections |
| Behavioral | ✅ | execution → instrument |
| Morning Brief | ✅ | multi-instrument + projections |
| Scanner / Alerts | ✅ | needs `LatestState` read model |
| Portfolio / Risk / Execution | ⚠ | needs contract specs (inherited ✓) **and leg decomposition for spreads** |
| Order Flow | ⚠ | **data exception, not model** — no Indian broker supplies an aggressor-tagged tape |

**Two exceptions, both named.** Spread leg decomposition is a genuine model gap (§9). Order flow is a
sourcing limit the model correctly expresses but no provider can fill.

---

## 11 · CTO challenge — brutally honest

### Brilliant

- **One fact, one owner.** The strongest rule in the document. It alone prevents the entire class of
  defect found in the audit (a future's OI living on an option snapshot).
- **Settlement Reference as an explicit relationship.** The MCX options-on-futures insight is real,
  usually missed, and already load-bearing in the pricing code.
- **Asset as global and venue-free.** Correct, and the only thing that makes cross-venue correlation
  free rather than a string-matching project.
- **Identity universal, collection by policy.** The single decision that lets this survive contact
  with 100k Indian F&O instruments.
- **Invariant 11** — "no entity may exist because a provider's response shape requires it." A good
  meta-rule that I then partially violated with Reference Series.

### Questionable

- **Reference Series** — elegant theory, fails four of eight consumers. Rejected above.
- **Product as Core** — overstated. Nothing reasons about it.
- **Chain as projection only** — a storage proof used to settle a domain question.
- **Observation everywhere** — right idea, wrong blast radius.

### Would redesign

- Collapse Reference Series (D3).
- Add the Core / Read Model split (D13) — the structural gap that caused the chain error.

### Elegant but unlikely to survive implementation

- **Polymorphic `settles_against`** — resolved by D3, but it is worth naming: polymorphic references
  look clean on a diagram and are unpleasant everywhere else.
- **`kind=spread` with ordered legs** — one line in a table, a genuine subsystem in practice.
- **Asset Reference as a general multi-role collection** — for ~95% of instruments this is
  "base, and nothing else". Keep the shape, resist building machinery for it until FX/crypto volume
  justifies it.

### The honest meta-criticism

**The document argued from the market and validated against the market — but never validated against
its own consumers.** Both reversals came from a test the document never ran. That is the process
lesson: a domain model is only correct if the things that must use it become simpler, not just if it
describes reality accurately.

---

## 12 · Conditions for freeze

Freeze is **recommended** once these are applied:

1. **Delete Reference Series**; add `index`, `rate`, `fund` to `Instrument.kind`; make
   `settles_against` a plain Instrument reference. *(D3 — blocking)*
2. **Reclassify Product** as Reference Data; consumers read specs through the instrument. *(D4)*
3. **Promote Option Chain** to a first-class Domain Read Model with identity `(product, expiry, as-of)`.
   *(D5 — blocking)*
4. **Introduce the Core / Read Model split**; add `LatestState`, `OrderBook`, `Watchlist`, `Breadth`,
   `Sector`, `HeatMap` as named read models. *(D13 — blocking)*
5. **Scope Observation** to cross-sectional facts. *(D9)*
6. **Record known extensions**: bond cashflow schedules; spread leg semantics; order-flow sourcing
   limit. *(D14)*
7. **Add the trader mental-model test** as a second acceptance question alongside the market-reality
   test. *(§3)*

With 1–4 applied, I would sign off. Without 1 and 3, I would not — they are the two decisions a
future team would have to unwind, and unwinding a domain model after engines depend on it is the
expensive failure this review exists to prevent.
