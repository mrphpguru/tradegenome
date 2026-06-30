# TradeGenome — Product Vision

## 1. Vision Statement

TradeGenome is a trading-strategy **lifecycle and intelligence platform** for retail and
semi-professional traders. It serves **two co-equal purposes**:

1. **Systematic track — validate before you risk capital.** Build a strategy, **backtest**
   it on historical data, **forward / paper-test** it in the live market, **compare**
   backtest vs reality, and — once it has earned trust — **automate and deploy it to a
   broker**. Powered by a provider-independent market-data layer (Indian markets first,
   global to follow).

2. **Discretionary track — learn from your own behavior.** A structured trade journal with
   strategy versioning, execution-lifecycle tracking, and descriptive behavioral analysis
   that turns a trader's own activity into a personalized "trading DNA" — revealing patterns
   and biases they cannot see on their own.

The two tracks share one spine: **market data, the execution lifecycle, and analytics.**
One load-bearing rule keeps them honest: the **systematic track is allowed to be
prescriptive** (a backtest exists to *judge* a strategy — "deploy / do not deploy"); the
**discretionary / behavioral track stays descriptive** (it reflects; it never tells you what
to do). That descriptive↔prescriptive line is enforced **per-surface**, not globally.

## 2. Target Users

| Segment | Description | Priority |
|---|---|---|
| **Active Retail Traders** | Day traders and swing traders on MCX, NSE, crypto, and forex who execute 5–50+ trades per week and want to improve consistency. | Primary |
| **Aspiring Traders** | Newcomers following YouTube influencer strategies who need structured validation before risking real capital. | Primary |
| **Semi-Professional Traders** | Traders managing ₹10L–₹1Cr+ portfolios who need institutional-grade journaling and analytics without institutional costs. | Secondary |
| **Trading Educators** | Coaches and mentors who want to demonstrate strategy performance with verifiable execution logs. | Future |

## 3. Core Problems Solved

1. **No structured feedback loop** — Most traders repeat mistakes because they lack a system to detect behavioral patterns across hundreds of trades.
2. **Strategy drift** — Traders deviate from their own rules without realizing it. There is no tool that compares *planned intent* vs *actual execution* at scale.
3. **Influencer strategy blindness** — Retail traders follow YouTube strategies with no way to backtest or validate claims before committing real money.
4. **Journal fatigue** — Existing trade journals are either too manual (spreadsheets) or too generic (one-size-fits-all apps) to sustain long-term use.
5. **Fragmented tooling** — Traders juggle brokers, charting tools, spreadsheets, and note apps. No single platform connects strategy definition → execution → reflection → AI analysis.

## 4. Unique Selling Proposition

> **"Validate your edge. Decode your behavior."**

TradeGenome unifies two things most tools keep separate: a **strategy-validation pipeline**
(backtest → paper / forward-test → compare → automate → deploy to broker) and
**execution-lifecycle behavioral analysis** (plan → open → legs → close, with descriptive
"trading DNA" insight) — purpose-built for Indian markets first, global next.

Key differentiators:
- **Closed validation loop** — the *same* strategy definition drives the backtest, the
  paper / forward test, and the eventual live deployment, so "backtest vs reality" is a true
  apples-to-apples comparison inside one system, not two disconnected tools.
- **Strategy Versioning** — Track rule changes over time; know exactly which version of your strategy produced which results.
- **Execution State Machine** — Not just "buy/sell" logs, but a full lifecycle: planned → opened → legs added → closed/abandoned, with guard rails preventing invalid transitions.
- **AI Mistake Detection** — Automated pattern recognition: revenge trading, oversizing, ignoring stops, session-inappropriate entries.
- **Influencer Strategy Validation** — Import and backtest strategies promoted by YouTube trading influencers before risking real capital.
- **MCX-First** — Deep support for Indian commodity markets alongside NSE, BSE, crypto, forex, and US equities.

## 5. Core Modules

### Currently Built (Phases 1–4 + Behavioral)

