# Architecture Compliance Review — MVP-001-02 (Deterministic Mock Parser)

Review of the completed **MVP-001-02 — Deterministic Mock Parser**, the second Phase-A story of the
**MVP-001 Strategy Compiler Vertical Slice** (`MVP-001_VERTICAL_SLICE_ROADMAP.md`).

> **Nature:** MVP-001 validation scaffolding under `App\Domain\StrategyCompiler\Slice\`, removable with
> the rest of `Slice/`. Phase A — independent of SC-ENG-010.

---

## 1. Walkthrough (what was built)

- **`MockStrategyParser`** — recognises exactly one sentence, `Buy when Close > EMA(5)` (after trivial
  normalization: trim → lowercase → collapse internal whitespace), and emits the slice `StrategyAst`
  (MVP-001-01 nodes + SC-ENG-006 `AstAssembler`) with a `SourceRef` attached to every node's
  provenance. Any other input raises `UnsupportedStrategyException`.
- **`UnsupportedStrategyException`** — deterministic error (message derived from the input).

There is **no grammar, no NL, no AI** — the parser is the seam the roadmap replaces later
(mock → Ollama → Claude → hybrid) with nothing downstream changing. A `?DateTimeImmutable $timestamp`
is injectable so provenance (and thus full serialization) is deterministic in tests; node ids and the
`ast_…` are content-addressed and **timestamp-independent** regardless.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **MVP-001-02 · recognises the one sentence** | Exact input → AST. | Normalized match → slice `StrategyAst`. | `MockStrategyParserTest::test_parses_the_supported_sentence_into_the_expected_tree` |
| **MVP-001-02 · trivial normalization** | trim / case / whitespace. | `strtolower(trim(collapse ws))`; variants accepted. | `MockStrategyParserTest::test_accepts_normalization_variants` (4 cases) |
| **MVP-001-02 · reject everything else** | Explicit error. | `UnsupportedStrategyException` for sell/operator/period/field/no-space/empty/gibberish. | `MockStrategyParserTest::test_rejects_unsupported_input` (7 cases) |
| **MVP-001-02 · source refs present** | Provenance to source. | `SourceRef` per node with snippet + 1-based column. | `MockStrategyParserTest::test_attaches_source_references_to_nodes` |
| **MVP-001-02 · deterministic AST** | Stable ids. | Ids identical across different timestamps; byte-stable with a fixed clock. | `MockStrategyParserTest::test_node_ids_are_deterministic_and_timestamp_independent`, `test_serialization_is_byte_stable_with_a_fixed_clock` |
| **MVP-001 · no grammar/NL/AI** | Mock only. | Single normalized string comparison; no parsing engine. | `MockStrategyParser` |
| **Hygiene · quarantine + removable** | `Slice/` only. | Under `Slice\Parser`; depends only on `Slice\Ast` (01) + `Ast/`+`Model\SourceRef`. | `Slice/Parser/*` |
| **Hygiene · no lifecycle/UI** | Pure. | No `CompilerHost`/`Draft`/`Version`/persistence/UI reference. | `Slice/Parser/*` |

---

## 3. Public API Review

### `Slice\Parser\MockStrategyParser`
- `__construct(NodeIdGenerator $ids = new NodeIdGenerator)`.
- `parse(string $input, ?DateTimeImmutable $timestamp = null): StrategyAst` — *throws*
  `UnsupportedStrategyException` on unsupported input.

### `Slice\Parser\UnsupportedStrategyException` (extends `RuntimeException`)
- `static forInput(string $input): self`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Slice/Parser/
├── MockStrategyParser.php
└── UnsupportedStrategyException.php
```
No existing files modified.

---

## 5. Architectural Decision Records

### ADR-MVP-001-02-01 — Match the exact sentence (period literal 5), not a general pattern
The parser matches the one normalized sentence including `ema(5)` literally; `EMA(10)` and any other
variation are rejected as unsupported. This honours the hard constraint "one deterministic strategy"
and avoids drifting toward a general parser. Generalizing (any period/indicator/operator) is future
parser work, behind the same seam.

### ADR-MVP-001-02-02 — Injectable provenance clock
`parse()` accepts an optional `DateTimeImmutable` used for all node provenance, so serialization is
byte-stable in tests and on repeated runs. Node ids and `astId` are content-addressed and exclude
provenance, so identity is timestamp-independent either way. The live page may pass `now()`; the
determinism-critical outputs (ids + projections) are unaffected.

---

## 6. Technical Debt / Deferred Scope

1. **Single-sentence recognition** — by design; the real parser (Ollama/Claude/hybrid) replaces this
   behind the unchanged `StrategyAst` output contract.
2. **Approximate source columns** — 1-based `stripos` on the raw input; good enough for the Explain
   Projection. A real parser would carry precise token spans.
3. **Slice scaffolding** — removable with `Slice/`.

---

## 7. Definition of Done Checklist

- [x] Recognises `Buy when Close > EMA(5)` (with trim/case/whitespace normalization) → slice `StrategyAst`.
- [x] Rejects everything else with a deterministic `UnsupportedStrategyException`.
- [x] Source references attached to node provenance.
- [x] Deterministic AST — content-addressed ids (timestamp-independent); byte-stable with a fixed clock.
- [x] No grammar / NL / AI; no lifecycle / persistence / UI; quarantined under `Slice/`.
- [x] Independent of SC-ENG-010 (Phase A).
- [x] Unit tests — 15 new cases (150 total / 1957 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: MVP-001 roadmap (frozen), MVP-001-01 (slice nodes), SC-ENG-005/006 (AST + construction).
No architectural contracts violated; hygiene rules upheld.
