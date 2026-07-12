# MVP-001 — Strategy Compiler Vertical Slice (Architecture Validation Roadmap)

> **Status: FROZEN (CTO, 2026-07-12) — implementation underway (Phase A).** Product-architect +
> engineering-lead roadmap. No further redesign. This milestone proves the *existing* compiler
> architecture can transform **one** deterministic strategy end-to-end, **in complete isolation** from
> persistence, authorization, UI, and runtime. It is an architectural validation harness, **not** a
> production feature.
>
> **Refinement 1 (CTO, 2026-07-12):** MVP-001 is a *pure* validation slice. It **does not touch** the
> Draft / Version lifecycle, `CompilerHost`, persistence, or authorization. The lifecycle-coupled
> "AST-Carrying Draft" is replaced by a lightweight **Builder Projection** derived directly from the
> AST; the slice likewise emits a **Canonical Projection**, an **Explain Projection**, and a
> **Compilation Report** directly from the compiler pipeline. Drafts, Versions, the Visual Builder,
> and the production Canonical Strategy are integrated later through their own engineering stories.
>
> **Refinement 2 (CTO, 2026-07-12):** The demonstration surface is a **Blade "Strategy Compiler
> (Labs)" page** (route `/admin/labs/strategy-compiler`), not a console command. Every
> engineer/investor/trader can open a browser and see the compiler working; when Ollama later replaces
> the mock parser, the UI does not change (mock → Ollama → Claude → hybrid changes the parser only).
> The page leads with the trader-facing **Builder Projection** and keeps the AST/engineer detail
> collapsible below, and pre-places an `[ Open in Builder ]` ("Coming Soon") button as the future
> Visual Builder seam — so unlocking it later needs zero UI redesign. This
> keeps the architecture pure (the page is a thin, read-only edge that calls the pure `SliceCompiler`)
> **while also validating the product experience**, not just compiler internals. All constraints
> hold: no Draft, no Version, no persistence, no execution, no AI.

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
Builder · **and — per Refinement 1 — the Draft/Version lifecycle, `CompilerHost`, persistence,
authorization, and runtime.** The compiler slice itself touches no UI; the **only** UI is the thin,
read-only Strategy Compiler (Labs) edge (Refinement 2), which persists nothing. Everything is
hardcoded/deterministic to the one
sentence and derived on read.

