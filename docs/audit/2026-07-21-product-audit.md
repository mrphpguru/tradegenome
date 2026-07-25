# TradeGenome Product Audit — 2026-07-21

**Method: code-first.** Every conclusion below comes from reading `app/Domain/`, the migration set,
the test tree, and **live row counts on production**. Where documentation and code disagree, the code
wins. Where code and *data* disagree, the data wins — a built engine with an empty table is not a
working engine.

**Scale:** 26 bounded contexts · ~890 PHP files under `app/Domain/` · 80 migrations · 342 test files.

---

## The single most important finding

TradeGenome is **not** short of engines. It has more engines than the documentation describes, several
of them well-built and well-tested.

What it is short of is **engines that are actually running**.

| Engine | Built | Rows in production |
|---|---|---|
| Option Structure | yes | **55,416 facts** |
| Price Structure | yes, fully | **0 facts** |
| Volatility (Greeks) | yes, with tests | **not referenced by any caller** |
| Strategy / Validation | 214 files | **0 definitions, 0 forward tests** |
| AI layer | scaffolding only | **0 insights** |

The market-data foundation is genuinely production-grade — 58,438 option-chain captures and 52,406
candles, captured every minute, with completeness scoring and gap repair. Almost everything built on
top of it is either dormant or unwired.

**The gap is not construction. It is activation.**

---

# Market Intelligence

### Market Data Platform — **EXISTS** · 85% · Confidence: High

`app/Domain/MarketData/` (284 files) · `Providers/`, `Ingestion/`, `Acquisition/`, `Identity/`,
`Consumption/`, `Provider/` · 21 tables.

**Capabilities:** multi-provider capture (Kotak sidecar, SmartAPI) with failover and chunk-fault
isolation; per-minute option-chain capture with `status` (ok/partial/failed) and leg counts;
candle ingestion with gap scan/repair (`market:gap-scan`, `market:gap-repair`); an instrument
identity plane (`instruments`, `provider_instrument_map`, `underlyings`, `exchange_segments`);
capture completeness scoring (`capture_completeness_daily`); provider health checks; a watch set;
a trading calendar table.

**Missing:** the `trading_calendar` table exists but the completeness scorer does not consult a
holiday calendar, so abnormal days score falsely low. Multi-expiry capture is coded but **not
enabled** — one expiry per underlying in production as of this audit. No websocket ingestion (spiked,
not built).

**Note:** this is the most mature part of the product by a wide margin, and it is the part with the
least documentation debt.

---

### Price Structure Engine — **EXISTS (built), DORMANT (unrun)** · 75% built / 0% operational · Confidence: High

`app/Domain/MarketData/Structure/` · `PriceStructureEngine.php` implements `Engine`;
`Detectors/` — `SwingDetector`, `StructureDetector`, `FvgDetector`, `FvgFillDetector`,
`OrderBlockDetector`, `OrderBlockLifecycleDetector`, `SwingFactBuilder`; plus `Store/`, `Query/`,
`Strategy/`, `Analysis/DetectorComparison`. Tables `structure_facts`, `structure_fact_edges`,
`structure_derivation_runs`.

**Capabilities:** full SMC detection chain (Swing → Structure → FVG → Order Block with lifecycle), a
fact store with edges, a query layer, and a `TrendProjection`.

**The finding: `structure_facts` has 0 rows in production.** The engine is complete and registered in
`EngineRegistry`, and has never produced a fact on the live system. Every downstream consumer —
Strategy Builder, backtest, forward test — is therefore reading from an empty store.

**Missing:** nothing structural. It needs a derivation run, not code.

---

### Candle Battle Engine — **MISSING (and probably unnecessary)** · 0% · Confidence: High

Zero matches for `Battle` anywhere in `app/`.

**Assessment:** the capability implied by the name — reading intra-candle aggression / who won a bar —
is substantially covered by existing components: `Liquidity/Detectors/` (14 detectors including
session/prev-day high-low, swing points, round numbers) and `Structure/Detectors/` (order blocks,
FVGs). Building a separate engine would overlap both. **Recommend: do not build. Fold any genuinely
missing bar-level primitive into the existing Structure detector set.**

---

### Liquidity Engine — **EXISTS** · 80% · Confidence: High

`app/Domain/MarketData/Liquidity/` · `Services/LiquidityEngine.php` (orchestrator),
`LiquidityScorer`, `LiquidityConfluenceMerger`, `LiquidityFreshnessCalculator`,
`LiquidityInputsBuilder`, `LiquidityProfileRegistry` · 14 detectors across price and OI.

