# 07 · The Structure Query Engine

The single read API for the platform. Every consumer — Strategy Factory, AI Coach, chart overlay,
backtest, automation, research — reads facts **only** through this engine. Its defining property:
**every query is temporal (as-of a point in time) and cannot look ahead.** Backtest honesty is
enforced here, once, for everyone.

## 1 · The as-of-T contract

Every query is evaluated **as of** an anchor — a bar index or timestamp on a `(symbol, timeframe)`.
The engine returns only facts with `confirmed_at ≤ anchor`. A fact anchored earlier (`formed_at`) but
confirmed later is **invisible** until the anchor reaches its `confirmed_at`.

```
query(symbol, timeframe, as_of = T, …) ⟹ { facts | fact.confirmed_at_index ≤ T }
```

Consequences:

- **No repainting.** As-of bar 500 you see exactly what was knowable at bar 500 — re-asking later
  with the same anchor gives the identical answer.
- **No look-ahead — structurally.** A consumer *cannot* accidentally use future structure, because
  the engine will not return it. Honesty is not a discipline each consumer must remember; it is a
  property of the only door in.
- **Live == backtest.** A live signal at bar T and a backtest evaluating bar T read the same facts.

An explicit `as_of = now` is the live case; it is the same code path.

## 2 · Query surface (capabilities, not syntax — syntax is `19`/`22`)

- **Existence / latest.** "Is there a bullish BOS as of T?" · "The latest external swing high before T."
- **State projections.** "Order blocks that are `live` as of T" — resolves lifecycle facts via `05 §2`.
- **Windowed.** "Any liquidity sweep above in `(t0, T]`."
- **Geometric.** "Order blocks whose zone contains price P" — via `price_ref`, never a candle scan.
- **Graph.** "Order blocks derived from a BOS that broke an *external* swing" — traverses `04`.
- **Multi-scope.** Join facts across timeframes/symbols for confluence (`16`) — still each as-of-T.

All of these are compositions the Lens framework (`08`) names into methodology conditions.

## 3 · Determinism & purity

- A query is a **pure function of `(fact log, projections, anchor, params)`** — no wall-clock beyond
  the explicit anchor, no randomness, no candle access.
- Same store + same query + same anchor ⟹ identical result, forever. This is what makes a backtest
  reproducible and a research result citable.

## 4 · Why the engine — and not each consumer — owns honesty

If each consumer filtered `confirmed_at` itself, one forgetful consumer would silently introduce
look-ahead and poison every backtest built on it. Centralizing the filter means:

- the invariant is written and tested **once**;
- a new consumer inherits honesty for free;
- audits have a single choke-point to verify.

This mirrors the platform's other central guarantees (immutability in the store, determinism in
detectors): **safety by construction, not by everyone remembering.**

## 5 · Performance posture

- **Hot path → projections.** Common as-of-now questions ("current trend", "open order blocks") hit
  materialized projections (`06 §2`), not the raw log.
- **As-of-T history → indexed log scans** bounded by `(symbol, timeframe)` partition and
  `confirmed_at` index (`17`, `18`).
- **Batch (backtest) → set-based.** A backtest over a range asks for the *stream* of facts by
  `confirmed_at` once and walks it, rather than issuing a query per bar (`23`).

## 6 · Contract guarantees (test-guarded)

1. No result ever contains a fact with `confirmed_at > anchor`.
2. Repeating a query with the same `(store version, anchor, params)` returns byte-identical results.
3. The engine touches no candle table and no detector — reads are pure over the store.
4. State projections returned by the engine equal the log-derived state rules of `05 §2` for the
   given anchor.
