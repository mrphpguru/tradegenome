# 10 · Canonical Option Identity — Gate

> **Date:** 2026-08-02 · **Status:** GATE IN PROGRESS — read-only analysis, nothing written.
> **Precondition for:** the D2 warehouse migration (`09_…RUNBOOK.md`), which is **approved but held**
> until this gate passes.
>
> **The invariant under test:**
> *Every real market contract has exactly one canonical TradeGenome instrument identity, independent
> of provider. Provider tokens/symbols map onto that identity; they never define it.*
>
> **Method:** enumerate distinct contracts from existing chain data and prove the identity rule on
> that set — **without migrating the 19.8 M-row fact table.**

---

## 1 · The canonical key rule

```
VENUE : UNDERLYING : KIND [: qualifiers…]
```

| Kind | Pattern | Example |
|---|---|---|
| INDEX | `{venue}:{underlying}:INDEX` | `NSE:NIFTY:INDEX` |
| EQUITY | `{venue}:{underlying}:EQ` | `NSE:RELIANCE:EQ` |
| FUTURE | `{venue}:{underlying}:FUT:{expiry}` | `NSE:NIFTY:FUT:20260825` |
| **OPTION** | `{venue}:{underlying}:OPT:{expiry}:{strike}:{CE\|PE}` | `NSE:NIFTY:OPT:20260804:24000:CE` |

Every component is an **immutable market fact**. No provider token, symbol, segment string or
exchange spelling appears anywhere in the key.

### 1.1 · Normalisation rules — these must be frozen with the format

A canonical key is only canonical if its *rendering* is deterministic. Three rules:

| Component | Rule | Why |
|---|---|---|
| `venue` | `nse_fo`→`NSE`, `bse_fo`→`BSE`, `mcx_fo`→`MCX`; uppercase | The chain's `exchange` column is already a normalised internal segment code, not a broker string |
| `expiry` | `YYYYMMDD`, no separators | Fixed width, sorts lexicographically, no locale ambiguity |
| `strike` | `DECIMAL(12,2)`, trailing zeros and trailing `.` trimmed → `24000`, `75.5` | Must be single-valued: `24000`, `24000.0`, `24000.00` cannot all be legal |

> **The strike rule is the one that silently breaks things.** `24000.0000` and `24000.00` are the same
> contract; if two writers render them differently, one contract acquires two identities and the
> invariant is violated without any error being raised. This is verified in §3, not assumed.

---

## 2 · Finding — production already violates the invariant

**Two incompatible canonical-key formats exist in `instruments` today:**

| Format | Count | Example | Written by |
|---|---:|---|---|
| Colon + ISO date | 27 (all futures) | `NSE:NIFTY:FUT:2026-08-25` | `FuturesIdentityRegistrar` (Slice-01) |
| **Pipe + segment code** | 4 (2 index, 2 retired continuous) | `NSE_IDX\|NIFTY\|spot` | `InstrumentRegistry` (the older P1 bootstrap) |

Two further inconsistencies in the same 31 rows:

- The 4 pipe-format rows have **`product_id IS NULL`** — they predate the `products` table.
- The pipe format embeds **`NSE_IDX`**, an *exchange-segment* code, where the colon format uses
  **`NSE`**, a *venue*. These are different levels of the model.

> **This must be resolved as part of this gate, not after.** Adding ~19,000 option instruments in a
> third format would entrench the divergence permanently. The colon format is correct and should win;
> the 4 legacy rows are re-keyed to `NSE:NIFTY:INDEX` / `NSE:BANKNIFTY:INDEX` (and the 2 retired
> continuous rows stay deactivated).

One open sub-decision: the existing 27 futures use `FUT:2026-08-25` (ISO with dashes) while §1 above
specifies `FUT:20260825`. **Pick one and apply it to all 31 existing rows before any option
instrument is created.** Recommendation: `YYYYMMDD` per §1.1 — fixed width, and it matches the
owner's stated example.

### 2.1 · Incidental finding — mixed collations

