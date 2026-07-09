# 03 · The Store

Answers **Q4 (what belongs in the Fact Store)**. Option Structure stores facts on the **same substrate**
as Price Structure (`docs/smc-engine-clasic/06`, `24`) — an append-only, immutable, versioned fact log
+ disposable projections — in its own `option.*` partition.

## 1 · What is stored

- **`option.*` facts** — the primary + derived facts of `01`, each with the full universal envelope:
  `fact_id` (content hash), `fact_type`, `underlying` (= symbol), `series`/`expiry`, `cadence`
  (= timeframe slot), `formed_at` (capture index/ts), `confirmed_at`, `price_ref`, `direction`,
  `attributes`, `derived_from`, versions, `derivation_run_id`, `lifecycle_of`.
- **Graph edges** — an `option.archetype` fact derives from the `option.call_wall` / `put_wall` /
  `concentration` facts it was classified from; a `wall_migration` from the two wall facts. Provenance
  + cascade, same as Price Structure (`04`).
- **Derivation runs** — every detection pass over a capture range at pinned versions.
- **Projections** — the hot reads: current archetype, live (undefended-not-broken) walls, current gap
  state. Derived from the log, rebuildable, never a source of truth.

## 2 · What is NOT stored here

- **Raw captures** — `OptionChainCapture` already stores those (the input, like the candle table).
  Facts reference a capture; they do not duplicate the chain.
- **PrimitiveSet as a blob** — it is *decomposed* into individual facts, not stored whole (so each fact
  is independently queryable, versioned, and joinable).
- **Salience / cockpit state** — interpretation, not facts.

## 3 · Scope & keys

Scoped by `(underlying, series/expiry, cadence)`. The "series/expiry" dimension is the option-specific
addition — a fact belongs to a specific expiry (weekly/monthly). Cross-expiry structure (term
structure) is a *future* derived family, not MVP. Indexed for the as-of-T hot path:
`(underlying, series, cadence, confirmed_at_index)`.

## 4 · The two-store relationship (the important design point)

TradeGenome now has two fact stores on one substrate:

```
Price Structure Store   (symbol, timeframe)      facts from candles
Option Structure Store  (underlying, series, cadence)  facts from the chain
        └──────────────── shared Fact Substrate (24): same envelope, versioning, as-of-T query ───┘
                                              │
                                              ▼
                                    UTQL federates both (30)
```

They are **separate stores, one contract**. A cross-engine query does not join tables — it asks UTQL,
which asks each store's as-of-T resolver and aligns their clocks (`04 §4`). Adding the Behavior /
Market-State stores later is the same pattern.

## 5 · Guarantees (inherited, unchanged)

Idempotent + immutable writes · as-of-T no-look-ahead reads · full rebuildability from captures +
versions · auditability via runs + graph. All enforced by the shared substrate, not re-implemented.

## 6 · Storage-growth note

Captures are 5-min; a session is ~75 captures × a handful of fact types × underlyings — far smaller
than m1 candle structure. Storage is not the constraint here; **capture continuity** (MSC-0) is
(`00 §5`). Retention/compaction follow the substrate policy (`docs/smc-engine-clasic/17`).

## 7 · Reuse vs New

- **Reuse:** the entire storage model — append-only immutable fact log, graph edges, derivation runs,
  projections, idempotent/as-of-T guarantees — from the shared substrate (`06`, `24`). The raw-capture
  store (`OptionChainCapture`) already exists and is the input.
- **New:** only the `option.*` **partition** (its own scope key `(underlying, series, cadence)` and
  indexes) and the option fact-type registry entries. Whether it is a partition of the generic fact
  table or a sibling table on the same schema is a build-time decision (`05` P0) — either way the model
  is the substrate's, not a new one.
