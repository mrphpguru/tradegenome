# Architecture Review — Market Data Domain Model

> **Date:** 2026-07-28 · **Trigger:** owner-called architecture reset. We had begun optimising the
> capture implementation before the domain model was defined.
> **Scope:** the domain model only — no code, no migration detail. Companion to
> `2026-07-27-market-data-warehouse-audit.md` (which audited the *state*; this reviews the *model*).
>
> **Design constraint:** must hold for Indian exchanges (NSE/BSE/MCX/CDS) **and** global venues —
> COMEX/CME, crypto exchanges, OTC forex — without a second architecture.

---

## Q1 · Are we modelling the market, or today's capture implementation?

**We are modelling the capture implementation.** This is not a close call, and there is one piece
of evidence that settles it.

Ask the simplest possible market question: *where does NIFTY JUL FUT's open interest live?*

The answer today is `option_chain_captures.future_oi` — a column on an **option-chain snapshot**.
Which means:
- it exists only for the **front** contract (AUG and SEP have no OI anywhere),
- only when a **chain** was captured (no chain → no future OI),
- at **chain cadence**, not the future's own cadence,
- and it vanishes the moment we stop capturing options on that underlying.

The same column family holds `future_ref`, `future_lower_circuit`, `future_upper_circuit`,
`future_depth`. Every one of those is a **fact about a futures instrument, stored on a different
instrument's snapshot**, for exactly one reason: the chain capture was the only pipeline that
existed, so facts were attached to the pipeline that happened to collect them.

`spot_ref` / `spot_source`, added earlier today, is the same mistake one layer newer — a fact about
the NIFTY *Index* stored on a chain row, because the Index has no row of its own to own it.

Five more symptoms of the same cause:

| Symptom | What it reveals |
|---|---|
| `market_candles` keyed by `(instrument, granularity, source, contract_expiry, ts)` — five strings; `instrument_id` **100% NULL** | Identity is *encoded*, not modelled |
| `contract_expiry = ''` means spot, `'front'` means continuous, a date means per-expiry | An encoding standing in for instrument **kind** |
| Each chain provider implemented `spotExchangeFor()` / `spotInstrumentType()` | Broker symbology leaked into domain logic |
| `config('marketdata.capture.underlyings')` with `opt` / `fut` / `session` keys | A capture *recipe* masquerading as a market model |
| Hardcoded `MarketSession` windows, `InstrumentProfileRegistry`, `LiquidityProfileRegistry` | Per-symbol knowledge that belongs to a venue ruleset |

**The owner's framing is correct: a broker does not serve "spot", "future" and "chain" as special
cases. It serves instruments.** Our model has three special cases and no instruments.

---

## Q2 · Can the Identity Plane be simplified to Underlying → Instrument?

**Almost — and the part that can't be dropped should be *referenced*, not nested.**

The proposed `Exchange → Segment → Underlying → Instrument` is a strict hierarchy. Two problems,
one fatal for the global requirement.

### Problem 1 (fatal): nesting makes an underlying venue-local

If Underlying sits *inside* Exchange→Segment, then GOLD-on-MCX and GOLD-on-COMEX are **two different
underlyings**. So are BTC-on-Binance and BTC-on-Coinbase, and NIFTY-on-NSE vs GIFT-NIFTY-on-NSE-IX.
Cross-market correlation — the entire point of onboarding global venues — becomes a string-matching
exercise between underlyings that the model insists are unrelated.

**An underlying is a global concept. An instrument is venue-bound.** That single inversion is what
makes the model work worldwide:

```
Underlying: GOLD  (asset_class = commodity)
    ├── MCX GOLD 05AUG26 FUT      venue MCX     ruleset mcx_fo
    └── COMEX GC AUG26 FUT        venue COMEX   ruleset cme_fo
```

Same underlying, two venues, correlation for free.

### Problem 2: Exchange/Segment is an Indian shape

Crypto has no "segment" — it has spot / perpetual / dated future, which is instrument **kind**, not
segment. OTC forex has no exchange at all. Force-fitting them creates fake exchanges and fake
segments — the same modelling error in a new place.