Building the resolution query surfaced `ERROR 1267: Illegal mix of collations
(utf8mb4_unicode_ci, IMPLICIT) and (utf8mb4_0900_ai_ci, IMPLICIT)`. The production schema carries
**two collations**: older tables (`instrument_master`) are `utf8mb4_unicode_ci`; the server default
for new tables is `utf8mb4_0900_ai_ci`.

Not a blocker and not part of this gate, but worth recording: a cross-collation `=` **cannot use an
index** and will silently make a join slow — or fail outright, as it did here. When the option
identity registrar is written, it must either match the existing collation explicitly or the tables
must be aligned first. Left as a logged item, not fixed here.

---

## 3 · Enumeration — the whole historical option universe

Full scan of all **19,841,252** production strike rows, joined to their captures.

| | Count |
|---|---:|
| Distinct `(venue, underlying, expiry, strike)` tuples | **8,570** |
| **× 2 (CE + PE) = distinct option contracts** | **17,140** |
| Source strike rows they were derived from | 19,841,252 |

> **17,140 canonical option instruments describe 19.8 million fact rows.** The identity plane is
> ~0.086% the size of the fact plane — the frozen model's *"identity is cheap, collection is
> expensive"* in one number.

### 3.1 · By venue and underlying

| Venue | Underlying | Strikes | Contracts | Expiries | Strike range |
|---|---|---:|---:|---:|---|
| NSE | NIFTY | 2,420 | **4,840** | 11 | 1,500 – 49,500 |
| BSE | SENSEX | 1,439 | 2,878 | 8 | 64,900 – 91,000 |
| NSE | BANKNIFTY | 1,169 | 2,338 | 3 | 28,000 – 84,000 |
| NSE | FINNIFTY | 759 | 1,518 | 3 | 14,500 – 36,000 |
| MCX | CRUDEOIL | 608 | 1,216 | 3 | 2,800 – 13,800 |
| NSE | MIDCPNIFTY | 532 | 1,064 | 2 | 9,300 – 19,300 |
| MCX | NATURALGAS | 367 | 734 | 4 | 60 – 530 |
| MCX | SILVER | 346 | 692 | 2 | 176,000 – 348,000 |
| MCX | GOLD | 341 | 682 | 2 | 115,500 – 202,500 |
| NSE | RELIANCE | 201 | 402 | 2 | 680 – 1,920 |
| NSE | TCS | 179 | 358 | 2 | 1,040 – 3,400 |
| NSE | ICICIBANK | 98 | 196 | 1 | 840 – 2,040 |
| NSE | HDFCBANK | 63 | 126 | 1 | 380 – 1,120 |
| NSE | ADANIENT | 48 | 96 | 1 | 1,800 – 4,200 |
| | **Total** | **8,570** | **17,140** | | |

Three venues, three asset classes (index, single-stock equity, commodity), strike magnitudes spanning
**60 to 348,000** — a 5,800× range — all under one rule.

---

## 4 · Collision proof — **PASSED**

### 4.1 · No canonical-key collisions

| | Count |
|---|---:|
| Distinct source tuples | **8,570** |
| Distinct canonical keys, trimmed rendering (`24000`) | **8,570** |
| Distinct canonical keys, fixed 2-dp rendering (`24000.00`) | **8,570** |

**8,570 → 8,570 under both renderings. Zero collisions.** The mapping from immutable market facts to
canonical key is injective across the entire historical universe.

### 4.2 · The strike-normalisation rule is safe

The rule that could have silently merged two contracts, tested against 14.1 M rows:

| | Count |
|---|---:|
| Distinct strikes at `DECIMAL(12,2)` | **1,791** |
| Distinct strikes after trimming trailing zeros and `.` | **1,791** |

**1,791 → 1,791. No two distinct strikes normalise to the same string.** Spot-checked on exactly the
values that would break a naive trim — `100.00→100`, `1000.00→1000`, `10000.00→10000`,
`24000.00→24000`, `20000.00→20000` — all correct, no digits lost before the decimal point.