| Module | Description |
|---|---|
| **Identity & Auth** | User registration, login, email verification, profile management via Laravel Breeze + Livewire Volt. |
| **Strategy Management** | Create named strategies with free-text descriptions. Publish versioned rule sets. Track which version is active. |
| **Execution Lifecycle** | Plan an execution (symbol, direction, market, regime, session type) → Open with first leg → Add legs (entries, adds, partial exits) → Close with realized P&L and R-multiple. Full state machine enforcement. |
| **Execution Groups** | Batch related executions into decision groups (e.g., "Morning breakout batch on 2026-05-09"). |
| **Trade Journal** | Free-text journal entries linked to individual executions for post-trade reflection. |
| **Media Uploads** | Chart screenshot uploads attached to trades for visual record keeping. |
| **Dashboard** | Live P&L stats, win rate, recent execution feed, win/loss tone indicators. |
| **Trader Workspace** | Central hub showing active/planned/needs-review counts with dedicated panels for each. |
| **Execution Review** | Post-close self-assessment with versioned immutable scores, discipline tracking, and mistake/strength identification. |
| **Behavioral Signal Detection** | Automated detection engine identifying patterns like oversized positions, averaged losers, scaled winners, scale-in behavior, partial profit taking, and mechanical signal violations. |
| **Legacy Trades** | Simple flat trade log (being deprecated in favor of the Execution lifecycle). |

### Planned (Phases 5–7+)

| Module | Description |
|---|---|
| **AI Analysis Engine** | FastAPI-powered analysis: mistake detection, behavioral scoring, pattern recognition. |
| **Backtesting** | Historical strategy validation with simulated execution runs. |
| **Influencer Strategy Testing** | Import strategies from YouTube influencers; run against historical data. |
| **Behavioral Analytics** | Session-level, regime-level, and strategy-level performance breakdowns. |
| **Performance Reports** | Automated weekly/monthly reports with AI-generated insights. |

## 6. AI Capabilities (Planned)

| Capability | Description | Implementation |
|---|---|---|
| **Mistake Detection** | Identify revenge trades, oversized positions, ignored stop-losses, trading outside planned sessions. | Pattern rules + LLM classification |
| **Behavioral Scoring** | Assign a "discipline score" per execution by comparing plan vs actual. | Rule engine + weighted scoring |
| **Strategy Performance** | Aggregate win rate, average R, expectancy, max drawdown per strategy version. | SQL aggregates + computed metrics |
| **Journal Sentiment** | Analyze trader's emotional state from journal entries over time. | LLM sentiment analysis |
| **Trade Clustering** | Group similar trades to find hidden patterns (e.g., "you lose on NIFTY shorts in ranging markets"). | Embedding-based clustering |
| **AI Coach** | Conversational interface for asking questions about your own trading data. | RAG over execution + journal data |

## 7. Monetization Model

| Tier | Price | Features |
|---|---|---|
| **Free** | ₹0 | 50 executions/month, basic journal, no AI insights |
| **Pro** | ₹499/month | Unlimited executions, AI mistake detection, behavioral scoring, screenshot uploads |
| **Premium** | ₹999/month | Everything in Pro + backtesting, influencer strategy testing, AI coach, priority support |
| **Team** | Custom | Multi-seat, shared strategies, coaching dashboards |

## 8. Platform Positioning

```
                    Manual ◄──────────────────────► Automated
                        │                              │
                        │   Spreadsheets    Zerodha    │
               Simple   │   TradingView     Streak    │
                  ▲      │                              │
                  │      │                              │
                  │      │      ┌──────────────┐       │
                  │      │      │ TradeGenome  │       │
                  │      │      └──────────────┘       │
                  │      │                              │
                  ▼      │   Edgewonk      TraderSync  │
              Advanced   │   TraderVue                  │
                        │                              │
```

TradeGenome sits at the intersection of **advanced journaling** and **AI automation** — more structured than spreadsheets, more intelligent than existing journal apps, and purpose-built for Indian market traders.

## 9. Technical Philosophy

1. **Start lean, scale smart** — AdminLTE + Livewire (23 components) for rapid iteration; migrate to a richer frontend only when PMF is validated.
2. **Domain-first design** — Business logic lives in domain services and actions, not in controllers or Livewire components.
3. **State machines over flags** — Financial state transitions are enforced programmatically, not by convention.
4. **AI as a service, not a monolith** — The Python FastAPI engine is a separate process, communicating via queued jobs and HTTP APIs.
5. **Repository abstraction** — All data access goes through repository contracts, enabling testability and future data source changes.
6. **Phased delivery** — Each phase delivers a usable increment; legacy modules are deprecated gracefully, not ripped out.