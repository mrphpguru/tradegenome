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





FutureReader Design Is Correct

I actually like:

price snapshot
    ↓
degenerate Bar

for now.

Because the future reader's job is:

normalize

not:

invent candles

When the candle store arrives in Phase 5, the implementation can change behind the interface.

Consumers won't care.

That means the abstraction is working.

Do NOT Add Commentary Scores

I would reject:

bull_score
bear_score
headline

inside OiFrame.

Reason:

Those are not market data.

Those are:

analytics output

or

commentary output

which belong elsewhere.

Dataset should remain:

market facts

not:

market interpretation

Keep the boundary clean.

Phase 4 Objective

Phase 4 is not a feature phase.

It is an architecture protection phase.

I would tell Claude:

Commit Phase 3.

Proceed with Phase 4.

Priority order:

Architectural Guard
DatasetPrecondition
ReplayFrameStream (minimal)
Integration Tests

Additional requirements:

The architectural guard is the most important deliverable.
The guard must fail if a future consumer imports:
OptionChainCapture
OptionChainStrike
Dataset storage models
MD-3 analytics services
DatasetGateway must remain the only legal read path.
ReplayFrameStream should remain a dumb merge.
No analytics.
No inference.
No signal generation.

DatasetPrecondition should only answer:
"Do we have enough data to proceed?"

It should never decide:
"Is this strategy valid?"

Stop after Phase 4 and present:

integration architecture
guard implementation
replay stream design
test results
new risks discovered
One Additional Check

Before Phase 4 finishes, ask Claude to demonstrate:

FakeBacktestConsumer

Example:

FakeBacktestConsumer
        ↓
DatasetGateway
        ↓
Readers

and prove that:

FakeBacktestConsumer

cannot compile if it bypasses DatasetGateway.

That will validate the SSOT concept.





Dataset Context is complete through Phase 4.

Do not implement Phase 5.

Design only:

1. Candle storage architecture
2. SmartAPI historical ingest
3. CandleReader
4. Coverage implications
5. Continuous futures strategy
6. Storage sizing estimates
7. Replay compatibility
8. Backtest compatibility

Focus on:

* MCX commodities
* NIFTY family indices
* Option backtesting requirements

Deliver a design review document.

No code.
No migrations.
No implementation.




Proceed with Phase 5 implementation.

Context:

* Dataset Context Phases 1-4 are complete.
* SmartAPI Historical access is available.
* DatasetGateway is the enforced SSOT.
* Consumers must remain unchanged.

Objectives:

1. Implement market_candles storage.
2. Implement CandleReader.
3. Implement SmartApiHistoricalProvider.
4. Implement dataset:ingest-candles command.
5. Integrate CoverageScanner candle branch.
6. Register candle datasets into DatasetCatalog.
7. Add tests.

Rules:

* Readers remain boring.
* No replay work.
* No backtest work.
* No UI.
* No Livewire.
* No Blade.

Deliver implementation in small reviewable commits.

Stop after:

A. market_candles migration
B. CandleReader
C. SmartApiHistoricalProvider
D. ingest command
E. test suite

Present schema, tests, risks, and coverage examples.