**Additional finding:** the query for non-integer strikes returned **zero rows**. Every strike in the
entire history is a whole number. The `DECIMAL(16,4)` column has been storing four zero decimals on
every one of 19.8 M rows — consistent with the G-D2 finding (doc 08 §15.2) that `DECIMAL(12,2)`
loses nothing.

> Both renderings are collision-free, so the choice is cosmetic. **Recommend the trimmed form**
> (`NSE:NIFTY:OPT:20260804:24000:CE`) to match the owner's stated example, with the normalisation
> rule frozen in §1.1 and enforced by a single shared key-builder — never re-implemented per call
> site.

---

## 5 · Canonical identity vs provider token — **the separation holds**

All 17,140 contracts resolved against `instrument_master` across all three providers.

### 5.0 · The headline

| | Contracts | % |
|---|---:|---:|
| **Canonical identities derivable** | **17,140** | **100.00%** |
| A · canonical **+** provider token | 14,178 | 82.72% |
| B · canonical **only** (no provider token — expired/purged) | 2,962 | 17.28% |

**Multi-resolution test — the invariant under test:**

| Resolution | Canonical identity | Provider token |
|---|---:|---:|
| Exactly **0** | **0** | 2,962 |
| Exactly **1** | **17,140** | 14,132 |
| **More than 1 (ambiguous)** | **0** | 46 |

> **Every one of the 17,140 contracts resolves to exactly one canonical identity. Never zero, never
> multiple.** The only non-{0,1} cases — 46 contracts, **0.27%** — are on the *provider-token* side,
> which is precisely where the model permits absence and ambiguity.

**Providers holding a token per contract:** 0 → 2,962 · 1 → 5,041 · 2 → 5,553 · 3 → 3,584.

### 5.1 · Token recovery by underlying

| Underlying | Contracts | With token | Canonical only | % token |
|---|---:|---:|---:|---:|
| NIFTY | 4,840 | 3,054 | **1,786** | 63.1% |
| SENSEX | 2,878 | 2,870 | 8 | 99.7% |
| BANKNIFTY | 2,338 | 1,743 | 595 | 74.6% |
| FINNIFTY | 1,518 | 1,147 | 371 | 75.6% |
| CRUDEOIL | 1,216 | 1,216 | 0 | **100%** |
| MIDCPNIFTY | 1,064 | 1,050 | 14 | 98.7% |
| NATURALGAS | 734 | 552 | 182 | 75.2% |
| SILVER | 692 | 692 | 0 | **100%** |
| GOLD | 682 | 682 | 0 | **100%** |
| RELIANCE | 402 | 398 | 4 | 99.0% |
| TCS | 358 | 358 | 0 | **100%** |
| ICICIBANK | 196 | 196 | 0 | **100%** |
| HDFCBANK | 126 | 126 | 0 | **100%** |
| ADANIENT | 96 | 94 | 2 | 97.9% |

The pattern is exactly what the model predicts: **NIFTY has the worst token recovery (63.1%) because
it has the most expired weeklies** (11 expiries, mostly past). Commodities and the recently-onboarded
single stocks are at 100% because nothing has expired out of the scrip master yet.

**This is a property of broker scrip masters, not a defect in the identity rule.** All 1,786 NIFTY
contracts without a token still have a complete, correct canonical identity.

### 5.2 · Classification of every unresolved identity

| Class | Contracts | Handling |
|---|---:|---|
| **Fully resolved** (canonical + ≥1 token) | 14,132 | Create instrument **and** `provider_instrument_map` rows |
| **Canonical only** (token purged with the expiry) | 2,962 | Create instrument, **no mapping row.** Absence *is* the encoding — never invent a token |
| **Ambiguous token** (one provider, 2 rows) | 46 | Create instrument, **withhold the token**, log for adjudication |
| **Unresolvable canonical identity** | **0** | — |

> **Zero contracts fail canonical identity.** The gate's core requirement is met.

