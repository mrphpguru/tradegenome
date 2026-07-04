# 30 · Unified Trade Query Language (UTQL)

The single query surface across **every** deterministic engine in TradeGenome. A strategy, a
playbook, the AI Coach, a backtest — all ask questions in one language, and the engines that answer
are pluggable providers behind it. This is the architectural move that turns a collection of engines
into a trading operating system.

> UTQL is the north-star. The Price-Structure Query Engine (`07`) is its **first provider**. It is
> built incrementally: single-engine today, federated as each engine adopts the Fact Substrate (`24`).

## 1 · The problem it solves

Without UTQL, Strategy Factory would query Price Structure one way, Option Structure another,
Behavior another — coupling every consumer to seven engines' internals and re-implementing as-of-T
honesty seven times. One forgetful integration leaks look-ahead into every strategy built on it.

UTQL inverts the dependency: **engines implement one contract; UTQL federates them; consumers speak
one language and never learn where a fact came from.**

## 2 · Shape

```
WHEN  Price.BOS(direction: bull)
AND   Price.OrderBlock(state: live, direction: bull).containsPrice()
AND   Option.CallWallBuilding(within: band)
AND   Behavior.NotRevengeTrading()
AND   Market.Trending(direction: up)
AND   Execution.WithinRisk()
THEN  BUY
```

- **Namespaced predicates.** `Engine.Fact(args)` — the namespace (`Price`, `Option`, `Behavior`,
  `Market`, `Execution`, `Opportunity`, `Macro`, …) selects the provider; the predicate selects a
  fact type or a provider-published condition.
- **Composable** with `AND / OR / NOT`, windows (`within`, `since`), and geometry
  (`containsPrice`, `near`).
- **Temporal by default.** Every predicate is evaluated *as of* the strategy's current bar; the
  language has no way to reference the future.

The concrete grammar/AST lives in `19` (API & query contracts); this doc owns the *model*.

## 3 · Providers and the federation contract

Each engine registers as a **UTQL provider** by implementing the Fact Substrate contract (`24`):

- a **namespace** (`Price`, `Option`, …);
- a **fact/condition catalog** (which predicates it answers, their args, their `price_ref` shapes);
- an **as-of-T resolver** that returns only facts with `confirmed_at ≤ anchor` (the provider's own
  Query Engine — for Price Structure that is `07`).

```
UTQL Engine
 ├─ provider: Price     → Price Structure Query Engine (07)     [first]
 ├─ provider: Option    → Option Structure (MSC) Query Engine   [second]
 ├─ provider: Behavior  → Behavior Store
 ├─ provider: Market    → Market State engine
 ├─ provider: Execution → Execution Store
 └─ provider: Opportunity · Macro · (future)
```

Registering a provider makes its whole vocabulary available to every strategy, playbook and Lens —
**no consumer changes**. This is the same registry pattern used everywhere in the product (Strategy
Factory capability/cloner registries, the Lens registry, the Fact registry).

## 4 · Non-look-ahead across engines (the hard guarantee)

Federation must not weaken honesty. UTQL enforces a **single anchor** per evaluation: given `as_of =
T` on the strategy's `(symbol, timeframe)`, every provider is asked for facts with `confirmed_at ≤
T` **in its own clock**, correctly aligned across timeframes and engines. A cross-engine query can
never see an option-chain fact or a behavior fact that was not yet knowable at the price bar being
evaluated. The alignment rules live with multi-timeframe/multi-engine scoping (`16`).

Because honesty is enforced at the UTQL layer *and* each provider's query engine, it holds by
construction for every strategy — no integration can opt out.

## 5 · Determinism & reproducibility

A UTQL evaluation is a **pure function of `(participating stores, anchor, query, provider versions)`**.
Same inputs → identical truth value, forever. A strategy's backtest is therefore reproducible and a
live signal is identical to its backtested self at the same bar. Provider versions are part of the
evaluation key, so a detector upgrade in any engine is a visible, versioned change (`14`, `24`).

## 6 · What compiles to UTQL

- **Lens conditions** (`08`) — a methodology's named conditions are UTQL fragments over one engine.
- **Playbook definitions** (`32`) — a named pattern is a UTQL composition (often single-engine now,
  multi-engine later).
- **Strategy Factory strategies** (`20`) — a deployed strategy is a UTQL query bound into the existing
  sequential-process state machine; the machine evaluates UTQL as-of each bar.

One language, three altitudes: fragment (Lens) → pattern (Playbook) → deployed query (Strategy).

## 7 · Why this is the highest-leverage long-term decision

- **Additive power.** A new engine → every existing strategy can immediately use its facts.
- **Decoupling.** Strategy Factory depends on *UTQL*, not on seven engines. Engines evolve behind the
  contract.
- **Honesty, once.** As-of-T + no-look-ahead is guaranteed at the federation layer for all consumers.
- **The moat compounds.** Every new fact type in any engine enriches every strategy, playbook and
  Lens across the whole product — not just its own engine.

## 8 · Build posture

- **v1:** single provider (Price Structure). UTQL is a thin façade over `07`; proves the grammar.
- **v2:** add the Option Structure provider (MSC). Two providers validate the federation + alignment
  rules — the real test of the contract.
- **v3+:** Behavior, Market State, Execution, Opportunity, Macro as they adopt the Fact Substrate.

Never big-bang. Each provider is an additive registration; the language is stable from v1.