**Capabilities:** price-side (swing high/low, session high/low, prev-day high/low, round number) and
OI-side (call wall, put wall, OI migration zone) detection; freshness decay; confluence merging;
scoring; barrier/map output; documented honest degradation (`NO_PRICE_DATA` → empty barriers,
no chain → price-only).

**Missing:** no persistence — derive-on-read only, no `liquidity_zones` table. That is a deliberate
choice, but it means no historical liquidity analysis and nothing to backtest against.

---

### Option Structure Engine — **EXISTS, and is ahead of its own documentation** · 70% · Confidence: High

`app/Domain/MarketData/OptionStructure/` · `OptionStructureEngine.php`, `Pipeline/CaptureProcessor`,
`Pipeline/OptionStructurePipeline`, `Archetype/ArchetypeDetector`, `Dynamics/DynamicsDetector`,
`Facts/PrimitiveSnapshot`, `Conditions/OptionConditionEvaluator`, `Emitters/`.
Tables `option_structure_facts`, `option_structure_fact_edges`, `option_structure_derivation_runs`.

**The finding: the engine's own docblock says *"Step 3 · Option Phase 0 — no detectors and no facts
yet."* Production holds 55,416 option-structure facts.** The comment is stale by at least one full
phase. This is the clearest case in the repository of the code being more mature than its
documentation — and, unusually, more mature than its own comments.

**Capabilities:** derivation pipeline off captures, archetype detection, dynamics detection, a fact
store with edges, and a condition evaluator wired into the cross-engine router.

**Missing:** archetype band constants are still uncalibrated (surfacing gate not lifted), so facts
are being produced but should not yet be shown to a trader as labels.

---

### Volatility Engine — **EXISTS BUT ORPHANED** · 60% built / 0% wired · Confidence: High

`app/Domain/MarketData/Greeks/` — `Black76.php`, `ImpliedVolatilitySolver.php`,
`OptionGreeksCalculator.php`. Tested: `tests/Unit/Domain/MarketData/Greeks/GreeksTest.php`.

**The finding: `grep` for these classes outside their own folder returns nothing.** A correct,
tested Black-76 pricer and IV solver exists and **no code calls it**.

This is the single cheapest high-value win in the repository. IV is the missing input named
repeatedly across the option surfaces (the Evidence Card's Defenders line explicitly degrades to
"direction unclear" because it cannot separate delta effects from writer flow — that is exactly what
these classes solve).

**Missing:** wiring, and a decision on whether to persist IV per strike per capture.

---

### Trend Engine — **EXISTS under a different name** · 70% · Confidence: Medium

`app/Domain/MarketData/Services/StateDetectors/` — `TrendingDetector`, `CompressionDetector`,
`ExpansionDetector`, `RangeBoundDetector`. Plus `Structure/Query/TrendProjection`.

This is a **Market State Engine (MSE)**, not a trend engine, and `OpportunityEngine` already consumes
it (`MSE.classify → OpportunityDetector → …`). **Recommend: do not create a separate Trend Engine.**
It exists; it is called market state; it is already integrated.

---

# Decision Layer

### Setup Engine — **EXISTS as OpportunityEngine** · 65% · Confidence: High

`app/Domain/MarketData/Opportunity/` · `Services/OpportunityEngine` (orchestrator),
`OpportunityDetector`, `OpportunityLifecycle`, `OpportunityReliabilityService`,
`Catalog/OpportunityCatalog`, `Catalog/OpportunityAssessment`, `DTOs/OpportunitySetup`.

**Capabilities:** composes market state with the trader's own record; lifecycle staging;
reliability scoring; a catalog of opportunity types; short-circuits to `NoOpportunity` when market
state is Unknown (it never asserts a setup the environment engine cannot support — good discipline).

**Missing:** no persistence (`derive-on-read`, no `opportunity_snapshots` — stated as MVP). Cannot
answer "how did opportunities of this type resolve historically."

---

### Risk Engine — **MISSING** · 5% · Confidence: High

There is **no risk domain**. `grep -rl Risk app/Domain` returns 12 files, all incidental:
`OversizedPositionRule` (a behavioural signal), `PnlCalculator` (R-multiple maths),
`ExecutionChecklist` (a boolean "risk plan" checkbox), `DailyScorecardBuilder` (a process dimension).

**What exists:** planned-risk basis for R-multiples, a per-trade risk checklist item, an oversized-
position behavioural rule.

**What does not:** position sizing, portfolio exposure, correlation/concentration, drawdown control,
per-strategy risk budget, margin awareness, or any pre-trade risk gate.

