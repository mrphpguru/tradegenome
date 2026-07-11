# Strategy Compiler — Sprint 1 Backlog

Complete implementation backlog for the Strategy Compiler Sprint 1: Infrastructure Foundation.

**Sprint Goal**: Establish the deterministic compiler foundation with repository structure, compiler core interfaces, AST infrastructure, symbol table scaffolding, compiler pass framework, validation system, and minimal Draft→Version lifecycle. No business logic or execution lowering in Sprint 1.

---

## Backlog Overview

| Epic | Story Count | Complexity | Duration |
|------|-------------|-----------|----------|
| Compiler Foundation | 4 | Medium | 2 weeks |
| AST Infrastructure | 4 | Medium-Large | 2 weeks |
| Symbol Table & Resolvers | 4 | Medium | 1.5 weeks |
| Compiler Pass Framework | 4 | Medium-Large | 2 weeks |
| Validation Framework | 4 | Medium | 1.5 weeks |
| **Total** | **20** | **Mixed** | **9 weeks** |

---

## Sprint 1 Stories

### Epic 1: Compiler Foundation

#### [SC-ENG-001: CompilerHost Interface & Lifecycle](./stories/SC-ENG-001.md)
- **Objective**: Design and implement the CompilerHost interface — the entry point for all compiler operations.
- **Complexity**: Medium
- **Dependencies**: None (foundational)
- **Deliverables**: CompilerHost interface, CompilerContext class, in-memory Draft store, compiler version constant

#### [SC-ENG-002: Pass Contract & PassRunner Framework](./stories/SC-ENG-002.md)
- **Objective**: Define the Pass contract (interface), PassRunner orchestration, and deterministic pass ordering.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-001
- **Deliverables**: Pass interface, PassRunner class, PassRegistry, PassExecutionTrace DTO

#### [SC-ENG-003: NodeVisitor & Traversal Utilities](./stories/SC-ENG-003.md)
- **Objective**: Implement the NodeVisitor pattern for traversing and inspecting the AST.
- **Complexity**: Small
- **Dependencies**: SC-ENG-001, SC-ENG-005
- **Deliverables**: NodeVisitor interface, DepthFirstVisitor, BreadthFirstVisitor, NodeTraversalUtils

#### [SC-ENG-004: PassRegistry & Deterministic Initialization](./stories/SC-ENG-004.md)
- **Objective**: Build the PassRegistry system ensuring deterministic registration and initialization order.
- **Complexity**: Small
- **Dependencies**: SC-ENG-002
- **Deliverables**: PassRegistry with deterministic ordering, registration enforcement, freeze mechanism

---

### Epic 2: AST Infrastructure

#### [SC-ENG-005: AST Base Node Types & Taxonomy](./stories/SC-ENG-005.md)
- **Objective**: Define the complete base node type hierarchy and taxonomy for the StrategyAST.
- **Complexity**: Large
- **Dependencies**: SC-ENG-001, SC-ENG-003
- **Deliverables**: StrategyNode base class, 20+ node types, NodeType enumeration, type checking utilities

#### [SC-ENG-006: NodeFactory & Node Creation](./stories/SC-ENG-006.md)
- **Objective**: Implement the NodeFactory for deterministic, traceable node creation.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-005
- **Deliverables**: NodeFactory interface, deterministic ID generation, node builders, creation tracing

#### [SC-ENG-007: AST Root Strategy Node & Draft Envelope](./stories/SC-ENG-007.md)
- **Objective**: Implement the root StrategyNode and the Draft envelope that wraps the AST.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-005, SC-ENG-006
- **Deliverables**: StrategyRoot class, Draft class, DraftState enum, AstPatch DTO, patch tracking

#### [SC-ENG-008: Version Envelope & Immutability Guarantee](./stories/SC-ENG-008.md)
- **Objective**: Implement the Version envelope, representing an approved, immutable strategy snapshot.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-007
- **Deliverables**: Version class (immutable), CanonicalStrategy DTO (stub), immutability enforcement

