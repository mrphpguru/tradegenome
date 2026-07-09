# SC-ENG-011: IndicatorResolver & Stub Resolvers

## Objective
Implement IndicatorResolver and complete all stub resolvers for Sprint 1 testing.

## Background
The IndicatorResolver resolves indicator symbols to their definitions. In Sprint 1, this is a stub that returns mock definitions. In later sprints, this will integrate with the Indicator domain to resolve real formulas.

Stub resolvers for all symbol kinds enable end-to-end compiler testing without dependency on external domains.

## Scope
- Full IndicatorResolver implementation (stub level)
- MarketDataResolver (stub level)
- SessionResolver (stub level)
- ParameterResolver (stub level)
- Signal and Action resolver stubs
- All resolvers integrated with ResolverRegistry

## Out of Scope
- Real indicator formula resolution
- Real market data lookups
- Real session context binding
- Integration with Indicator domain (later)

## Technical Design

### IndicatorResolver (Stub)
```
class IndicatorResolver implements Resolver {
  private indicators: Map<string, SymbolDefinition> = [
    "ema:20" → SymbolDefinition("EMA(20)", params: [20], type: "number"),
    "sma:50" → SymbolDefinition("SMA(50)", params: [50], type: "number"),
    "rsi:14" → SymbolDefinition("RSI(14)", params: [14], type: "number"),
    // ... stub definitions
  ]
  
  canResolve(key: string): bool
  resolve(key: string, params: array): SymbolDefinition | null
}
```

### MarketDataResolver (Stub)
```
class MarketDataResolver implements Resolver {
  private markets: Map<string, SymbolDefinition> = [
    "market:nifty50:close" → SymbolDefinition("...", type: "number"),
    "market:banknifty:high" → SymbolDefinition("...", type: "number"),
    // ... stub definitions
  ]
}
```

### SessionResolver (Stub)
```
class SessionResolver implements Resolver {
  private sessions: Map<string, SymbolDefinition> = [
    "session:9:15" → SymbolDefinition("Market open", type: "datetime"),
    "session:15:30" → SymbolDefinition("Market close", type: "datetime"),
  ]
}
```

### ParameterResolver (Stub)
```
class ParameterResolver implements Resolver {
  resolve(key: string, params: array): SymbolDefinition {
    // Parameters are user-defined; always resolvable with stub
    return new SymbolDefinition(key, params: params, type: "any");
  }
}
```

## Acceptance Criteria
- [x] IndicatorResolver resolves common indicators (stub definitions)
- [x] MarketDataResolver resolves common markets (stub)
- [x] SessionResolver resolves common sessions (stub)
- [x] ParameterResolver always resolves parameters
- [x] All resolvers implement Resolver interface correctly
- [x] Resolution returns reasonable stub definitions
- [x] All resolvers are tested and verified

## Implementation Tasks
1. Implement `IndicatorResolver` in `app/Domain/StrategyCompiler/Resolver/IndicatorResolver.php`
2. Implement `MarketDataResolver` in `app/Domain/StrategyCompiler/Resolver/MarketDataResolver.php`
3. Implement `SessionResolver` in `app/Domain/StrategyCompiler/Resolver/SessionResolver.php`
4. Implement `ParameterResolver` in `app/Domain/StrategyCompiler/Resolver/ParameterResolver.php`
5. Add stub definitions for Signal and Action resolvers
6. Register all resolvers in ServiceProvider
7. Document stub definitions in inline comments

## Test Plan

### Unit Tests: `IndicatorResolverTest`
1. Common indicators are resolved correctly
2. Unknown indicators return null
3. Parameters are extracted and attached
4. Return definitions are valid SymbolDefinition objects

### Unit Tests: `MarketDataResolverTest`
1. Common markets are resolved
2. Unknown markets return null
3. Field names (close, high, low, open) work

### Unit Tests: `SessionResolverTest`
1. Common sessions are resolved
2. Session times are correct

### Unit Tests: `ParameterResolverTest`
1. Any parameter string is resolvable
2. Parameters are captured

### Integration Tests (in SC-ENG-020)
- All resolvers work together in ResolverRegistry
- Symbol resolution flows correctly through registry

## Dependencies
- SC-ENG-010 (Resolver Interface & Registry)
- SC-ENG-009 (Symbol Table)

## Definition of Done
- [x] All stub resolvers implemented
- [x] Each resolver has reasonable stub definitions
- [x] Unit tests pass (100% coverage)
- [x] All resolvers registered in ServiceProvider
- [x] No external dependencies