**This is the largest genuine hole in the product.** For an options-selling platform, absent risk
tooling is not a missing feature — it is a missing organ.

---

### Strategy Engine — **EXISTS (large), UNUSED (empty)** · 70% built / 0% operational · Confidence: High

`app/Domain/Validation/` (143 files) + `app/Domain/StrategyCompiler/` (71 files) — the two largest
contexts after MarketData. `StrategyCompiler` has a full pipeline: `Ast/`, `Compiler/`, `Pass/`,
`Pipeline/`, `Registry/`, `Resolution/`, `SymbolTable/`. `Validation` has `Strategy/`, `Process/`
(`ProcessCompiler`, `SequenceEvaluator`, `ProcessNarrator`), `Position/` (`PositionPlan`,
`PositionLeg`, `PartialTarget`), `Indicators/`, `Library/`, `Inspector/`.
Tables: `strategy_definitions`, `strategy_drafts`, `strategy_versions`, `strategy_theses`,
`strategy_backtests`, `reference_backtests`, `forward_tests`, `forward_test_snapshots`.

**Test coverage is serious:** 49 StrategyCompiler test files, 39 Validation test files.

**The finding: production holds 0 `strategy_definitions` and 0 `forward_tests`.** A compiler with a
symbol table, AST and multi-pass pipeline has never compiled a production strategy.

**Missing:** not code. Content and use.

---

### Evidence Platform — **EXISTS** · 80% · Confidence: High

`app/Domain/Analyst/Evidence/` — `Services/EvidenceCompiler`, `EvidenceComparator`,
`StalenessEvaluator`, `SignatureLogger`; `Observations/` (6 kinds); `Builders/` (6);
`Card/EvidenceCardComposer`; `Warehouse/EloquentEvidenceWarehouse`; `Contracts/` (4 ports).
Table `evidence_reads` (10 rows — in real use). Route `/admin/evidence`. 71 tests.

**Capabilities:** pure time-parameterised compilation (`(subject, asOf) → snapshot`); immutable
observations carrying facts + statement + provenance + signature; signature-based materiality;
re-read invitations that cannot leak their reason (enforced by object shape); vocabulary guard;
append-only reading log; separate `evidenceVersion` / `signatureVersion`.

**Missing:** V1 signatures are deliberately crude and now have one expiry session of calibration
(2026-07-21) showing Distance is too coarse near the money. `Time` reads `n=0` — needs 5 expiry-day
sessions and has 1.

**Assessment: the newest code in the repository and the cleanest.** It is also the only engine whose
architecture document is *accurate*.

---

### Validation Framework — **EXISTS** · 75% · Confidence: Medium

`app/Domain/Validation/` — backtest (`strategy_backtests`, `reference_backtests`), forward test
(`forward_tests`, `forward_test_snapshots`), `Inspector/`, `Library/` (catalog + learning assets),
`Process/SequenceEvaluator`.

**Missing:** zero rows in every validation table. Backtest↔forward parity is claimed in docs; with no
data I cannot verify it, and I will not assert it. **Confidence Medium for that reason.**

---

# Trader Intelligence

### Execution Engine — **EXISTS** · 85% · Confidence: High

`app/Domain/Execution/` (59 files) — `ExecutionLifecycleOrchestrator`, state machines,
`LegMatchingEngine`, `PnlCalculator`, `ExecutionGroup`/`StrategyExecution`/`TradeLeg`,
`ReplayWorkspaceForTrade`. Production: 69 executions, 141 legs, 30 reviews.

**Capabilities:** plan → open → leg → close → review lifecycle; deterministic idempotent replay with
`execution.replay_mutated` audit events; bcmath truncation throughout; group (multi-leg) support;
broker import and broker fetch as sources; evidence attachments; checklists; plan→outcome linkage.

**Missing:** nothing significant for single-user use.

---

### MFE / MAE — **EXISTS** · 70% · Confidence: High

`app/Domain/Execution/Metrics/MfeMaeAnalyzer.php`, `DTOs/MfeMaeResult`,
`Actions/ComputeExecutionExcursionAction`, `Console/ComputeExecutionExcursionCommand`.

**Capabilities:** correct long/short excursion maths off candle high/low over the trade window, with
R on the same planned-risk basis as `realized_r`. Degrades to null with no candles.

**Missing:** depends on candle coverage for the traded instrument at the traded resolution. With
52,406 candles concentrated on the watch set, coverage for arbitrary traded instruments is the
constraint — not the algorithm.

---

### Trade Replay — **EXISTS** · 85% · Confidence: High

