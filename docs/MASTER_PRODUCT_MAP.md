# TradeGenome — Master Product Map

> Source: `docs/archive/backfronttest.md` (owner reply). Scope: **the complete map before further
> development — no code, no implementation.** Organizes everything already built into three
> product pillars over one shared data foundation. Influencer validation is a *supporting*
> capability of Pillar 3, not the centre of the product.

---

## 1. Product Vision Map

**"Your trading DNA, decoded."** TradeGenome is three reinforcing loops a serious retail/
semi-pro trader runs, sitting on one market-data foundation:

```
                         ┌───────────────────────────────────────────────┐
                         │   Shared Foundation: Market Data + Dataset SSOT │
                         │  (broker feed · OI warehouse · candles · catalog)│
                         └───────────────────────────────────────────────┘
                            ▲                  ▲                    ▲
        ┌───────────────────┘        ┌─────────┘          ┌─────────┘
   PILLAR 1                      PILLAR 2                PILLAR 3
   Trader Journal &              OI Intelligence         Strategy Validation
   Learning System               Cockpit                 Lab
   "decode MY behaviour"         "read THE market"        "prove an EDGE"
   plan→trade→journal→           OI migration, PCR,       validate strategies &
   reflect→improve               patterns, regime,        calls on out-of-sample
                                  self-scored commentary   data, by regime
```

- **Pillar 1 — Trader Journal & Learning System.** The personal loop: prepare → execute →
  review → reflect → improve, turning the trader's own execution history into behavioural
  pattern detection and reflective learning. *The original product spine.*
- **Pillar 2 — OI Intelligence Cockpit.** The market-reading loop: option-chain OI migration,
  PCR/max-pain, pattern library, market-structure/regime classification — and, uniquely, a
  Research Scorecard that **validates the cockpit's own interpretations** against realized moves.