### Architectural-hygiene rules (binding)
1. **Quarantine.** All slice-specific compiler concretions (6 node types, mock parser, passes,
   projections, report, `SliceCompiler`) live under `App\Domain\StrategyCompiler\Slice\` (tests under
   `tests/…/StrategyCompiler/Slice/`). They are **validation scaffolding**, explicitly superseded by
   the general stories. Nothing in `Slice/` may be mistaken for the general compiler; nothing outside
   `Slice/` may depend on it.
2. **No lifecycle coupling.** No `Slice/` **domain** code may reference `CompilerHost`, `Draft`,
   `Version`, `InMemoryDraftStore`, authorization, persistence, or any Livewire/HTTP/UI type. The
   compiler slice is pure. The **only** UI/Laravel edge is the Strategy Compiler (Labs) page
   (MVP-001-08) — a thin, read-only Livewire component + Blade view that lives *outside* `Slice/` and
   calls the pure `SliceCompiler`. That preview page is the single permitted consumer of `Slice/`.
3. **Projections are read-only, derived-on-read.** Every projection is a pure function of the AST +
   resolution + pipeline output. No mutation of the AST, the Symbol Table, or anything else.
4. **Removable (CTO rule, 2026-07-12).** The `Slice/` namespace **plus the Strategy Compiler (Labs)
   page** (its route, Livewire component, and Blade view) are *temporary validation scaffolding*. No
   **production** subsystem may depend on `Slice/`; the only permitted consumer is the preview page,
   and the whole set MUST be removable together once the production implementation exists. An
   automated check (MVP-001-08) enforces that nothing except the preview page imports from `Slice/`.

---

## 2. User Journey

1. A trader types `Buy when Close > EMA(5)` into the Strategy Compiler (Labs) page and clicks "Compile".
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
6. The **Strategy Compiler (Labs) page** (`/admin/labs/strategy-compiler`) renders the outputs
   **trader-first**: Strategy input + `[ Compile ]` `[ Open in Builder → Coming Soon ]`, then **Builder
   Projection**, **Canonical Projection**, **Explain Projection**, **Compilation Report**, then **AST**
   and **Resolved Symbols** as collapsible engineer detail. Any other input renders the deterministic
   "unsupported in MVP-001" message. Read-only — nothing is persisted.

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
| Demonstration surface | Livewire 3 + Blade + admin shell (existing) | Strategy Compiler (Labs) page (thin read-only edge, outside `Slice/`) |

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

### MVP-001-08 · Pipeline Assembly, Strategy Compiler (Labs) page & End-to-End Validation
- **Objective:** Wire the slice passes into a `CompilerPipeline`, run the full flow via a pure
  orchestrator, expose it through a read-only Blade preview page, and prove end-to-end determinism.
- **Scope:**
  - **Domain (pure, in `Slice/`):** assemble the pipeline (004) — InputNormalization (trivial) →
    SymbolResolution (03) → CanonicalProjection (05) — in canonical phase order; a `SliceCompiler`
    orchestrator (parser → pipeline → projections → report), pure and lifecycle-free.
  - **UI edge (outside `Slice/`, removable scaffolding):** a **Strategy Compiler (Labs)** page —
    route `/admin/labs/strategy-compiler`, a Livewire 3 component + Blade view inside the existing admin
    shell, calling the pure `SliceCompiler`. Unsupported input → the deterministic "unsupported in
    MVP-001" message. Read-only; nothing persisted; no auth-gated Draft/Version.
  - **Trader-first layout (fixed order — the trader sees the Builder first; the engineer inspects the
    AST later):**
    1. **Strategy** input box (pre-filled `Buy when Close > EMA(5)`) + actions: **`[ Compile ]`** and
       **`[ Open in Builder ]`**.
    2. **Builder Projection**
    3. **Canonical Projection**
    4. **Explain Projection**
    5. **Compilation Report**
    6. **AST** *(collapsible)*
    7. **Resolved Symbols** *(collapsible)*
  - **`[ Open in Builder ]` is present from day one but disabled → "Coming Soon".** It is the seam for
    the future Visual Builder (`[ Open in Builder ] → Visual Builder`) — added now so that unlocking it
    later requires **zero UI redesign**. Likewise the page is parser-agnostic: mock parser → Ollama →
    Claude → hybrid changes the parser only, never the page.
  - A temporary sidebar entry "Strategy Compiler (Labs)".
- **Dependencies:** MVP-001-02…07, SC-ENG-002, SC-ENG-004, Livewire 3 + admin shell.
- **Deliverables:** pipeline assembly + `SliceCompiler` + preview page (route + Livewire + Blade) +
  a domain-level **e2e determinism test** (drives `SliceCompiler` directly) + a **Livewire page test**
  (renders the report; unsupported input shows the message) + the **isolation check** (only the
  preview page imports `Slice\`) + milestone compliance review.
- **Acceptance Criteria:** the page renders the full Compilation Report for the sentence; the
  underlying run is fully deterministic (repeat → identical, asserted at the domain level); pipeline
  order is the canonical phase order; `Slice/` domain code references no Laravel/UI type; the only
  consumer of `Slice/` is the preview page; the preview page + `Slice/` are removable together.
- **DoD:** gate green; milestone compliance review; gap-list feed-forward recorded.

**Sequencing:** 01 → 02 → 03; then 04, 05, 06 (each depends on 03; 06 also on 05); 07 depends on
04/05/06; 08 depends on all. **03 is gated on SC-ENG-010 merging.**

---

## 5. Milestone Acceptance Criteria

- The **Strategy Compiler (Labs) page** (`/admin/labs/strategy-compiler`) transforms `Buy when Close >
  EMA(5)` into a visible **Compilation Report** containing all six outputs (AST, Symbol Resolution,
  Builder / Canonical / Explain projections, report metadata).
- Every output is **deterministic** (repeat runs → identical serializations; content-addressed ids
  stable).
- **Reuse proven:** the slice uses the existing Pass/PassRunner, CompilerPipeline, AST foundation +
  construction, Symbol Table, and Resolution framework — no forks of that infra.
- **Isolation proven:** **zero** references from `Slice/` domain code to `CompilerHost`, `Draft`,
  `Version`, persistence, authorization, or UI; the **only** consumer of `Slice/` is the preview page
  (verifiable by a dependency/grep check in MVP-001-08).
- **Doctrines upheld:** natural language never reaches the canonical projection except through the
  compiled AST; one canonical representation; provenance preserved end-to-end; deterministic outputs.
- Full gate green (PHPUnit + Pint + PHPStan); every story has a compliance review.

---

## 6. Success Metrics

- **Coverage of the chain:** 6/6 outputs produced from one input, visible on one page.
- **Determinism:** 100+ repeated end-to-end runs yield identical outputs (asserted at the domain level
  in MVP-001-08).
- **Product visibility:** any engineer/investor/trader can open `/admin/labs/strategy-compiler` and see the
  compiler turn the sentence into artifacts.
- **Isolation:** automated check confirms `Slice/` domain code imports no lifecycle/persistence/UI
  symbols, and only the preview page imports `Slice\`.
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
2. The Strategy Compiler (Labs) page (`/admin/labs/strategy-compiler`) displays the full Compilation Report
   for `Buy when Close > EMA(5)`, deterministically.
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
into structured artifacts** — the first tangible demonstration of the Strategy Factory vision. The
Blade preview page makes that proof *visible in a browser* to every engineer, investor, and trader,
and — because the UI is a thin edge over a pure `SliceCompiler` — swapping the mock parser for Ollama
later changes nothing about the page. After this slice, every subsequent story *extends a working,
visible flow* rather than adding more infrastructure: the projections validated here become the
persisted Draft, the authorized Version, the Visual Builder, and the production Canonical Strategy
through their dedicated stories, and the preview page evolves into the real Strategy Factory surface.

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

**Compilation Report (aggregate; what the preview page renders):**
```
input · normalized input · source refs
ast (summary or full)
symbol resolution (report + diagnostics)
builder projection
canonical projection
explain projection
determinism metadata (ast_id, canonical hash)
```