`app/Domain/Execution/Queries/ReplayWorkspaceForTrade` + `ReplayWorkspace`, `ReplayTimelineEvent`,
`ReplayReflection`, `ReplayPlanComparison`, `ReplayTradePlanComparison` DTOs. Livewire
`GroupDetailView`. Plus `Analyst/OptionsIntelligence/OptionStructureReplay` for session replay.

**Capabilities:** typed narrative timeline merging fills, evidence, signals, journal and review
chronologically; plan-vs-outcome panel; forbidden-vocabulary guard on replay copy.

---

### Behavior Engine — **PARTIALLY EXISTS** · 45% · Confidence: High

`app/Domain/Behavior/` (19 files) — `BehavioralSignalDetector`, 6 rules (`AveragedLoserRule`,
`OversizedPositionRule`, `ScaledWinnerRule`, `PartialProfitTakenRule`, `ScaleInBehavior`,
`MechanicalSignalRule`), a signal taxonomy of 7 enums, `behavioral_signals` table.
Production: **12 signals**. Only **2 test files** — the lightest coverage of any substantial context.

**Missing:** six rules is a thin behavioural vocabulary for a product whose positioning is
"your trading DNA, decoded." No revenge-trading, no overtrading-after-loss, no time-of-day
clustering, no hesitation/late-entry detection.

---

### Journal Intelligence — **PARTIALLY EXISTS** · 40% · Confidence: Medium

`app/Domain/Journal/` (8 files) + `Review/` (11 files). Production: 29 journal entries, 30 reviews.

**Capabilities:** structured journal, execution review with versioning (`execution_review_versions`),
setup-type and strength taxonomies, `fact_reviews`.

**Missing:** the "intelligence" half. Entries are stored and displayed; nothing mines them.
No text analysis, no theme extraction, no linkage between what was written and what was done beyond
the replay timeline.

---

### Learning Engine — **PARTIALLY EXISTS (two unrelated things share the name)** · 30% · Confidence: Medium

Two distinct things:
1. `app/Domain/Ledger/LearningLedgerRecord` + `learning_ledger_records` — a learning ledger.
2. `app/Domain/Validation/Library/Learning/` — **admin-authored educational media** attached to
   catalog strategies (`StrategyLearningAsset`, upload/delete actions, policy). This is a CMS
   feature, not a learning engine.

**Missing:** there is no engine that learns from the trader. The Evidence Platform's `evidence_reads`
is the only substrate designed for it (readings + outcomes), and nothing consumes it yet.

---

### Market Match Score — **EXISTS** · 65% · Confidence: High

`app/Domain/MarketData/DTOs/MarketMatchScore.php`, consumed by `InstrumentCockpitView` and
`OpportunityReliabilityService`; backed by `Analytics/DTOs/InstrumentOutcomesResult` and
`AnalyticsService`.

**Capabilities:** 0–100 score from the user's avg-R and win rate **conditioned on today's regime**,
per-direction breakdown, explicit cold-start handling (`score` null below `needed`, shows
"building your profile" rather than a fabricated number).

**Assessment:** this is the clearest expression of the product thesis in code — market × your record.

---

# AI Layer

### Explanation Engine — **MISSING** · 5% · Confidence: High
### Recommendation Engine — **MISSING (deliberately)** · 0% · Confidence: High
### Coaching Engine — **MISSING** · 10% · Confidence: High

`app/Domain/AI/` contains **15 `.gitkeep` files and one model** (`AiInsight`). Production
`ai_insights`: **0 rows**. No provider client, no prompt, no pipeline. The Python FastAPI AI sidecar
described in `CLAUDE.md` does not exist (the `sidecar/` that does exist is the Kotak broker sidecar).

**What partially covers explanation:** `Validation/Process/ProcessNarrator`,
`Validation/Strategy/StrategyNarrator`, `DTOs/NarratedRuleset` — rule-based narration, not AI.
`Livewire/Coach/StrategyCheck` is a UI surface with no engine behind it.

**On Recommendation:** its absence is a *product decision*, not a gap. The Evidence Card doctrine
("never forecast, recommend, score") and the analytics forbidden-vocabulary guards actively prohibit
it. **Do not build a Recommendation Engine — it contradicts the product's stated principle and would
fail existing tests.**

---

# Data Audit

