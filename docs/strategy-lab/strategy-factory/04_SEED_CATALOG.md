# 04 · Seed Catalog — the launch 12 & the A→B evidence gate

## 1 · Composition principle

The launch catalog is **12 entries chosen to exercise all three tiers and prove the capability
model**, not 12 shallow trend systems. It deliberately includes flagship Encyclopedia entries (an
SMC and an options strategy) so the "coming soon, lights up when the engine lands" path is real and
visible from day one.

Tier is **computed** by the `CapabilityResolver` (`02`) — the table below is the *expected* result
given today's two registered providers (`systematic_single`, `sequential_process`) and the current
warehouse, not a hand-set field.

## 2 · The 12

| # | Name | Category | Family | Binding | Expected tier | Why that tier |
|---|---|---|---|---|---|---|
| 1 | EMA 20/50 Crossover (Long) | Trend Following | `systematic_single` | ruleset (ema) | **Deployable** | Expressible; NIFTY m5 data present |
| 2 | EMA Triple Trend (5/20/50) | Trend Following | `systematic_single` | ruleset (ema) | **Deployable** | Already seeded; data present |
| 3 | RSI Mean-Revert (14, 30/70) | Mean Reversion | `systematic_single` | ruleset (rsi) | **Deployable** | Expressible; data present |
| 4 | VWAP Reclaim | Intraday | `systematic_single` | ruleset (vwap) | **Deployable** | Expressible; data present |
| 5 | EMA-5 Rejection Short | Price Action | `sequential_process` | process_json | **Deployable** | The owner's real strategy; runs on `SequenceEvaluator` |
| 6 | VWAP Pullback (Long) | Trend Following | `sequential_process` | process_json (anchors + glossary) | **Deployable** | above-VWAP → pullback → rejection mark → enter |
| 7 | Inside Bar Breakout | Breakout | `sequential_process` | process_json (mother/inside/break) | **Deployable** | Expressible via anchors |
| 8 | NatGas EMA Trend | Trend Following | `systematic_single` | ruleset (ema/atr) | **Reference** | Expressible but no NATURALGAS candles ingested |
| 9 | ATR Volatility Breakout | Volatility | `systematic_single` | ruleset (atr) | **Reference** or **Deployable** | Depends on instrument coverage at seed time |
| 10 | Opening Range Breakout (15m) | Breakout | `systematic_single` | ruleset (orb_* — unsupported fn) | **Encyclopedia** | Needs an opening-range primitive the engine lacks → promotes to Deployable when added |
| 11 | Break of Structure (BOS) | Smart Money Concepts | `structure_smc` | structure_plan *(future)* | **Encyclopedia** | No provider yet; promotes when MSC structure engine lands |
| 12 | Iron Condor | Options | `options_multileg` | leg_plan *(future)* | **Encyclopedia** | No options engine yet; promotes when Option Strategy Lab lands |

Notes:
- #10 is the honest home for ORB: the existing `lab:seed-strategies` already ships an ORB that the
  engine flags as a DSL gap. Under the capability model that is precisely an Encyclopedia entry that
  becomes Deployable the day an `orb_high/orb_low` primitive is added — a clean first demonstration
  of automatic promotion **within** the `systematic_single` family.
- #11 and #12 are the flagship "any type" proofs. They carry full `LibraryProfile` content and
  render beautifully; they simply have no clone button until their families get providers.
- The 5 existing `lab:seed-strategies` entries are folded in / reconciled — the Library seeder
  supersedes it (or extends the same rows with a `library` profile). No duplicate strategies.

## 3 · The A→B performance-number policy

Owner decision: **launch with A, fast-follow B. Never curated numbers.**

### Phase A (launch) — descriptive only

Cards and detail pages show **no performance numbers**: category, difficulty, tier badge, regime
fit, markets, tags, and the authored `LibraryProfile`. This is fully doctrine-compliant and ships
with the catalog surface (P1).

### Phase B (fast-follow) — computed reference backtests

The house runs each **Deployable** entry through the **existing backtest engine against the real
warehouse** and stores a `ReferenceBacktest` record. Only then do metrics appear, and always
labeled:

```
ReferenceBacktest  (computed, house-side; NOT authored, NOT on the card as prose)
    strategy_definition_id
    instrument, granularity
    window: { from, to }
    candles_count
    metrics: { trades, win_rate, profit_factor, max_drawdown_pct, avg_rr, net_return_pct }
    engine_version / band_config context
    computed_at
```

Rendering rules (doctrine-enforced):
- Always shown **with its provenance**: *"Reference backtest · NIFTY m5 · 4,120 candles ·
  2026-01→06 · TradeGenome engine."* Never a bare "62% win rate."
- Shown **only** for Deployable entries with a real run and **≥N trades** (N configurable, e.g. 30);
  below that → *"Not enough trades in the reference window (n=X, need Y)"* — the same insufficient-
  sample copy the analytics layer uses. Never silently hidden, never rounded up.
- **"Verified" = a Deployable entry has a ReferenceBacktest meeting the ≥N-trade gate.** It is a
  computed badge, not an editorial seal. Reference/Encyclopedia tiers are never "Verified."
- Reference backtests are **evidence, stored separately** from authored content — consistent with
  the house's content/evidence separation. (This is a *house-side* computed artifact for the shared
  catalog; the per-user derive-on-read analytics invariant is unaffected — it governs a different
  surface.)

### Storage of `ReferenceBacktest`

A small dedicated table (house catalog is shared, not per-user, so it is not a derive-on-read user
metric). Recomputed by a command when the engine version or warehouse window changes; the card reads
the latest. This is the one place the Library persists computed numbers, and it does so only for
strategies the engine genuinely ran.

## 4 · The seeder

Follows the established idempotent, code-as-config pattern (exactly like `LabSeedStrategiesCommand`):

```
php artisan library:seed        # idempotent by strategy name; writes house StrategyDefinition
                                 # rows (created_by = null) + metadata_json.library profile
php artisan library:reference-backtest   # (Phase B) runs Deployable entries through the engine,
                                         # (re)writes ReferenceBacktest rows
```

- `library:seed` is the single writer of house catalog content. Re-running reconciles (updates
  profiles, adds new entries) without duplicating.
- Each entry is defined in code: `name`, executable identity (`instrument_scope`, `timeframe`,
  `style`, `status`, `ruleset`/`process_json`), and the full `LibraryProfile` (`01`).
- The content lint (`01` §4) runs over every seeded profile in CI.

## 5 · Growth path (how the catalog reaches "all types")

1. **Within a live family:** author more `systematic_single` / `sequential_process` entries →
   instantly Deployable/Reference. (The bulk of the ~330 list that maps to indicators + anchors.)
2. **Add an engine primitive** (e.g. opening-range, Bollinger, SuperTrend, Donchian) → all catalog
   entries referencing it promote Encyclopedia→Deployable. No catalog edit.
3. **Register a new family provider+cloner** (`structure_smc`, then `options_multileg`, then
   `futures_spread`, `event_driven`) → every entry of that family lights up. This is the
   "one by one we deploy as many as possible" mechanism, made operational.

Each step is additive and independently shippable — which is the whole point of the seam in `02`.