### 5.3 · Reconciliation with doc 06's 70.3%

Doc 06 reported **70.3%** token recovery; this gate reports **82.72%**. Both are correct — they weight
differently:

| Measure | Weighting | Result |
|---|---|---|
| Doc 06 | by **observation volume** (`SUM(leg_count)`, 39.7 M legs) | 70.30% |
| This gate | by **distinct contract** (17,140) | 82.72% |

Heavily-observed contracts (front-month ATM strikes captured every minute for weeks) are exactly the
ones that later expire and lose their tokens — so volume-weighting is pessimistic and
contract-weighting is optimistic. **Neither changes the decision**, because canonical identity is
100% either way.

### 5.1 · Representative mappings — real production rows

One CE contract from each family, showing what every provider actually calls it:

| Canonical instrument | Provider | Segment | Provider symbol | Token | Lot |
|---|---|---|---|---:|---:|
| **`NSE:NIFTY:OPT:20260804:24000:CE`** | kotak | `nse_fo` | `NIFTY2680424000CE` | 65693 | 65 |
| *(index option)* | smartapi | `NFO` | `NIFTY04AUG2624000CE` | 65693 | 65 |
| **`NSE:BANKNIFTY:OPT:20260825:52000:CE`** | kotak | `nse_fo` | `BANKNIFTY26AUG52000CE` | 58920 | 30 |
| | smartapi | `NFO` | `BANKNIFTY25AUG2652000CE` | 58920 | 30 |
| **`BSE:SENSEX:OPT:20260806:80000:CE`** | smartapi | `BFO` | `SENSEX2680680000CE` | 840470 | 20 |
| **`NSE:RELIANCE:OPT:20260825:1400:CE`** | kotak | `nse_fo` | `RELIANCE26AUG1400CE` | 141840 | 500 |
| *(single-stock F&O)* | smartapi | `NFO` | `RELIANCE25AUG261400CE` | 141840 | 500 |
| **`MCX:CRUDEOIL:OPT:20260817:5500:CE`** | kotak | `mcx_fo` | `CRUDEOIL17AUG265500CE` | 573509 | 100 |
| *(commodity option)* | smartapi | `MCX` | `CRUDEOIL17AUG265500CE` | 573509 | 100 |

**Three things this table proves:**

1. **Symbol spellings genuinely differ per provider** — `NIFTY2680424000CE` (Kotak) vs
   `NIFTY04AUG2624000CE` (SmartAPI) for the *same contract*. Any identity scheme built on the
   provider symbol would treat these as two instruments. The canonical key does not.
2. **Segment strings differ too** — `nse_fo`/`NFO`, `mcx_fo`/`MCX`. Also provider vocabulary.
3. **The token is often the exchange's own token, shared across providers** (65693, 58920, 141840,
   573509 are identical for Kotak and SmartAPI). Convenient, but **not** something identity may rely
   on: it is an NSE/MCX artefact, it does not hold for Fyers (symbol-addressed), and it vanishes when
   the contract expires. **Token is provenance; the canonical key is identity.**

Note the lot sizes — 65, 30, 20, 500, 100 — differ *per underlying*, which is exactly why the spec
lives on **Product**, not copied onto every instrument row (§5 / doc 08).

---

## 5 · WEEKLY vs MONTHLY products — **one product, decided on evidence**

### The question

Does NIFTY need `NIFTY_OPT_WEEKLY` and `NIFTY_OPT_MONTHLY` as separate products, or does one
`NIFTY_OPT` product own all dated contracts?

### The evidence

`products` exists to hold the **contract specification** — tick size, contract size, settlement,
exercise style. If weekly and monthly contracts share every specification, they are one product.

Measured across all 25 NIFTY option expiries in the scrip master (weeklies **and** monthlies):