| Engine | Required inputs | Current | Missing | Historical | Live | Quality concerns |
|---|---|---|---|---|---|---|
| Market Data Platform | chains, candles, instruments | all present | websocket push | 58k captures, 52k candles | yes | ~1-3% missing minutes; partial captures on failover |
| Price Structure | candles | present | — | yes | yes | **engine never run: 0 facts** |
| Liquidity | candles + chain | both | — | yes | yes | no persistence → no history |
| Option Structure | chain captures | present | **IV** | 55k facts | yes | band constants uncalibrated |
| Volatility | chain + spot + rate + time | present | rate curve | derivable | derivable | **not wired to anything** |
| Market State | candles | present | — | yes | yes | — |
| Opportunity | market state + user record | both | — | derive-only | yes | no snapshots → unfalsifiable historically |
| Risk | positions, margin, exposure | **none** | everything | no | no | no margin/exposure feed at all |
| Strategy/Validation | facts + candles | facts empty | strategies | 0 rows | — | untested against real data |
| Evidence | chain + candles + session | present | IV, expiry-day history | 1 expiry session | yes | `Time` line n=0, needs 5 |
| Execution | fills | broker + CSV | — | 69 executions | yes | small sample |
| MFE/MAE | candles over trade window | partial | coverage for traded symbols | limited | yes | candle coverage is the constraint |
| Behavior | executions + legs | present | — | 12 signals | yes | thin rule set |
| Market Match | user outcomes + regime | both | — | 69 executions | yes | **sample too small to be meaningful** |
| AI | everything above | — | provider, prompts | — | — | nothing built |

**The binding data constraint across the whole product is sample size**, not plumbing: 69
executions, 12 behavioural signals, 1 expiry-day session. Market data is abundant; *trader* data is
not. Every personalisation feature (Market Match, Behavior, Learning) is starved.

---

# Architecture Review

### Engines that already exist under different names

| Audit name | Actual implementation |
|---|---|
| Trend Engine | `Services/StateDetectors/` — a **Market State Engine** (trending/compression/expansion/range-bound) |
| Setup Engine | `Opportunity/Services/OpportunityEngine` |
| Volatility Engine | `MarketData/Greeks/` (Black76 + IV solver) — built, orphaned |
| Explanation Engine (partial) | `ProcessNarrator`, `StrategyNarrator`, `NarratedRuleset` — rule-based |
| Learning Engine (partial) | `Ledger/LearningLedgerRecord`; **not** `Validation/Library/Learning` (that is a CMS) |

### Engines that overlap and should be merged

- **Liquidity OI detectors vs Option Structure primitives.** `OiCallWallDetector`, `OiPutWallDetector`,
  `OiMigrationZoneDetector` and the Option Structure primitive builder both compute walls from the
  same captures, with independent definitions. **These will drift and disagree in front of a user.**
  One should consume the other.
- **`OiMigrationProjector` (Analyst) vs Liquidity `OiMigrationZoneDetector`.** Two OI-migration
  implementations in different contexts.
- **`Analyst/Evidence` vs `Domain/Evidence`.** Two unrelated contexts named Evidence
  (decision evidence vs execution file attachments). A naming collision that will confuse.
- **`StrategyCompiler` vs `Validation/Strategy` vs `Validation/Process/ProcessCompiler`.** Three
  compilation-shaped subsystems, 214 files, zero production rows. Strong candidate for consolidation
  *before* any of it is used in anger.

### Engines that are unnecessary

- **Candle Battle Engine** — covered by Liquidity + Structure detectors.
- **Recommendation Engine** — contradicts the product principle and would fail the vocabulary guards.
- **A separate Trend Engine** — the Market State Engine exists and is integrated.

### Where architecture has outrun documentation

1. **Option Structure Engine** — its own docblock says "Phase 0, no facts yet"; production has 55,416
   facts. Documentation *and* code comments are a phase behind reality.
2. **`CLAUDE.md` "Current state" says MSC has "no code yet"** — the archetype detector, dynamics
   detector, pipeline, fact store and condition evaluator all exist and are producing data.
3. **The engine platform is real.** `Domain/Engine/EngineRegistry` with two registered engines and a
   `CrossEngineConditionRouter` + `TemporalAligner` — a genuine multi-engine architecture that the
   docs describe as aspirational.
4. **Greeks exist.** Every option document lists IV as a missing input; a tested Black-76 pricer and
   IV solver have been sitting unreferenced.

---

# Product Readiness

