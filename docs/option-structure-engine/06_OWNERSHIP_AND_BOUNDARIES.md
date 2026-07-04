# 06 · Ownership & Boundaries

OSE-1 Rules 6, 10, 13, 14. Defines exactly what the Option Structure Engine owns, what it must never
own, and its sibling relationship to Price Structure.

## 1 · The single concern it owns

> **Converting option-chain structure into immutable facts.**

Nothing more. It reads captures, detects structure, and appends `option.*` facts to the shared store.
Every question of "what does it mean" or "what should we do" belongs to a consumer.

## 2 · What it explicitly does NOT own

| Not owned | Owner |
|---|---|
| Execution / order routing | Execution engine (future) |
| Automation | Automation layer (after cross-engine) |
| Strategy evaluation / backtest / forward | The shared Fact Backtester / Forward Evaluator |
| Coaching / explanations | AI Coach (a consumer) |
| Dashboards / cockpit / UI | Consumer surfaces |
| Analytics / reporting | Analytics layer |
| Salience ("what to surface") | A Lens over facts (`MK-1_SALIENCE`) — interpretation, not detection |
| Predictions / recommendations / opinions | Nothing — the engine never predicts (Rule 14) |

The engine emits **structural observations only** — never "bullish", "bearish", "good setup". A
`option.archetype = at_support` fact is a structural statement, not a recommendation.

## 3 · The sibling rule (Rule 10)

```
Price Structure Engine        Option Structure Engine
        │                              │
        └──────── shared Fact Substrate ───────┘
                          │
                   Strategies consume both
```

- Price Structure and Option Structure are **siblings**. Neither depends on the other.
- **One engine never calls another.** A strategy that combines them does so by querying *facts* from
  each via UTQL — not by one engine invoking the other.
- Both publish to the shared substrate; consumers federate. This is the rule that keeps engines
  independently buildable, testable, versionable and replaceable.

## 4 · Inbound & outbound boundaries

- **Inbound (the only thing it reads):** `OptionChainCapture` (+ the day's frozen-open baseline) — the
  raw chain. It reads nothing else — no price facts, no strategies, no consumers.
- **Outbound (the only thing it produces):** `option.*` facts on the shared store. It calls no
  consumer and knows no consumer exists. This is the detection≠interpretation boundary
  (`docs/smc-engine-clasic/02`), enforced the same way (a detector importing a consumer namespace is a
  design error).

## 5 · Consumers (who reads its facts — none of which it knows about)

Strategy Factory (via UTQL) · AI Coach · the market cockpit · Validation Lab · backtest/forward. Each
reads facts through the Query Engine; none is referenced by the engine.

## 6 · Reuse vs New

- **Reuse:** the ownership model, the detection≠interpretation boundary, the "engine emits facts,
  consumers interpret" stance — all inherited verbatim from Price Structure. The sibling-on-substrate
  pattern is the substrate's design (`24`).
- **New:** only the *identity* of the concern — "option-chain structure → facts". No new boundary
  *mechanism* is introduced; this document instantiates the existing ones for a second engine.
