# SC-ENG-012: MarketResolver & Session Resolver Stubs

## Objective
Complete stub implementations for MarketResolver and SessionResolver, finalizing the resolver ecosystem.

## Background
MarketResolver and SessionResolver complete the resolver suite for Sprint 1. These stubs enable:
- Symbol resolution for market data context (prices, volatility, etc.)
- Symbol resolution for session context (market hours, holidays, etc.)
- End-to-end compiler testing without external dependencies
- Placeholder for later real integrations with market data providers

## Scope
- Complete MarketResolver stub implementation
- Complete SessionResolver stub implementation
- Stub definitions for common instruments (NIFTY, BANKNIFTY, FINNIFTY, etc.)
- Stub definitions for common sessions (market open/close, pre-market, etc.)
- Integration with ResolverRegistry

## Out of Scope
- Real market data integration
- Real session calendar integration
- Time zone handling (assume UTC for now)
- Holiday calendars

## Technical Design

### Enhanced MarketResolver
```
class MarketResolver implements Resolver {
  private instruments: string[] = [
    'NIFTY50', 'BANKNIFTY', 'FINNIFTY', 'MIDCPNIFTY', 'NIFTYJR',
    'NIFTYINFRA', 'NIFTYIT', 'NIFTYPHARM', 'NIFTYAUTO', 'NIFTYBANK'
  ]
  
  private fields: string[] = [
    'open', 'close', 'high', 'low', 'volume', 'openinterest'
  ]
  
  canResolve(key: string): bool {
    // key format: "market:NIFTY50:close"
    return matches pattern
  }
  
  resolve(key: string): SymbolDefinition {
    // Extract instrument and field
    // Return mock definition: type: "number", expression: key
  }
}
```

### Enhanced SessionResolver
```
class SessionResolver implements Resolver {
  private sessions: Map<string, object> = {
    "market:open" → { time: "09:15", type: "datetime" },
    "market:close" → { time: "15:30", type: "datetime" },
    "premarket" → { time: "08:00", type: "datetime" },
    "postmarket" → { time: "16:00", type: "datetime" },
    "holiday" → { type: "bool" }
  }
  
  resolve(key: string): SymbolDefinition {
    // Map to stub definition with correct type
  }
}
```

### Symbol Key Formats
- Market: `market:<INSTRUMENT>:<FIELD>`
  - Instruments: NIFTY50, BANKNIFTY, etc.
  - Fields: open, close, high, low, volume, openinterest
- Session: `session:<NAME>`
  - Names: market_open, market_close, premarket, postmarket, holiday

## Acceptance Criteria
- [x] MarketResolver resolves all common instruments and fields
- [x] SessionResolver resolves all common sessions
- [x] Both resolvers handle unknown symbols gracefully (return null)
- [x] Key formats are documented and consistent
- [x] Stub definitions are reasonable (correct types, units)
- [x] Integration with ResolverRegistry verified

## Implementation Tasks
1. Complete `MarketResolver` in `app/Domain/StrategyCompiler/Resolver/MarketResolver.php`
2. Complete `SessionResolver` in `app/Domain/StrategyCompiler/Resolver/SessionResolver.php`
3. Document key format conventions inline
4. Add test fixtures for all common instruments and sessions
5. Register both resolvers in ServiceProvider (after IndicatorResolver)
6. Verify resolution order in ResolverRegistry

## Test Plan

### Unit Tests: `MarketResolverTest`
1. **Instrument Resolution**
   - All common instruments resolve correctly
   - Unknown instruments return null
2. **Field Resolution**
   - All fields (open, close, high, low, etc.) resolve
   - Unknown fields return null
3. **Key Format**
   - Keys are parsed correctly
   - Keys with wrong format return null
4. **Definition Quality**
   - Definitions have correct type (number)
   - Definitions preserve instrument and field

### Unit Tests: `SessionResolverTest`
1. **Session Resolution**
   - market_open, market_close resolve
   - premarket, postmarket resolve
2. **Unknown Sessions**
   - Unknown session names return null
3. **Definition Quality**
   - Times are correctly formatted
   - Types are correct (datetime for times, bool for holiday)

### Integration Tests (in SC-ENG-020)
- Multiple resolvers working together
- MarketResolver and SessionResolver coexist with IndicatorResolver
- Resolution fallback chain works (IndicatorResolver → MarketResolver → etc.)

## Dependencies
- SC-ENG-010 (Resolver Interface & Registry)
- SC-ENG-011 (IndicatorResolver)

## Definition of Done
- [x] MarketResolver fully implemented (all common instruments/fields)
- [x] SessionResolver fully implemented (all common sessions)
- [x] Key format conventions documented
- [x] Unit tests pass (100% coverage)
- [x] Integration with ResolverRegistry verified
- [x] No external dependencies