| Engine | Exists | Ready % | Production Ready | Notes |
|---|---|---|---|---|
| Market Data Platform | ✅ | 85 | **Yes** | The mature core; 58k captures live |
| Price Structure | ✅ | 75 / **0 live** | No | Complete engine, **0 facts in prod** |
| Candle Battle | ❌ | 0 | — | Unnecessary; covered elsewhere |
| Liquidity | ✅ | 80 | Yes (read-only) | No persistence → no history |
| Option Structure | ✅ | 70 | Partly | 55k facts; labels gated on calibration |
| Volatility (Greeks) | ✅ | 60 / **0 wired** | No | Built + tested, **called by nothing** |
| Trend / Market State | ✅ | 70 | Yes | Exists as MSE; integrated |
| Setup / Opportunity | ✅ | 65 | Yes (read-only) | No snapshots |
| Risk | ❌ | 5 | **No** | **Largest genuine hole** |
| Strategy / Compiler | ✅ | 70 / **0 live** | No | 214 files, 0 definitions |
| Evidence Platform | ✅ | 80 | Yes | Newest, cleanest, in real use |
| Validation Framework | ✅ | 75 / **0 live** | No | Zero rows; parity unverified |
| Execution | ✅ | 85 | **Yes** | Solid; small sample |
| MFE / MAE | ✅ | 70 | Yes | Gated on candle coverage |
| Trade Replay | ✅ | 85 | **Yes** | Genuinely good |
| Behavior | ⚠️ | 45 | Partly | 6 rules, 12 signals, 2 tests |
| Journal Intelligence | ⚠️ | 40 | Partly | Storage yes, intelligence no |
| Learning | ⚠️ | 30 | No | Name covers two unrelated things |
| Market Match Score | ✅ | 65 | Yes | Best expression of the thesis |
| Explanation | ❌ | 5 | No | Rule-based narrators only |
| Recommendation | ❌ | 0 | — | **Deliberately excluded** |
| Coaching | ❌ | 10 | No | UI shell, no engine |

---

# Gap Analysis — top 10

Ranked by **user value × (1 / cost) × backfill urgency**. Items 1–3 are urgent because the data
cannot be recovered later.

1. **Execution structure stamping (NON-BACKFILLABLE).** Stamp every fill with the option/price
   structure present at entry. Every un-stamped trading day is permanently unstampable, and this is
   the substrate for the entire "your record in this structure" thesis. *High value, low cost, urgent.*
2. **Persist IV per strike per capture (NON-BACKFILLABLE).** The Greeks classes already exist. Without
   stored IV, the Defenders line can never separate writer flow from delta, and no volatility history
   accumulates. *High value, low cost (wiring only), urgent.*
3. **Run Price Structure derivation (0 facts today).** The engine is finished. Every downstream
   consumer is reading an empty store. *High value, near-zero cost.*
4. **A Risk Engine.** Position sizing, exposure, drawdown, concentration. The largest genuine hole,
   and unavoidable for an options-selling product. *Highest value, high cost.*
5. **Expiry-day corpus for Evidence.** `Time` needs 5 expiry sessions and has 1. Accrues at one per
   week; nothing accelerates it except capturing every expiry. *Medium value, zero cost, time-gated.*
6. **Reconcile the two wall definitions** (Liquidity OI detectors vs Option Structure primitives)
   before either is surfaced. *Medium value, low cost, prevents a user-visible contradiction.*
7. **Behavioural rule expansion** — revenge trading, overtrading after loss, time-of-day clustering,
   late entry. Six rules is thin for the stated positioning. *High value, medium cost.*
8. **Opportunity/liquidity snapshots.** Both are derive-on-read, so neither can be validated
   historically. Without persistence you cannot ask "did this setup type actually work." *Medium
   value, medium cost.*
9. **Journal mining.** 29 entries stored, nothing extracted. *Medium value, medium cost.*
10. **Consolidate the three compilation subsystems** (214 files, 0 rows) before they are used.
    *Low immediate value, high long-term value, medium cost.*

---

# Final Assessment

### 1 · If development stopped today, what product exists?

**A production-grade options market-data warehouse with a working single-trader execution journal on
top of it.**

Concretely and honestly: a system that captures full option chains and candles every minute across
14 underlyings with failover, completeness scoring and gap repair; derives option-structure facts
from them; lets a trader import or fetch fills, compose them into multi-leg trades, review them,
attach evidence, and replay them as a narrative timeline; scores an instrument against the trader's
own record in the current regime; and — newest — compiles a six-line factual Evidence Card for an
expiry seller with a re-read invitation mechanism.

That is a real, usable product for one disciplined trader. It is **not** a trading intelligence
platform yet, because the intelligence layer above the data (strategy, validation, AI, risk) is
either empty or unbuilt.

### 2 · Five highest-priority milestones

1. **Turn on what is already built** — Price Structure derivation, Greeks/IV wiring, execution
   structure stamping. Three activations, minimal code, and the second and third are non-backfillable.