What Exchange and Segment are *actually used for* is: session calendar, tick/lot conventions,
expiry & settlement convention, regulatory classification. That is a **ruleset**, and it should be
named as one.

### Recommendation — two axes, not one hierarchy

```
        IDENTITY AXIS                          CONTEXT AXIS
   Underlying  (global concept)          Venue    (NSE, MCX, BINANCE, OTC-FX)
        │  has many                      Ruleset  (session cal, tick/lot, expiry conv.)
        ▼                                      ▲
   Instrument  ───────── references ───────────┘
```

`Instrument` carries: `underlying_id`, `venue_id`, `ruleset_id`, **`kind`**, and the nullable
qualifiers `expiry_date`, `strike`, `option_type`.

`kind` ∈ `INDEX · EQUITY · FUTURE · OPTION · PERPETUAL · SPOT_PAIR` — this is what replaces the
`contract_expiry=''` encoding, and it is what makes the model **sparse by construction**:

| Underlying | Instruments that exist | Instruments that don't |
|---|---|---|
| NIFTY | INDEX, 3 dated FUTUREs, ~1,900 OPTIONs | — |
| RELIANCE | EQUITY, dated FUTUREs, OPTIONs | no INDEX |
| NATURALGAS | dated FUTUREs, OPTIONs | **no spot at all** |
| Small-cap equity | EQUITY | no derivatives |
| BTC | SPOT_PAIR, PERPETUAL, dated FUTUREs | no INDEX |
| EURUSD | SPOT_PAIR | no exchange, no expiry |

No assumption that any level exists. An underlying has whatever instruments exist — because they're
rows, not fields.

### One correction to the owner's list

> "Current Future / Next Future / Monthly Future" as instruments

**Current and Next are roles, not instruments.** `NIFTY 28JUL26 FUT` is the instrument — dated and
immutable. "Current" is a *time-varying label* that points at it and moves to AUG the day it expires.

If "Current Future" is an instrument, its candle series silently jumps at every roll, and every
backtest run across a roll is quietly wrong. So:

| Concept | Modelled as |
|---|---|
| `NIFTY 28JUL26 FUT` | **Instrument** — dated, immutable, its own facts |
| front / next / far | **Derived role** — computed from expiry + as-of date. A view, never stored |
| continuous front-month series | **Derived series** with an explicit, re-derivable `roll_rule` |

This is already the right instinct in `MARKET_DATA_POLICY.md` §1 (Continuous Future is a *derived*
level) and §9 (research vs execution series). Keep it.

---

## Q3 · Which existing work can be reused?

More than expected. **The identity plane was already designed to this model — it was simply never
populated.** `instruments` already carries `kind`, `canonical_key`, `expiry_date`, `strike`,
`option_type`, `roll_rule`, `adjustment`, `first_seen` / `last_seen`. That schema anticipates
almost everything above.

| Asset | Status | Reuse |
|---|---|---|
| `instruments`, `underlyings`, `provider_instrument_map`, `trading_calendar`, `watch_set`, `sync_*`, `data_gaps`, `provider_health_checks` | migrated, **0 rows** | **Keep.** Populate. Generalise `exchanges`/`exchange_segments` → venue + ruleset |
| `instrument_master` — 393,488 provider scrip rows | live, load-bearing | **Keep, demote.** Becomes the provider **staging** plane feeding `provider_instrument_map`. Never read by a product |
| `market_candles` | 76k rows, `ts_utc` correct on prod | **Keep the table.** Needs `instrument_id` NOT NULL + drop the string key (already logged as TD-5) |
| `option_chain_captures` + `_strikes` (15M rows) | live | **Keep as a chain snapshot model** — the owner's call is right (see Q5) |
| `MarketQuoteProvider` / `MarketDataProvider` seams, `ChainCaptureProviderRegistry` failover | live | **Keep.** Provider abstraction + priority failover is sound |
| `SpotReferenceResolver` (built today) | green, 8 tests | **Keep the pattern, widen the scope** (see Q4) |
| `option_structure_facts` versioning (`primitives_version` / `band_config_version` / `schema_version` / `derivation_run_id`) | live | **Keep — and copy it.** The reference model for every derived store |
| Kotak / SmartAPI / Fyers sidecars + auth | live | **Keep.** Acquisition is fine; only what it *writes into* changes |
| `ts_utc` timebase fix (Phase 1) | prod-verified | **Keep.** Prerequisite for instrument-keyed facts |

