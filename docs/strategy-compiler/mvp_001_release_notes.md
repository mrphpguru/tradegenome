# Strategy Compiler MVP v1 — Release Notes (short)

**Milestone:** first end-to-end product proof — a trading idea compiles into structured artifacts,
visible in a browser.

**Try it:** `/admin/labs/strategy-compiler` → type `Buy when Close > EMA(5)` → **Compile**.

**You get:** Builder Projection · Canonical Projection · Explain Projection · Compilation Report
(plus collapsible AST + Resolved Symbols). Deterministic, no AI, nothing saved.

**Scope:** one strategy only (`Buy when Close > EMA(5)`); the mock parser rejects anything else. This
is an architecture-validation slice, not a production feature — all slice code lives under
`app/Domain/StrategyCompiler/Slice/` and is removable together with the Labs page.

**Quality gate at merge:** PHPUnit 187 / 2108 assertions · PHPStan level 6 clean · Pint clean.

**Not in this release (deferred to their own stories):** Drafts, Versions, persistence, authorization,
the production Visual Builder, a general parser, more indicators, execution/backtesting, AI.

**Next:** a product review (UX · compiler workflow · builder usability · direction) decides the next
milestone — driven by product value, not infrastructure completion.
