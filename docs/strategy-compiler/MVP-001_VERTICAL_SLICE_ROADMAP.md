# MVP-001 — Strategy Compiler Vertical Slice (Architecture Validation Roadmap)

> **Status: PLAN ONLY — no implementation.** Product-architect + engineering-lead roadmap.
> This milestone proves the *existing* compiler architecture can transform **one** deterministic
> strategy end-to-end, **in complete isolation** from persistence, authorization, UI, and runtime.
> It is an architectural validation harness, **not** a production feature.
>
> **Refinement (CTO, 2026-07-12):** MVP-001 is a *pure* validation slice. It **does not touch** the
> Draft / Version lifecycle, `CompilerHost`, persistence, or authorization. The lifecycle-coupled
> "AST-Carrying Draft" is replaced by a lightweight **Builder Projection** derived directly from the
> AST; the slice likewise emits a **Canonical Projection**, an **Explain Projection**, and a
> **Compilation Report** directly from the compiler pipeline. Drafts, Versions, the Visual Builder,
> and the production Canonical Strategy are integrated later through their own engineering stories.

The single supported strategy:

> **Buy when Close > EMA(5)**

---

## 1. Milestone Objective

Prove that the compiler infrastructure built across SC-ENG-001…006 + 009 (+ 010, see gate) can take
one trader sentence and produce, deterministically and with no AI, a chain of **read-only
projections**:

**Strategy AST · Symbol Resolution · Builder Projection · Canonical Projection · Explain Projection ·
Compilation Report.**

Success is measured by *integration in isolation*, not features: every architectural seam (parse →
AST → symbols → resolve → project → report) must connect and round-trip deterministically, while the
compiler pieces stay free of persistence, authorization, UI, and runtime. The milestone's real
output is **confidence + a gap list** that de-risks the remaining Semantic Layer, lowering, and
production-integration stories.

### What this milestone deliberately does NOT build or touch
Natural-language understanding · AI Gateway / Ollama / Claude · a real/general parser · more than one
indicator · optimization · execution · backtesting · a general node taxonomy · a production Visual
Builder · **and — per the CTO refinement — the Draft/Version lifecycle, `CompilerHost`, persistence,
authorization, and any UI/runtime concern.** Everything is hardcoded/deterministic to the one
sentence and derived on read.

### Architectural-hygiene rules (binding)
1. **Quarantine.** All slice-specific concretions (6 node types, mock parser, projections, report,
   demo command) live under `App\Domain\StrategyCompiler\Slice\` (tests under
   `tests/…/StrategyCompiler/Slice/`). They are **validation scaffolding**, explicitly superseded by
   the general stories. Nothing in `Slice/` may be mistaken for the general compiler; nothing outside
   `Slice/` may depend on it.
2. **No lifecycle coupling.** No `Slice/` code may reference `CompilerHost`, `Draft`, `Version`,
   `InMemoryDraftStore`, authorization, persistence, or any Livewire/HTTP/UI type. The only Laravel
   edge is the demo command (MVP-001-08).
3. **Projections are read-only, derived-on-read.** Every projection is a pure function of the AST +
   resolution + pipeline output. No mutation of the AST, the Symbol Table, or anything else.
4. **Removable (CTO rule, 2026-07-12).** The entire `Slice/` namespace is *temporary validation
   scaffolding*. No production subsystem may depend on it, and it MUST be removable in a single
   deletion once the production implementation exists. An automated check (MVP-001-08) enforces that
   nothing outside `Slice/` imports from `Slice/`.

---

## 2. User Journey

1. A trader types `Buy when Close > EMA(5)` (or triggers the demo command with that fixed input).
2. The **mock parser** recognises exactly this sentence and emits a **Strategy AST** (with source
   references + provenance). Any other input → an explicit, deterministic "unsupported in MVP-001"
   error.
3. The **compiler pipeline** runs deterministic passes over the AST: input normalization →
   **symbol population + reference resolution** → **canonical-projection** (lowering phase).
4. From the pipeline's resolved AST, the slice derives read-only projections:
   - **Builder Projection** — nested, presentation-shaped block tree (the "how a builder would show
     it" view). *This stands in for a Draft/Visual-Builder without any lifecycle.*
   - **Canonical Projection** — execution-shaped payload (the canonical *shape*, derived directly —
     **not** lowered from a Version, no authorization).
   - **Explain Projection** — provenance-chain fragments (source → AST → symbols → canonical).
5. A **Compilation Report** aggregates the whole run: input, AST summary, symbol resolution, the three
   projections, diagnostics, and determinism metadata.
6. The **demo command displays** the Compilation Report (all outputs) as readable, structured text.

Target AST for the slice:

```
StrategyRoot (root · strategy)
└── EntryNode (structural · entry · name="buy", side="long")
    └── ConditionNode (behavioral · condition)
        └── ComparisonNode (expression · comparison · op=">")
            ├── MarketFieldReference (reference · market_field · field="close")
            └── IndicatorReference   (reference · indicator · fn="ema", period=5)