2. **Build the Risk Engine.** Non-negotiable for an options-selling product.
3. **Accumulate trader sample.** Every personalisation feature is starved at 69 executions. Market
   Match, Behavior and Learning cannot be evaluated — let alone tuned — at this sample size.
4. **Prove the Strategy/Validation stack on one real strategy end-to-end.** 214 files and 0 rows is
   the largest unvalidated investment in the repository.
5. **Finish Evidence calibration** across ~5 expiry sessions, then implement signature v2.

### 3 · Biggest competitive advantage

**The pairing of a minute-resolution proprietary option-chain warehouse with the trader's own
execution record, joined at the moment of decision.**

Not the warehouse alone (vendors sell that) and not the journal alone (many exist). The advantage is
that `MarketMatchScore` and the Evidence Platform's `evidence_reads` can answer *"what is your record
in this structure"* — and that is only possible because the warehouse is per-minute, proprietary, and
non-backfillable. A competitor starting today cannot buy 58,438 captures of *your* historical
sessions.

The discipline is also an asset: the forbidden-vocabulary guards and the "never forecast, never
recommend" doctrine are enforced by tests. That is a defensible product stance, not just a style.

### 4 · Documentation ideas to discard

- **"MSC Phase 1 not started / no code exists"** (`CLAUDE.md`) — false. The archetype detector,
  dynamics detector, pipeline, fact store and condition evaluator exist and have produced 55,416 facts.