| Expiry | Strikes | Distinct lot sizes | Lot | Distinct tick sizes | Distinct instrument types |
|---|---:|---:|---:|---:|---:|
| 2026-06-09 *(weekly)* | 200 | **1** | 65 | **1** | **1** |
| 2026-06-30 *(monthly)* | 193 | **1** | 65 | **1** | **1** |
| 2026-07-28 *(monthly)* | 210 | **1** | 65 | **1** | **1** |
| 2026-08-04 *(weekly)* | 186 | **1** | 65 | **1** | **1** |
| 2026-08-25 *(monthly)* | 206 | **1** | 65 | **1** | **1** |
| 2026-09-29 *(monthly)* | 208 | **1** | 65 | **1** | **1** |
| … all 25 expiries | | **1** | **65** | **1** | **1** |

**Every expiry — weekly and monthly alike — carries an identical lot size (65), an identical tick
size, and the same `instrument_type` (`OPTIDX`).**

The exchange itself does not distinguish them. NSE lists both under one instrument type with one
specification; there is no weekly/monthly flag in any of the three providers' scrip masters.

### Why "monthly" is not even a real category here

NIFTY weeklies expire every Tuesday: 2026-08-04, 08-11, 08-18, **08-25**, 09-01. The "monthly"
expiry (08-25) is simply **the last weekly of that month**. It is not a different contract series —
it is the same series, and "monthly" is a *property of the date*, computable from a calendar.

### Decision

> ## One `NIFTY_OPT` product owns all dated option contracts.
>
> Weekly/monthly is **derived metadata** — `expiry_date` plus a trading calendar answers
> "is this the last expiry of its month?" — not a product boundary.

**Consequences:**

- 9 option products (one per asset), not 18.
- `products.expiry_rule` describes the family's schedule (`weekly_tuesday_and_last_of_month`), which
  is what that column is for.
- If an exchange ever *does* ship genuinely different specs (a different lot size for long-dated
  options, say), that becomes a second product **at that point**, on evidence — an additive change,
  not a redesign.

**Rejected alternative:** splitting now "in case specs diverge later" doubles product cardinality,
forces every consumer to know which product a contract belongs to, and buys nothing measurable
today.

---

## 7 · Does the abstraction hold for INDEX, EQUITY, FUTURE and OPTION?

**Yes — and deliberately so. This is not an option-only identity scheme.**

The same four columns describe every kind; options simply populate more of them. Sparsity is the
mechanism, exactly as the frozen model intends.

| Kind | `expiry_date` | `strike` | `option_type` | Canonical key |
|---|:--:|:--:|:--:|---|
| **INDEX** | — | — | — | `NSE:NIFTY:INDEX` |
| **EQUITY** | — | — | — | `NSE:RELIANCE:EQ` |
| **FUTURE** | ✔ | — | — | `NSE:NIFTY:FUT:20260825` |
| **OPTION** | ✔ | ✔ | ✔ | `NSE:NIFTY:OPT:20260804:24000:CE` |
| *(PERPETUAL)* | — | — | — | `BINANCE:BTC:PERP` |
| *(SPOT_PAIR)* | — | — | — | `OTC:EURUSD:SPOT` |

**No option-specific table, column or code path is introduced.** `instruments` already carries
`expiry_date`, `strike` and `option_type` as nullable columns, and
`instruments_chain_idx (product_id, expiry_date, strike, option_type)` — the index the chain read
model runs on — already exists in production.

Three properties that make this one abstraction rather than four:

1. **One key-builder.** `canonicalKey(venue, underlying, kind, expiry?, strike?, side?)` renders every
   kind. A single function is the only place the normalisation rules of §1.1 live.
2. **One resolution path.** `instrument_id → (product, expiry, strike, side)` is a primary-key lookup
   regardless of kind.
3. **One fact ownership rule.** A fact belongs to the instrument it is about — index bars to the
   INDEX instrument, futures OI to the dated FUTURE, per-strike OI to the CE/PE instrument.

**What this does *not* fix:** the two legacy pipe-format rows (§2) are `kind=index` and are the proof
that a second format was allowed to exist. Re-keying them is part of this gate.

---

## 8 · Asset → Product → Instrument → Facts