```

Symbols (root scope): `market:close` and `indicator:ema(5)` (attributes `{period:5}`).
References resolve `market:close` and `indicator:ema(5)` to those symbols.

---

## 3. Architecture Mapping — reuse vs. new

| Slice stage | Existing infra reused | New (slice-scoped, quarantined) |
| :--- | :--- | :--- |
| Parse → AST | `StrategyNode`/`NodeProvenance` (005), `NodeIdGenerator`/`AstAssembler` (006), `SourceRef` value object (001, non-lifecycle) | 6 concrete nodes; mock parser |
| Symbol table | `SymbolTable`/`SymbolRegistry` (009) | slice symbol population |
| Resolution | `ReferenceResolver`/`SymbolTableResolver` (010 — **gate**), traversal (003) | reference extraction from AST |
| Pipeline | `Pass`/`PassRunner` (002), `CompilerPipeline`/`PipelineBuilder` (004) | 3 slice passes (normalize, resolve, canonical-projection) |
| Builder Projection | AST traversal (003) | `BuilderProjection` builder |
| Canonical Projection | pass framework, lowering phase (002) | `CanonicalProjection` (derived, no Version) |
| Explain Projection | `SourceRef` + provenance (005) | `ExplainProjection` builder |
| Compilation Report | — | `CompilationReport` aggregate |

**Explicitly NOT reused (by CTO decision):** `CompilerHost`, `Draft`, `Version`,
`InMemoryDraftStore`, authorization, `ExplainTrace` lifecycle DTO. The slice proves the projection
*shapes* are derivable; production Drafts/Versions/Visual-Builder/Canonical integrate later via
SC-ENG-007/008/014 + dedicated Visual-Builder / Explainability stories.

---

## 4. Engineering Stories

> IDs `MVP-001-0x`. Every story follows the standing engineering standard: feature branch → PHPUnit +
> Pint + PHPStan → Architecture Compliance Review + ADRs + Tech-Debt notes + DoD → stop for review.
> All code under `App\Domain\StrategyCompiler\Slice\`; hygiene rules (§1) are enforced per story.

### MVP-001-01 · Slice AST Node Types
- **Objective:** The six concrete `StrategyNode` subclasses needed for `Close > EMA(5)`.
- **Scope:** `StrategyRoot`, `EntryNode`, `ConditionNode`, `ComparisonNode`, `MarketFieldReference`,
  `IndicatorReference`. Each declares `category`/`nodeType`/`payload`, derives its id via
  `NodeIdGenerator` (006), and is immutable. No other node types; no validation.
- **Dependencies:** SC-ENG-005, SC-ENG-006.
- **Deliverables:** node classes + unit tests; compliance review.
- **Acceptance Criteria:** nodes immutable; content-addressed ids; canonical `toArray`; compose into
  the exact target tree; identical trees → identical ids.
- **DoD:** gate green (PHPUnit/Pint/PHPStan); review; quarantined namespace; no lifecycle references.

### MVP-001-02 · Deterministic Mock Parser (text → AST)
- **Objective:** Turn the fixed sentence into the slice `StrategyAst`.
- **Scope:** `MockStrategyParser` recognising exactly `Buy when Close > EMA(5)` (after trivial
  normalization: trim/case/whitespace); builds the tree from MVP-001-01 nodes + `AstAssembler`, with
  `SourceRef`s attached; any other input → deterministic `UnsupportedStrategyException`. **No grammar,
  no NL, no AI.**
- **Dependencies:** MVP-001-01, SC-ENG-006, `SourceRef` (value object).
- **Deliverables:** parser + tests.
- **Acceptance Criteria:** exact input → deterministic AST (stable ids across runs); source refs
  present; unsupported input → explicit error; parser is pure/deterministic.
- **DoD:** gate green; review.

### MVP-001-03 · Symbol Population & Reference Resolution
- **Objective:** Register the slice's symbols and resolve the AST's references against them.
- **Scope:** Traverse the AST (003) to collect references; populate a `SymbolTable` (009) with
  `market:close` and `indicator:ema(5)`; resolve each reference via `ReferenceResolver` +
  `SymbolTableResolver` (010); produce a **Symbol Resolution report** (resolved symbol per reference
  + diagnostics). Registration mutates a fresh table; resolution is read-only.
- **Dependencies:** MVP-001-01/02, SC-ENG-003, SC-ENG-009, **SC-ENG-010 (must be merged — GATE)**.
- **Deliverables:** symbol-population + resolution step + report DTO + tests.
- **Acceptance Criteria:** both references resolve deterministically; a missing symbol → deterministic
  diagnostic; resolution never mutates the table (asserted); report is serializable.
- **DoD:** gate green; review.

### MVP-001-04 · Builder Projection *(replaces the old AST-Carrying Draft)*
- **Objective:** A lightweight, read-only builder representation derived directly from the AST — the
  "how a visual builder would render it" view, with **no Draft, no persistence, no lifecycle**.
- **Scope:** Traverse the AST (003) into an ordered, human-labelled nested block tree (Entry →
  Condition → Comparison → operands, with labels "Buy", "Close", "EMA(5)"). Pure projection; may
  fold in resolution labels. No editing/round-trip (that is the future Visual Builder story).
- **Dependencies:** MVP-001-01/03.
- **Deliverables:** `BuilderProjection` builder + DTO + tests.
- **Acceptance Criteria:** faithful nested structure + human labels; deterministic; derived only from
  AST (+ resolution); references no lifecycle/persistence type.
- **DoD:** gate green; review; ADR noting this is a projection, not a Draft.

### MVP-001-05 · Canonical Projection
- **Objective:** Produce the execution-shaped canonical payload **directly** from the resolved AST.
- **Scope:** A **lowering-phase `Pass`** (002) that walks the resolved AST and emits the canonical
  projection for the slice (entry `buy`/long, comparison `>`, resolved symbol ids + params),
  excluding presentational data. **Derived directly — not lowered from a `Version`, no
  authorization.** It demonstrates the canonical *shape* the future SC-ENG-014 lowering will
  productionize.
- **Dependencies:** MVP-001-03, SC-ENG-002.
- **Deliverables:** canonical-projection pass + `CanonicalProjection` DTO + tests.
- **Acceptance Criteria:** deterministic payload; references carry resolved symbol ids; no UI
  annotations; identical resolved AST → identical projection (byte-stable serialization); no
  `Version`/lifecycle reference.
- **DoD:** gate green; review; ADR: projection vs. Version-lowering (SC-ENG-014).

### MVP-001-06 · Explain Projection
- **Objective:** Produce a read-only provenance-chain explanation, derived directly.
- **Scope:** Assemble ordered, human-readable, **descriptive** fragments from the provenance chain:
  source text → AST nodes → resolved symbols → canonical projection. Each fragment references
  sourceRefs/nodeIds. Respects the descriptive-language discipline (facts, no advice). **Does not use
  the `ExplainTrace` lifecycle DTO** — a slice `ExplainProjection`.
- **Dependencies:** MVP-001-02/03/05.
- **Deliverables:** `ExplainProjection` builder + tests (determinism + a light vocabulary check).
- **Acceptance Criteria:** every fragment traces to a source ref / node id; deterministic ordering +
  wording; no causal/advice language.
- **DoD:** gate green; review.

### MVP-001-07 · Compilation Report
- **Objective:** Aggregate the entire slice run into one read-only report — the artifact the demo
  displays and the integration test asserts on.
- **Scope:** `CompilationReport` bundling: normalized input + source refs; AST summary (or full
  serialization); Symbol Resolution report; Builder / Canonical / Explain projections; diagnostics;
  determinism metadata (e.g. AST id, canonical hash). Serializable and deterministic. Pure aggregate
  — no lifecycle.
- **Dependencies:** MVP-001-03/04/05/06.
- **Deliverables:** `CompilationReport` DTO + assembler + tests.
- **Acceptance Criteria:** report contains all six outputs; fully serializable; deterministic;
  contains no lifecycle/persistence data.
- **DoD:** gate green; review.

### MVP-001-08 · Pipeline Assembly, Demo Command & End-to-End Validation
- **Objective:** Wire the slice passes into a `CompilerPipeline`, run the full flow via a command,
  display the Compilation Report, and prove end-to-end determinism.
- **Scope:** Assemble the pipeline (004) — InputNormalization (trivial) → SymbolResolution (03) →
  CanonicalProjection (05) — in canonical phase order; a `SliceCompiler` orchestrator (parser →
  pipeline → projections → report), pure and lifecycle-free; an artisan command
  `strategy:compile-slice` (fixed input) that runs it and prints the report; a single **end-to-end
  integration test** running the whole chain and asserting byte-stable outputs across repeated runs.
- **Dependencies:** MVP-001-02…07, SC-ENG-002, SC-ENG-004.
- **Deliverables:** pipeline assembly + `SliceCompiler` + command + e2e integration test + milestone
  compliance review.
- **Acceptance Criteria:** one command produces the full Compilation Report; the run is fully
  deterministic (repeat → identical); pipeline order is the canonical phase order; the only Laravel
  type in the slice is the command; no lifecycle/persistence/UI reference anywhere in `Slice/`.
- **DoD:** gate green; milestone compliance review; gap-list feed-forward recorded.

**Sequencing:** 01 → 02 → 03; then 04, 05, 06 (each depends on 03; 06 also on 05); 07 depends on
04/05/06; 08 depends on all. **03 is gated on SC-ENG-010 merging.**

---

## 5. Milestone Acceptance Criteria

- The command `strategy:compile-slice` transforms `Buy when Close > EMA(5)` into a **Compilation
  Report** containing all six outputs (AST, Symbol Resolution, Builder / Canonical / Explain
  projections, report metadata).
- Every output is **deterministic** (repeat runs → identical serializations; content-addressed ids
  stable).
- **Reuse proven:** the slice uses the existing Pass/PassRunner, CompilerPipeline, AST foundation +
  construction, Symbol Table, and Resolution framework — no forks of that infra.
- **Isolation proven:** **zero** references from `Slice/` to `CompilerHost`, `Draft`, `Version`,
  persistence, authorization, or UI (verifiable by a dependency/grep check in MVP-001-08).
- **Doctrines upheld:** natural language never reaches the canonical projection except through the
  compiled AST; one canonical representation; provenance preserved end-to-end; deterministic outputs.
- Full gate green (PHPUnit + Pint + PHPStan); every story has a compliance review.

---

## 6. Success Metrics

- **Coverage of the chain:** 6/6 outputs produced from one input, via one command.
- **Determinism:** 100+ repeated end-to-end runs yield identical outputs (asserted in MVP-001-08).
- **Isolation:** automated check confirms `Slice/` imports no lifecycle/persistence/UI symbols.
- **Reuse ratio:** ≥ ~70% of the slice is orchestration over existing infra; new code is confined to
  `Slice/` and is small per story.
- **Seam count validated:** 6 seams round-trip (parse, construct, populate, resolve, project ×3,
  aggregate).
- **Gap yield:** a concrete, prioritized list of what the production stories (SC-ENG-007 Draft, 008
  Version, 014 lowering, business-node taxonomy, Visual Builder, Explainability) must add to turn
  each proven projection into a persisted, authorized, trader-facing artifact.
- **Zero regressions:** existing compiler test suite stays green throughout.

---

## 7. Risks

| # | Risk | Likelihood | Mitigation |
| :--- | :--- | :--- | :--- |
| R1 | **SC-ENG-010 not merged** blocks resolution (MVP-001-03). | Med | Gate 03 on the 010 merge; sequence 01/02 first; 010 PR is already open. |
| R2 | **Canonical projection shape** is provisional (no SC-ENG-014 yet). | High | Define a minimal, documented slice shape; mark explicitly as provisional input to SC-ENG-014; it is a *projection*, not a committed contract. |
| R3 | **Slice concretions ossify** into pseudo-production taxonomy. | Med | Quarantine `Slice/`; binding hygiene rules (§1); automated isolation check; general stories supersede. |
| R4 | **Scope creep** toward a real parser / more indicators / lifecycle. | Med | Hard constraints: one sentence only; parser rejects everything else; no lifecycle coupling. |
| R5 | **Determinism leak** (timestamps/provenance in identity or canonical). | Med | Reuse content-addressed ids (006); exclude wall-clock from projections + id hashes (already the rule). |
| ~~R(old)~~ | ~~Draft-AST bridge / lifecycle impedance~~ | — | **Eliminated by the CTO refinement** — the slice no longer touches the lifecycle. |

---

## 8. Exit Criteria

MVP-001 is **complete** when:

1. All eight stories are merged to `main`, each with a green gate and a compliance review.
2. `strategy:compile-slice` displays the full Compilation Report for `Buy when Close > EMA(5)`,
   deterministically.
3. The end-to-end integration test passes and asserts repeat-run byte-stability.
4. All slice code is isolated under `Slice/`; an automated check confirms **no** lifecycle /
   persistence / UI dependency **and that no code outside `Slice/` imports from `Slice/`** (the
   namespace is removable in a single deletion); the existing compiler suite is unchanged and green.
5. A **feed-forward gap report** is recorded, mapping each proven projection to the production story
   that will persist/authorize/surface it (SC-ENG-007 Draft, 008 Version, 014 lowering,
   business-node taxonomy, Visual Builder, Explainability).
6. Owner sign-off that the architecture is validated → integrate the real Draft/Version/Visual
   Builder/Canonical via their dedicated stories, and resume the Semantic Layer.

**Non-goals restated:** MVP-001 does not ship a trader-facing feature, a general parser, more than one
indicator, any execution/backtest capability, or any change to the Draft/Version lifecycle. It ships
*proof* + *a map*.

---

## 9. Strategic Note — the inflection point

Until MVP-001, the work has been building a **compiler framework**. MVP-001 is where TradeGenome
gains something more valuable: **proof that a trader can describe a strategy and the compiler turns it
into structured artifacts** — the first tangible demonstration of the Strategy Factory vision. After
this slice, every subsequent story *extends a working flow* rather than adding more infrastructure:
the projections validated here become the persisted Draft, the authorized Version, the Visual
Builder, and the production Canonical Strategy through their dedicated stories.

---

## Appendix — illustrative projection shapes (for alignment; final shapes set per story)

**Canonical Projection (derived from the resolved AST — not from a Version):**
```json
{
  "compiler_version": "sc-1.0.0",
  "ast_id": "ast_…",
  "entries": [{
    "id": "buy", "side": "long",
    "when": { "op": ">",
      "left":  { "ref": "market:close",      "symbol_id": "sym_…" },
      "right": { "ref": "indicator:ema(5)",  "symbol_id": "sym_…", "params": { "period": 5 } }
    }
  }]
}
```

**Builder Projection:**
```json
{ "title": "Buy when Close > EMA(5)",
  "blocks": [ { "type": "entry", "label": "Buy", "children": [
    { "type": "condition", "children": [
      { "type": "comparison", "operator": ">", "operands": [
        { "type": "field", "label": "Close" },
        { "type": "indicator", "label": "EMA(5)", "params": { "period": 5 } } ] } ] } ] } ] }
```

**Explain Projection (descriptive fragments, each traceable):**
```
1. Parsed "Buy when Close > EMA(5)" (source 1:1).
2. Built one entry "Buy" gated by a single condition.
3. The condition compares Close (market field) greater-than EMA(5) (indicator, period 5).
4. Resolved Close → symbol market:close; EMA(5) → symbol indicator:ema(5).
5. Projected canonical entry "buy" (long) with comparison ">".
```

**Compilation Report (aggregate; what the command prints):**
```
input · normalized input · source refs
ast (summary or full)
symbol resolution (report + diagnostics)
builder projection
canonical projection
explain projection
determinism metadata (ast_id, canonical hash)
```