Nothing built so far is wasted. What changes is **where facts land**, not how they're fetched.

---

## Q4 · Which parts are solving the wrong problem?

Ordered by severity.

**1. `future_*` columns on `option_chain_captures`** — `future_ref`, `future_oi`,
`future_lower_circuit`, `future_upper_circuit`, `future_depth`. A futures instrument's facts stored
on an options snapshot. This is the clearest wrong-owner in the system, and it's why AUG/SEP futures
have no data at all.

**2. `spot_ref` / `spot_source`** (added today). Same category — the Index's price on a chain row.
Defensible **short-term** as a denormalised point-in-time stamp (it makes a snapshot self-describing
without a time-join, which matters given the timebase history), but it is not the canonical home.

**3. `SpotReferenceResolver` as a spot-specific service.** Right pattern, wrong scope. "Resolve fact
F for instrument I from the highest-priority provider that can answer, with fallback and provenance"
is the **general** acquisition contract. Hardcoding it to one fact means writing it again for quotes,
again for depth, again for OI.

**4. Per-provider symbology in domain code** — `spotExchangeFor()`, `spotInstrumentType()`,
`EXCHANGE_MAP`, `source` filters scattered through queries. All of it belongs in
`provider_instrument_map`. **No domain code should ever branch on provider.**

**5. `contract_expiry` as an encoding** (`''` / `'front'` / date). Identity and kind smuggled into a
string column.

**6. `config('marketdata.capture.underlyings')`** — a capture recipe standing in for the market
model. Should become `watch_set` rows referencing instruments.

**7. Hardcoded per-symbol knowledge** — `MarketSession` windows, `InstrumentProfileRegistry`,
`LiquidityProfileRegistry`, `structure.timeframes`. All of it is ruleset/calendar/watch-set **data**,
not code.

---

## Q5 · The simplest architecture that matches how exchanges and brokers actually work

Four planes. Two rules.

### Plane 1 — Identity · *what exists*

```
underlyings   NIFTY · GOLD · RELIANCE · BTC · EURUSD        (global; asset_class)
venues        NSE · BSE · MCX · NSE-IX · COMEX · BINANCE · OTC-FX   (country, tz)
rulesets      nse_cm · nse_fo · mcx_fo · cme_fo · crypto_24x7 · fx_24x5
                 └ session calendar · tick/lot · expiry & settlement convention
instruments   underlying_id · venue_id · ruleset_id · kind
                 · expiry_date? · strike? · option_type? · canonical_key
                 · first_seen / last_seen / is_active
provider_instrument_map   instrument_id × provider → token · symbol · segment
trading_calendar          per RULESET (so crypto's "always open" is a rule, not 365 rows/yr)
```

### Plane 2 — Facts · *what happened* (append-only; `instrument_id` + UTC instant)

| Store | Grain | Note |
|---|---|---|
| `candles` | instrument × granularity × ts_utc | OHLCV + `oi`. **1-min is SSOT**, higher TFs derived |
| `quotes` | instrument × ts_utc | ltp, bid/ask, circuit band |
| `depth` | instrument × ts_utc | book snapshot (or folded into `quotes`) |
| `option_chain_captures` + `_strikes` | (underlying, expiry, instant) × strike | **unchanged — see below** |
| `reference_series` | breadth, FII/DII, events | the genuinely non-instrument facts |

**India VIX stops being a special case** — it is an `INDEX` instrument. Most of what the warehouse
audit called the "context layer" (MF-22 VIX, MF-25 sector indices, MF-28 cross-market) collapses
into ordinary instruments the moment instruments exist. Only breadth, FII/DII and the event calendar
genuinely need their own home.

### The option chain — the owner's call, and why it's right

The chain **stays its own capture model**: a cross-section belonging to `(underlying, expiry,
instant)`, not an instrument.

The nuance that reconciles both views: **each strike leg *is* an instrument** (`NIFTY 24000 CE
28JUL26` is tradeable and has its own OI, LTP, depth). The chain is a *cross-section over those
instruments at one instant*. So:

