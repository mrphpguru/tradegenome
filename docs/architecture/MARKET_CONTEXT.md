# Market Context — architecture

> **Canonical for `app/Domain/MarketData/Context/`.** Read before adding any read model, card,
> provider, or query to the Market Detail page (`/admin/markets/{symbol}`) or the Instrument
> Cockpit. Supersedes `docs/market/MARKET_CONTEXT.md` (kept as a pointer). Hardened in Sprint 7
> (Foundation Stabilization, 2026-07-23): the context now pins **one capture**, not just one expiry,
> and is resolved **once per request**.

---

## 1 · What Market Context is

`MarketContext` is the single, immutable answer to *"which slice of the warehouse is this page
looking at?"* for one request. It names:

- the **instrument** (resolved, upper-cased underlying),
- the one **expiry** the whole page reads,
- the **trade date** (IST session) it is anchored on,
- the **asOf** instant it was resolved as of,
- the one **capture** (`captureId` + `capturedAt`) every chain-based card reads.

It is produced **only** by `MarketContextResolver`. No read model assembles one itself, and no read
model chooses an expiry or a capture on its own.

```php
$ctx = $resolver->resolve($symbol);           // front expiry, latest session, one pinned capture
// read the capture by id; scope every fact query to $ctx->expiry / $ctx->instrument
```

## 2 · Why it exists (the bug it prevents)

An instrument is captured across **several expiries every minute** (NIFTY: 4). Before the context,
each read model picked its own capture with `latest('captured_at')` — which **ties across all four
expiries every cycle** and resolved arbitrarily. Observed on prod 2026-07-22 for NIFTY:

| Surface | Showed |
|---|---|
| Cockpit | far month 08-18 — call wall 25,500, PCR 1.08 |
| Daily baseline | front 07-28 — call wall 24,200, PCR 0.74 |
| Liquidity / Option Structure | each its own arbitrary expiry |

One page compared **different contracts against each other**, and which expiry showed **flipped
between page loads**. The context makes "one instrument, one expiry, one capture, one session" a
guarantee rather than a coincidence.

### Sprint 7 · the residual defect it closed

Resolving the same *expiry* was not enough. The three chain read models still ran their **own**
capture query with **different filters** — Option Structure took the latest `status='ok'` row,
Liquidity took the latest `≤ asOf` row (any status), Header took the latest of any status — so they
could land on **different capture rows** of the same expiry. Sprint 7 moved capture selection **into
the resolver** (`captureId`/`capturedAt`) and every chain card now reads that one row.

## 3 · Fields

| Field | Type | Meaning |
|---|---|---|
| `instrument` | `string` | Resolved, upper-cased underlying. |
| `expiry` | `string` (Y-m-d) | The one expiry the whole page reads. |
| `tradeDate` | `string` (Y-m-d) | IST session date the context is anchored on. |
| `asOf` | `CarbonImmutable` | The instant the context was resolved as of (pinned once per request for live reads). |
| `captureId` | `?int` | The one capture every chain card reads. Null only when the expiry has no capture. |
| `capturedAt` | `?CarbonImmutable` | That capture's timestamp. |

**Capture selection** (deterministic, in the resolver): the latest `status='ok'` capture of the
chosen expiry at/before `asOf`, then latest of **any** status (so a session with only partials still
resolves), then the **earliest** (when `asOf` precedes the first capture).

## 4 · Which services own it

- **`MarketContextResolver`** — the *only* thing allowed to pick an expiry or a capture. Pure over
  the warehouse: deterministic, instrument-agnostic, works for any instrument added later with no
  new code. Bound **`scoped`** (see `DomainServiceProvider`), so within one request:
  - the resolution is **memoized** by instrument (+ expiry + asOf), and
  - one **`now`** is pinned for every live (asOf-less) resolution,

  which means every card on the page lands on the identical context **deterministically**, and the
  ~dozen `resolve()` calls a full render makes collapse to **one** warehouse resolution per
  instrument.
- **`MarketContext`** — the immutable value object it returns.

## 5 · Which read models consume it

Chain-based (must resolve through the context and read `$ctx->captureId`):

- `MarketHeaderReadModel` — price/change from the pinned capture.
- `OptionStructureReadModel` — capture (atm/IV) + `option_structure_facts.series` scoped to expiry.
- `OiMigrationChainSnapshotProvider` (Liquidity) — reads the pinned capture via `OptionChainMigration`.
- `OptionChainMigration::today()` — cockpit + composed cards.

Composite (inherit the context by delegating; hold **no** chain query of their own):

