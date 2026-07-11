SC-2_00_IMPLEMENTATION_PLAN — Sprint 1 Engineering Implementation Plan

Purpose

Translate the frozen SC-1 architecture into a focused, risk-managed Sprint 1 implementation plan. This document is intentionally implementation-oriented but does not contain code. It defines deliverables, milestones, repository layout guidance, engineering order, risks, and acceptance criteria for Sprint 1.

1. Sprint Goal

Establish the deterministic compiler foundation: repository structure, compiler core interfaces, AST infrastructure, symbol table scaffolding, compiler pass framework, and the minimal Draft→Version lifecycle. Do not implement domain business logic or execution lowering yet.

2. Deliverables

Minimum viable deliverables for Sprint 1:
- Repository skeleton under app/Domain/StrategyCompiler/ with folders: Core, AST, Passes, SymbolTable, Validation, Explainability, Adapters, Tests.
- Compiler Core interfaces: CompilerHost, PassRunner, Pass contract, NodeVisitor contract.
- AST infrastructure: node base types, draft/version envelope concepts, provenance attachments (conceptual, no models).
- Symbol Table scaffolding: resolver registry, indicator resolver interface, market resolver interface.
- Compiler Pass framework: pass registration, deterministic ordering harness, incremental pass re-run hook.
- Draft lifecycle: create/read/update Draft in memory-backed test harness; snapshot→Version flow emulated in tests.
- Validation framework: validator registration, error/warning severity, sample ValidationReport structure.
- ExplainTrace framework: conceptual explainTrace hooks and small test harness showing sample traces.
- AI Gateway contracts: definition of suggestion/request shapes (conceptual), audit logging hooks.
- Tests: unit tests for deterministic pass ordering and round-trip Draft→Version in memory.

3. Milestones

Milestone 1 — Infrastructure & Repo (2 days)
- Objective: create folder structure, basic CI skeleton, test harness.
- Dependencies: none.
- Outputs: repo skeleton, README for StrategyCompiler folder, baseline tests running.
- Acceptance: tests run and pass (empty harness).

Milestone 2 — Compiler Core & AST (3 days)
- Objective: implement core interfaces, AST node base types, draft/version envelopes (in memory only).
- Dependencies: Milestone 1.
- Outputs: CompilerHost interface, Node base, in-memory Draft store, provenance stubs.
- Acceptance: unit tests create Drafts, attach provenance, and snapshot to Version.

Milestone 3 — Pass Framework & Symbol Table (3 days)
- Objective: pass runner, deterministic ordering, resolver registry.
- Dependencies: Milestone 2.
- Outputs: PassRunner harness, example Pass (noop), SymbolTable registry with stub resolvers.
- Acceptance: deterministic run order test; resolvers can register and resolve test indicators.

Milestone 4 — Validation & ExplainTrace (3 days)
- Objective: implement validator contracts and explainTrace hooks; sample validators.
- Dependencies: Milestone 3.
- Outputs: Validation framework, sample validators (presence, type checks), explainTrace sample generator.
- Acceptance: validators produce ValidationReport in harness; explainTrace sample shown in tests.

Milestone 5 — Draft→Version Flow & Integration Tests (3 days)
- Objective: full in-memory flow from Draft edit → validation → Version snapshot; CI tests.
- Dependencies: Milestone 4.
- Outputs: end-to-end integration tests exercising Draft→Version; deterministic pass ordering verified.
- Acceptance: integration tests pass consistently on CI.

Buffer & Review (2 days)
- Time reserved for bugfixes, documentation updates, and handover notes.

Total sprint estimate: 16 working days (1 sprint of 2 weeks + buffer) — team should scope to first three milestones for an initial 2-week delivery.

4. Repository Structure (recommended)

app/Domain/StrategyCompiler/
- Core/           — Compiler core interfaces, pass runner, host
- AST/            — AST base types, taxonomy, node utilities
- Passes/         — pass implementations, registration
- SymbolTable/    — resolver registry, resolvers, adapters
- Validation/     — validators, ValidationReport artifacts
- Explainability/ — explainTrace hooks, sample generators
- Adapters/       — import adapters (Pine, OCR) stubs
- Tests/          — unit & integration tests
- docs/           — design notes, usage guides (SC-1 docs are canonical)

Rationale: clear separation of concerns, easy test scoping, adapters isolated.

5. Engineering Order

1. Repo skeleton & CI
2. Core interfaces & AST base
3. Pass framework & deterministic runner
4. Symbol Table scaffolding
5. Simple validators & explainTrace hooks
6. Draft→Version in-memory flow
7. Integration tests & CI stabilization

6. Risks & Mitigations

Risk: Tight coupling between Compiler and Strategy Domain storage
- Mitigation: use in-memory stores and interfaces; only define contracts; integration adapters added later.

Risk: Non-deterministic pass ordering
- Mitigation: enforce explicit pass ordering with deterministic keys and tests asserting order.

Risk: AI bypass or auto-apply of suggestions
- Mitigation: design AI Gateway as advisory-only; require explicit accept action in the workflow; audit logs.

Risk: Mutable Versions
- Mitigation: enforce immutability in Version snapshot tests; audit provenance is required for any change.

7. Definition of Done

- Compiler repository skeleton exists and passes baseline CI.
- Compiler core interfaces and AST base implemented and covered by unit tests.
- Deterministic PassRunner proven by tests.
- In-memory Draft→Version flow implemented and verified by integration tests.
- Validation framework emits ValidationReports; at least two sample validators present.
- ExplainTrace hooks exist and produce sample traces in tests.
- No business logic or lowering implemented yet.

Final principle

"Implementation follows architecture. Engineering decisions may optimise the implementation but must never violate the architectural contracts established during SC-1."

Notes

- This plan converts architecture into a narrow, test-first Sprint 1. Adjust estimates based on team size and parallel work. SC-1 docs remain the source of truth; any deviation requires re-approval from architecture owners.