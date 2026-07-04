# Engine Platform — the generic parent for every deterministic engine

> **Design-only.** The platform milestone inserted before Option Structure implementation (owner:
> "Approved with amendments"). Freezes what *every* deterministic fact engine is, so Price Structure,
> Option Structure and the eight engines after them conform to one contract instead of each
> re-inventing the shape.

## Why this exists

TradeGenome's long-term architecture is **many deterministic market-intelligence engines feeding one
Strategy Factory**:

```
Price Structure ✅   Option Structure 🚀   Liquidity   Market State   Behavior
Execution            Macro                 News        Sentiment      Fundamental
```

Each is the same *shape*: read a raw input, detect structure, emit immutable versioned as-of-T facts
onto the shared substrate, consumed via UTQL. Building that shape ad-hoc per engine invites drift.
This package makes the shape **explicit and frozen** — a generic parent that each engine declares
against (Manifest), obeys (Contract), and is gated by (Checklist).

## What was learned

Price Structure was built first and *became* the reference. Option Structure's architecture proved the
substrate survives a structurally different engine (a chain, not candles; a capture, not a bar). The
platform is the **abstraction extracted from those two** — not a new design, the common truth of both.

## The three frozen artifacts

| Artifact | Answers | Doc |
|---|---|---|
| **Engine Manifest** | *What is this engine?* — its declared identity + shape | `00_ENGINE_MANIFEST.md` |
| **Engine Contract** | *What must this engine do?* — the behavioural obligations | `01_ENGINE_CONTRACT.md` |
| **Engine Checklist** | *Does this engine conform?* — the gate before it ships | `02_ENGINE_CHECKLIST.md` |
| **Conformance** | Price Structure conforms · Option Structure conforms | `03_CONFORMANCE.md` |

## Relationship to existing docs

The **Fact Substrate** (`docs/smc-engine-clasic/24`) is the *data contract* core of the Engine
Contract. This package generalises it into a full engine contract (adding the Manifest declaration,
sibling isolation, backfill/rebuild, and UTQL-provider registration) and adds the conformance process.
It does **not** replace the substrate or any kernel component (OSE-1 Rule 17).

## Rule 18 · Platform Stability Rule (governs the platform build)

The first implementation of the Engine Platform is an **extraction, not a refactor**. Make the
existing Price Structure Engine explicitly conform to the platform **without changing any observable
behaviour**. Success is measured by *identical* outputs, Backtest ≡ Forward parity, Strategy Builder
behaviour, Validation Lab behaviour, and (future) UTQL results. If any existing behaviour changes, the
extraction has failed. The platform **emerges from** the existing implementation; it never replaces it.
Platform-first, feature-second. Every platform-build commit must be independently releasable, compile,
pass the full suite, and preserve parity — the repository is never left in an intermediate architecture.

## Sequence (owner-approved)

1. **Freeze this platform** (Manifest / Contract / Checklist) — design, now.
2. **Platform build** — extract the shared Engine contract in code; make Price Structure conform
   explicitly (if needed).
3. **Option Structure** — build as the *first consumer* of the platform (its architecture is already
   designed: `docs/option-structure-engine/`).
4. **Liquidity / Behavior / Market State / …** — each a new conforming engine.

No engine implementation begins until this platform is reviewed and approved.
