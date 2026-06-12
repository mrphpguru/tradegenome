You are designing TradeGenome.

Primary goal:
Validate YouTube influencer trading strategies.

Secondary goal:
Allow traders to forward-test, replay, and backtest strategies.

Design a Bloomberg-quality research workspace.

Focus on:

1. Strategy Explorer
2. Influencer Validation Dashboard
3. Forward Testing Cockpit
4. Trade Replay Environment
5. Backtesting Workspace
6. Strategy Comparison Screen
7. Market Dataset Explorer

Provide:

- User journeys
- Information architecture
- Screen hierarchy
- Navigation structure
- Desktop wireframes
- Mobile wireframes
- Database entities
- UX rationale

Avoid typical broker terminal designs.
Think TradingView + Notion + Bloomberg.


Reply 

Excellent.

Now design only the Dataset Explorer bounded context.

TradeGenome already collects:

* SmartAPI historical data
* Kotak Neo live data
* Option Chain snapshots
* OI analytics
* Futures data
* MCX commodities

Design:

1. Dataset domain model
2. Navigation hierarchy
3. Laravel modules
4. Database schema
5. APIs
6. Dataset coverage metrics
7. Replay compatibility
8. Backtest compatibility
9. Future AI compatibility

Goal:

Every future feature (Validation, Replay, Backtest, AI Analysis, Research Notebook) must consume Dataset Explorer as the single source of truth.

Do not design screens first.

Design the domain architecture first.


DATASET_EXPLORER_DESIGN.md reply
Proceed with implementation planning only.

Do not design more screens.

Create an execution roadmap for Dataset Context implementation.

Phase 1:

* Dataset enums
* DTOs
* Contracts
* DatasetGateway

Phase 2:

* datasets registry
* coverage scanner
* dataset registrar

Phase 3:

* Option Chain Reader
* OI Reader
* Futures Reader

Phase 4:

* Integration tests

Phase 5:

* Migration plan for future candle storage

For each phase provide:

* deliverables
* risks
* dependencies
* estimated effort
* tests required

Follow seam-first architecture.
No UI.
No Livewire.
No Blade.
Domain first.



Proceed with Phase 1 implementation only.

Do not build readers.
Do not build catalog.
Do not build UI.

Implement:

Enums
DTOs
Contracts
DatasetGateway
Unit tests

Then stop and present the diff.




one additional artifact before coding starts:

Dependency Graph

Something like:

Dataset
│
├── depends on:
│     MarketSession
│     RegimeClassifier
│
├── reads:
│     OptionChainCapture
│     OptionChainStrike
│     MD3 tables
│
└── must not depend on:
      Analytics
      Replay
      Backtest
      Validation
      AI

I want this written down before Phase 2 grows.

Phase 2 Guidance

Commit Phase 1.

Proceed with Phase 2.

Additional requirements:

1. Produce a dependency graph before implementation.

2. Dataset context may depend on:

   * MarketSession
   * RegimeClassifier
   * Existing MarketData storage models

3. Dataset context must NOT depend on:

   * Replay
   * Backtest
   * Validation
   * AI
   * Research

4. CoverageScanner must be deterministic and testable.

5. Catalog rows are derived artifacts only.
   Never manually edited.
   Storage remains the source of truth.

6. Do not implement dataset_coverage_segments yet unless required.
   Keep Phase 2 minimal.

7. After Phase 2 stop and present:

   * schema
   * dependency graph
   * tests
   * coverage examples
   * risks discovered



   What I would do next
Commit Phase 2

Then move to:

Phase 3

but with one instruction.

Do not implement:

quote
candle
tick

readers.

Only:

OptionChainReader
OiDerivedReader
FutureReader

exactly as planned.

The goal is:

DatasetGateway.read()

becomes real.

Not complete.

Additional instruction for Claude

Before Phase 3 implementation:

Reader Rule

Readers may map data.
Readers may normalize data.

Readers may NOT:

- calculate analytics
- infer signals
- classify strategies
- mutate data
- write data

Readers should be extremely boring.

If a reader becomes "smart", your Dataset layer starts absorbing business logic.

Avoid that.
