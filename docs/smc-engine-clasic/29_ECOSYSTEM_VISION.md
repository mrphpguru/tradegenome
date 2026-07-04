# 29 · Ecosystem Vision — from platform to trading product (5-year view)

The Tier-1 kernel is a beautifully honest *structure database*. But a database is not a product. A
trader never thinks "Bullish BOS + Order Block + FVG + Liquidity Sweep" — they think **"Breaker
Retest"**, **"Judas Swing"**, **"Power of Three"**. This document adds the layers that carry the
platform from *facts* to a *trading ecosystem*, and states, as product architect, which belong and
in what order.

## 1 · The complete stack

```
DETERMINISTIC ENGINES   Price Structure · Option Structure(MSC) · Behavior · Market State ·
(facts → store)         Execution · Opportunity · Macro · (future)
        │                             all implement the shared Fact Substrate (24)
        ▼
UNIFIED TRADE QUERY      federated, temporal (as-of-T), no-look-ahead query across ALL engines
LANGUAGE  (UTQL, 30)     Price.BOS() · Option.CallWallBuilding() · Behavior.NotRevengeTrading() …
        │
   ┌────┴───────────────┐
   ▼                    ▼
LENS (08)            KNOWLEDGE (31)     definitions · relationships · examples · mistakes ·
methodology          semantic +         best practices  →  powers AI Coach + reuses the
vocabulary over      educational        Strategy Library "Learning Assets" already shipped
facts; compiles      layer over
to UTQL              facts/terms/playbooks
   │                    │
   ▼                    │
PLAYBOOK (32)  ◄─────────┘   named trading pattern = a UTQL/Lens composition + entry zone +
                              risk model  (Breaker Retest, Turtle Soup, AMD, OB Mitigation …)
        │
        ▼
TEMPLATE (33)          playbook + bound parameters (instrument · timeframe · style · risk)
        │                     → one click from deployable
        ▼
STRATEGY FACTORY /     deploy template → user-owned Strategy — reuses the EXISTING
LIBRARY (shipped)      clone → lab → backtest → forward → deploy spine
        │
        ▼
COMMUNITY /            playbooks · templates · strategies as shared assets with COMPUTED
MARKETPLACE (34)       stats (win rate · RR · popularity) from real forward results —
                       provenance-first, exactly like the Library's reference backtests
```

Read it top-down as *dependency*, bottom-up as *user journey*: a user browses the marketplace,
picks a playbook, deploys a template, and a strategy runs — evaluating UTQL over facts that seven
engines produced, none of which the strategy knows by name.

## 2 · The five additions — verdict

| Addition | Verdict | Why | Doc |
|---|---|---|---|
| **Playbook Layer** | **Adopt now** | The missing layer. Traders reason in named patterns, not primitives. Without it we expose raw facts and lose 90% of the value. | `32` |
| **Unified Trade Query Language** | **Adopt as north-star; build incrementally** | Generalizes the Fact Substrate into one query surface across all engines. Makes Strategy Factory engine-agnostic. The single highest-leverage long-term decision. | `30` |
| **Knowledge Layer** | **Adopt now (scoped)** | The AI Coach's foundation and the semantic home of definitions/relationships. Reconciles the already-shipped Learning Assets. Keep it a semantic layer, not a CMS. | `31` |
| **Strategy Templates** | **Adopt now** | The bridge from abstract Playbook to a deployable Strategy. Maps directly onto the existing Library clone→deploy flow. | `33` |
| **Community / Marketplace** | **Design-for now, build last** | Powerful network effect, but needs a user base and *computed* stats. Reserve the seams (assets are identifiable, versioned, provenance-stamped); don't build the social product pre-PMF. | `34` |

## 3 · Why UTQL is the keystone long-term bet

Today each consumer would query each engine's store directly. That couples Strategy Factory to seven
engines' internals and re-implements as-of-T honesty seven times. **UTQL inverts this:** every engine
implements the Fact Substrate contract (`24`); UTQL federates them behind one temporal, no-look-ahead
query surface; a strategy composes across engines without knowing where a fact came from:

```
WHEN  Price.BOS(bull)  AND  Option.CallWallBuilding()  AND  Behavior.NotRevengeTrading()
AND   Market.Trending()  AND  Execution.WithinRisk()   THEN  BUY
```

Add a new engine → every strategy can use it, no Strategy-Factory change. This is how a collection of
engines becomes a *trading operating system*. The Price-Structure Query Engine (`07`) is UTQL's first
provider; Lens conditions (`08`) and Playbook definitions (`32`) compile *to* UTQL.

## 4 · How this reconciles with what already ships

- **Strategy Library + clone→deploy** → Templates *are* the generated library entries; the Library is
  where they're browsed and cloned. No new deploy spine.
- **Reference backtests (computed, provenance-first)** → the exact pattern Community stats follow;
  "58% win rate over 145 strategies" is computed from forward results, never authored.
- **Learning Assets (educational media)** → a Knowledge-Layer content store; the Knowledge Layer gives
  it structure (definitions/relationships keyed to fact types, Lens terms, and playbooks).
- **MSC Option Structure engine** → the second Fact-Substrate engine and UTQL's second provider.

Nothing here is a rewrite; it is the connective tissue that turns shipped pieces into an ecosystem.

## 5 · Sequencing (what to build when)

1. **Now / near:** finish the Price Structure platform kernel; introduce the **Playbook** and
   **Knowledge** models (design), because they shape the fact vocabulary and the store's semantic keys.
2. **As the second engine matures:** stand up **UTQL v1** federating Price Structure + Option Structure
   (two providers prove the contract), and **Templates** onto the Library.
3. **Post-PMF:** **Community/Marketplace** once enough strategies run to make computed stats meaningful.

Design everything for the end-state; build in this order.

## 6 · Product principles this adds to the kernel principles

- **Users compose *patterns*, not primitives.** Raw facts are an implementation detail; the Playbook
  is the unit of trader thought.
- **Strategies are engine-agnostic.** They query UTQL; engines are pluggable providers behind it.
- **Stats are computed, never authored.** Every performance number in the marketplace traces to real
  forward results with provenance — the Library's discipline, applied to community.
- **Knowledge is structured, not just stored.** Definitions and relationships are first-class so the
  AI Coach reasons over them, not just displays them.
