# 06 · The Structure Store

The persistence layer. Two responsibilities, kept strictly separate: the **Fact Log** (the immutable
truth) and **Projections** (fast, disposable read models). Concrete schema lives in `18`; this doc
owns the *model*.

## 1 · Fact Log — the source of truth

- **Append-only.** Facts are inserted, never updated or deleted in normal operation. New information
  appends new facts (`05`). The only non-append operations are *version rebuilds* (`14`), which add a
  new run's facts and retire an old run's — an administrative, audited action, never inline mutation.
- **Immutable rows.** Every column of a stored fact is fixed at write time. There is no `status`
  column to flip (`03 §2`, `05 §2`).
- **Deterministic ids.** `fact_id` (`03 §4`) makes writes idempotent — re-running a detector over the
  same bars at the same versions is a no-op, so backfills and retries are safe.
- **Scoped & partitioned.** Physically organized by `(symbol, timeframe)` and time, so one
  instrument's m1 history is a bounded, independently rebuildable slice (`17`).

The log holds facts, lifecycle facts, and the Structure Graph edges (`04`) — together they are the
complete, replayable record.

## 2 · Projections — the fast path

Consumers rarely want "all facts"; they want *current answers*: the active trend, the open
(unmitigated) order blocks, the unswept liquidity, the last BOS. Computing these by scanning the log
every time is wasteful, so the store maintains **materialized projections**:

- Derived purely from the log (`05 §2` state rules) — **never a source of truth**, always
  rebuildable, safe to drop and recompute.
- Maintained incrementally as facts append (a new mitigation fact updates the "open order blocks"
  projection).
- Versioned with the active detector/params set — a projection belongs to one version (`14`).

Examples: `current_trend(symbol, timeframe)`, `open_order_blocks`, `unswept_liquidity`,
`latest_structure_event`. Each is an as-of-*now* convenience; historical/as-of-T answers come from
the log via the Query Engine (`07`).

## 3 · Registries & ledgers (metadata)

Alongside facts, the store holds:

- **Fact Registry** — the catalog of fact types + their schemas/versions (`03 §5`).
- **Derivation Run ledger** — every run: `(symbol, timeframe, range, detector/params/schema versions,
  status, produced-fact count)` (`14`). The provenance of *how* facts got there.
- **Detector Registry** — which detectors exist and their pinned versions (`02`).

## 4 · Truth vs cache — the load-bearing rule

```
Fact Log            = TRUTH        (append-only, immutable, replayable)
Projections         = CACHE        (derived, disposable, rebuildable)
Candles             = INPUT        (never read by consumers)
```

If a projection and the log ever disagree, the log wins and the projection is rebuilt. Nothing the
store exposes to consumers can be a source of truth except the log.

## 5 · What the store guarantees to consumers

1. **Idempotent, deterministic writes** — same input, same facts, always.
2. **As-of-T correctness** — via the Query Engine, only facts with `confirmed_at ≤ T` are visible
   (`07`); the store never leaks look-ahead.
3. **Full rebuildability** — the entire store for any `(symbol, timeframe)` can be reconstructed from
   candles + versions; projections from the log. Nothing is un-recreatable (`15`).
4. **Auditability** — every fact traces to a Derivation Run and, through the graph, to its inputs.

## 6 · What the store explicitly is not

- Not a chart cache, not an indicator cache — it stores *facts*, not renderings.
- Not mutable — no consumer, and no detector, updates a fact in place.
- Not candle-coupled on read — consumers never join to the candle table; if they need a price they
  read `price_ref` off the fact.
