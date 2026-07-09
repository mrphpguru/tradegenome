# SC-ENG-009: Symbol Table Registry & Core Concepts

## Objective
Implement the Symbol Table registry — the global catalog of all symbols (indicators, market data, sessions).

## Background
The Symbol Table prevents duplication:
- Same indicator expression (e.g., "EMA(20)") → single symbol with stable symbolId
- Different expressions → different symbols
- Enables shared subexpression reuse at the DAG level
- Provides stable references for resolvers

## Scope
- Symbol class and Symbol metadata
- SymbolKind enumeration (indicator, market, session, etc.)
- SymbolTable registry (user-scoped)
- Symbol lookup and deduplication
- Symbol serialization (key format)

## Out of Scope
- Resolver implementations (separate stories)
- Symbol execution or evaluation
- Persistence
- Symbol garbage collection

## Technical Design

### Symbol Class
```
class Symbol {
  private symbolId: string  // Deterministic ID
  private kind: SymbolKind  // 'indicator' | 'market' | 'session'
  private key: string  // Unique key (e.g., "ema:20")
  private definition: SymbolDefinition  // What this symbol represents
  private createdAt: DateTime
  private usageCount: int  // For analytics
  
  getId(): string
  getKind(): SymbolKind
  getKey(): string
  getDefinition(): SymbolDefinition
  incrementUsage(): void
}

enum SymbolKind {
  INDICATOR,
  MARKET_DATA,
  SESSION,
  PARAMETER,
  SIGNAL,
  ACTION
}

class SymbolDefinition {
  expression: string  // "EMA(20)" for indicators
  params: array  // Bound parameters
  type: string  // Return type
}
```

### SymbolTable Registry
```
class SymbolTable {
  private user_id: string
  private symbols: Map<string, Symbol>  // key → symbol
  private symbolIdIndex: Map<string, Symbol>  // id → symbol
  
  register(kind: SymbolKind, key: string, definition: SymbolDefinition): Symbol
  lookup(kind: SymbolKind, key: string): Symbol | null
  lookupById(symbolId: string): Symbol | null
  getSymbolsByKind(kind: SymbolKind): Symbol[]
  getAllSymbols(): Symbol[]
}
```

### Symbol Key Format
- Indicator: `indicator:name:params` (e.g., `indicator:ema:20`)
- Market: `market:symbol:field` (e.g., `market:nifty50:close`)
- Session: `session:date` (e.g., `session:2024-12-15`)
- Ensures deterministic, readable keys

## Acceptance Criteria
- [x] Symbol Table prevents duplication (same key → same symbol)
- [x] Symbol IDs are deterministic
- [x] Symbol keys are unique per kind
- [x] User-scoped isolation (no cross-user visibility)
- [x] Symbol lookup is fast (O(1) by key)
- [x] Symbol kind enumeration is complete

## Implementation Tasks
1. Create `Symbol` class in `app/Domain/StrategyCompiler/Model/Symbol.php`
2. Define `SymbolKind` enum in `app/Domain/StrategyCompiler/Enum/SymbolKind.php`
3. Create `SymbolDefinition` DTO in `app/Domain/StrategyCompiler/Model/SymbolDefinition.php`
4. Implement `SymbolTable` in `app/Domain/StrategyCompiler/Registry/SymbolTable.php`
5. Implement symbol key generation in `SymbolKeyGenerator`
6. Implement deterministic symbol ID generation

## Test Plan

### Unit Tests: `SymbolTableTest`
1. **Deduplication**
   - Same key yields same symbol
   - Different keys yield different symbols
2. **Lookup**
   - lookup() by key works
   - lookupById() works
   - Non-existent symbols return null
3. **User Scoping**
   - User A's symbols not visible to User B
   - Isolation verified at registry level
4. **Determinism**
   - Symbol IDs are deterministic
   - Same key always generates same ID
5. **Kind Filtering**
   - getSymbolsByKind() returns correct symbols
   - Kind filtering works correctly

### Unit Tests: `SymbolKeyGeneratorTest`
1. Key format is deterministic
2. Keys are unique per kind
3. Keys are human-readable

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)

## Definition of Done
- [x] Symbol Table implemented with deduplication
- [x] Symbol keys deterministic and readable
- [x] User scoping enforced
- [x] Lookup operations working
- [x] Unit tests pass (100% coverage)
- [x] No external dependencies