- **Write shape** = the cross-section. Natural for a board snapshot, one write per capture, and it
  preserves the 15M rows already collected. No rewrite.
- **`option_chain_strikes` carries `instrument_id`** where resolvable.
- **Per-leg OI history** — "show me the 24000 CE's OI over the week" — is a *derived read* over the
  cross-section, not a second write path.

This is the answer to the shape question raised earlier: **keep the cross-section, derive the
series.** Migration, not rewrite.

### Plane 3 — Derived · *what it means* (versioned, re-derivable, disposable)

Continuous series (with `roll_rule`), structure facts, option-structure facts, primitives,
archetypes, front/next roles, breadth aggregates. Rule: reconstructible from Plane 2 + a version
stamp. Never a source of truth.

### Plane 4 — Governance · *do we trust it*

`watch_set` — **instrument × fact_type × cadence × history_depth × retention**. This is the table
that makes the model survive Indian F&O scale (see below).
Plus `sync_runs` / `sync_checkpoints` / `data_gaps` / `provider_health_checks` / `certification`.

### The two rules

1. **Every fact keys on `instrument_id` + a UTC instant.** Never a symbol string, never local
   wall-clock. (This is what F2 cost us.)
2. **Broker symbology exists in exactly one table.** `provider_instrument_map`. No domain code
   branches on provider, ever.

### Identity is universal; collection is a policy

The one thing that keeps this from becoming a bonfire at Indian F&O scale.

- **Identity is cheap and universal** — every tradeable thing gets an instrument row. 393k already
  exist in `instrument_master` waiting to be canonicalised.
- **Collection is deliberate** — `watch_set` decides which instruments get which fact streams at
  which cadence and depth.

NIFTY alone is ~1,900 option legs across four weeklies; `nse_fo` is 120k rows per provider. Giving
every instrument candles + quotes + depth + trades is not a warehouse. Giving every instrument an
*identity* costs almost nothing and is what makes every engine's join work.

### Global extension test

| Market | Underlying | Instruments | Holds? |
|---|---|---|---|
| Indian index | NIFTY | INDEX(NSE) · 3 dated FUT · ~1,900 OPT | ✅ |
| Indian equity | RELIANCE | EQUITY · dated FUT · OPT | ✅ |
| Indian commodity | NATURALGAS | dated FUT · OPT — **no spot** | ✅ sparse |
| Global commodity | GOLD | MCX FUT **+** COMEX FUT, one underlying | ✅ correlation free |
| Crypto | BTC | SPOT_PAIR · PERPETUAL (no expiry) · dated FUT | ✅ `kind` covers it |
| Forex | EURUSD | SPOT_PAIR, venue = OTC/vendor, ruleset `fx_24x5` | ✅ no exchange needed |

No special cases. Adding a market = rows in Plane 1 + one provider adapter. No schema change, no
second architecture.

---

## What this means for sequencing

The audit's phase list survives, with one reordering: **the Identity Plane moves ahead of
everything except the non-backfillable facts.** It was step 1 of "after certification"; it is
actually the prerequisite for certification (you cannot compute expected-vs-actual for an
instrument that doesn't exist), for the derivation layer, and for the historical warehouse.

Still genuinely first, because it is irreversible and the clock runs daily:

- spot / OI baseline / depth / breadth / VIX capture (Phase 0 — in flight)
- **per-expiry futures capture** — prospective-only (`MARKET_DATA_POLICY.md` P4: expired broker
  tokens vanish; there is no retroactive source). Every session not captured is permanently lost,
  which makes it a Phase-0-class item, not a later one.

## Policy amendments this review implies

`MARKET_DATA_POLICY.md` is the governing document and says deviations must amend it. Three do:

1. **§1 five levels → instrument `kind`.** Spot / Continuous / Per-expiry / Options stop being
   storage levels and become instrument kinds + one derived series.
2. **§11 "spot-only is the index default"** — superseded if index futures become first-class
   (the owner's stated intent). This is a deliberate amendment, not drift.
3. **§2 provider table → venue + ruleset**, so global venues don't need a second model.