- `MarketEvidenceReadModel` → Price + Option + Liquidity.
- `MarketSummaryReadModel` → Evidence + `MarketStateEngine`.
- `OpportunityCardReadModel` → `OpportunityEngine` + Summary.

These composites, plus the leaf read models, are bound **`scoped`** and **self-memoize** their
`for()` result, so the leaf tree (Price / Option / Liquidity) runs **once** per request even though
three composites each compose it.

Candle-based (no expiry — not chain cards): `PriceStructureReadModel`, `MarketStateEngine`. They
share the instrument and the request but read `structure_facts` / m5 candles, which carry no expiry.

### Data flow

The page renders each card as an independent Livewire component (only `:symbol` is passed). Cards
call their read model directly; composites *compose* the leaves rather than sitting below them — so
this is a DAG, not a straight pipe. The context is **not** threaded top-down from the page: every
read model resolves it lazily, and the `scoped` + memoized resolver makes all of those calls return
the **same** object. "Resolved once" is a runtime guarantee, not a call direction.

```
market-detail-page.blade.php
  └─ renders each card as <livewire:…>  (independent components, :symbol only)
        │
   ┌────┴───────────────── Livewire cards ──────────────────────┐
   │ PriceStructureCard   OptionStructureCard   LiquidityCard    │  leaf-backed
   │ EvidenceCard         MarketSummaryCard     OpportunityCard  │  composite-backed
   └────┬───────────────────────────────────────────────────────┘
        │ ->for($symbol)
        ▼
   Composite read models            Leaf read models
   Evidence ─┐                      Price
   Summary  ─┼─ compose ──────────► Options ─┐
   Opportunity┘                     Liquidity ┘
                                         │  resolve($symbol) — memoized
                                         ▼
                             MarketContextResolver  (scoped)
                                         │  one resolution per request
                                         ▼
                                  MarketContext
                             (one expiry · one capture)
```

Why not literally top-down (page resolves once, threads the context down as props)? It is the same
outcome with more brittle plumbing: Livewire's independent components would each need `expiry` /
`captureId` / `asOf` props threaded through the composites too. The scoped resolver gives the same
one-context guarantee without that coupling, so the dependency arrow points *down* (read models →
resolver), and the page stays a dumb layout that just names the instrument.

## 6 · Performance (Sprint 7 benchmark)

Context resolution for a full page, measured on the live dev warehouse (SILVER, ~10 resolution
points per render):

| | Queries | Time |
|---|---|---|
| **Before** (fresh resolver per card) | 30 | 194 ms |
| **After** (scoped, memoized) | 3 | 15 ms |

**90% fewer queries, ~12× faster** — and that is *only* the resolution. The leaf read-model
memoization removes a further ~3× redundant engine execution (Price/Option/Liquidity were each run
by the standalone card **and** by Evidence, Summary and Opportunity). Both wins follow directly from
the correctness fix (one shared context), not from separate tuning.

## 7 · Rules for future development

1. **Never pick an expiry or a capture in a read model.** Inject `MarketContextResolver`, call
   `resolve($symbol, $expiry, $asOf)` once, read `$ctx->expiry` / `$ctx->captureId`.
2. **Never `latest('captured_at')` on `option_chain_captures` without the context.** That is the
   anti-pattern this document forbids — it ties across expiries and resolves arbitrarily.
3. **Read the pinned capture by id** (`$ctx->captureId`); scope fact queries to `$ctx->expiry`
   (`series` for `option_structure_facts`) and `$ctx->instrument`.
4. **Composites hold no chain query.** If a new card needs chain data, it resolves the context and
   reads the pinned capture — it must not grow its own capture query.
5. **Accept an optional `?string $expiry = null`** on the public entry point and pass it straight to
   `resolve()` — never interpret it yourself. Live callers pass `asOf = null` so they join the
   shared request context; only genuine point-in-time/replay passes a concrete `asOf`.
6. **Add a case to `MarketContextConsistencyTest` / `MarketContextCaptureTest`** proving your read
   model returns front-context data by default, follows an override, and reads the pinned capture.

## 8 · Known limitation — per-expiry baseline

`option_chain_daily_baseline` is `unique(instrument, trade_date)` — **one baseline per day**, the
front expiry's. Under the **default** (front) context everything is consistent. When an **override**
selects a non-front expiry, the live structure is that expiry's, but the "since open" deltas still
compare against the **front** baseline until baselines are recorded per expiry. Add an `expiry` to
the baseline before promoting a visible non-front expiry selector.