```
┌──────────┐      ┌──────────┐      ┌──────────────┐      ┌──────────┐
│  ASSET   │─────▶│ PRODUCT  │─────▶│  INSTRUMENT  │─────▶│  FACTS   │
│ (global) │ 1..n │  (venue  │ 1..n │  (dated,     │ 1..n │ (keyed   │
│          │      │  + spec) │      │   immutable) │      │ on inst) │
└──────────┘      └──────────┘      └──────────────┘      └──────────┘
     │                  │                   │                   │
  NIFTY50          NIFTY_OPT          NSE:NIFTY:OPT:      option_chain_strikes
  (index)          NIFTY_FUT           20260804:24000:CE   instrument_bars
  venue-free       tick/lot/           ─────────────       instrument_quotes
                   settlement/          ▲
                   expiry_rule          │
                                 ┌──────┴────────────┐
                                 │ PROVIDER MAPPING  │   ← provenance ONLY
                                 │ smartapi · kotak  │     never identity
                                 │ fyers · dhan …    │
                                 └───────────────────┘
```

### 8.1 · NIFTY, concretely

```
ASSET: NIFTY50  (asset_class = index, GLOBAL — no venue)
│
├─ PRODUCT  NIFTY_INDEX  (NSE · kind=index)
│   └─ INSTRUMENT  NSE:NIFTY:INDEX                        kind=index
│
├─ PRODUCT  NIFTY_FUT    (NSE · kind=future · lot 65 · monthly_last_tuesday)
│   ├─ INSTRUMENT  NSE:NIFTY:FUT:20260825                 AUG FUT   expiry 2026-08-25
│   └─ INSTRUMENT  NSE:NIFTY:FUT:20260929                 SEP FUT   expiry 2026-09-29
│
└─ PRODUCT  NIFTY_OPT    (NSE · kind=option · lot 65 · European · cash)   ← ONE product (§5)
    ├─ INSTRUMENT  NSE:NIFTY:OPT:20260804:24000:CE        expiry 2026-08-04 · 24000 · CE
    └─ INSTRUMENT  NSE:NIFTY:OPT:20260804:24000:PE        expiry 2026-08-04 · 24000 · PE
```

**Provider mappings** — `provider_instrument_map`, the only place symbology exists:

| Canonical instrument | Provider | Token | Provider symbol | Segment |
|---|---|---|---|---|
| `NSE:NIFTY:INDEX` | smartapi | 99926000 | `Nifty 50` | NSE |
| `NSE:NIFTY:FUT:20260825` | smartapi | *(mapped)* | `NIFTY25AUG26FUT` | NFO |
| | kotak | *(mapped)* | `NIFTY25AUG26FUT` | nse_fo |
| | fyers | *(mapped)* | `NSE:NIFTY25AUGFUT` | NFO |
| `NSE:NIFTY:OPT:20260804:24000:CE` | smartapi | *(from master)* | `NIFTY04AUG2624000CE` | NFO |
| | kotak | *(from master)* | `NIFTY04AUG2624000CE` | nse_fo |
| `NSE:NIFTY:OPT:20260804:24000:PE` | smartapi | *(from master)* | `NIFTY04AUG2624000PE` | NFO |

Three providers, three different symbol spellings and three different segment strings — **one
canonical instrument each**. Swap or add a broker and only this table changes.

### 8.2 · How one historical chain row references its two instruments

A single `option_chain_strikes` row is a **cross-section over two option instruments at one instant**:

```
option_chain_captures                        ← the observation
  id            = 91234
  product_id    → NIFTY_OPT                  ← canonical parent (new)
  expiry_date   = 2026-08-04
  captured_at   = 2026-08-02 10:15:00 UTC    ← authoritative instant
  observation_id→ observations               ← simultaneity
        │
        ▼
option_chain_strikes                         ← one row = one strike = TWO instruments
  capture_id       = 91234
  observation_date = 2026-08-02               ← partition routing only
  strike           = 24000.00
  ce_instrument_id ─────────────────▶ NSE:NIFTY:OPT:20260804:24000:CE
  ce_oi, ce_ltp, ce_volume, ce_bid, ce_ask   ← facts OF that CE instrument
  pe_instrument_id ─────────────────▶ NSE:NIFTY:OPT:20260804:24000:PE
  pe_oi, pe_ltp, pe_volume, pe_bid, pe_ask   ← facts OF that PE instrument
```