---

### Epic 3: Symbol Table & Resolvers

#### [SC-ENG-009: Symbol Table Registry & Core Concepts](./stories/SC-ENG-009.md)
- **Objective**: Implement the Symbol Table registry — the global catalog of all symbols.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-001
- **Deliverables**: Symbol class, SymbolKind enum, SymbolTable registry, deterministic symbol IDs

#### [SC-ENG-010: Resolver Interface & Registry](./stories/SC-ENG-010.md)
- **Objective**: Implement the Resolver interface and registry — the pluggable system for resolving symbols.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-009
- **Deliverables**: Resolver interface, ResolverRegistry, resolution composition, error handling

#### [SC-ENG-011: IndicatorResolver & Stub Resolvers](./stories/SC-ENG-011.md)
- **Objective**: Implement IndicatorResolver and complete all stub resolvers for Sprint 1 testing.
- **Complexity**: Small
- **Dependencies**: SC-ENG-010, SC-ENG-009
- **Deliverables**: IndicatorResolver, MarketDataResolver, SessionResolver, ParameterResolver (stubs)

#### [SC-ENG-012: MarketResolver & Session Resolver Stubs](./stories/SC-ENG-012.md)
- **Objective**: Complete stub implementations for MarketResolver and SessionResolver.
- **Complexity**: Small
- **Dependencies**: SC-ENG-011
- **Deliverables**: Enhanced MarketResolver, enhanced SessionResolver, integration verification

---

### Epic 4: Compiler Pass Framework

#### [SC-ENG-013: InputNormalization Pass (Stub)](./stories/SC-ENG-013.md)
- **Objective**: Implement the InputNormalization Pass — a stub that normalizes input AST structure.
- **Complexity**: Small
- **Dependencies**: SC-ENG-002, SC-ENG-004, SC-ENG-005
- **Deliverables**: InputNormalizationPass (Input phase, priority 100), basic structure validation

#### [SC-ENG-014: IntentExtraction Pass (Stub)](./stories/SC-ENG-014.md)
- **Objective**: Implement the IntentExtraction Pass — a stub that extracts semantic intent from the AST.
- **Complexity**: Small
- **Dependencies**: SC-ENG-002, SC-ENG-003, SC-ENG-004, SC-ENG-013
- **Deliverables**: IntentExtractionPass (Intent phase, priority 10), AST traversal, intent metadata

#### [SC-ENG-015: ValidationPass (Presence & Type Checks Stub)](./stories/SC-ENG-015.md)
- **Objective**: Implement the ValidationPass — a stub that performs presence and type validation.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-002, SC-ENG-004, SC-ENG-005, SC-ENG-014
- **Deliverables**: ValidationPass (Validation phase, priority 5), validator execution, finding aggregation

#### [SC-ENG-016: Deterministic Pass Ordering & Execution Tests](./stories/SC-ENG-016.md)
- **Objective**: Implement comprehensive test suite verifying deterministic pass execution and ordering.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-002, SC-ENG-004, SC-ENG-005, SC-ENG-013, SC-ENG-014, SC-ENG-015
- **Deliverables**: 100+ determinism tests, pass ordering tests, full pipeline tests, idempotency tests

---

### Epic 5: Validation Framework

#### [SC-ENG-017: ValidationReport Structure & Error/Warning Severity](./stories/SC-ENG-017.md)
- **Objective**: Implement the ValidationReport structure and finding severity framework.
- **Complexity**: Small
- **Dependencies**: SC-ENG-001
- **Deliverables**: ValidationFinding DTO, ValidationReport class, FindingSeverity enum, FindingCategory enum

#### [SC-ENG-018: Validator Registration & Composition](./stories/SC-ENG-018.md)
- **Objective**: Implement the Validator registration system and composition framework.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-015, SC-ENG-017
- **Deliverables**: Validator interface, ValidatorRegistry, ValidatorComposer, framework integration

