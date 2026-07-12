# MVP-001 — Developer Notes (architectural deltas per story)

Lightweight running notes for the MVP-001 slice (per CTO: no comprehensive per-story
design writeups; record only architectural deltas + developer notes). Full context lives in
`MVP-001_VERTICAL_SLICE_ROADMAP.md` (frozen). Per-story compliance reviews exist for 01–03.

## MVP-001-04 · Builder Projection
- `Slice/Projection/{BuilderProjection, BuilderBlock}`. Pure, read-only derivation of a nested
  human-labelled block tree from the AST (trader-first view). Type-switched on the six slice nodes.
- No public compiler-contract change. **Labs-page test: YES** — this is the first (and top) section
  the page renders.

## MVP-001-08 (minimal) · Strategy Compiler (Labs) page
- Domain: `Slice/SliceCompiler` (pure orchestrator: parser → resolution → Builder Projection) +
  `Slice/SliceCompilation` (result, grows with later projections).
- UI edge (outside `Slice/`, single permitted consumer): `App\Livewire\Labs\StrategyCompiler`
  (`#[Layout('components.app-layout')]`) + `resources/views/livewire/labs/strategy-compiler.blade.php`
  (+ recursive `partials/builder-block`), route `/admin/labs/strategy-compiler`, sidebar "Labs" group.
  Read-only, derive-on-render, nothing persisted. Placeholders for Canonical/Explain/Report light up
  in 05/06/07.
- **Isolation enforced by test** (`SliceIsolationTest`): only `app/Livewire/Labs/` imports `Slice\`.
- **Architectural finding / delta (flag):** roadmap-08 named "pipeline assembly (CompilerPipeline)".
  The mock-parser slice has **no AST-mutating passes** — the parser emits the final AST and
  resolution/projections are read-only *derivations*, not `Pass`es. So the `CompilerPipeline` (002/004)
  is not exercised by this slice; `SliceCompiler` composes the steps directly (reuse/composition over
  a forced abstraction, per CTO guidance). The pipeline earns its place when a real parser
  (Ollama/Claude) introduces normalization/intent-extraction passes. Public compiler contract
  unchanged; recorded here as a developer note, not a roadmap redesign.
- **Labs-page test: YES** — this *is* the page. Browser-verified (headless render): trader types
  the sentence → Builder Projection displayed.

## MVP-001-05 · Canonical Projection
- `Slice/Projection/CanonicalProjection` — execution-shaped payload derived directly from the resolved
  AST (entry buy/long, comparison `>`, refs with resolved symbol ids + params). No Version/lowering,
  deterministic (content-addressed ids). Wired into SliceCompiler/SliceCompilation; page section
  lights up (JSON). No public contract change. **Labs-page test: YES** — fills the Canonical section.

## MVP-001-06 · Explain Projection
- `Slice/Projection/ExplainProjection` — ordered descriptive fragments (source → AST → symbols →
  canonical), facts only (vocabulary-guarded test). Wired into SliceCompiler; page section lights up
  as a numbered list. No public contract change. **Labs-page test: YES**.

## MVP-001-07 · Compilation Report
- `Slice/Projection/CompilationReport` — read-only aggregate summary (input, ast id, canonical hash,
  fully-resolved status, reference/symbol/diagnostic counts). All fields content-derived → byte-stable
  determinism metadata. Wired into SliceCompiler; final page section lights up. No public contract
  change. **Labs-page test: YES** — completes the page (Builder + Canonical + Explain + Report).

### MVP-001 status
Phase A (01, 02) + Phase B (03–08) complete. The Labs page at /admin/labs/strategy-compiler now
shows all four artifacts for "Buy when Close > EMA(5)". CompilerPipeline deliberately NOT forced in
(no AST-mutating passes in the mock slice — CTO-approved finding).