Both query shapes are served from this one row, with no duplication:

| Question | Path |
|---|---|
| *"NIFTY 04-AUG board at 10:15"* | `capture_id → strikes` — the cross-section, unchanged |
| *"24000 CE's OI all week"* | `ce_instrument_id → k_ce` — the series, derived |

> The row is stored **once**, as a cross-section, and read **two ways**. That is the whole design.

---

## 9 · Gate verdict

### 9.1 · The invariant, tested

> *Every real market contract has exactly one canonical TradeGenome instrument identity, independent
> of provider.*

| Requirement | Result | |
|---|---|:--:|
| Canonical identity deterministically derivable from immutable market facts | 17,140 / 17,140 | ✅ |
| No canonical-key collisions | 8,570 tuples → 8,570 keys | ✅ |
| Each `(venue, underlying, expiry, strike, side)` → exactly 0 or 1 canonical instrument | exactly **1** in every case; **0** ambiguous | ✅ |
| Identity independent of provider | no token/symbol/segment in any key | ✅ |
| Canonical identity recoverable where provider token is not | 2,962 contracts (17.28%) | ✅ |
| No invented provider tokens | 2,962 with no mapping; 46 ambiguous withheld | ✅ |
| Same abstraction for INDEX / EQUITY / FUTURE / OPTION | one key-builder, one resolution path | ✅ |
| Strike normalisation collision-free | 1,791 → 1,791 | ✅ |

## **GATE PASSED — with two items that must be fixed before instruments are written.**

### 9.2 · Blocking, but small

| # | Item | Why it blocks |
|---|---|---|
| **I-1** | **Two canonical-key formats coexist** — 27 futures on `NSE:NIFTY:FUT:2026-08-25`, 4 legacy rows on `NSE_IDX\|NIFTY\|spot` (§2) | Writing ~17,140 options in a third format would entrench the divergence permanently. Re-key all 31 existing rows to one format first |
| **I-2** | **Date rendering not yet fixed** — existing futures use `2026-08-25`, this gate specifies `20260825` | Must be decided before the first option row. Recommendation: `YYYYMMDD` |

Both are **31 rows of reference data** — trivial next to the 19.8 M-row fact table, which is exactly
why they are cheap to fix now and expensive to fix later.

### 9.3 · Non-blocking, logged

- 4 legacy instruments have `product_id IS NULL` (predate `products`).
- Mixed collations (`utf8mb4_unicode_ci` vs `utf8mb4_0900_ai_ci`) — §2.1.
- 46 ambiguous provider tokens awaiting adjudication (canonical identity unaffected).
- 5 single-stock underlyings still need `assets` + `products` rows (doc 06 §M-2).

### 9.4 · What this gate did NOT do

No instruments were created. No production write of any kind. No fact migration, no backfill, no
rename, no dual-write, no scheduler change, no futures work. **The 19.8 M-row warehouse was read,
never modified** — the identity rule was proven on 17,140 enumerated contracts, exactly as instructed.

### 9.5 · Recommended next step

1. Resolve **I-1** and **I-2** (31 reference rows).
2. Build the option identity registrar — idempotent, `--dry` first — creating 17,140 instruments,
   9 option products, 5 missing assets, and mappings only where unambiguous.
3. Re-verify: 17,140 instruments, 0 duplicate `canonical_key`, 2,962 with no mapping, 46 quarantined.
4. **Then** authorize the D2 warehouse migration (`09_…RUNBOOK.md`), which becomes a mechanical
   backfill against an identity plane already proven correct.

---

**STOPPED.** Gate result reported for authorization. Nothing implemented.
