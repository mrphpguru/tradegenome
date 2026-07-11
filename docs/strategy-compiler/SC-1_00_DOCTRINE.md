Strategy Compiler Doctrine
The Strategy Compiler Doctrine defines the permanent architectural laws governing every component of the Strategy Compiler. Every future design and implementation must conform to these doctrines.

What makes a Doctrine

A statement is a Doctrine only if it satisfies all four acceptance tests:
- Timeless — still true 10 years from now.
- Architectural — defines the system, not an implementation.
- Non-negotiable — violating it means the architecture is wrong.
- Universal — every module in the Strategy Compiler must obey it.

Doctrine 1 — The Strategy Compiler assists the trader; it never owns the strategy
- Ownership: the trader owns the strategy and is responsible for its behaviour.
- The compiler converts trader intent into a structured, executable representation.
- Compiler may: Understand, Extract, Organize, Validate, Explain.
- Compiler must never: Invent entries, exits, stops, targets, risk rules, or optimise profitability without explicit trader consent.

Doctrine 2 — Natural language is never executable
- Human intent flows: Human Intent → Strategy Compiler → Canonical Strategy → Strategy Engine.
- The execution engine must only receive a canonical strategy; it must never parse English.

Doctrine 3 — The Canonical Strategy is the single source of truth
- One canonical strategy representation is consumed by backtest, forward-test, deployment, and analytics.
- No parallel or divergent representations; one execution logic for all consumers.

Doctrine 4 — Only the trader can authorize a Strategy Version
- AI may generate, validate, or explain, but only the trader authorizes a Strategy Version for execution.
- Authorization is an explicit user action that creates a new, versioned canonical strategy.

Doctrine 5 — Preserve intent; never reinterpret
- The compiler must faithfully preserve the user's intent.
- It must not change rules (e.g., "two candles" → "three candles") or substitute different indicators.
- Any transformation must be explicit, visible, and approved by the trader.

Doctrine 6 — Execution is deterministic after compilation
- Once a Canonical Strategy is produced, all downstream steps (backtest, forward-test, deployment, analytics) are deterministic.
- No runtime AI, interpretation, or guesswork may alter execution logic post-compilation.
- Determinism protects reproducibility and auditability.

Motto

The Strategy Compiler exists to faithfully transform trader intent into deterministic execution without altering that intent.