- **Pillar 3 — Strategy Validation Lab.** The evidence loop: validate any strategy (your own
  codified rules, or an external/influencer's calls) on historical data, with regime-conditioned,
  sample-honest metrics. **Influencer validation (Mode B) is one supporting use case here.**

**The through-line:** the same disciplines run across all three — *descriptive not prescriptive*,
*sample size always prominent*, *regime/cohort splits not single numbers*, *derive-on-read*. And
one data foundation (Dataset SSOT + the OI warehouse + broker feed) serves all three.

---

## 2. Bounded Context Map

```
                 ┌──────────────── Foundation (shared) ─────────────────┐
                 │ BrokerFeed · MarketData(warehouse/candles) · Dataset  │
                 │ · Seed · workflow instrumentation                     │
                 └───────────────────────────────────────────────────────┘
 PILLAR 1                          PILLAR 2                      PILLAR 3
 Execution ─┬─ Strategy            MarketData(MD-3 OI) ─┐        Dataset (SSOT) ──┐
 Evidence   ├─ Analytics           (engine, commentary, │        Validation ──────┤
 Behavior   ├─ Preparation(DL-1)    patterns, scorecard) │        (registries,     │
 Trades(legacy)┴─ Migration         Price Terminal(MD-4) │         scoring, metrics,│
 BrokerImport(IMP-1/2)              Market Cockpit(MC-1) ─┘         report, leaderboard)
```

- **Foundation contexts** (consumed by multiple pillars):
  - **BrokerFeed** (SA-1 SmartAPI, KN-1 Kotak Neo sidecar, sessions) — live broker/market access.
  - **MarketData** (MD-2 warehouse, MD-3 OI engine, MD-4 candle provider) — raw + derived market data.
  - **Dataset** (Phases 1–5) — the **single source of truth** read facade; the only legal market-
    data read path for new consumers (guard-enforced).
  - **Seed** (SD-1) — deterministic golden-set substrate for tests/demos.
- **Pillar-1 contexts:** Execution (lifecycle/groups/legs/review), Strategy, Evidence, Behavior
  (signals), Analytics (AN-1/AN-2), Preparation (DL-1 daily loop), Migration (legacy cutover),
  Trades (legacy), BrokerImport (IMP-1).
- **Pillar-2 context:** MarketData/MD-3 (OI migration terminal, commentary, pattern library,
  Research Scorecard 4D), MD-4 Price Terminal, MC-1 Market Cockpit.
- **Pillar-3 contexts:** Dataset (foundation it owns) + Validation (registries, Mode-B scoring,
  metrics, scorecard, reporting, leaderboard, CSV import).

**Dependency rule:** Pillar 3 reads market data **only** through `DatasetGateway`; Pillar 2's OI
surfaces read the warehouse directly (predate Dataset). Both honour the descriptive-language and
sample-size guards.

---

## 3. Module Map (pillar · role · priority)

Roles: **Foundation** (infra others depend on) · **Core** (a pillar's primary value) ·
**Supporting** (enhancer). Priority: **P0** shipped-foundation · **P1** core value ·
**P2** supporting/next · **P3** later.

### Foundation (shared)
| Module | Pillar(s) | Role | Priority | Status |
|---|---|---|---|---|
| BrokerFeed (SA-1, KN-1 sidecar, sessions) | all | Foundation | P0 | shipped (KN live) |
| MarketData warehouse (MD-2: captures/strikes, bhavcopy) | 2,3 | Foundation | P0 | shipped |
| MD-4 candle provider (SmartAPI historical) | 1,3 | Foundation | P0 | shipped (key live) |
| **Dataset Context (P1–5: gateway, catalog, readers, candles, MCX continuous)** | 3 (serves 1,2) | Foundation | P0 | shipped & frozen |
| Seed layer (SD-1 golden set) | all | Foundation | P0 | shipped |
| Workflow instrumentation (U-1 events) | 1 | Foundation | P0 | shipped |

### Pillar 1 — Trader Journal & Learning System
| Module | Role | Priority | Status |
|---|---|---|---|
| Execution lifecycle (groups/legs/orchestrator/state machines) | Core | P1 | shipped |
| Strategy module | Core | P1 | shipped |
| Execution Review (UX-2) | Core | P1 | shipped |
| Analytics Foundation (AN-1) + Insight Layer (AN-2) | Core | P1 | shipped |
| Behavior (behavioral signals) | Core | P1 | shipped |
| REF-1A Replay & Reflection Workspace | Core | P1 | shipped |
| Today Cockpit & Preparation (DL-1: plans, scorecard, checklist) | Core | P1 | shipped |
| Evidence / screenshots (E-1) | Supporting | P2 | shipped |
| Portfolio Calendar (CAL-1A) | Supporting | P2 | shipped |
| Broker Import workspace (IMP-1) | Supporting | P2 | shipped |
| MFE/MAE on executions (MFE-2) | Supporting | P2 | shipped (candles live) |
| Contract-note import (IMP-2) | Supporting | P3 | designed |
| Legacy Trades + Migration (Phase 5 cutover) | Supporting | P3 | 5a done, 5b paused |

### Pillar 2 — OI Intelligence Cockpit
| Module | Role | Priority | Status |
|---|---|---|---|
| MD-3 OI-migration engine + dark terminal | Core | P1 | shipped |
| Commentary layer + Commentary Accuracy/Validation (4B) | Core | P1 | shipped |
| OI Pattern Library (4C) | Core | P1 | shipped |
| Research Scorecard + Regime breakdown + confidence (4D) | Core | P1 | shipped |
| OI Replay (Phase 4) | Supporting | P2 | shipped |
| Market Cockpit (MC-1) · Option History · Capture Health (MD-2) | Supporting | P2 | shipped |
| Price Terminal (MD-4 candlestick) | Supporting | P2 | shipped |
| KN-2/KN-3 live quotes / websocket streaming | Supporting | P3 | KN-2 partial, KN-3 deferred |

### Pillar 3 — Strategy Validation Lab
| Module | Role | Priority | Status |
|---|---|---|---|
| Validation Context V1 (primitives/seams) | Foundation | P0 | shipped & frozen |
| Validation V2 (registries: influencers/calls/strategies) | Core | P1 | shipped |
| Validation V3 (Mode B scoring + regime classifier) | Core | P1 | shipped |
| Validation V4 (metrics + regime scorecard) | Core | P1 | shipped |
| Reporting (validation:report, leaderboard, CSV import) | Core | P1 | shipped |
| **Influencer validation (Mode B end-to-end)** | **Supporting** | P1 | shipped |
| Mode A — codified strategy validation (StrategyEvaluator + run engine) | Core | P2 | designed, not built |
| Validation UI (dashboard/leaderboard/compare surfaces) | Supporting | P2 | designed (PRODUCT_UX_DESIGN) |

---

## 4. User Journey Map

A trader moves *across* pillars in one operating rhythm:

```
  MORNING            ── Pillar 1 (Prep) + Pillar 2 (read market)
   Today Cockpit: plan the day → consult OI Cockpit (PCR, walls, regime) for context
        │
  IN-SESSION         ── Pillar 1 (execute) + Pillar 2 (live OI)
   capture/import fills → live OI migration + commentary alongside
        │
  EVENING            ── Pillar 1 (reflect/learn)
   Execution Review → Replay & Reflection → Analytics/Insights → Calendar/Scorecard
        │
  WEEKLY/RESEARCH    ── Pillar 3 (validate) + Pillar 2 (self-score)
   Validation Lab: import influencer calls / encode strategies → report → leaderboard →
   compare; OI Research Scorecard checks whether the cockpit's own reads are trustworthy
```

- **J1 Operate (P1):** morning plan → checklist → execute → evening review → reflect → improve.
- **J2 Read the market (P2):** open OI terminal → migration/PCR/patterns → regime → (replay a
  past session) → and the Research Scorecard tells you *where* that interpretation has held up.
- **J3 Validate an idea (P3):** discover a strategy/influencer call → import → score → regime-
  split report → leaderboard → compare → decide on evidence.
- **J-cross:** OI context (P2) informs a trade plan (P1); a validated strategy (P3) becomes a
  plan template (P1); the trader's own executions (P1) are the eventual Mode-A self-validation set (P3).

(Detailed per-surface flows live in `docs/PRODUCT_UX_DESIGN.md`.)

---

## 5. Screen Hierarchy (by pillar)

```
TradeGenome
├── PILLAR 1 · Journal & Learning
│   ├── Today Cockpit (/admin/today)            daily loop · plans · scorecard · checklist
│   ├── Executions / Groups / Review            lifecycle + review
│   ├── Replay & Reflection (REF-1A)            narrative timeline + evidence
│   ├── Analytics / Insights (AN-1/2)           behavioural metrics + insight cards
│   ├── Portfolio Calendar (/admin/calendar)
│   ├── Strategies · Evidence · Broker Import   supporting
│   └── Dashboard / Workspace
│
├── PILLAR 2 · OI Intelligence Cockpit
│   ├── OI Terminal (/admin/terminal)           migration · commentary · alerts
│   ├── OI Replay · Commentary Accuracy · Pattern Library · Research Scorecard
│   ├── Market Cockpit (MC-1) · Option History · Capture Health
│   └── Price Terminal (MD-4)
│
└── PILLAR 3 · Strategy Validation Lab        (UI designed, CLI live)
    ├── Leaderboard · Influencer Dashboard      ✅ backed (report/leaderboard)
    ├── Strategy Explorer · Compare             ◑ influencer-backed; codified → Mode A
    ├── Market Dataset Explorer                 ✅ backed (catalog/coverage)
    ├── Trade Replay (call/strategy overlay)    ◑ stream + candles exist
    ├── Backtesting Workspace · Forward Cockpit  ✗ Mode A
    └── CLI today: dataset:* · validation:report · validation:leaderboard · influencer:import-calls
```

---

## 6. Development Roadmap

**Done (foundation + core across all three pillars):** Pillar 1 journal/learning loop (execution,
review, replay, analytics, daily cockpit) · Pillar 2 OI cockpit incl. the self-validating Research
Scorecard · Pillar 3 Dataset SSOT + Validation Mode B + reporting/leaderboard/import. Market-data
foundation (broker feed, warehouse, historical candles incl. MCX continuous) is live.

**Next (proposed sequence):**
1. **Collect real validation data** (P3 supporting, *now*) — load real influencer calls via CSV;
   run leaderboard/report. Cheap; decides everything downstream. *Data is the bottleneck, not code.*
2. **Validation UI** (P3 supporting) — build the Influencer Dashboard + Leaderboard + Dataset
   Explorer surfaces (all backed today) once data makes them worth showing.
3. **Mode A — codified strategy validation** (P3 core) — StrategyEvaluator + run engine +
   backtest/forward surfaces; the heavy lift, gated behind Mode B proving value.
4. **Cross-pillar bridges** — OI context into trade plans (P2→P1); validated strategy → plan
   template (P3→P1); trader's own executions as a Mode-A self-validation set (P1→P3).

**Deferred / paused:** KN-3 websocket streaming (P2, finer ticks) · IMP-2 contract-note import
(P1) · Phase-5b legacy migration (P1) · AI commentary/research layer (cross-pillar, behind the
`CommentaryEngine` interface + Dataset API) · options-*price* historical (vendor-gated).

**Sequencing principle:** the foundation is strong across all three pillars; the leverage now is
**using each pillar with real data and connecting them**, not adding more infrastructure. Validate
with real calls before building Validation UI; prove Mode B before investing in Mode A.

> Complete map only — **no code, no implementation.** Every existing module is placed by pillar,
> role (foundation/core/supporting), and priority above; detailed surface UX is in
> `docs/PRODUCT_UX_DESIGN.md`; per-context detail in the respective `docs/*` canonical files.
