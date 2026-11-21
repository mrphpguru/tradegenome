# 12 · Opportunity Engine — reusable architecture (design only)

> **Removed 21 Nov 2026 (owner):** the P4 modules, the opportunity engine core, the P4 ledgers, the P6 simulation and the gold page's P4 candidate and P6 review panels are deleted from main (doc 81 §7). This document is kept as the record of that research.

Written 2026-10-14. Status: **approved by the owner on 2026-10-14** (U1–U9, §11.2; the P1 amendments C1–C4 and C-B1,
§14). No code, schema, definition, snapshot, cache or review record was changed for this document. It covers master plan Phase 2 (2.1–2.4) and the engine-side seams of Phase 3
(replay, simulation, costs) and Phase 5 (shadow). It does not authorise implementation.

Throughout, **"exists"** means present in the repository today, with the file named. Every class, field or table
marked **(proposed)** does not exist yet.

---

## 0 · Summary

- **Keep the Sentinel's fact layer as the single source of market facts.** The `lq-0.5` builders, the immutable
  `Fact` / `Event` model and the `confirmed_at` projection already provide auditable, point-in-time evidence. The
  engine reads them; it never re-detects them.
- **Add one small, deterministic engine core** that owns:
  - candidate identity;
  - the lifecycle state machine;
  - timing and leakage checks;
  - risk arithmetic and costs;
  - ranking, conflicts and WAIT;
  - the audit trail.
- **Strategy modules are pure functions behind one contract.**
  - A module proposes hypotheses, transitions, evidence and levels.
  - The engine accepts or rejects each proposal.
  - Modules never own time, ids, persistence, costs or ranking.
- **Instruments are data plus three small adapters:** a session calendar, a cost model and a data source. They are
  injected and never imported by the core or the modules.
- **The first slice (§10, P1–P4) is the engine core plus sweep-and-reclaim and breakout-and-retest**, run through one
  replay driver. This is the owner's recommendation, and the repository supports it: both modules can be fed by the
  same lq-0.5 liquidity facts and the same take events, so they also exercise deduplication and conflict handling
  from day one (§12).

---

## 1 · Current-state findings (repository evidence)

### 1.1 Files inspected

| Area | Files |
|---|---|
| Sentinel docs | `HANDOVER.md`, `00_MASTER_PLAN.md`, `todo.md`, `01_DEFINITIONS.md` (lq-0.1: §0.1 fact shape, §1.9–1.11, §2 decision sequence, §3 / §3.1 timing, §4 simulation, §5 experiments), `01_DEFINITIONS_LQ_0_5.md`, `03_STORAGE_PROPOSAL.md`, `11_LIVE_VIEWER.md`, `OVERNIGHT_COMPLETION_REPORT.md` |
| Sentinel code | `definition.py`, `observer.py`, `data/asof.py`, `data/bars.py`, `data/sessions.py`, `data/session_series.py`, `data/gate_lq02.py`, `data/native.py`, `facts/model.py`, `facts/liquidity.py`, `facts/zones.py`, `facts/regime.py`, `state/structure.py`, `state/lifecycle.py`, `store/candles.py`, `store/ingest.py`, `live/feed.py`, `live/source.py`, `viewer/server.py`, `viewer/db_source.py`, `viewer/static/app.js` (`stateAt`), `tests/test_sentinel_isolation.py`, `tests/helpers.py` |
| Sentinel schema | `database/sentinel/ddl/0011`–`0015` (candidates, transitions, research runs, sim trades, shadow observations), `0017` (append-only triggers), `database/sentinel/sentinel_db.php` |
| Coach (read only, for patterns) | `bots/xau_screenshot/backtest/experiment.py` (`Period`, `SealedPeriod`, `CostModel`), `experiment_plan.py` (`plan_hash`), `live_check.py` (evaluation delay) |
| TradeGenome app | `app/Domain/MarketData/Opportunity/*` (OE-1), `docs/OE-1_OPPORTUNITY_ENGINE.md`, `app/Domain/MarketData/DTOs/InstrumentProfile.php`, `app/Domain/MarketData/Services/InstrumentProfileRegistry.php`, `app/Domain/MarketData/PointInTime/PointInTimeMarketData.php`, `app/Domain/Validation/DTOs/CostModel.php`, `app/Domain/Engine/Contracts/Engine.php`, `app/Domain/Engine/EngineManifest.php`, `docs/engine-platform/01_ENGINE_CONTRACT.md`, `docs/strategy-compiler/SC-1_00_DOCTRINE.md`, `SC-1_02_SYSTEM_ARCHITECTURE.md`, `SC-1_09_EXPLAIN_TRACES.md` |

### 1.2 Findings

**F1 · The fact substrate is already the right evidence model.**
- `facts/model.py` has a frozen `Event`, a `Fact` with `formed_at` / `confirmed_at` / `derived_from` / `attributes`,
  and a content-hash `id` that includes the definition version.
- `state_at(t)` projects the lifecycle from events with `at <= t`; nothing is mutated.
- This matches lq-0.1 §0.1 and the app-wide engine contract (`docs/engine-platform/01_ENGINE_CONTRACT.md` §1:
  "event-sourced immutability … state = projection").
- **Consequence:** evidence can cite fact ids and an as-of time; nothing new is needed for provenance.

**F2 · Point-in-time correctness is achieved by "build once, project at t", not through the as-of door.**
- `observer.build_all()` builds every fact over the whole history.
- Readers project with `confirmed_at <= t`: Python `Fact.state_at`, and the browser `stateAt` in
  `viewer/static/app.js:24`.
- Correctness is proven by truncation-invariance tests and by the live-versus-gated consistency check (0 differing
  facts, `11_LIVE_VIEWER.md` §2).
- `data/asof.py` (`MarketData` / `AsOfView` / `FormingBar`) implements lq-0.1 §3's "single door", but **only
  `tests/test_sentinel_data_asof.py` uses it**. No builder reads through it.
- **Consequence:** the engine's context must be a projection over prebuilt facts plus as-of bars, and leakage must
  be enforced at the engine boundary (§7.2). That is cheap in replay; live, it means waiting for the background facts
  rebuild (F11).

**F3 · The definition in force is process-global mutable state.**
- `definition._current` is changed by `use()` / `active()`.
- It is read by `sessions.closed()` (via `closed_trading_days()`), by `Fact.version` (default factory), by
  `liquidity.py` (sweep window) and by `observer.py`.
- `live/source.py` wraps its background rebuild in `definition.active(LQ05)`.
- This works for one instrument and one definition per process. It cannot express two instruments, or two
  definitions evaluated side by side, and a thread switching it affects every other thread.
- **Consequence:** the engine must receive the definition and calendar explicitly (§6). Rewriting the existing
  builders is *not* required for the first slice (§9).

**F4 · Instrument specifics are hard-coded below the fact layer; detector thresholds mostly are not.**

Hard-coded, by location:

| What | Where |
|---|---|
| Spot-gold New York calendar | `data/sessions.py` |
| `TICK = Decimal("0.01")` | `state/lifecycle.py:17` |
| Pool floor `0.20` points | `facts/liquidity.py:39` |
| `PAIR = "B-XAU_USDT"` | `data/native.py:26`, `store/ingest.py:311`, `live/source.py:263` |
| `DECIMAL(18,6)` precision | `store/candles.py` |
| `HISTORY_START` | `data/session_series.py` |
| Parity `MATERIAL_POINTS` | `data/parity.py:15` |

Thresholds are ATR-relative almost everywhere (`FVG_MIN_ATR`, `DISPLACEMENT_ATR`, `TWO_WAY_ATR`,
`POOL_ATR_FRACTION`). lq-0.1 has point-denominated rules: minimum room `10.00` (§1.10), stop buffer floor `0.20`
(§2.6), slippage rows in points (§4).

**F5 · Bar alignment is epoch-UTC and fixed to six timeframes.**
- `data/bars.py`: `Timeframe` is M1…H4, and `bucket_open` aligns to the Unix epoch.
- That suits a 24-hour feed. It does not suit NSE (09:15–15:30 IST), where 1H bars conventionally open at 09:15.
  With epoch alignment, the first session hour would be a partial (`mixed`) 09:00 UTC-aligned bucket.
- **Consequence:** bucket alignment belongs to the instrument's calendar, not to the core.

**F6 · Candidate, research and shadow tables exist but have no writer.**
- `database/sentinel/ddl/0011`–`0015` define:
  - `sentinel_candidates`: family, family_version, direction, detected_at_ms, context, dataset_id, shadow_session;
  - `sentinel_candidate_transitions`: state, at_ms, reason_code, facts_used, levels;
  - `sentinel_research_runs`: plan_hash, dataset, period, params, code_version, status, summary;
  - `sentinel_sim_trades`;
  - `sentinel_shadow_observations`.
- They are referenced only by `sentinel_db.php`'s permission tests. No Python code writes them.
- Gaps for this design:
  - no deterministic candidate key;
  - no module params hash or engine version;
  - no instrument column;
  - no evidence rows;
  - no assessment (WAIT) record for replay;
  - no overlap group.
- Only `research_runs` is writer-updatable; candidates and transitions are INSERT-only for the writer, but not
  trigger-protected (`0017` covers ten tables, not these).

**F7 · The app already has an opportunity engine, and it is built on assumptions this brief forbids.**

`app/Domain/MarketData/Opportunity/` (OE-1, PHP):

| OE-1 behaviour | Where | Why it doesn't fit this brief |
|---|---|---|
| Selects **one** setup by argmax of a 0–1 `fit` | `OpportunityDetector::detect`, floor `0.40` | A single winner hides the competing hypotheses this brief requires to stay distinct. |
| Stage thresholds `0.55` / `0.70` | `OpportunityLifecycle` | Fixed cut-offs on an uncalibrated score. |
| Blends fit with regime quality and **the trader's own record** (0.5 / 0.3 / 0.2) | `OpportunityEngine` | A weighted score is the "arbitrary probability score" this brief forbids, and the trader's record would leak into selection. |
| Stages Forming → Confirmed → Active → Expiring → Invalidated | `OpportunityStage` | No entry, stop, target or cost stages. |
| Price-only, single working timeframe | OE-1 catalog | The Sentinel needs several timeframes and the liquidity facts. |

