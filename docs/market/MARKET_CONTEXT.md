# Market Context — the one expiry a Market Detail page reads

> **Superseded by [`docs/architecture/MARKET_CONTEXT.md`](../architecture/MARKET_CONTEXT.md)**
> (Sprint 7, 2026-07-23), which is now canonical: the context pins **one capture** (not just one
> expiry) and is resolved **once per request**. This file is kept for the historical bug write-up in
> §3; follow the architecture doc for current rules.

> **Canonical rule for `app/Domain/MarketData/Context/`.** Read this before adding any read model,
> card, provider, or query to the Market Detail page (`/admin/markets/{symbol}`) or the Instrument
> Cockpit. It exists because breaking it shipped a real bug (see §3).

## 1 · The rule

**A Market Detail read model never chooses an expiry. It resolves a `MarketContext` and reads the
expiry from it.**

```php
$ctx = $this->context->resolve($symbol);          // front expiry, this session
// ... scope every chain query to $ctx->expiry and $ctx->instrument ...
```

- The **only** thing allowed to pick an expiry is `MarketContextResolver`.
- Every chain-based query (`option_chain_captures`, `option_chain_strikes`, `option_structure_facts`)
  filters on `$ctx->expiry` (`expiry_date`, or `series` for facts) and `$ctx->instrument`.
- A read model must **not** write `->latest('captured_at')->first()` on `option_chain_captures`
  without an expiry filter. That is the anti-pattern this document forbids — it silently lands on
  whichever of the several captured expiries sorts first, which is arbitrary.

## 2 · What the resolver guarantees

`MarketContextResolver::resolve(string $instrument, ?string $expiry = null, ?CarbonImmutable $asOf = null)`:

- **Default expiry = the nearest captured expiry (front)** of the instrument's latest session at
  `$asOf`. Same contract the daily baseline anchors; where a weekly-options trader looks.
- **Override:** pass an `$expiry`. Honoured **iff** it was captured that session; otherwise it falls
  back to front, so a stale or foreign expiry can never blank a card.
- **Point-in-time:** pass `$asOf`. The session is derived from the warehouse (the latest capture
  at/before `$asOf`), not the wall clock, so it is correct off-hours and for replay. If `$asOf`
  precedes the first capture, it falls back to the earliest session.
- **Instrument-agnostic:** pure over the warehouse. No per-instrument code; a new instrument added to
  the capture watch set is covered with zero changes here.

Because the resolution is pure and deterministic, every read model that resolves through it lands on
the **same** expiry for the same request — that is the consistency the page relies on.

## 3 · Why this exists (the bug)

An instrument is captured across several expiries every cycle (NIFTY: 4). Before the Market Context,
each read model picked its own capture with `latest('captured_at')`, which **ties across all
expiries every minute** and resolved arbitrarily. The result, observed on prod 2026-07-22 for NIFTY:

| Surface | Showed |
|---|---|
| Cockpit (`OptionChainMigration::today`) | **far month 08-18** — call wall 25,500, PCR 1.08 |
| Daily baseline (the "since open" reference) | front 07-28 — call wall 24,200, PCR 0.74 |
| Liquidity card / Option Structure card | each its own arbitrary expiry |

So one page compared different contracts against each other, and which expiry showed **flipped
between page loads**. `timeline()` and `recentFlow()` additionally blended all four into one series.

## 4 · Conformance (who resolves through the context today)

- `OptionChainMigration::today()` — cockpit + composed cards.
- `OiMigrationChainSnapshotProvider` — Liquidity card.
- `OptionStructureReadModel` — Option Structure card (capture **and** `option_structure_facts.series`).
- Composite read models (`MarketEvidenceReadModel`, `MarketSummaryReadModel`,
  `OpportunityCardReadModel`) inherit it by delegating to the three above — they hold no chain query
  of their own, and must not grow one.

`OptionChainMigration::timeline()` / `recentFlow()` scope to `$current->expiry_date` (the resolved
context flows in through `$current`). The analyst heatmap uses a **separate** class
(`Analyst\OptionsIntelligence\OiMigrationProjector`, already expiry-parametered) and is out of scope.

## 5 · Known limitation — per-expiry baseline

`option_chain_daily_baseline` is `unique(instrument, trade_date)` — **one baseline per day**, the
front expiry's. So under the **default** (front) context everything is consistent: current, baseline,
timeline, recentFlow all describe the front contract. When an **override** selects a non-front expiry,
the live structure (walls, ATM, PCR) is that expiry's, but the "since open" deltas (`atmShift`,
`pcrChange`, wall `shift`) still compare against the **front** baseline until baselines are recorded
per expiry. Add an `expiry` to the baseline before promoting a visible non-front expiry selector.

## 6 · Checklist for a new Market Detail read model

1. Inject `MarketContextResolver`; call `resolve($symbol, $expiry, $asOf)` once.
2. Return empty if it is `null` (no captures).
3. Filter every chain query on `$ctx->instrument` **and** `$ctx->expiry`.
4. Accept an optional `?string $expiry = null` on the public entry point and pass it straight to
   `resolve()` — never interpret it yourself.
5. Add a case to `MarketContextConsistencyTest` proving your read model returns front-context data by
   default and follows an override.
