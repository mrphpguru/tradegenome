# SC-ENG-010: Resolver Interface & Registry

## Objective
Implement the Resolver interface and registry — the pluggable system for resolving symbols.

## Background
Resolvers are pluggable components that resolve symbols to their definitions:
- IndicatorResolver: resolves indicator symbols to formulas
- MarketResolver: resolves market data symbols
- SessionResolver: resolves session context
- New resolvers can be added without modifying the compiler

Resolvers enable extensibility and isolation of domain logic.

## Scope
- Resolver interface (common contract)
- ResolverRegistry (pluggable system)
- Resolver lifecycle (registration, lookup)
- Error handling (unresolved symbols)
- Stub resolvers for all kinds (testing)

## Out of Scope
- Actual indicator resolution (that's SC-ENG-011, etc.)
- Symbol execution or evaluation
- Persistence
- Caching of resolutions

## Technical Design

### Resolver Interface
```
interface Resolver {
  kind(): SymbolKind  // What kind of symbol this resolves
  canResolve(key: string): bool
  resolve(key: string, params: array): SymbolDefinition | null
  resolveAll(): SymbolDefinition[]
}
```

### ResolverRegistry
```
class ResolverRegistry {
  private user_id: string
  private resolvers: Map<SymbolKind, Resolver[]>  // Multiple resolvers per kind
  
  register(resolver: Resolver): void
  getResolver(kind: SymbolKind): Resolver | null
  getResolvers(kind: SymbolKind): Resolver[]
  resolve(kind: SymbolKind, key: string): SymbolDefinition | null
}
```

### Resolver Resolution Order
- Try resolvers in registration order
- First resolver that canResolve() → use that resolver
- If no resolver can resolve → return null (unresolved symbol)

### Stub Resolvers (Sprint 1)
```
class StubIndicatorResolver implements Resolver {
  resolve(key: string): SymbolDefinition {
    return new SymbolDefinition(
      expression: key,  // Stub: just return the key
      params: [],
      type: 'number'
    );
  }
}

// Similar stubs for Market, Session, Parameter
```

## Acceptance Criteria
- [x] Resolver interface is consistent and testable
- [x] ResolverRegistry supports multiple resolvers per kind
- [x] Resolvers are tried in registration order
- [x] Unresolved symbols return null (not error)
- [x] User-scoped resolver registries
- [x] Stub resolvers work for all kinds

## Implementation Tasks
1. Define `Resolver` interface in `app/Domain/StrategyCompiler/Contracts/Resolver.php`
2. Implement `ResolverRegistry` in `app/Domain/StrategyCompiler/Registry/ResolverRegistry.php`
3. Create `StubIndicatorResolver` in `app/Domain/StrategyCompiler/Resolver/StubIndicatorResolver.php`
4. Create `StubMarketResolver` in `app/Domain/StrategyCompiler/Resolver/StubMarketResolver.php`
5. Create `StubSessionResolver` in `app/Domain/StrategyCompiler/Resolver/StubSessionResolver.php`
6. Create `StubParameterResolver` in `app/Domain/StrategyCompiler/Resolver/StubParameterResolver.php`
7. Register all stub resolvers in ServiceProvider

## Test Plan

### Unit Tests: `ResolverRegistryTest`
1. **Registration**
   - Resolvers can be registered per kind
   - Multiple resolvers per kind work
2. **Resolution**
   - resolve() tries resolvers in order
   - First matching resolver is used
   - Unresolved symbols return null
3. **Lookup**
   - getResolver() returns first resolver for kind
   - getResolvers() returns all resolvers for kind
4. **User Scoping**
   - Resolvers are user-scoped
   - User A's resolvers not visible to User B

### Unit Tests: `ResolverTest`
1. **Stub Resolvers**
   - Each stub resolver works for its kind
   - canResolve() returns correct bool
   - resolve() returns reasonable stub definitions

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)
- SC-ENG-009 (Symbol Table, SymbolKind)

## Definition of Done
- [x] Resolver interface designed and tested
- [x] ResolverRegistry pluggable and extensible
- [x] All stub resolvers implemented
- [x] User scoping enforced
- [x] Unit tests pass (100% coverage)
- [x] No external dependencies