Two parts are worth keeping:
- `CanonicalSetup` limits user-facing setup names to five, and **fails closed** (an unmapped key shows "No Qualified
  Setup").
- `InstrumentProfile` shows instrument-by-data (NIFTY vs Natural Gas differ "by data, not by code"). It also shows the
  pitfall: it mixes instrument identity with detector calibration weights.

**F8 · The app's engine contract fixes the dependency direction.**
- `01_ENGINE_CONTRACT.md` §2: an engine "reads one input, knows no consumer", "never calls another engine", and
  "cross-engine combination happens in *consumers*".
- So the Sentinel fact layer is engine-like, and **the opportunity engine is a consumer**.
- Strategy modules must not become new fact engines with their own persisted facts. Their lower-timeframe derived
  values are as-of computations, as lq-0.1 §3 already requires ("a rank or target is never cached across `t`") and
  lq-0.5 §1 anticipates ("3M/5M entry zones are a candidate-layer use of the same functions").

**F9 · The coach already has proven validation patterns, but they must be re-implemented, not imported.**
- Patterns: `Period(sealed=…)` + `SealedPeriod`, a `CostModel(name, fee_pct, slippage)` applied per fill, and a
  `plan_hash` over periods, costs and experiments (`bots/xau_screenshot/backtest/experiment.py`,
  `experiment_plan.py`).
- `tests/test_sentinel_isolation.py` forbids imports in either direction, so the Sentinel copies the pattern
  (lq-0.1 §4: "copies the coach's conventions, not its code").

**F10 · Cost structures differ by venue, not just by rate.**
- The app's `Validation\DTOs\CostModel` is NSE futures: flat brokerage per order, exchange bps on turnover, STT on
  the sell side only, slippage bps.
- The coach's model is CoinDCX's 0.01% of notional per fill.
- **Consequence:** a single `fee_pct` cannot be the contract; costs must be a list of components (§6.4).

**F11 · Live and replay already share the causal rules.**
- `live/source.py` merges gated > archive > live minutes and runs the *unchanged* lq-0.5 builders.
- Live facts therefore equal the gated snapshot up to the gated end (0 differences), and any change to a fact
  already shown is counted as a revision, never applied silently.
- The live facts build lags the newest candle by about one minute (35–60 s per build); minutes become final only
  20 s after their close (settle rule, `live/feed.py`).
- **Consequence:** shadow mode can reuse the replay engine exactly. Its decision instant is the facts build's as-of
  time, and the measured delay must be logged (lq-0.1 §3.1 item 2 already requires this).

**F12 · lq-0.1 already specifies one module completely, mixed with generic engine rules.**
- Module-specific parts: §2 (4H → 3M stages, reason codes) and §1.9–1.10 (contexts, targets).
- Generic parts that belong to the engine:
  - §2.7 (the UNEVALUABLE versus WAIT distinction);
  - §3.1 (decision availability `A = C + D`, earliest eligible 1M open, recheck, CANCELLED codes);
  - §4 (simulation: adverse-first, gap fill, max hold, session close, unresolved);
  - §5 (freeze, sealed holdout, baselines, rejection rules).
- **Consequence:** the migration is mostly *separating* an existing spec, not inventing one.

**F13 · The Strategy Compiler (SC-1) solves a different problem.**
- It turns trader-authored intent into a canonical strategy (`SC-1_00_DOCTRINE.md`).
- Two of its doctrines carry over directly:
  - Doctrine 3: one canonical representation for backtest, forward test and analytics → here, one module code path
    for replay and shadow;
  - Doctrine 6: deterministic after compilation → no runtime AI.
- Its explain-trace shape (node, timestamp, inputs, result, provenance, explanation; `SC-1_09_EXPLAIN_TRACES.md`)
  is a good template for evidence records.
- The Sentinel's research modules are developer-authored hypotheses, so they should not be routed through the
  compiler (§11, non-goals).

---

## 2 · Module boundaries and dependency direction

```
                ┌──────────────────────────────────────────────────────────────┐
                │ 10 explain/      template text → optional LLM phrasing         │
                │  9 research/  shadow/   replay driver, simulator, metrics, plan │
                └───────────────┬──────────────────────────────────────────────┘
                                │ uses
                ┌───────────────▼──────────────┐      ┌──────────────────────────┐
                │ 3–8 engine/  (core)           │◄─────┤ modules/<family>/ (plug) │
                │ candidate · lifecycle · risk  │ impl │ sweep_reclaim, breakout_ │
                │ evidence · rank · WAIT · log  │ of   │ retest, trend_pullback,  │
                └───────────────┬──────────────┘ contract trap_sequence          │
                                │ reads                └────────────┬─────────────┘
                ┌───────────────▼─────────────────────────────────── ▼ ──────────┐
                │ 2 context/   MarketContext(t): as-of bars + fact projections    │
                │              + declared derived providers (ATR, EMA, 3M FVG …) │
                └───────────────┬────────────────────────────────────────────────┘
                                │ reads
                ┌───────────────▼────────────────────────────────────────────────┐
                │ existing:  facts/ (lq-0.5) · state/ · data/ · live/ · store/      │
                └───────────────┬────────────────────────────────────────────────┘
                                │ configured by
                ┌───────────────▼────────────────────────────────────────────────┐
                │ 1 instrument/  InstrumentSpec · SessionCalendar · DataSource ·  │
                │                CostModel · RiskPolicy   (one adapter per market)│
                └─────────────────────────────────────────────────────────────────┘
```

Rules:

1. **Arrows point down only.**
   - `engine/` never imports `modules/`; a registry built from the research plan wires them.
   - `modules/` import only `engine.contracts` and `context/`. They never import `facts/`, `live/`, `store/`, the
     viewer, or another module.
2. **Only `instrument/` knows the market.** No price, tick, fee, session or pair literal appears in `engine/`,
   `context/` or `modules/`. A module's own parameters are ATR- or R-relative, or are explicit parameters with a
   unit (§3.3).
3. **`context/` is the only reader of the fact layer.** A module cannot reach a `SessionSeries`, a snapshot file or
   a live cache.
4. **One code path for replay and shadow.** `research/` and `shadow/` differ only in the clock and the data source
   (§7).
5. **The existing packages are not reorganised.** New code lives in new subpackages under
   `bots/tradegenome_sentinel/`. The viewer, observer, live feed and stored snapshots are unaffected.
6. **No order path exists anywhere.** There is no broker client, credential or order type in any layer. `TRIGGERED`
   means "a simulated entry would have occurred" (§4).

Proposed package layout (all **proposed**):

```
bots/tradegenome_sentinel/
  instrument/   spec.py  calendar.py  costs.py  risk.py  sources.py  coindcx_xau.py
  context/      market_context.py  providers.py
  engine/       contracts.py  candidate.py  lifecycle.py  evidence.py  levels.py  rank.py
                assess.py  engine.py  ledger.py
  modules/      sweep_reclaim/  breakout_retest/  trend_pullback/  trap_sequence/
                (each: module.py, params.py, SPEC reference, tests)
  research/     clock.py  replay.py  simulate.py  metrics.py  plan.py
  shadow/       runner.py
  explain/      templates.py  phrase.py
```

---

## 3 · Strategy-module contract

### 3.1 What a module declares

```python
@dataclass(frozen=True)
class ModuleManifest:                       # (proposed)
    module_id: str          # "sweep_reclaim" — stable forever; a different idea is a new id
    version: str            # "sr-0.1" — any rule or default change → new version (immutable, like lq-x)
    family: str             # one of the master-plan families; maps to OE-1 CanonicalSetup only at display time
    spec_doc: str           # "docs/AiBot/TradeGenomeSentinel/13_MODULE_SWEEP_RECLAIM_SR_0_1.md"
    params_schema: tuple[ParamSpec, ...]    # name, unit (atr|r|bars|minutes|price|ratio), default, tag F/D/S
    requires: Requirements
    phases: tuple[str, ...]                 # module-specific sub-phases (§4.2), ordered
    reason_codes: tuple[ReasonCode, ...]    # namespaced "sr.NO_5M_BREAK", each WAIT | UNEVALUABLE | CANCELLED
    counter_checks: tuple[str, ...]         # every counter-evidence check it performs (§5.1)

@dataclass(frozen=True)
class Requirements:                         # (proposed)
    timeframes: frozenset[str]              # e.g. {"4H","1H","15M","5M","3M","1M"}
    evaluate_on: frozenset[str]             # closes that trigger evaluation, e.g. {"3M"}; "1M" for trigger watching
    facts: tuple[FactNeed, ...]             # ("liq.*", "lq-0.5"), ("fvg", "lq-0.5") … kind + min definition
    regime: str | None                      # "regime-0.2"
    derived: tuple[str, ...]                # context providers: "atr", "ema5", "fvg_ltf", "ob_ltf", "structure_ltf"
    warmup: Mapping[str, int]               # bars per timeframe before any hypothesis may start
    max_lifetime_minutes: int               # hard expiry for any candidate of this module
```

`params_hash = sha256(module_id, version, sorted(params))[:16]`, the same idea as the coach's `plan_hash` and the
fact id's `definition_version`.

### 3.2 What a module does

A module is **stateless and pure**. It receives the as-of context and, for an open candidate, the candidate's own
history. It returns proposals. Nothing it returns takes effect until the engine validates it.

```python
class StrategyModule(Protocol):            # (proposed)
    manifest: ModuleManifest

    def seed(self, ctx: MarketContext, params: Params) -> Sequence[Seed]:
        """New hypotheses visible at ctx.t. A Seed names its anchor facts (ids) and a direction (or 'undecided'
        for a trap before its opposite-side failure). Never returns a seed whose anchors confirm after ctx.t."""

    def step(self, cand: CandidateView, ctx: MarketContext, params: Params) -> Step:
        """The next proposed move for one open candidate at ctx.t: stay, advance (to a lifecycle state and/or
        phase), or end (invalidated / expired), with reason code, evidence for and against, and levels when the
        state requires them (§5.3)."""
```

```python
@dataclass(frozen=True)
class Step:                                # (proposed)
    kind: Literal["stay", "advance", "end"]
    to_state: str | None                   # generic lifecycle state (§4.1)
    to_phase: str | None                   # module phase (§4.2)
    reason: str                            # namespaced reason code
    evidence: tuple[Evidence, ...]         # for, against, neutral — each with provenance (§5.1)
    levels: Levels | None                  # required from AWAITING_CONFIRMATION onwards
    watch: tuple[WatchItem, ...]           # "what would change this" — structured, for §8 and the UI's ⑬
```

What the module **never** does:
- generate ids;
- read a clock;
- compute costs, R:R after costs, or ranking;
- persist anything;
- simulate fills.

### 3.3 Parameters versus engine configuration

| Kind | Lives in | Example | Changes require |
|---|---|---|---|
| Module parameter | module `params.py`, hashed into `params_hash` | `confirm_bars_15m = 8`, `stop_buffer_atr = 0.10` | new module version (or a pre-registered **S** sensitivity row) |
| Instrument fact | `instrument/` adapter | tick `0.01`, calendar, pair, fee 0.01%/fill | new instrument spec version |
| Risk policy | research plan (per instrument) | `min_room`, `min_rr = 1.5`, max entries per day, −3R daily stop | new plan hash |
| Engine configuration | `engine/` constants, versioned `engine_version` | the lifecycle graph, rank keys, the decision delay rule | new engine version |

lq-0.1's `10.00` minimum room is a point value, so it is **risk policy per instrument** and not a module constant.
Expressing it as `min_room_atr` instead is unresolved decision U6.

---

## 4 · Candidate lifecycle and state transitions

### 4.1 Generic states (engine-owned; same for every module)

These are the master plan 2.2 / `todo.md` 2.2 states, made precise.

```
            ┌────────────┐   ┌────────────┐   ┌──────────────────────┐   ┌────────────┐   ┌────────────┐
 seed ────► │ DETECTED   ├──►│ DEVELOPING ├──►│ AWAITING_CONFIRMATION├──►│ ACTIONABLE ├──►│ TRIGGERED  ├──► CLOSED
            └─────┬──────┘   └─────┬──────┘   └──────────┬───────────┘   └─────┬──────┘   └────────────┘
                  │ any non-terminal state may end as ▼                         │ entry recheck fails
                  └──────────► INVALIDATED · EXPIRED · UNEVALUABLE              └──► CANCELLED
```

| State | Meaning | Must carry |
|---|---|---|
| `DETECTED` | Anchor facts exist; the hypothesis is named | anchors, direction or `undecided` |
| `DEVELOPING` | Structural conditions are progressing | evidence so far |
| `AWAITING_CONFIRMATION` | Only the trigger condition is missing | **levels** (entry zone, stop, targets), expiry |
| `ACTIONABLE` | Trigger condition met at close `C`; decision available at `A = C + D` | levels as of `C`, risk check passed |
| `TRIGGERED` | Simulated entry at the earliest eligible 1M open ≥ `A`, recheck passed | entry reference, 1R |
| `CLOSED` | Simulated exit: stop / target / time / session / unresolved | exit record (simulator) |
| `INVALIDATED` | A declared invalidation condition was observed | the fact or bar that did it |
| `EXPIRED` | A time limit was reached | which limit |
| `CANCELLED` | lq-0.1 §3.1 entry recheck failed | `ENTRY_*` / `*_BEFORE_ENTRY` code |
| `UNEVALUABLE` | Required data was invalid or missing | `DATA_GAP`, `ATR_WARMUP`, … (never WAIT) |

**Engine-enforced transition rules.** A step that breaks any of them is rejected and logged as a module defect,
never silently corrected.

1. **Allowed moves only.** Forward along the graph, with no skipping. One exception: the engine itself moves
   ACTIONABLE → TRIGGERED / CANCELLED; modules never propose those.
2. **Time is the evaluation instant.** Every transition's `at` is `ctx.t` (a bar close). It is stamped by the engine,
   not by the module.
3. **Causality.** Every evidence item's `confirmed_at ≤ at`, every bar used has `closes_at ≤ at`, and every level is
   computable from those.
4. **Terminal is final.** One candidate never reopens; a new attempt is a new candidate.
5. **One attempt per anchor.** As lq-0.1 §1.9 "one attempt per context": once a module's candidate on a given anchor
   set reaches a terminal state, the same module never seeds that anchor set again.
6. **Lifetime.** `max_lifetime_minutes` and the module's own expiries are checked by the engine on every evaluation,
   including when the module proposes `stay`.

### 4.2 Module phases (module-owned, inside the generic states)

The generic state answers "how close is this to an entry?". The phase answers "where is this pattern in its own
story?". Phases are declared, ordered and recorded on each transition. The engine checks that they only move
forward.

| Module | Phases (in order) | Generic states they occupy |
|---|---|---|
| `sweep_reclaim` (lq-0.1 §2 as a module) | `take` → `sweep_confirmed` → `htf_confirmed` (15M EMA5) → `ltf_break` (5M + displacement) → `zone_retest` (3M) | DETECTED → DEVELOPING → DEVELOPING → AWAITING → ACTIONABLE |
| `breakout_retest` | `break` → `run_confirmed` → `retest` → `hold` | DETECTED → DEVELOPING → AWAITING → ACTIONABLE |
| `trend_pullback` | `trend` → `pullback_into_poi` → `reaction` → `continuation_trigger` | DETECTED → DEVELOPING → AWAITING → ACTIONABLE |
| `trap_sequence` | `initial_break` → `rejection` → `opposite_attempt` → `opposite_failure` → `resolution` | DETECTED (`undecided`) → DEVELOPING → DEVELOPING → AWAITING (direction now set) → ACTIONABLE |

### 4.3 Trap sequences: observed facts versus hypotheses

For a two-sided trap, the observed sequence is built only from existing fact kinds and events:

| Phase | Observed fact (exists today) | Hypothesis label (inference, never stated as fact) |
|---|---|---|
| `initial_break` | `liq.taken` on level H (buy side), or an up structure break | — |
| `rejection` | `sweep` event on H (close back below within W = 3 × 15M) | `inferred.breakout_buyers_offside` |
| `opposite_attempt` | `liq.taken` on level L (sell side) of the same range | — |
| `opposite_failure` | `sweep` on L | `inferred.breakdown_sellers_offside` |
| `resolution` | `run` on either side, `sweep_failed` on H or L, or expiry | the side that runs is the observed outcome; "trapped traders fuelled it" stays inferred |

Rules:
- Direction stays `undecided` until `opposite_failure`. Only then can levels exist.
- The `rejection` phase on its own is exactly a `sweep_reclaim` seed. Both modules may hold a candidate on the same
  anchor, and they are linked by `overlap_group` (§5.5), not merged.
- Every `inferred.*` item is an `Evidence` with `basis = [fact ids]`, `kind = "inference"`, and fixed wording "may
  have", matching lq-0.1 §0 ("inferred liquidity", never "stops were hit").

---

## 5 · Evidence, risk, ranking, WAIT and conflict contracts

### 5.1 Evidence

```python
@dataclass(frozen=True)
class Evidence:                            # (proposed)
    code: str                 # "sr.sweep_of_4h_pool", "bo.retest_held", "against.htf_bearish"
    polarity: Literal["for", "against", "neutral"]
    kind: Literal["fact", "derived", "absence", "inference"]
    observed_at: datetime     # fact: its confirmed_at; derived: ctx.t; absence: ctx.t
    fact_ids: tuple[str, ...] # facts it rests on (fact / inference); empty for derived
    inputs: Mapping[str, str] # derived: e.g. {"atr_15m": "6.41", "ema5_15m": "4211.20", "bar": "2026-…"}
    provider: str             # "lq-0.5" | "regime-0.2" | "derived:atr@ctx-0.1" | module id@version
    basis: tuple[str, ...]    # inference only: the evidence codes it is inferred from
```

- **Counter-evidence is mandatory and enumerable.** Each module declares `counter_checks`, for example:
  - higher-timeframe state against the direction;
  - an opposing unmitigated POI between entry and target (lq-0.1 §1.10 "obstacle");
  - a target already taken;
  - a regime of `compression`.

  Every check runs on every `step`. A check that finds nothing records an `absence` item, so "no counter-evidence"
  is a statement of what was checked, never silence.
- Evidence never carries a weight, a score or a probability.

### 5.2 Levels and risk

```python
@dataclass(frozen=True)
class Levels:                              # (proposed) — proposed by the module
    entry_zone: tuple[Decimal, Decimal] | None    # top, bottom (None for a market-at-trigger entry)
    entry_ref: Decimal                    # price the plan is measured from at ctx.t (lq-0.1 P24: the confirming close)
    stop: Decimal
    stop_basis: str                       # "protected_extreme" | "zone_far_side" | "sweep_extreme" …
    targets: tuple[Target, ...]           # each: price, basis fact id ("liq.pool:…"), kind
    invalidation: tuple[Condition, ...]   # structured: {"close_beyond": 4198.30, "tf": "15M"}, {"fact_state": [id, "invalidated"]}
    expires_at: datetime
```

The engine derives every risk number from `Levels`, the instrument's `CostModel` and the plan's `RiskPolicy`.
Modules never supply these numbers.

```python
@dataclass(frozen=True)
class RiskView:                            # (proposed) — engine-computed, in price points and R; never currency
    stop_distance: Decimal                 # |entry_ref − stop|
    room: Decimal                          # |target₁ − entry_ref|
    rr_gross: Decimal                      # room / stop_distance  (bcmath-style truncation, never rounding)
    cost_points: CostBreakdown             # fee per fill × 2, slippage row, spread if known — separate columns
    rr_net: Decimal                        # (room − C) / (stop_distance + C), C = both fees + 2 × slippage row (conservative)
    checks: tuple[PolicyCheck, ...]        # min_room, min_rr, stop_sanity (×ATR), each pass/fail with values
```

Each policy check states its basis. `min_rr` is gross in lq-0.1 (P25), so sr-0.1 keeps it gross, and `rr_net` is
shown beside it. A net-basis check is a new plan, not a silent change. A failed policy check keeps the candidate in AWAITING with WAIT code `RISK.RR_TOO_LOW`, `RISK.TARGET_TOO_CLOSE` or
`RISK.STOP_TOO_TIGHT`. It is never promoted to ACTIONABLE. The entry recheck at the eligible open recomputes the
`RiskView` from that open (lq-0.1 §3.1 item 7).

### 5.3 Ranking: an evidence rank, never a probability

Several candidates may be open at once. The **assessment** orders them with a transparent lexicographic key.
Every component is a count or a computed ratio, and the key is shown:

1. Lifecycle stage: ACTIONABLE > AWAITING > DEVELOPING > DETECTED.
2. Unresolved **against** items of severity `blocking` (declared per check): fewer first.
3. `rr_net` at the plan's primary slippage row (higher first). Only candidates with levels have it.
4. **Matched declared conditions / total declared conditions** for the current phase, shown as "6 of 7", never as a
   percentage.
5. Earliest `detected_at`, then candidate id (a deterministic tiebreak).

- Labels: "best-supported candidate" and "evidence rank #1 of 3". Never "confidence", "quality score" or "probability".
- **Research results join the display, not the key.** After Phase 3, a module version with a frozen, promoted
  research record may show "validation: n = 41, net +0.12R at fee + 0.10 (2026-06-24 → 08-17)" next to the candidate.
  It does not re-weight the rank. A future rank that uses research outcomes is a new `engine_version` and needs owner
  approval.
- Because the key is ordinal and visible, a reviewer can reproduce it from the assessment JSON by hand.

### 5.4 Assessment and WAIT

One assessment is produced per evaluation instant and per instrument.

```python
@dataclass(frozen=True)
class Assessment:                          # (proposed)
    instrument: str
    t: datetime                            # evaluation instant (a bar close)
    available_at: datetime                 # t + D (decision delay)
    data: DataQuality                      # LIVE / STALE / MARKET_CLOSED / DISCONNECTED (live) or VALID / GAP (replay)
    decision: Literal["SETUP", "WATCH", "WAIT", "UNEVALUABLE"]
    reasons: tuple[str, ...]               # ordered; engine codes first, then the leading candidate's
    best: str | None                       # candidate id
    ranked: tuple[str, ...]                # every open candidate, rank order
    conflicts: tuple[Conflict, ...]
    versions: VersionSet                   # §8.2
```

| Decision | When |
|---|---|
| `UNEVALUABLE` | Data quality is not valid (`DATA_GAP`, `FEED_STALE`, `DISCONNECTED`, `ATR_WARMUP`, `HTF_UNKNOWN`). Counted separately and never folded into WAIT (lq-0.1 §2.7). |
| `WAIT` | No candidate is ACTIONABLE, or a conflict blocks it. Reason codes are engine codes (`NO_CANDIDATE`, `MARKET_CLOSED`, `SESSION_END_NEAR`, `CONFLICT_DIRECTION`, `POSITION_OPEN`, `DAILY_LIMIT`) followed by the best candidate's own missing condition (`sr.NO_5M_BREAK`). |
| `WATCH` | The best candidate is AWAITING and no conflict exists. |
| `SETUP` | The best candidate is ACTIONABLE, its risk checks pass, and there is no blocking conflict. |

`MARKET_CLOSED` reuses `SessionCalendar.closed(t)`. The live feed's own `MARKET_CLOSED` status already relies on the
same calendar (`11_LIVE_VIEWER.md` §3).

### 5.5 Deduplication and conflict resolution

| Situation | Rule | Result |
|---|---|---|
| Same module, same version and params, same anchor facts, same direction | Same `candidate_key` | Idempotent: re-detection is a no-op. No duplicates across replay restarts or live rebuilds. |
| Same module, overlapping anchors (e.g. a pool superseding its member level) | The module declares which anchor kinds are *primary*; a pool and its absorbed `pooled` members share a primary anchor | One candidate. The superseded anchor is recorded as evidence, not as a second candidate. |
| Different modules on the same anchor or overlapping entry zones, **same direction** | `overlap_group = hash(direction, sorted(primary anchor ids))`, or overlapping entry zone *and* identical stop basis | **Kept as separate candidates** (distinct hypotheses, distinct research records), shown as one cluster with both names. The best-ranked member leads; the others are listed. |
| Opposite directions, both AWAITING or later | Conflict | `WAIT CONFLICT_DIRECTION`. Both stay open and neither is promoted, as lq-0.1 `CONFLICT_CONTEXT`. |
| One candidate TRIGGERED (simulated position open) | Exposure policy (risk policy) | Others continue their lifecycle; new SETUPs are recorded with WAIT `POSITION_OPEN` (lq-0.1 §4). Research also runs each module on its **own** book (U7). |

Nothing is merged. A cluster is a view; each candidate keeps its own id, transitions, evidence and outcome.

---

## 6 · Instrument-adapter and cost-model contracts

```python
@dataclass(frozen=True)
class InstrumentSpec:                      # (proposed) — identity only, no calibration
    instrument_id: str        # "coindcx:B-XAU_USDT"
    venue: str                # "coindcx"
    symbol: str               # "B-XAU_USDT"
    quote_ccy: str            # "USDT"
    tick_size: Decimal        # 0.01
    price_scale: int          # 6 (storage precision; store/candles.py SCALE)
    contract_multiplier: Decimal | None
    multiplier_verified: bool # False for CoinDCX today → results in points and R only (lq-0.1 §4)
    spec_version: str         # "coindcx-xau-1"

class SessionCalendar(Protocol):           # (proposed)
    version: str                                      # tied to the definition: "lq-0.5"
    def closed(self, t: datetime) -> str | None: ...  # existing: data/sessions.closed
    def trading_day(self, t: datetime) -> date | None: ...
    def bucket_open(self, t: datetime, tf: str) -> datetime: ...   # epoch for CoinDCX; 09:15-anchored for NSE
    def session_end_before(self, t: datetime) -> datetime | None: ...  # for "no entry later than max hold before close"

class DataSource(Protocol):                # (proposed)
    def history_m1(self, start: datetime, end: datetime) -> Mapping[datetime, Bar]: ...
    decision_delay: timedelta          # D in lq-0.1 §3.1: 20 s for CoinDCX
    revision_policy: str               # "settle-20s" (live/feed.py) — documented, not re-implemented

class CostModel(Protocol):                 # (proposed)
    version: str
    def per_fill(self, side: str, price: Decimal, kind: str) -> tuple[CostComponent, ...]: ...
    # components, each named and in price points per unit:
    #   coindcx-xau-1: fee 0.01% notional per fill; alt row 0.0118% (GST reading, unconfirmed)
    #   slippage rows are NOT in the model — they are plan rows (0 / 0.10 / 0.25 / 0.50), per lq-0.1 §4
    #   nse-fut-1 (future): brokerage per order, exchange bps, STT on sell side (cf. app Validation CostModel)

@dataclass(frozen=True)
class RiskPolicy:                          # (proposed) — per instrument, inside the research plan
    min_room: Decimal | None          # 10.00 points for XAU (lq-0.1 §1.10)
    min_rr: Decimal                   # 1.5
    stop_sanity_atr: tuple[str, Decimal]   # ("15M", 0.25)
    max_entries_per_day: int          # 4
    daily_stop_r: Decimal             # −3
    max_hold: timedelta               # 3 h
```

The first adapter, `instrument/coindcx_xau.py` **(proposed)**, wraps what exists:
- `sessions.closed` / `trading_day` / `trading_day_close`, with `definition.active(...)` applied inside the adapter
  (F3);
- `bars.bucket_open`;
- `lifecycle.TICK`;
- `native.PAIR`;
- the archive / MySQL / live merge from `live/source.py`.

It adds no new behaviour. The engine and modules see only the protocols.

**Reuse for NIFTY, Bank NIFTY, MCX Natural Gas and Gold** (not in scope now; this shows the seams hold):

| Need | Where it goes |
|---|---|
| 09:15–15:30 IST session, no 24-hour feed, exchange holidays | `SessionCalendar` (NSE), including its `bucket_open` |
| Tick 0.05, lot sizes | `InstrumentSpec`. Its source in the app is the identity plane (`instruments` / `products.tick_size`). |
| Brokerage, STT, exchange fees | `CostModel` `nse-fut-1` |
| History | A `DataSource` over the app's `market_candles` (via an export, or a read-only reader; U9) |
| Facts | Run the same lq builders under a **new definition** for that instrument (calendar-dependent rules are definition-scoped). ATR-relative thresholds carry over; point floors (`POOL_FLOOR`, `TICK`) must come from `InstrumentSpec` first (migration step M6). |

---

## 7 · Replay, testing and evaluation integration

### 7.1 One engine, two clocks

```
           ┌─ ReplayClock: every close of the union of modules' evaluate_on TFs, in order (deterministic)
 Clock ────┤
           └─ ShadowClock: each new live facts build (LiveSource.snap["asof"]); t = that as-of, measured delay logged

 for t in clock:
     ctx = MarketContext.at(t, facts_source, bars_source, calendar)     # projection only
     for each module m: seeds = m.seed(ctx); engine.accept_seeds(seeds, t)
     for each open candidate c: engine.apply(m.step(view(c), ctx), t)   # validated, stamped
     engine.trigger_and_entries(t)                                       # ACTIONABLE → TRIGGERED / CANCELLED (§3.1)
     ledger.write(engine.assess(t))
```

- **`MarketContext.at(t)` (proposed)** exposes:
  - completed bars per timeframe (`closes_at ≤ t`);
  - the forming bar as a separate type (the `FormingBar` idea from `data/asof.py`);
  - facts with `confirmed_at ≤ t`, each with `state_at(t)`;
  - regime rows with `at ≤ t`;
  - declared derived providers computed from those bars only.

  It has no method that accepts a time and no access to the underlying series.
- **Facts source:**
  - replay: the content-addressed lq-0.5 snapshot (`storage/bot-sentinel/observer/0c6c9a4616ea/…dcd2bbfc5e78.json`);
  - shadow: `LiveSource.snap["source"]`.

  These are the two sources the viewer already uses, and they are proven consistent (F11).
- **Entries and exits:** a simulator implements lq-0.1 §3.1 and §4 generically. It takes `decision_delay` from the
  `DataSource`, sessions from the calendar and costs from the `CostModel`. It is the only place 1M bars after `t` are
  read, and only for outcome measurement, *after* the decision is logged.

### 7.2 Leakage defences (tests required before any metric is reported)

| # | Test | Source |
|---|---|---|
| T1 | **Candidate truncation invariance:** for a deterministic list of cut times, every candidate transition with `at ≤ cut` is identical whether data ends at the cut or a month later | lq-0.1 §3 test 1, extended to candidates |
| T2 | **No future evidence:** every transition's evidence has `observed_at ≤ at`; the engine rejects violations at runtime too | lq-0.1 §3 test 3 |
| T3 | **HTF perturbation:** replacing the forming 4H / 1H bar with arbitrary values changes no transition before its close | lq-0.1 §3 test 4 |
| T4 | **Live = replay:** the same 1M input through ShadowClock and ReplayClock gives identical candidate logs at shared instants | lq-0.1 §3 test 5; the live consistency check |
| T5 | **Module purity:** each module run twice on the same inputs gives byte-identical steps; a module cannot import `facts/`, `live/`, `store/`, `viewer/`, other modules or the coach (AST test, like `test_sentinel_isolation.py`) | new |
| T6 | **Core is instrument-free:** no numeric price literal, pair or fee in `engine/`, `context/`, `modules/` (AST scan for `Decimal("…")` outside params files) | new |
| T7 | **Two-module neutrality:** the engine test suite runs with two fake modules of different phase graphs, and changes in either fake require no engine change | new (§12) |

Fixtures follow the existing convention (`tests/helpers.py` `minute_bar` / `minutes`, deterministic series, no
network, no MySQL unless skipped).

### 7.3 Evaluation (Phase 3, using the engine's records)

- **Plan (proposed `research/plan.py`):**
  - `plan_hash` over: dataset id, definition, module id@version + params, instrument spec, cost model, risk policy,
    periods (`data/gate_lq02.PERIODS`), slippage rows, metrics and criteria (lq-0.1 §5);
  - runs on another dataset or plan hash are refused;
  - the holdout is sealed, as the coach's `SealedPeriod`.
- **Fair comparison (master plan 2.3):** every module in a round uses the same dataset, periods, costs, slippage rows
  and risk policy, all hashed in the same plan. The plan reports how many modules and settings were tried (master
  plan §3.3).
- **Baselines:** each module declares its own (sweep-only for `sweep_reclaim`, per lq-0.1 §5). The engine supplies
  the generic **mirror** baseline: the same entries and distances in the opposite direction.
- **Outputs:** per module version, the lq-0.1 §5 metrics, breakdowns and rejection / promotion verdicts. "Promoted"
  means "worth observing live, read-only", never "profitable".

---

## 8 · Persistence and versioning

### 8.1 What is recorded

| Record | Content | First slice | Later (additive DDL `0019+`, owner-run `sentinel_db.php migrate`) |
|---|---|---|---|
| Candidate | `candidate_key` (hash of module id, version, params hash, instrument, direction, primary anchor ids), family, module id@version, params hash, instrument, direction, detected_at, anchors, overlap group, mode (replay / shadow), run or shadow session | JSONL per run, content-addressed folder `storage/bot-sentinel/research/<plan_hash>/` | `sentinel_candidates` + columns `candidate_key` (unique), `module_id`, `params_hash`, `instrument`, `engine_version`, `overlap_group`, `mode` |
| Transition | state, phase, at, reason code, evidence (full items), levels, risk view | same JSONL | `sentinel_candidate_transitions` (exists: `facts_used`, `levels`) + `phase`; evidence in a new append-only `sentinel_candidate_evidence` |
| Assessment | §5.4 in full | JSONL (replay); live: `sentinel_shadow_observations.payload` (exists; append-only trigger, `payload_sha256` unique) | replay assessments stay files (volume), summarised in `sentinel_research_runs.summary` |
| Simulated trade | lq-0.1 §4 per-trade output | JSONL | `sentinel_sim_trades` (exists) |
| Run | plan hash, dataset, period, code version, status | JSON manifest | `sentinel_research_runs` (exists; the only writer-updatable table) |

- **Files first, database second.** This is how observer snapshots were introduced (`07_OBSERVER_SNAPSHOT_LOAD.md`):
  write once, content-addressed and never rewritten; a later loader verifies and inserts idempotently. The first
  slice therefore needs **no schema change**.
- **Immutability:**
  - every record is append-only;
  - a changed module, engine, definition or cost model writes a new run beside the old;
  - candidates and transitions should gain the same append-only triggers as `0017` when the DDL is added.

### 8.2 Version set carried by every assessment and candidate

`instrument_spec` · `calendar` (= definition, e.g. `lq-0.5`) · `facts` (`lq-0.5`, snapshot facts sha) · `regime`
(`regime-0.2`) · `context` (derived providers version) · `engine_version` · `module_id@version` + `params_hash` ·
`cost_model` · `risk_policy` (inside `plan_hash`) · `dataset_id` · `explain_template` (and LLM model id, if used).

### 8.3 Explanations and the LLM

- **The only input is a stored `Assessment` and its candidates' evidence.**
- **The template layer always produces a complete explanation** from reason codes and evidence (`explain/templates.py`,
  proposed). That is the fallback, and also the test oracle.
- **An optional LLM step may rephrase the template output** (master plan D6). Before display, a grounding check runs:
  - every number, price, time and fact name in the output must occur in the structured payload;
  - no forbidden words appear ("probability", "guaranteed", "will", "institutions bought", "stops were hit");
  - on failure, the template text is shown and the failure is logged.
- **The LLM never chooses, ranks, levels or labels a candidate,** and is never on the replay or research path.
  Explanations are stored by `payload_sha256` + template version + model id.

---

## 9 · Migration plan from the current Sentinel

Each step leaves every lq-0.2 … lq-0.5 snapshot rebuilding to its recorded hash, the 37 review and snapshot files
byte-identical, and the viewer unchanged (the checks in `OVERNIGHT_COMPLETION_REPORT.md` §3).

| Step | Change | Touches existing code? | Guard |
|---|---|---|---|
| M0 | This design approved; module spec docs written for the first two modules (`13_…`, `14_…`), extracting lq-0.1 §2 into `sr-0.1` unchanged | no | owner review |
| M1 | `instrument/` protocols + `coindcx_xau.py` wrapping existing functions | **no** (wraps only) | adapter tests equal direct calls on the gated range |
| M2 | `context/MarketContext` over the lq-0.5 snapshot + bars; Python projection = `Fact.state_at` | no | context-vs-viewer `stateAt` parity test (as the existing Node test does for `replay.js`) |
| M3 | `engine/` core + contracts + ledger (files) | no | T1–T7 with fake modules |
| M4 | `modules/sweep_reclaim` (sr-0.1 = lq-0.1 §2) and `modules/breakout_retest` (bo-0.1) | no | module tests + T1–T5 on gated data |
| M5 | `research/` simulator + plan + metrics; development period only | no | lq-0.1 §5 discipline; holdout sealed |
| M6 | Point floors moved behind `InstrumentSpec` (`TICK`, `POOL_FLOOR`) | **yes, behaviour-neutral** | all four definitions rebuild to identical hashes; otherwise revert |
| M7 | `shadow/` on `LiveSource` (read-only), assessments to `sentinel_shadow_observations` | adds a consumer only | T4; status shows the measured decision delay |
| M8 | Additive DDL `0019+` + a loader for research files | schema (owner-run) | `sentinel_db.php migrate --dry-run`, `check --require-complete` |
| M9 | `trend_pullback`, `trap_sequence` modules | no | T7 already proves no engine change is needed |
| M10 | Explicit definition / calendar context replacing `definition._current` inside the builders | yes | only when a second instrument or definition must run in one process; hash-identical rebuilds |

M6 and M10 are the only steps that edit existing builders, and both are deferred until the engine runs.

---

## 10 · Phased implementation tasks

Sizes: **S** ≈ a session, **M** a few sessions.

| # | Task | Depends on | Acceptance criteria | Size |
|---|---|---|---|---|
| P0 | Owner decisions U1–U7 (§11) | — | Recorded in `HANDOVER.md` §2 | S |
| P1 | Module specs `13_MODULE_SWEEP_RECLAIM_SR_0_1.md` (lq-0.1 §1.9–2.7 restated as phases, reason codes, counter-checks, params with F/D/S tags) and `14_MODULE_BREAKOUT_RETEST_BO_0_1.md` | P0 | Every rule has a timestamp source and a reason code; no number without a tag; owner-approved | M |
| P2 | `instrument/` + `context/` (M1, M2) | P0 | The CoinDCX adapter equals the existing functions on 2026-02-19 → 10-10; context parity with `stateAt` on 10 fixed instants per review day; T6 passes | S |
| P3 | `engine/` core with two **fake** modules (different phase graphs) | P2 | T1, T2, T5, T7 pass; transition-rule violations are rejected with a logged defect; deterministic JSONL ledger; no schema change | M |
| P4 | `sweep_reclaim` sr-0.1 + `breakout_retest` bo-0.1 on gated data (replay, development period) | P1, P3 | Both run through the same engine with **zero core edits** after P3 (diff check); T1–T4 pass; every assessment explains WAIT / UNEVALUABLE with codes; candidate counts per phase reported; no outcome metrics yet | M |
| P5 | Visual review of candidates in the viewer (read-only overlay of the ledger; the viewer's replay clock is reused) | P4 | The owner reviews ~10 days of candidates as with facts (`10_…`); `minor` / `wrong` verdicts re-open the module spec | M |
| P6 | Simulator + costs + plan + metrics (development only) | P4 | lq-0.1 §3.1 / §4 tests (adverse-first, gap fill, recheck, session close); plan hash refuses a changed input; costs in separate columns | M |
| P7 | Validation run, holdout still sealed | P5, P6 | Verdict per module: rejected / inconclusive / promoted-to-holdout, using lq-0.1 §5 criteria unchanged | S |
| P8 | Shadow runner on `LiveSource` (assessments only, then simulated outcomes) | P4 (P7 for outcomes) | T4 passes; measured delay logged; assessments in `sentinel_shadow_observations` (exists) | S |
| P9 | `trend_pullback`, then `trap_sequence` | P4 (P5 for review) | **No engine change** (T7 + diff); trap phases follow §4.3 with inference items labelled | M each |
| P10 | Additive DDL + loader (M8) | P6 | Idempotent load; append-only triggers on the new tables; the owner runs the migration | S |
| P11 | Explanation templates, then optional LLM phrasing with the grounding check | P4 | Templates cover every reason code; the grounding check rejects an injected invented number in a test | S |

The exit of P4 is the reusability proof. The exit of P7 is the first honest answer on whether any family deserves
attention.

---

## 11 · Risks, unresolved decisions and non-goals

### 11.1 Risks

| Risk | Mitigation |
|---|---|
| **Over-engineering:** a framework before a working module | P3 uses fakes for a few sessions only. P4 must ship real modules. No plugin loading, no DSL, no generic rule language (§11.3). |
| **Two opportunity engines in one repo** (OE-1 in PHP, this one in Python) confuse the product | Keep them separate by purpose: OE-1 is the app card's environment-fit read; this engine is research and shadow. Any Sentinel output surfaced in the app goes through OE-1's `CanonicalSetup` mapping, which fails closed (U3). |
| **Rank mistaken for probability** | Ordinal key shown in full; forbidden words in templates and the LLM check; research stats shown with n and period. |
| **False winners from four modules × parameters** | At most two modules per research round; frozen specs; sensitivity on development only; tried-count reported (master plan §3.3). |
| **Live decision delay larger than modelled** (facts build ≈ 35–60 s, settle 20 s) | Shadow logs the measured delay; replay sensitivity row at `D = 60 s` (lq-0.1 §2.6 already lists it); if the shadow delay regularly exceeds it, an incremental facts build is a separate task. |
| **Global definition state** (F3) under threads | The engine never calls `definition.use()`; the adapter wraps reads in `definition.active(...)`. Shadow runs in the facts-build thread or reads finished snapshots only. M10 removes the global when needed. |
| **NSE bar alignment** (F5) | Calendar-owned `bucket_open`; any non-epoch alignment is a new definition with its own gate. |
| **Trap "hypotheses" read as facts** | `inference` evidence kind, fixed "may have" wording, and `basis` required (§4.3). |
| **Short history** (≈ 4 months of development data) | Expect "inconclusive" (master plan §3.2); forward shadow is the real exam. |
| **No spread data** (`04_D7_ORDERBOOK_FINDINGS.md`) | `CostModel` has a spread component that is `unknown` for CoinDCX, so results never imply spread is zero. |

### 11.2 Unresolved decisions (owner)

| # | Decision | Recommendation |
|---|---|---|
| U1 | Write per-module spec docs before code (lq-style, versioned `sr-0.1`, `bo-0.1`) | **Yes.** It is how every fact definition was made trustworthy. |
| U2 | Lifecycle names: master plan 2.2 (Detected … Triggered / Closed) or OE-1's (Forming … Expiring) | **Master plan 2.2.** It has the entry and exit stages that OE-1 lacks. Map to OE-1 only for display. |
| U3 | Relationship to OE-1 | **Independent.** Do not modify OE-1. Revisit after P7 if a promoted module should feed the app. |
| U4 | Persistence: files first, DB later | **Files first** (no schema change until P10). |
| U5 | Second module for the first slice: breakout-retest or trend-pullback | **Breakout-retest.** It shares anchors with sweep-reclaim (the same take resolves to sweep *or* run), so it tests dedup and conflict for free. Trend-pullback shares fewer seams. |
| U6 | `min_room` in points (lq-0.1: 10.00) or in ATR | Keep **10.00 points for XAU** in sr-0.1 (unchanged spec); add an ATR form only as a new version, with sensitivity. |
| U7 | Simulated exposure: one shared book, or one per module | **One per module** for comparison (fair, independent records), plus a combined book as a separate report. |
| U8 | Evaluation cadence | **Module-declared** (`evaluate_on`); sr-0.1 = 3M closes + 1M for retest, as lq-0.1. |
| U9 | Data source for a future NSE instrument | Deferred; the app's `market_candles` via a read-only export is the likely path. |

### 11.3 Deliberate non-goals

- **No order execution, broker credentials or order types,** in any mode. `TRIGGERED` is simulated only.
- **No probability, confidence or quality scores,** and no ML models.
- **No strategy DSL** and no routing through the Strategy Compiler (SC-1 serves trader-authored strategies; these are
  research hypotheses).
- **No runtime plugin loading.** Modules are registered in the research plan by id and version.
- **No change to:**
  - the Senior EMA Coach, its rulebook or its caches;
  - OE-1;
  - lq-0.2 … lq-0.5;
  - existing snapshots or review records.
- **No multi-instrument portfolio logic.** Each instrument has its own engine instance and assessment.
- **No LLM in detection, ranking, levels or research.**
- **No UI build** beyond a read-only candidate overlay for review (P5). Release 4b is a separate decision.
- **Not now:** a second instrument, the round-2 families, or external gold data (Phase 6).

---

## 12 · Example: one engine, two modules

> **HYPOTHETICAL. Invented prices for illustration, not market data.** XAU-USDT scale, UTC times.

**Setup.** A 1H buy-side `liq.pool` P (id `a1f…`, price 4,231.40) is active. At 14:07 a 1M bar trades 4,231.52, so
the lq-0.5 builder will record a `taken` event at 14:07 (1 tick beyond).

**Both modules read the same fact.** Neither recomputes it.

| Evaluation `t` | Fact layer (as of `t`) | `sweep_reclaim` sr-0.1 | `breakout_retest` bo-0.1 | Engine |
|---|---|---|---|---|
| 14:09 (3M close) | P `taken` @14:07; sweep/run undecided (W = 3 × 15M) | seed: anchor P, direction **short**, phase `take` → `DETECTED` | seed: anchor P, direction **long**, phase `break` → `DETECTED` | 2 candidates; same primary anchor, **opposite directions**: conflict recorded; decision `WAIT` [`CONFLICT_DIRECTION`, `sr.TAKE_UNDECIDED`] |
| 14:30 (15M close) | 15M close 4,233.10, beyond P (1 of 3) | `stay` (`sr.TAKE_UNDECIDED`) | `stay` (`bo.RUN_UNDECIDED`) | unchanged |
| 15:00 (15M close) | 3rd close beyond → P `run` @15:00 | `end` → `INVALIDATED` (`sr.LIQUIDITY_RUN`; evidence: P `run`) | `advance` → `DEVELOPING`, phase `run_confirmed` (evidence for: run on 1H pool; against: 4H `TRANSITION_DOWN` → `blocking: no`) | conflict resolves (one side terminal); no levels yet → `WAIT` [`bo.NO_RETEST`] |
| 15:42 (3M close) | 1M low 4,231.60 touches P from above | — | `advance` → `AWAITING_CONFIRMATION`, phase `retest`; levels: entry_ref 4,232.80, stop 4,228.90 (below retest low − buffer), target 1H buy-side level 4,247.00 | RiskView: stop 3.90, room 14.20, rr_gross 3.64 ≥ 1.5 ✓, room ≥ 10.00 ✓; shown beside it: C = fees ≈ 0.85 + slippage 2 × 0.10 → rr_net ≈ 2.66 → `WATCH` |
| 15:48 (3M close) | 3M closes 4,234.20, bullish, above P | — | `advance` → `ACTIONABLE`, phase `hold` | `C = 15:48:00`, `A = 15:48:20`; `SETUP` (rank #1 of 1) |
| 15:49 (1M open) | — | — | — | Engine: eligible open 4,234.05 ≥ A; recheck room 12.95 ✓, rr 2.51 ✓ → `TRIGGERED` (simulated) |

Read across the rows:
- **The core did not change between modules.** Both used `seed` / `step`; the engine stamped every time, rejected
  nothing, computed the risk numbers, and held the conflict as WAIT until the fact layer resolved it.
- **No merge, no silent winner.** Both hypotheses kept their own id and outcome. The sweep hypothesis ended
  `INVALIDATED` with the `run` fact as evidence, which is itself a research data point (how often sweeps become runs).
- **Swap the outcome and the roles swap.** Had the 15M closed back below P at 14:30, the `sweep` event would have
  advanced `sweep_reclaim` and invalidated `breakout_retest` with `bo.SWEPT_NOT_RUN`. The same engine handles both.
- **Instrument numbers came only from the adapter and plan:** tick 0.01 (the take test), fee 0.01% per fill, the
  10.00 room, the 20 s delay.

Assessment record at 15:48 (abridged):

```json
{
  "instrument": "coindcx:B-XAU_USDT", "t": "2026-xx-xxT15:48:00Z", "available_at": "2026-xx-xxT15:48:20Z",
  "data": "VALID", "decision": "SETUP", "reasons": [],
  "best": "c7d2e19a04b3f611",
  "ranked": ["c7d2e19a04b3f611"],
  "closed_since_last": [{"id": "5be0a4c1d9e27f30", "module": "sweep_reclaim@sr-0.1", "state": "INVALIDATED",
                         "reason": "sr.LIQUIDITY_RUN", "at": "…T15:00:00Z"}],
  "candidates": {
    "c7d2e19a04b3f611": {
      "module": "breakout_retest@bo-0.1", "params_hash": "3e91…", "direction": "long", "state": "ACTIONABLE",
      "phase": "hold", "overlap_group": "9f0c…", "anchors": ["a1f…"],
      "levels": {"entry_ref": "4234.20", "stop": "4228.90", "stop_basis": "retest_low_minus_buffer",
                 "targets": [{"price": "4247.00", "basis": "liq.level:7d4…"}],
                 "invalidation": [{"close_beyond": "4231.40", "tf": "15M", "side": "below"}],
                 "expires_at": "…T17:00:00Z"},
      "risk": {"stop_distance": "5.30", "room": "12.80", "rr_gross": "2.41",
               "costs": {"fee_entry": "0.42", "fee_exit": "0.42", "slippage_per_fill": "0.10"}, "rr_net": "1.85",
               "checks": [["min_room", "12.80 ≥ 10.00", true], ["min_rr (gross, lq-0.1 P25)", "2.41 ≥ 1.5", true],
                          ["stop_sanity", "5.30 ≥ 0.25×ATR15M(6.40)=1.60", true]]},
      "evidence": [
        {"code": "bo.run_on_1h_pool", "polarity": "for", "kind": "fact", "fact_ids": ["a1f…"], "observed_at": "…T15:00:00Z"},
        {"code": "bo.retest_held", "polarity": "for", "kind": "derived", "inputs": {"retest_low": "4231.60"}, "observed_at": "…T15:42:00Z"},
        {"code": "against.htf_transition_down", "polarity": "against", "kind": "fact", "fact_ids": [], "provider": "regime-0.2", "observed_at": "…T12:00:00Z"},
        {"code": "against.obstacle_poi", "polarity": "neutral", "kind": "absence", "observed_at": "…T15:48:00Z"}
      ],
      "conditions": "5 of 5"
    }
  },
  "versions": {"instrument_spec": "coindcx-xau-1", "calendar": "lq-0.5", "facts": "lq-0.5/dcd2bbfc5e78",
               "regime": "regime-0.2", "engine": "eng-0.1", "cost_model": "coindcx-fee-1", "plan": "…"}
}
```

(The 15:42 numbers in the table and the 15:48 record differ because ACTIONABLE re-measures from the confirming close,
lq-0.1 P24, and TRIGGERED re-measures again from the eligible open, §3.1. All three are recorded.)

---

## 13 · Recommendation: the smallest slice that proves reuse

Build **P1–P4 and nothing else first**:

1. **The engine core**, tested with two fake modules that have different phase graphs.
2. **`sweep_reclaim` sr-0.1** (lq-0.1 §2, restated as a module, unchanged rules).
3. **`breakout_retest` bo-0.1.**
4. Both running through **one replay driver over the existing lq-0.5 snapshot** on the development period, writing
   **files only**.
   - Leave out costs, simulation and metrics until the candidates have been reviewed on the chart (P5), as the
     observer was.

**The proof is objective:** after P3 is frozen, adding the two real modules requires **zero lines changed** in
`engine/`, `context/` or `instrument/` (checked by diff), and T1–T7 pass.

These two modules are the right pair because:
- they are genuinely different: reversal versus continuation, with different phases, levels and invalidations;
- yet they compete for the same liquidity events, so deduplication, conflict and WAIT are exercised immediately,
  rather than discovered when the third module arrives.

Then add `trend_pullback` and `trap_sequence` against the unchanged core. No database change, no edit to existing
builders, no OE-1 change and no LLM is needed until after that proof.

---

## 14 · Approved amendments (owner, 2026-10-14)

The P1 module specifications reported five contradictions with this document. The owner approved each recommended
resolution on 2026-10-14. They amend the sections named below; the original text above is kept for the record, and
where it differs, **this section governs**.

| # | Amends | Approved rule | Source |
|---|---|---|---|
| C1 | §4.2 (sweep_reclaim phases) | The §4.2 table is illustrative; each module's manifest is authoritative. sr-0.1 phases: `take → context_confirmed → htf_confirmed → ltf_break → zone_set → zone_retest`. | `13_…` §4.1, §17.2 |
| C2 | §5.4 (`WATCH`) | The engine's `WATCH` keeps its meaning (the best candidate is AWAITING, levels known). A module may report its own historical label (sr-0.1: lq-0.1 `WATCH` = phases 3–4) as a module statistic. | `13_…` §4.2 |
| C3 | §4.1 rule 1, §7.1 loop | Within one evaluation instant the engine re-applies `step` to a candidate until it returns `stay` or `end`, bounded by the module's phase count. Each move is a separate transition, all with the same `at`; no phase is skipped. | `13_…` §5.2 |
| C4 | §3.1 manifest, §5.5 conflicts | `ModuleManifest` gains `conflict_from_phase`. Two candidates of the **same module** in opposite directions, both at or beyond that phase, are held: the engine calls `step` only for terminal and expiry checks until one ends (sr-0.1: `context_confirmed`, reason `sr.CONFLICT_CONTEXT`). Cross-module conflicts keep §5.5. A conflict is **recorded** from `DETECTED` and **blocks** per these rules. | `13_…` §5.2, §17.2 |
| C-B1 | §12 example | §12 is illustrative only. Its run timing (15:00), retest touch (4,231.60 against 4,231.40) and stop (4,228.90) do not follow the fact layer or bo-0.1. `14_…` §13 B0 supersedes it for module behaviour. The §12 text is left unchanged. | `14_…` §15.2, §17.2 |

P2 (instrument and context) needs none of these; they bind P3 (engine core) and P4 (modules). The P2 implementation
record is §15.

---

## 15 · P2 implementation record (2026-10-14)

P2 (§10) is built: `instrument/` and `context/`. Nothing in P3 or later exists: no engine, module, candidate,
ranking, WAIT, simulator, ledger or replay driver. No existing file was edited.

| File (new) | Content |
|---|---|
| `instrument/spec.py` | `InstrumentSpec` (identity only) |
| `instrument/calendar.py` | `SessionCalendar` protocol: `closed`, `trading_day`, `trading_day_close`, `next_trading_day`, `bucket_open` (timeframes by label), `build_series` |
| `instrument/sources.py` | `DataSource` protocol: `history_m1`, `data_end`, `decision_delay`, `revision_policy` |
| `instrument/costs.py` | `CostComponent` (points, or `None` = unknown), `CostModel` protocol |
| `instrument/risk.py` | `RiskPolicy` |
| `instrument/coindcx_xau.py` | The only market-specific file. `SPEC` (`native.PAIR`, `lifecycle.TICK`, `candles.SCALE`); `CoinDcxCalendar` (wraps `data/sessions`, `bars.bucket_open`, `session_series.build`, each inside `definition.active(version)`); `CoinDcxGatedSource` (the gated cache, `data_end` = last minute + 1 min, `identity()` as `observer.snapshot`); `CoinDcxLiveSource` (delegates to `LiveSource.merged_m1`: gated > archive > live); `DECISION_DELAY` = 20 s; fees 0.01% (and 0.0118%) per fill, spread unknown; `RISK_POLICY` = the lq-0.1 values |
| `context/snapshot.py` | Loads an Observer snapshot. It refuses a snapshot whose facts hash, any fact id (recomputed under the snapshot's own definition) or event order does not reproduce. |
| `context/market_context.py` | `MarketHistory(series, m1, snapshot, declared).at(t)` → `MarketContext`: `entries`, `bars`, `forming` (`data/asof.FormingBar`), `facts` / `fact` (`FactView`: events ≤ t, state = `Fact.state_at(t)`), `regime`, and the declared providers `atr`, `ema5`, `structure_state`, `structure_events`, `fvgs`, `order_blocks`, each computed by the existing function on the series truncated at `t` |
| `tests/test_sentinel_instrument_context.py` | P2 acceptance (§7.2 T1–T3, T6 for P2; adapter and viewer parity; repeatability) |

**Deviations from §6 / §7.1, all deliberate and small:**
- `SessionCalendar.session_end_before` is not implemented. Its only user is the engine's `SESSION_END_NEAR` (P3), and
  writing it now would add behaviour that no existing function has. P3 adds it to the adapter.
- `SessionCalendar.build_series` was added. The session-series policy (lq-0.2 §0.3) is calendar- and
  definition-scoped, so it belongs to the adapter, not the context.
- Provider names are `atr`, `ema5`, `structure`, `fvg` and `ob`, with the timeframe as an argument (§3.1 listed
  `fvg_ltf`, `ob_ltf`, `structure_ltf`).
- `RiskPolicy` carries a `version`; `CostComponent.points` may be `None` (unknown spread, §11.1).
- The forming bar uses `data/asof.MarketData` — the first production use of the lq-0.1 §3 "single door".

**Known limits (for P3/P4):**
- Providers recompute on the truncated series whenever a new bar of that timeframe has closed (one memo slot per
  provider and timeframe). That is correct by construction, but slow for a full replay; an incremental version must be
  proven equal to it before it replaces it.
- `definition.active` is process-global (finding F3). The adapter restores it after every call, but it must not run
  concurrently with a thread that relies on another definition, such as the viewer's live rebuild.

---

## 16 · P3 implementation record (2026-10-14)

P3 (§10) is built: the engine core, proven with three test-only fake modules. No real module (`sweep_reclaim`,
`breakout_retest`), replay driver, simulator, metric, baseline, research plan, shadow runner, explanation, UI or
database writer exists. P2's `instrument/` and `context/` were not changed.

| File (new) | Content |
|---|---|
| `engine/contracts.py` | The module contract: `ModuleManifest` (with `reason_prefix`, `anchor_used_code`, and C4's `conflict_from_phase` / `conflict_code`), `Requirements`, `ParamSpec`, `ReasonCode`, `Seed`, `Step`, `Evidence` (with `blocking`), `Levels`, `Target`, `CandidateView`, `StrategyModule`, `params_hash` |
| `engine/lifecycle.py` | Validation of seeds, steps, evidence and levels. Each rule returns a named violation: phase or state skips, backward moves, state/phase mismatch, post-terminal steps, undeclared reasons or reason kinds, future or not-yet-visible evidence, anchors not yet confirmed, missing or wrong-sided levels |
| `engine/risk.py` | `RiskView`: stop distance, room, gross and net R:R (`C` = both fees + 2 × slippage; an unknown spread is listed, never counted), and the policy checks `RISK.TARGET_TOO_CLOSE` / `RR_TOO_LOW` / `STOP_TOO_TIGHT` on exact decimals, with truncated display |
| `engine/rank.py` | The §5.3 key, exposed in full in every assessment |
| `engine/ledger.py` | Append-only JSONL with canonical serialization; a run never reuses a file |
| `engine/engine.py` | `Engine.register` (validates the manifest's graph and parameters) and `Engine.evaluate(ctx)`. One instant does the following: closed window → `MARKET_CLOSED`; warm-up → per-module UNEVALUABLE; lifetime → `ENGINE.LIFETIME`; validated and deduplicated seeds; used anchors refused (logged once); steps with in-instant re-stepping (C3); same-module holds (C4); risk gate before ACTIONABLE; then the assessment (decision, reasons, ranked ids, rank keys, risk, conflicts, clusters, unevaluable modules, closed candidates, defect count, version set) |
| `tests/fakes/fake_alpha.py`, `fake_beta.py`, `fake_gamma.py` | Test-only modules with three different phase graphs: alpha (one phase per state, reaches ACTIONABLE), beta (five phases, two per state, never ACTIONABLE, with a same-module hold), and gamma (scripted, starts DEVELOPING, added after the core was frozen) |
| `tests/engine_scenario.py` | The deterministic synthetic scenario (P2 wave market, a hand-built snapshot with scripted events) |
| `tests/test_sentinel_engine_core.py`, `tests/test_sentinel_engine_gamma.py` | P3 acceptance |

**Decisions made in P3, all within the approved architecture:**
- The candidate id is the candidate key (§8.1). A re-detected open candidate is a no-op. A seed on anchors already
  used by a terminal candidate of the same module is refused under the module's `anchor_used_code`. It is logged once,
  because stateless modules re-propose it at every instant.
- A `stay` is recorded in the ledger only when its reason or levels change; every assessment still carries the
  reason.
- Decision `UNEVALUABLE` is used when every registered module fails its warm-up at `t`. Otherwise the unevaluable
  modules are listed in the reasons as `module:CODE`, after the engine and candidate codes.
- A same-module hold (C4) is checked at each proposal, in candidate order. It blocks only its own pair; only
  cross-candidate `direction` conflicts produce `CONFLICT_DIRECTION`.
- A failed risk check leaves the candidate in `AWAITING_CONFIRMATION` with the engine's `RISK.*` code, recorded as an
  engine reason. This happens, for example, when ATR(15M) is not known yet.

**Not in P3 (later phases):** ACTIONABLE → TRIGGERED / CANCELLED (the lq-0.1 §3.1 entry recheck) and CLOSED (the
simulator) are P6, so an ACTIONABLE candidate stays ACTIONABLE until its module ends it or its lifetime expires.
`SESSION_END_NEAR`, `POSITION_OPEN` and `DAILY_LIMIT` need positions and `session_end_before`, so they are P6 as well.

---

## 17 · P4 implementation record (2026-10-14)

P4 (§10) is built: the two real modules, run through the frozen P3 engine over the development period. **Zero lines
changed in `engine/`, `context/` or `instrument/` since the P3 freeze (`b5d51c9`)**, checked by
`test_zero_core_edits_since_the_p3_freeze` (BT-12). No simulator, entry, exit, cost outcome or metric exists (P6).
No schema change; no fact, snapshot, definition or review record was written.

| File (new) | Content |
|---|---|
| `modules/common.py` | Strategy-free helpers shared by both modules: the take group (O-2b; bo-0.1 §11 requires "the same function"), session-entry arithmetic, the lq-0.2 §3.3 requirements, P23 target selection, and the record-only counter-evidence both specs share |
| `modules/sweep_reclaim/` | `sr-0.1` (13_…): `module.py`, `params.py` (§10.1) |
| `modules/breakout_retest/` | `bo-0.1` (14_…): `module.py`, `params.py` (§10.1) |
| `research/replay_context.py` | A replay-speed `MarketContext`: every provider runs once on the full series and is projected to `t`. Proven equal to the P2 reference context method by method, on synthetic and real data (the §15 "known limit"; `context/` itself is unchanged) |
| `research/replay.py` | The replay driver: one engine, both modules, every open-market session 3M close of the development period; ledger + summary under `storage/bot-sentinel/research/p4_<hash>/` |
| `tests/p4_fixtures.py`, `tests/test_sentinel_modules_p4.py` | P4 acceptance (below) |

**Development-period run** (`storage/bot-sentinel/research/p4_7450d0eebdb9/summary.json`; 2026-02-19 → 06-24 IST,
lq-0.5 snapshot `dcd2bbfc5e78`, ledger sha256 `5c886295d56e…`, 929 s):

| | `sweep_reclaim` sr-0.1 | `breakout_retest` bo-0.1 |
|---|---|---|
| Candidates | 660 (437 take, 223 POI) | 437 |
| Reached phase | take 437 · context_confirmed 524 · htf_confirmed 189 · ltf_break 88 · zone_set 75 · zone_retest 7 | break 437 · run_confirmed 121 · retest 62 · hold 38 |
| SETUP transitions (ACTIONABLE) | **7** | **38** |
| lq-0.1 WATCH (phases 3–4, C2) | 189 | — |
| Terminal reasons | CONTEXT_INVALIDATED 192 · CONFIRMATION_EXPIRED 127 · LIQUIDITY_RUN 121 · SETUP_EXPIRED 87 · TRIGGER_EXPIRED 62 · CONFLUENCE_ABSORBED 46 · ZONE_INVALIDATED 23 · CONTEXT_EXPIRED 2 | SWEPT_NOT_RUN 316 · LIFETIME_EXPIRED 64 · CLOSE_BACK_INSIDE 55 · HOLD_EXPIRED 2 |
| Seeds refused (rule 5) | 656 `sr.CONTEXT_USED` | 373 `bo.ANCHOR_USED` |

- 40,412 instants: WAIT 39,035 · SETUP 833 · WATCH 544. **Module defects 0. Module-level UNEVALUABLE instants 0**
  (the lq-0.2 gate's 0 % for development, re-measured by the modules' own requirements).
- **Mutual exclusion (ST-10 / BT-10):** 437 shared take groups; the two modules never both passed phase 1 on one.
- No outcome metric is reported, as P4 requires. The SETUP counts are counts of hypotheses, not results.

**Acceptance:** the P4 tests prove the replay context equal to the reference (synthetic every 51 min over three
days; real at four development instants, all methods and timeframes); sr-0.1 E1 (golden: transitions, levels, the
`1.74` truncated R:R, the confluence absorption and the competing bo end), E2, E3 (`RR_TOO_LOW` is not consumption;
timeout at 11:06 IST), E4, E6, E10 and O-2b; bo-0.1 B0 (golden, `3.62`), B2, B3, B6, B7, B8 (the 22:03 UTC seed after
the 17:00 New York close), B9 and B5; every declared reason code reached or documented; module purity (byte-identical
ledgers), the import whitelist and no price literal outside `params.py` (T5, T6); and on real data, determinism,
zero defects, T1 truncation and T3 forming-bar perturbation (identical records before the cut).

**Implementation decisions, within the approved specs** (each in the module docstrings):
1. **Reason-code namespace.** The frozen engine accepts only codes under the module's prefix, so the specs'
   engine-listed U codes are `sr.ATR_WARMUP_3M`, `bo.DATA_GAP`, etc.
2. **Evaluability is module-evaluated.** The engine's only channel is a contiguous-entry warm-up, which cannot express
   lq-0.2 §3.3 (`L`, `R`, the previous day, the 4H state, `FLAT_DATA`). The modules evaluate it exactly, stay with
   the U code (O-15), end on a reset (`DATA_GAP`) and propose no seed while it fails. **Limit:** with no candidate
   open, such an instant is assessed `WAIT NO_CANDIDATE`, not `UNEVALUABLE`; the replay therefore counts module
   U instants separately (0 in development). An engine channel for this is an `eng-0.2` decision.
3. **Lifetimes are module-measured.** Both run from the take / context start, which never follows detection, so
   neither module declares `max_lifetime_minutes`; at a tie the engine's detection-based limit would hide the
   module's own code.
4. **ACTIONABLE until P6.** With no entry path, an ACTIONABLE candidate stays `*.ENTRY_PENDING` (an implementation
   code); its pre-entry invalidations and lifetime keep applying ("until TRIGGERED"). Hence 833 SETUP *instants* for
   45 SETUP *transitions*. Also added: `sr.CONTEXT_CONFIRMED`, the seed reason of a POI context.
5. **Pre-trigger levels.** At `zone_set` the entry reference is the zone's near edge (the price a confirming close
   must clear); at `retest` (bo) it is the latest 3M close, as B0. Inclusive windows give `expires_at` = the last
   entry's close + 1 minute; bounds still in the future are projected with no closure, so they are the earliest
   possible instant.
6. **Confluence partners** are other candidates' anchors (take-group primaries with a visible sweep; POI-group
   primaries), and "seeded first" uses each anchor's first evaluation instant, computed identically from both sides.
   A confluence candidate keeps its own path's terminal rules.
7. **Small gaps filled.** The O-2 POI rank's confluence count needs lq-0.1 P4's `T`, so sr-0.1 carries it as F
   parameters (`poi_level_tolerance_atr/floor`). The 4H dealing range is the latest confirmed 4H swing high and low
   (the context exposes no structure references). **Amended 2026-10-14 (§19): this was wrong.** The context does expose
   enough (`structure_events` with their kinds, plus the 4H `liq.level` swing facts); the stale range was an
   implementation error, corrected in sr-0.2 / bo-0.2. sr-0.1 / bo-0.1 keep it unchanged as their historical record. `against.conflict_context` is not a module item: only the engine
   sees other candidates, and it records the C4 hold (`held`, 381 records).

**For owner review:**
- **O-2 absorbs into ended survivors.** Of 46 absorptions, **15** linked to a survivor that had already ended (e.g. a
  POI context invalidated at 11:30 still absorbed sweeps confirmed at 11:45 and 12:00 on 2026-03-03). That is O-2 as
  approved ("the candidate seeded first survives"); a stateless module cannot see whether the survivor is open. If
  "absorb only into an open survivor" is wanted, it is an `sr-0.2` rule needing an engine-visible link.
  **Resolved 2026-10-15 (owner): Option A.** The O-2(a) rule is kept as approved and recorded as a known limitation;
  the 0.2 counts, the consequence and the pre-P7 measurement are in §18 "P5 close-out". (The 15 above are the
  survivors that ended at an earlier instant; 5 more ended earlier in the same instant.)
- **sr-0.1 is selective:** 7 SETUPs in 4 months, mostly stopped by EMA5 (stage 3: 127 expiries) and by the
  displacement and 5M-break requirements (87 `SETUP_EXPIRED`). That is lq-0.1 unchanged; whether it is too strict
  is a P7 question, not a P4 change.

**Not in P4:** P5 (visual review of candidates in the viewer) is next and needs owner authorisation. P6 owns
TRIGGERED / CANCELLED / CLOSED, `SESSION_END_NEAR`, `POSITION_OPEN`, `DAILY_LIMIT` and every outcome. ST-3 / BT-3,
the independent straight-line oracle, is not built: the golden fixtures check the rules against the specs' own
examples. A full oracle over the development period is recommended before P7 reports any metric.

---

## 18 · P5 implementation record (2026-10-14)

P5 (§10) is built: a **read-only overlay of the P4 ledger in the existing replay viewer**, on the viewer's own replay
clock. No engine, context, instrument, module, ledger, fact, snapshot, definition, schema or Coach change (the core
diff against `b5d51c9` is empty). No simulation, costs, metrics or new detection.

| File | Change |
|---|---|
| `viewer/candidates.py` (new) | Reads one P4 run over the snapshot the viewer shows. Refuses, with a stated reason: no run, a run over other facts, a ledger whose sha256 differs from its summary, a non-JSON line, an unknown record type or missing key, a module other than `sweep_reclaim@sr-0.1` / `breakout_retest@bo-0.1`, an engine other than `eng-0.1`. Serves each candidate's own records (seed, transition, stay, held) and the engine's assessments; suggests ~10 review days (every day with an sr SETUP, then the busiest). Candidate verdicts: new files only. |
| `viewer/static/candidates.js` (new) | Pure, Node-tested causality: a candidate's state, reason, levels and markers are its last ledger record with `t ≤` the replay time; nothing later is shown, so stepping back or seeking removes it. |
| `viewer/server.py`, `viewer/static/app.js`, `viewer/static/index.html` | Additive: `/api/candidates/meta`, `/api/candidates/day`, `POST /api/candidate-review`, `/candidates.js`; markers merged with the fact markers (which pass through untouched); the selected candidate's recorded levels as price lines; a candidate list, inspector and verdict form. Built on top of the concurrent session overlay (`sess-0.1`), unchanged. |
| `tests/test_sentinel_viewer_candidates.py` (new) | 13 tests (below) |

**Using it.** Start the viewer (`run_viewer.cmd`), stay in **Replay**. Pick a day from **Candidate review days…** in
the *Opportunity candidates* panel (suggested ~10, or any day with candidates), or use the existing calendar. The
replay clock, play, 3M and candle steps, and **◂ event / event ▸** (the previous / next detection or transition of the
day) drive everything. Filters: sr-0.1, bo-0.1, ended. Click a candidate to inspect it; its levels are drawn.
Markers: ■ sr (magenta), ● bo (sky); below the bar long, above short; phase tags, ★ ACTIONABLE, ✕ invalidated,
⌛ expired. Live mode shows no candidates (the ledger is a replay of the development period).

**Verdicts.** `correct` / `minor` / `wrong`, saved per candidate as a new file in
`storage/bot-sentinel/reviews/candidates/` (the fact-review write-once contract, in its own folder so a candidate
verdict never marks a fact day reviewed or re-opens Phase 1). Each record carries the module, params hash, the state
seen at review, the ledger run and sha256. `minor` / `wrong` set `spec_follow_up` and the panel lists the flagged spec
(`13_…` / `14_…`); nothing edits a spec, a ledger or a research result.

**Verified:** 13 P5 tests (both modules served at ledger times with no invented record; future terminal state hidden;
step / seek / play give the same overlay at the same instant; fact markers untouched; malformed payloads and ledgers
refused; HTTP 503 with the reason; a verdict changes no ledger, summary, snapshot, fact review or spec); all 331
Sentinel Python tests and the 13 PHP Sentinel tests pass. A headless-Edge run on the real P4 run (2026-03-03,
2026-02-23) showed no console error, a bo SETUP at 13:39 IST hidden again one 3M step earlier, a candidate removed when
seeking before its detection, and Live showing no candidates.

**Open for the owner:** the review itself — about 10 days of candidates (`10_…` style). A `minor` or `wrong` verdict
re-opens the module spec (P1) before P6.

**Review register (2026-10-14).** *Opportunity candidates* → **📋 Review register**: every candidate of the selected
run (`/api/candidates/register`, a read-only aggregation of the run's ledger and its verdict files) with module and
version, direction, detection time, outcome (★ SETUP or final state and reason), verdict (`unreviewed` / `correct` /
`minor` / `wrong`), note and review time; counts (total, reviewed, unreviewed, per verdict, per module) from the same
data; filters by run, module, verdict and SETUP, plus a search. A row opens the candidate in Replay at its last
ledger record with the inspector selected; the inspector's **📋 Review register** returns with the filters kept.
Verdicts belong to (`ledger_run`, candidate id), the fields every record already holds: a verdict never shows in
another run, even under an identical id (the reader previously keyed by id alone). A candidate has **one verdict per
run**: a second is refused (HTTP 409) and the form says corrections are not supported; the verdict file format is
unchanged. Tests: `tests/test_sentinel_review_register.py`.

**Superseding verdicts (2026-10-14, owner-approved).** An ordinary save stays write-once (409 when any verdict
exists). A correction is the separate *Supersede verdict* operation (`POST /api/candidate-review/supersede`): a new
record naming the effective record it replaces; the original is never touched.
- **Record id** = the record's file name (the existing convention). New fields, on superseding records only:
  `supersedes` (the replaced record id) and `supersede_reason` (required, non-empty). Every other field is the
  ordinary record's, including `candidate_id`, `ledger_run`, `module` and `direction` of the same candidate and run.
- **Names and atomicity.** First verdict `{ledger_run}_{candidate}.json`; the one record allowed to supersede record
  `id`: `{ledger_run}_{candidate}_s{sha256(id)[:16]}.json`. A record is written whole to a temp file and published with
  `os.link`, which fails if the name exists: two first verdicts, or two successors of one record, cannot exist
  whatever the concurrency, and a refused or failed write publishes nothing. Legacy `{date}_{candidate}_{stamp}.json`
  records (none existed) read as first verdicts.
- **Effective verdict** = the end of the single chain from the one first verdict. Two first verdicts, a reference to
  a missing record, a record superseded twice, a cycle or an orphan make the candidate `conflict` (shown, counted
  apart, nothing may supersede or add to it until the owner resolves the files). Refused: another run's or another
  candidate's record, a record that is no longer effective, a missing reason or confirmation, an unsupported verdict.
- **UI.** The inspector shows the effective verdict and the full chain (verdict, note, time, record id, what it
  supersedes and why); *Supersede verdict…* opens a separate form that previews current → proposed and submits only
  with a verdict, a reason and an explicit confirmation. The register shows the effective verdict, `↻n` when corrected,
  `conflict` when inconsistent, and counts effective verdicts only (plus `corrected` and `conflict`).
- Tests: `tests/test_sentinel_verdict_supersede.py`.


### P5 close-out (owner sign-off, 2026-10-15)

**P5 is closed.** The owner's decisions, recorded as given:

**Decision 1: the authoritative P5 review run is `p4_fbb36b5102a1`** (`eng-0.2`, sr-0.2 + bo-0.2; ledger sha256
`232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345`, §20).
- The owner accepts the **45 delegated review verdicts** recorded against this run: 45 reviewed, 45 `correct`, 0
  conflicts, covering every SETUP of the run (bo 38, sr 7).
- They are **delegated Claude reviews accepted by the owner**; the owner did not personally perform the individual
  chart inspections. Method per record: the independent straight-line replays (bo: every one of the 437 bo candidates
  over the development period, record for record; sr: the 7 SETUP lifecycles, 341 field checks), the viewer inspector
  machine-checked at each SETUP instant, and by-eye inspection of chart screenshots for 13 of them (bo 6, sr 7).
- They are independent records of this run, not copies: each names the earlier record of the same candidate as
  provenance only.
- The verdicts on `p4_5578c0e3c26b` (`eng-0.1`) stay unchanged as historical records: 44 `correct`, 1 `minor`
  (`8613d627bac76a0a`, the C4 reason code). That discrepancy is resolved in `eng-0.2` (§20), and the candidate's
  verdict on the authoritative run is `correct`.

**Acceptance criterion (§10 P5).** "The owner reviews ~10 days of candidates as with facts; `minor` / `wrong` verdicts
re-open the module spec." Met in its owner-accepted, delegated form: the reviewed SETUPs fall on 34 days, including all
7 days with an sr SETUP (the review days the overlay suggests first); the authoritative run has no `minor` or `wrong`
verdict, so no module spec is re-opened. Scope, stated plainly: verdicts exist for the 45 SETUP candidates only. The
other 1,052 candidates have no individual verdict; for bo, all 437 candidates matched the independent replay, while sr
candidates without a SETUP were not individually reviewed.

**Decision 2: O-2 absorption into ended survivors (§17): Option A, a documented known limitation.** The O-2(a) rule
(`13_…` §5.1, §17.1; lq-0.1 §1.9) and the module/engine architecture are unchanged in this phase.
- In the authoritative run, 46 contexts are absorbed: 26 into an open survivor (the intended single context), **20
  into a survivor that had already ended**: 15 at an earlier instant (13 `CONTEXT_INVALIDATED`, 2 themselves
  `CONFLUENCE_ABSORBED`), 5 earlier in the same instant (4 `CONTEXT_INVALIDATED`, 1 `ZONE_INVALIDATED`).
- **Consequence:** these 20 absorbed contexts (14 sweep, 6 POI) are **not evaluated as independent hypotheses**. The
  absorbed candidate ends `sr.CONFLUENCE_ABSORBED` and its anchor is refused afterwards (`sr.CONTEXT_USED`), while
  the survivor it is linked to is no longer open.
- One survivor had reached SETUP: **`77b7bf87dd0797ea`** (SETUP 2026-05-05 14:21 UTC; `ZONE_INVALIDATED` 14:27). The
  4H bear FVG `3fad05a13b8f243c`, first touched at 14:26, was absorbed at 14:27 after the survivor had ended in that
  instant. That SETUP's verdict is unaffected: the absorption came after it.
- **Before P7 reports any opportunity or performance metric:** a separate scratch analysis measures how many of the 20
  would have reached SETUP under a candidate alternative rule, without changing the approved rule or any frozen run.
- Alternative O-2 rules (absorb only into an open survivor; absorb only when the survivor's context was not already
  invalidated) are future work and need a separate owner decision and a new sr version.

**Verified at close (2026-10-15).** Ledger sha256: `p4_fbb36b5102a1` `232fc39c…7f4345` (equal to its summary),
`p4_5578c0e3c26b` `bdbd888b…6fbc63`, `p4_7450d0eebdb9` `5c886295…4cbafe`. Verdict files: 45 on `p4_5578c0e3c26b`
(44 correct, 1 minor; the 38 bo files unchanged against git, the 7 sr files unchanged since saved) and 45 on
`p4_fbb36b5102a1` (45 correct); every candidate's verdict history resolves without a conflict. Tests: Sentinel Python
373 passed (full suite after `eng-0.2`), PHP Sentinel 13 passed; the verdict guard passes over all 90 records.

**Open after P5:** the module-level UNEVALUABLE channel and a version-independent rank tie-break (`eng` decisions,
undesigned, not implemented); the O-2 pre-P7 measurement; the full ST-3 / BT-3 independent oracle before P7 (the P5
replays cover bo over the whole development period but sr only for its 7 SETUP lifecycles); a tool to resolve a
verdict `conflict`; the credential rotation. **P6 stays blocked until it is explicitly authorised.**
---

## 19 · sr-0.2 / bo-0.2: dealing-range correction (owner-approved Option A, 2026-10-14)

**Problem.** P5 review of `e4712259416a8b41` and the follow-up audit found that sr-0.1 / bo-0.1 computed the 4H
dealing range from the latest confirmed 4H swings, keeping a swing after a close had consumed it. lq-0.1 §1.3 (and
sr-0.1 §3.3, bo-0.1 §8) define it from the **current** 4H structure references. Of 2,252 recorded observations, 794
(233 candidates, both modules) showed premium / discount where no range existed; 66 sr confluence items carried a
spurious `htf_*` item. No decision depended on it (record-only; no POI primary changed).

**Fix (Option A, no frozen contract changed).** `modules/common.py`:
- `structure_references(ctx, tf)`: the current references from what the modules already see, `ctx.structure_events`
  and the `liq.level` swing facts (every confirmed 1H/4H swing is one). The high reference is the latest 4H buy-side
  level with `confirmed_at ≥` the last `up` / `ambiguous` / `reset` close and pivot `≥` the last reset; the low
  mirrors it with `down`. A swing confirmed at the breaking close replaces the consumed one (the walk breaks first,
  then applies the swings confirmed at that close); a consumed swing never returns; only events and facts at or before
  `t` are read, so a forming 4H bar never consumes and a swing counts from its `confirmed_at`.
- `reference_range(ctx)`: `(high, low)` of those references, or None when either is missing or they are inverted.
- `dealing_range` (the 0.1 helper) is unchanged, so sr-0.1 / bo-0.1 still reproduce `p4_7450d0eebdb9`.
- `SweepReclaim02` / `BreakoutRetest02` differ from 0.1 only in `version` and in using `reference_range` for
  `against.dealing_range` and the POI confluence item. Rules, parameters, phases and codes are unchanged (13_… §18,
  14_… §18). `research.replay` runs 0.2 by default; `--modules 0.1` reproduces the historical run.
- `ambiguous` cannot occur with k = 2 swings (the later-confirmed reference's confirming close is beyond the other,
  which consumes it); its clearing rule is implemented and tested on a hand-written event list.

**Evidence.**
- Parity with the frozen `state/structure.py` walk (a recording copy of the loop, asserted to give `structure()`'s
  events exactly): every gated 4H close and every historical observation, 2,708 instants, 0 differences; synthetic
  series with up / down breaks, resets, unreplaced references and a same-close replacement, at each close and one
  minute before it.
- New development run **`p4_5578c0e3c26b`** (sr-0.2 + bo-0.2; ledger sha256 `bdbd888bf0e77d0dd3d3…`, equal to its
  summary). A second independent run gave a byte-identical ledger. The 0.1 run `p4_7450d0eebdb9` is untouched
  (`5c886295d56e…`).
- Old against new, all 40,412 instants: the same 1,097 hypotheses (module, direction, primary anchors, secondary
  anchors, seed phase); every lifecycle and every level identical (1,978 transitions); every record identical once
  ids are mapped and the corrected evidence removed. Evidence: exactly the audit's 794 dealing-range records and 66
  confluence items changed, all to `range: none` / no `htf_*` item (421 `against` became neutral); the same correction
  appears in 224 `held` proposals; no other evidence changed. Counts, SETUPs (sr 7, bo 38), decisions and defects (0)
  are unchanged.
- **One version-derived difference:** 1,496 assessments differ, every one an exact tie on all rank keys broken by
  the candidate id (§5.3 key 5), and ids include the version. The decision never changes; the leading candidate
  differs in 938 and the leading WAIT reason in 800. This is the engine's documented tie-break, not a strategy change;
  a version-independent tie-break would be an `eng-0.2` decision.
- Viewer: `SUPPORTED` holds both versions; `/api/candidates/*?run=` serves any run over the snapshot (newest by
  default) and the candidate panel has a run selector. Verified in headless Edge: the 0.2 run shows `range none` for
  the e4712259416a8b41 take (`add05d3e5d868630`), the 0.1 run still shows its original "premium".
- Tests: `tests/test_sentinel_dealing_range_02.py` (16); all 347 Sentinel Python tests and the 13 PHP Sentinel tests
  pass. P5 verdicts are tied to candidate ids and runs and are not transferred (none existed at the time).

---

## 20 · `eng-0.2`: the C4 conflict code on held stays (owner-approved 2026-10-15)

**Problem (P5 review of `8613d627bac76a0a`, run `p4_5578c0e3c26b`).** C4 (§14; `13_…` §5.2, §17.2) says a held
candidate reports `sr.CONFLICT_CONTEXT` and no stage is evaluated. `eng-0.1` held only `advance` proposals (§16:
"checked at each proposal"), so a held candidate whose module stayed kept the module's stage code (`sr.EMA_AGAINST`
at 15:09/15:12 for 8613d627). The documents decide for C4; §16 described the implementation, it did not amend C4.

**Change (the only core edit since the P3 freeze `b5d51c9`; `engine/engine.py`).**
- `ENGINE_VERSION = "eng-0.2"`, so every new run gets a new run directory (§8.1 "a changed engine writes a new run
  beside the old"); the `eng-0.1` runs are untouched.
- While held, a module `stay` is recorded as a stay with the manifest's `conflict_code`; its levels, conditions and
  evidence are kept. An evaluability (U) code still outranks the conflict (`13_…` §5.2 order, O-13). `end` steps pass
  as before (terminal and expiry checks). The `advance` hold path (the `held` record) is unchanged.
- Holds are still checked at each proposal in candidate order: a candidate that steps before its partner ends in the
  same instant is still held at that instant (7 such instants in development).
- Not in eng-0.2: the module-level UNEVALUABLE channel (§17) and a version-independent rank tie-break (§19). Neither
  has an approved design; both stay open owner decisions.

**Evidence: run `p4_fbb36b5102a1`** (sr-0.2 + bo-0.2, eng-0.2; ledger sha256 `232fc39cc273…`, equal to its summary),
against `p4_5578c0e3c26b` over all 40,412 instants:
- identical in order: 1,097 candidates, 1,978 transitions (states, phases, reasons, levels), 381 `held` records,
  1,029 refused seeds, 0 defects; decisions (SETUP 833, WATCH 544, WAIT 39,035), the leading candidate, ranking, rank
  keys, risk, conflicts and clusters identical at every instant;
- stays: 1,490 → 1,529 records over 116 sr candidates; at the 1,440 instants both ledgers record a stay, levels and
  evidence are identical and only the reason differs (92, all to `sr.CONFLICT_CONTEXT`); every candidate-instant
  whose reason differs (1,313) is held at its step;
- assessments: `reasons` differ at 486 instants, every one a substitution of a stage code by `sr.CONFLICT_CONTEXT`
  (the leading WAIT reason in all 486); `versions.engine` differs everywhere, as it must.
- Viewer: `ENGINES` accepts `eng-0.1` and `eng-0.2`; the run selector serves all three runs, the newest by default.
  Verdicts stay with their run: the 45 P5 verdicts belong to `p4_5578c0e3c26b` and are not transferred.
- Tests: `tests/test_sentinel_engine_c4.py` (6, fake modules), the sr E8 conflict fixture in
  `test_sentinel_modules_p4.py` (`sr.CONFLICT_CONTEXT` is no longer listed as unreached), the P3-freeze guard pins the
  eng-0.2 `engine.py` byte for byte, and the verdict guard validates every real verdict instead of requiring none.

**Owner acceptance (2026-10-15):** `p4_fbb36b5102a1` is the authoritative P5 review run; its 45 delegated verdicts
(all `correct`) are accepted (§18 "P5 close-out").

---

## 21 · `sr-0.3` (approved for implementation 2026-10-16; not authoritative)

**C4 implementation note (clarifies §14 C4; no change).**
- The module computes its full step.
- The engine records a held `advance` as `held` and passes `end` steps.
- So a module expresses a window's expiry as an `end` step (`13_…` §19.1).
- "The engine calls `step` only for terminal and expiry checks" is met in outcome: a held advance is never a
  transition.

**Scope.**
- sr-0.3 changes only `modules/sweep_reclaim/module.py`, which adds `SweepReclaim03`.
- Small integration edits: the replay module set `0.3`, which is not the default; a P6 plan *profile*, where the
  default reproduces the authoritative plan; and the viewer's supported versions.
- `engine/`, `context/`, `instrument/` and bo-0.2 are unchanged; eng-0.2 stays pinned.
- The validation record is `21_SR_0_3_FIX_PLAN.md` §8 *(never written; corrected 2026-10-17: the record is
  `22_PRE_P7_GATE_RECORDS.md` §6)*. sr-0.3 is **not** authoritative; `p4_fbb36b5102a1` stays the
  authoritative run until the owner decides S-10.

---

## 22 · `sr-0.4` (CTO decision 2026-10-17; implemented and validated, not authoritative)

- **Rules.**
  - D1 is sr-0.3's window expiry, accepted.
  - D2 is option (b): a POI group's primary is the lq-0.1 §1.8 rank evaluated once, as of the group's seed
    instant, and frozen (`13_…` §20.2).
  - The instants before the first stage-3 bar stay undefined and UNEVALUABLE, pending PO-1 … PO-3
    (`13_…` §20.3).
- **Scope.**
  - Module: `SweepReclaim04`, `poi_groups_at_seed` and `AsOf` in `modules/sweep_reclaim/module.py`. `AsOf` is a
    read-only view of the context as of an earlier instant, built from causal inputs only (facts with their
    state at `s`, structure events by `s`, ATR through the last entry closed by `s`).
  - Integration: the replay module set `0.4` and the P6 plan profile `sr-0.4`; neither is the default.
  - `engine/`, `context/`, `instrument/`, bo-0.2 and the pinned eng-0.2 are unchanged.
- **Validation:** `22_PRE_P7_GATE_RECORDS.md` §6.4. sr-0.4 is **not** authoritative; S-10 is open.

---

## 23 · `eng-0.3` (CTO approval 2026-10-17; accepted with sr-0.5 2026-10-18; not the default): three-valued conditions in rank key 4

- **Why.** A pending condition (nothing to judge yet) is neither met nor failed (`26_PENDING_CONDITIONS_SPEC_DRAFT.md`
  §5.3, option D).
- **Contract.** A step may report `conditions = (met, declared, pending)`, with `0 ≤ met`, `0 ≤ pending` and
  `met + pending ≤ declared`; `(met, declared)` means `pending = 0`. Validation lives in `engine/lifecycle.py`.
- **Rank key 4.** It becomes `(−met/declared, +failed/declared)` as exact fractions, with
  `failed = declared − met − pending`, and `(0, 0)` when there are no declared conditions. Keys 1–3 and 5 are unchanged.
  - With `pending = 0` and `declared > 0`, this orders exactly as eng-0.2.
  - One difference holds even with nothing pending, as the spec defines it: a candidate with no declared conditions
    ties with "0 of d" under eng-0.2, but ranks above it under eng-0.3, because "0 of d" has `d` failed conditions.
- **Display.** `rank_view` shows "m of d" and appends ", p pending" when `p > 0`.
- **Coexistence.**
  - `Engine(..., version)` selects the ranker; the default is **eng-0.2**.
  - Only the replay module set `0.5` runs on eng-0.3. Every earlier module set and run replays unchanged under
    eng-0.2 (`22_…` §6; `sr05_validation` AC-2).
- **Core edit and re-pin.** This is the second approved core edit since the P3 freeze, after eng-0.2. It touches
  `engine/engine.py`, `engine/rank.py`, `engine/lifecycle.py` and `engine/contracts.py` (type annotation only). The
  four files are pinned byte for byte in `tests/test_sentinel_modules_p4.py`. Every other core file must still equal
  the freeze.
