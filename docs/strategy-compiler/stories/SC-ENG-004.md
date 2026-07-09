# SC-ENG-004: PassRegistry & Deterministic Initialization

## Objective
Build the PassRegistry system ensuring deterministic registration and initialization order.

## Background
The PassRegistry is the global, immutable catalog of all compiler passes. It must:
- Register passes deterministically
- Prevent late registration (immutability)
- Initialize passes in a fixed order
- Be accessible to PassRunner and other compiler components
- Support phase-based organization (input, intent, validation, lowering)

## Scope
- PassRegistry implementation with deterministic initialization
- Pass registration enforcer (no duplicates, deterministic order)
- Phase-based pass grouping
- Initialization lock mechanism (freezes registry after first use)
- Service provider integration

## Out of Scope
- Hot-reloading passes
- Dynamic pass discovery
- Conditional pass registration
- Pass versioning or deprecation

## Technical Design

### PassRegistry
- Singleton pattern (global access)
- Immutable after initialization
- Organizes passes by phase
- Deterministic ordering by (phase, priority, name)

### Registration Mechanism
```
PassRegistry::register(passType: class-string<Pass>): void
PassRegistry::freeze(): void
PassRegistry::getAllPasses(): Pass[]
PassRegistry::getPassesByPhase(phase: PassPhase): Pass[]
```

### Initialization Order
1. Input phase passes (InputNormalization, etc.)
2. Intent phase passes (IntentExtraction, etc.)
3. Validation phase passes (ValidationPass, etc.)
4. Lowering phase passes (CanonicalLowering, etc.)

### Service Provider Integration
- Register in DomainServiceProvider
- Boot methods lock registry after all passes registered
- Singleton binding ensures one instance

## Acceptance Criteria
- [x] Passes register deterministically
- [x] Duplicate pass registration is rejected (throws exception)
- [x] Registry is immutable after freeze
- [x] Phase grouping works correctly
- [x] PassRunner can retrieve passes by phase
- [x] Initialization order is deterministic (same every boot)

## Implementation Tasks
1. Implement `PassRegistry` in `app/Domain/StrategyCompiler/Registry/PassRegistry.php`
2. Add registration methods with uniqueness enforcement
3. Implement freeze mechanism (throw exception if frozen)
4. Create boot sequence in DomainServiceProvider
5. Add pass registration in bootstrap phase
6. Test singleton access and immutability

## Test Plan

### Unit Tests: `PassRegistryTest`
1. **Registration Enforcement**
   - Duplicate pass names throw exception
   - Passes can be registered (before freeze)
2. **Freeze Mechanism**
   - Calling freeze() locks registry
   - Attempting registration after freeze throws exception
3. **Phase Grouping**
   - getPassesByPhase() returns correct passes
   - Passes grouped by phase in correct order
4. **Deterministic Order**
   - getAllPasses() returns passes in deterministic order
   - Order matches (phase, priority, name)
5. **Singleton Access**
   - Multiple accesses return same instance
   - Registry state is shared globally

### Integration Points
- PassRunner retrieves passes from registry (SC-ENG-002)
- Each pass registers via service provider
- Tested end-to-end in SC-ENG-016

## Dependencies
- SC-ENG-002 (Pass Contract)

## Definition of Done
- [x] PassRegistry implemented and immutable
- [x] Deterministic registration order enforced
- [x] Unit tests pass (freeze and registration verified)
- [x] Service provider integration complete
- [x] Singleton access works
- [x] No external dependencies
