# Price Structure Platform — Architecture Package

> **Design-only.** This folder is the canonical architecture that future implementation follows.
> No code is written until the package is frozen. Working name of the program: **Structura** — the
> Price Structure Platform. "SMC" is the *first methodology* built on it, not the platform itself.

## What this is

A **deterministic price-structure platform**: an engine that reads raw candles and detects
**immutable market-structure facts** (swings, breaks of structure, liquidity, imbalances, order
blocks), stores each as a first-class, versioned, event-sourced entity, and exposes them through a
**temporal query engine**. Consumers — Strategy Factory, AI Coach, chart overlays, backtesting,
forward-testing, automation, research — **query facts; they never re-scan candles.**

It is **not** an indicator, not a chart drawing, not a TradingView clone. It is a *price-structure
database*. Smart Money Concepts is the first **Lens** (methodology) that interprets the facts; ICT,
Wyckoff, Dow, Price Action, Breakout, Support/Resistance and Trend-Following are future Lenses on
the same facts.

## Reading order

Start with `DOCUMENTATION_ROADMAP.md` — it lists every canonical document, what each one owns, the
dependency order between them, and the improvements this package makes over the originally-proposed
structure. Then read the **Foundations** tier (00→08) before any layer or integration doc.

## Relationship to the rest of TradeGenome

This is the second "deterministic fact engine" in the product, after the MSC **Option Structure**
engine. `24_FACT_SUBSTRATE_CROSS_ENGINE.md` defines the shared kernel the Price Structure Store,
Option Structure Store, Behavior Store, Execution Store and AI Store all sit on — one philosophy,
one fact envelope, one versioning model, one temporal query contract, five domains.

## Status

Design in progress (started 2026-07-04). See `DOCUMENTATION_ROADMAP.md` for per-document status.
The `structure_smc` execution family already exists as a registered id in the Strategy Factory
(`ExecutionFamily::StructureSmc`) with no provider yet — this platform is what will power it.
