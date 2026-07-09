# Documentation Roadmap — Option Structure Engine (OSE-1)

The canonical architecture package. Design-only; no code until reviewed and approved. Each document
owns one concern, stands on its own, and contains a **Reuse vs New** section (OSE-1 Rule 5). The
package inherits the frozen Price Structure kernel and never modifies it (Rules 4, 11, 17).

## Document set

| Doc | Owns | OSE-1 rules it answers |
|---|---|---|
| `README.md` | What this is; the bet; reconciliation summary; reading order | 1, 4 |
| `00_RECONCILIATION_AND_VISION.md` | Why Option Structure next; how existing MSC assets map onto the kernel | 1, 4, 5 |
| `01_FACT_MODEL.md` | The immutable `option.*` facts; Swing→BOS→OB equivalent; primary vs derived; lifecycle | 8, 14, 15 |
| `02_DETECTOR_PIPELINE.md` | Capture → Primitive → Dynamics → Archetype; wrap existing math | 7, 15 |
| `03_STORE.md` | What belongs in the store; two stores / one contract; scope keys | 8, 10 |
| `04_CROSS_ENGINE_STRATEGY.md` | How it becomes a fact provider; cross-engine strategies; temporal alignment | 10, 11 |
| `05_ROADMAP.md` | Phased build sequencing; reuse-vs-new ratio; gates | 5 |
| `06_OWNERSHIP_AND_BOUNDARIES.md` | The single concern it owns; what it does NOT own; the sibling rule | 6, 10, 13, 14 |
| `07_VERSIONING.md` | The six version axes; reproducibility forever | 9 |
| `08_DETERMINISM_AND_INVARIANTS.md` | Determinism, immutability, no-look-ahead — the guaranteed invariants | 7, 8 |
| `09_SUBSTRATE_CONTRACT.md` | How it implements the frozen substrate + UTQL without changing the kernel | 4, 11, 17 |
| `10_FUTURE_ENGINES.md` | Designing so the platform is MORE reusable after this (ten-engine horizon) | 16 |
| `11_RISKS_AND_TRADEOFFS.md` | The architectural risks, the decisions taken, the trade-offs | — |

## The frozen kernel this package inherits (never redesigned — Rule 4)

Fact Substrate · Universal Fact Envelope · two-clock model (`formed_at`/`confirmed_at`) · Event
Sourcing · Structure Graph · UTQL · Query Engine · Validation Lab · Fact Backtester · Forward
Evaluator · Backtest ≡ Forward parity · family-driven Strategy Builder. All defined in
`docs/smc-engine-clasic/`. This package **reuses** them; it does not duplicate, improve, or replace
them.

## The required thinking process (applied to every section — OSE-1)

Before any design choice: (1) Can this reuse an existing component? (2) Deterministic? (3) Immutable?
(4) Versioned? (5) Compatible with Price Structure? (6) Preserves Backtest ≡ Forward? (7) Avoids
look-ahead? (8) Belongs in *this* engine? Any "No" → redesign before writing. Where a choice would
require changing a frozen kernel component, the design is wrong — find another solution (Rule 17).

## Status

Design in progress. Price Structure Engine V1 is complete and is the gold-standard architecture this
package inherits. Implementation begins only after this package is reviewed and approved.