#### [SC-ENG-019: Sample Validators (Presence, Type, Reference Integrity)](./stories/SC-ENG-019.md)
- **Objective**: Implement sample validators for presence checks, type checks, and reference integrity.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-017, SC-ENG-018, SC-ENG-009
- **Deliverables**: PresenceValidator, TypeValidator, ReferenceValidator, validator registration

#### [SC-ENG-020: Validation Framework Integration Test](./stories/SC-ENG-020.md)
- **Objective**: Implement comprehensive integration tests for the complete validation framework.
- **Complexity**: Medium
- **Dependencies**: SC-ENG-015, SC-ENG-017, SC-ENG-018, SC-ENG-019
- **Deliverables**: 100+ integration tests, determinism verification, end-to-end validation flow

---

## Implementation Order (Critical Path)

1. **Week 1: Compiler Foundation + AST Infrastructure (Parallel)**
   - SC-ENG-001, SC-ENG-002, SC-ENG-003, SC-ENG-004 (Compiler Foundation)
   - SC-ENG-005, SC-ENG-006, SC-ENG-007, SC-ENG-008 (AST Infrastructure)

2. **Week 2: Symbol Table + Pass Framework**
   - SC-ENG-009, SC-ENG-010, SC-ENG-011, SC-ENG-012 (Symbol Table)
   - SC-ENG-013, SC-ENG-014, SC-ENG-015 (First 3 Pass stories)

3. **Week 3: Pass Testing + Validation Framework**
   - SC-ENG-016 (Pass ordering tests)
   - SC-ENG-017, SC-ENG-018, SC-ENG-019, SC-ENG-020 (Validation Framework)

---

## Definition of Done (Sprint 1)

✓ All 20 stories implemented, reviewed, and merged  
✓ 200+ unit tests passing  
✓ 100+ integration tests passing  
✓ Determinism verified on 500+ compiler runs  
✓ No external service dependencies (all stubs)  
✓ In-memory Draft/Version store working end-to-end  
✓ AST snapshot tests stable (no regressions)  
✓ Pass execution traces accurate and human-readable  
✓ All code reviewed and linted  
✓ CI/CD pipeline green  
✓ Sprint 1 deliverables documented in code  

---

## Architecture Conformance

All stories conform to the Strategy Compiler architecture (SC-1 documents):

- ✅ **Determinism Doctrine**: Every story includes determinism tests (100+ runs)
- ✅ **Immutability Guarantee**: Draft is mutable, Version is immutable (enforced)
- ✅ **Hybrid IR Design**: AST as primary, DAG derivation as separate (Sprint 2+)
- ✅ **Pass Framework Pattern**: Passes are isolated, composable, ordered deterministically
- ✅ **Symbol Deduplication**: Same expression → single symbol with stable ID
- ✅ **Validation as Registry**: Validators register independently, composable
- ✅ **ExplainTrace for Auditability**: Every pass generates trace (Sprint 2+ for detailed traces)
- ✅ **Draft Lifecycle State Machine**: Editing → pending_review → approved (no backward transitions)
- ✅ **No Business Logic in Sprint 1**: All passes are stubs, no real computation

---

## Next Steps (Sprint 2+)

**Sprint 2**: Draft Editing & Lifecycle Flow
- SC-ENG-021 onwards: ExplainTrace, Draft editing, approval workflow, persistence

**Sprint 3+**: Real Business Logic
- Real pass implementations (IntentExtraction with NL parsing, Semantic Analysis, etc.)
- AI Gateway integration
- Visual Builder integration
- Canonical Lowering
- Execution integration

---

## Effort Summary

| Category | Count | Estimate |
|----------|-------|----------|
| Engineering Stories | 20 | 9 weeks |
| Estimated Tests | 300+ | Included |
| Estimated Code Files | 50+ | Included |
| CI/CD Gates | 5+ | Included |

**Team Recommendation**: 4 engineers working in parallel, 2–3 weeks for full implementation.

---

Generated: 2026-07-09  
Sprint: 1  
Status: Ready for Development