- **"Option Structure Phase 0 — no detectors and no facts yet"** (the engine's own docblock) — false
  by the same evidence.
- **The planned Python FastAPI AI sidecar** — the existing `sidecar/` is a broker client. Given the AI
  layer is 15 `.gitkeep` files, adding a second Python service is premature; the AI layer should be
  proven in-process first.
- **Any Recommendation Engine proposal** — contradicts the frozen product principle and would fail
  the existing vocabulary guards. Discard permanently, not defer.
- **Multi-expiry capture described as live** — it is coded and dormant; production captures one expiry
  per underlying as of this audit.
- **A separate Trend Engine or Candle Battle Engine** — both are covered by existing components.

---

*Audit performed 2026-07-21 against the working tree and live production data. Row counts from the
production database at time of audit. No conclusion here rests on documentation.*

---

# Post-Audit Update — 2026-07-25

**Method unchanged: code-first + live row counts.** This section checks every commit made since
2026-07-21 (`git log --since=2026-07-21`, 26 commits) plus the current uncommitted working tree
against the findings above, and re-queries the same production-synced database the audit used.
Where a claim below isn't independently verified against a running count, it's marked as such —
same discipline as the rest of this document.

### 1 · Price Structure Engine — activated (closes Gap Analysis #3)

`structure_facts`: **0 → 11,073** rows. `structure_derivation_runs`: **5**. The engine the audit
described as "finished — needs a derivation run, not code" has now been run. It is **not** on the
schedule yet (`structure:build` / `structure:aggregate` are not registered in `routes/console.php`
— the runs so far are manual, not continuous). The facts are also, for the first time, reaching a
trader directly: a new chart overlay, `Chart/Overlays/Providers/PriceStructureOverlayProvider.php`
(Sprint 10, still uncommitted on `main` as of this update), renders FVGs, order blocks and
BOS/CHoCH straight onto the price chart, reading the same `StructureFact` rows the Price Structure
card reads.

### 2 · Volatility / Greeks — wired, not persisted (half-closes Gap Analysis #2)

A **second**, previously-unaudited Black-76 implementation — `MarketData/Support/Black76.php`,
added in the 2026-07-22 snapshot commit — is now called from `OptionChainGridBuilder` and drives
live IV + Delta columns on the option chain grid (`ChainGridRow::$ceIv/$ceDelta/$peIv/$peDelta`).
"Called by nothing" is no longer true.

Two caveats:
- It's derive-on-read only, not persisted per strike per capture. The non-backfillable urgency the
  audit flagged is still live — every unpersisted moment of IV is still gone for good, and no
  volatility history is accumulating.
- The originally-audited `MarketData/Greeks/Black76.php` + `ImpliedVolatilitySolver` +
  `OptionGreeksCalculator` remain completely unreferenced outside their own folder. There are now
  **two** Black-76 implementations — one dead, one live. New entry for the "should be merged"
  table; not something either document currently owns.

### 3 · Chart Platform (new — Sprints 7–10) — the first real surface for structure facts

`app/Domain/MarketData/Chart/` — an overlay-provider seam (`ChartOverlayProvider`,
`ChartOverlayRegistry`, primitives `OverlayZone/Segment/Line/Marker`) on Lightweight Charts v5.
Two live overlays: **Option Walls** (Sprint 9) and **Price Structure** (Sprint 10). This is the
first place Option Structure and Price Structure facts reach a trader visually rather than as a
warehouse row or an internal card. It stays inside the audit's own calibration discipline — it
renders geometry (walls, zones, breaks), not archetype *labels*, which are still correctly gated.

### 4 · Market Context refactor (Sprint 7) — narrows, doesn't close, the drift risk

`MarketContextResolver` now resolves one expiry/context per page load, shared by Header, Summary,
Evidence, Liquidity, Option Structure and Price Structure read models
(`docs/architecture/MARKET_CONTEXT.md`). This closes the *expiry-mismatch* flavor of "these will
drift and disagree in front of a user." It does **not** touch the specific overlap the audit named:
`OiCallWallDetector` / `OiPutWallDetector` / `OiMigrationZoneDetector` (Liquidity) and the Option
Structure primitive builder still compute walls independently. Gap Analysis #6 is still open.

### 5 · Scheduler Doctrine — the structural answer to "built but not running"

New `/admin/market-data/scheduler` page + `SchedulerHealth` service +
`docs/architecture/SCHEDULER_DOCTRINE.md` (2026-07-23). The rule: every scheduled job must be
registered in `routes/console.php`, and it then appears automatically on that page with a live
status (`firing` / `stalled` / `waiting` / `scheduled` / `disabled`). This is the most structurally
important change in this window — it's a direct institutional answer to this audit's central
thesis ("the gap is not construction, it is activation"): an engine that's built but not running can
no longer hide behind absent documentation.

### 6 · Forex market data (new asset class, outside the original audit's scope)

New `app/Domain/Forex/` context — `forex_candles` table (separate store, same shape as
`market_candles`), a TwelveData provider, `forex:sync-candles` scheduled every 5 minutes but
**off by default** (`FOREX_SYNC_ENABLED` gate) pending a provider key. XAUUSD only so far, candles
only — no option chain, no structure/liquidity engines running on this segment yet. Extends the
Market Data Platform (the audit's most mature component) beyond the 14 underlyings it covered.

### 7 · Fyers sidecar TOTP automation

Unattended login (`sidecar-fyers/auto_login.py`, `fyers:connect` scheduled ~08:40 IST) — a
reliability improvement to provider health, same shape as the existing Kotak TOTP auto-login.

### A tension worth flagging, not resolving

`docs/candel-battel-quant-based/vision.md` (2026-07-23) proposes a new **"Candle Battle Engine"**
(buyer/seller strength, aggression, absorption, control score) as a peer to Price Structure and
Option Structure. This directly contradicts this audit's explicit finding: *"Candle Battle Engine —
MISSING (and probably unnecessary) ... Recommend: do not build."* The reasoning hasn't changed —
full overlap with the 14 existing Liquidity detectors and the Structure order-block/FVG detectors.
Flagging this as a decision point rather than silently overriding either document.

### Still open — re-verified against the same production-synced database

| Table | 2026-07-21 | 2026-07-25 | Status |
|---|---|---|---|
| `strategy_definitions` | 0 | 0 | still unused |
| `forward_tests` | 0 | 0 | still unused |
| `ai_insights` | 0 | 0 | still unbuilt |
| `behavioral_signals` | 12 | 12 | unchanged, still thin |
| `evidence_reads` | 10 | 10 | unchanged |

**Risk Engine** — a `RiskCard.php` Livewire component was added 2026-07-22, but its own docblock
reads *"V1 skeleton — renders placeholders only. No data, no queries, no derivation."* The hole the
audit called "the largest genuine hole in the product" is unchanged; it now has a labeled empty
slot waiting for it in the UI.

### Gap Analysis top-10 — deltas only

1. Execution structure stamping — unchanged. `StampEntryStructureCommand` is still not in
   `routes/console.php`; whether it's being run manually wasn't re-verified this pass.
2. Persist IV per strike per capture — **downgraded in urgency, not closed.** Wiring is done
   (§2 above); the persistence decision is the only piece left.
3. Run Price Structure derivation — **closed** (§1 above). The open question is now cadence
   (put it on the scheduler), not existence.
4. A Risk Engine — unchanged, still the largest hole, still highest value / highest cost.
6. Reconcile the two wall definitions — unchanged, and joined by a second duplicate-implementation
   case (Black-76 `Support/` vs `Greeks/`).

---

*Update performed 2026-07-25 against `git log --since=2026-07-21` (26 commits), the current
uncommitted working tree, and the same production-synced database. No conclusion here rests on
documentation either.*
