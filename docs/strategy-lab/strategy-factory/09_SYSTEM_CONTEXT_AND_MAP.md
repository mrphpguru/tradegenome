# 09 · System Context & Context Map

> Where the Strategy Library sits, what it depends on, and — critically — what it must **not** reach
> around. C4 Level 1 (system context) + Level 2 (context map) in one doc. The dependency rules here
> are load-bearing: they keep the Library a thin catalog layer and prevent the coupling mistakes this
> codebase guards against (bypassing `AnalyticsService`, reading the warehouse directly, mutating
> shared state).

## 1 · C4 L1 — System Context

```
                         ┌───────────────────────────────────────────┐
                         │                TradeGenome                 │
                         │                                            │
   ┌────────┐  browse    │   ┌───────────────┐    Clone    ┌────────┐ │
   │ Trader │────────────┼──▶│   Strategy    │────────────▶│Strategy│ │
   │(retail │◀───────────┼───│    Library    │  (redirect) │  Lab   │ │
   │ semi-  │  study      │   │  (read-only)  │             │(author,│ │
   │  pro)  │             │   └───────┬───────┘             │backtest│ │
   └────────┘             │           │ reads               │ deploy)│ │
                          │           ▼                     └────────┘ │
                          │   the Validation engine + warehouse         │
                          └───────────────────────────────────────────┘
```

- **Actor:** the trader (single-tenant). Browses/studies the catalog; the *only* action that leaves
  the Library is **Clone**, which redirects into the Lab (ADR-001).
- **The Library owns:** the catalog surface, the content model, the capability resolver, the clone
  action. It **runs nothing** (no backtest, no deploy).
- **Downstream system:** Strategy Lab (existing) owns everything after Clone.

## 2 · C4 L2 — Context Map (dependencies)

The Library is a **sub-namespace of the Validation context** (ADR-006). Its dependencies are mostly
*intra-context* (same bounded context) plus a few *cross-context reads*.

```
                        app/Domain/Validation/Library/  (this subsystem)
                        ─────────────────────────────
    ┌──────────────────────────────┼───────────────────────────────────────┐
    │ intra-context (Validation)   │            cross-context               │
    ▼                              ▼                                        ▼
┌───────────────────────┐  ┌───────────────────────┐          ┌────────────────────────┐
│ StrategyDefinition     │  │ StrategyCoverageProbe │          │ Dataset  (warehouse)   │
│ StrategyProcess/DTOs   │  │ StrategyExpressibility│─probes──▶│ candles / coverage     │
│ StrategyThesis         │  │ (→ CapabilityProvider)│          │ (READ via probe only)  │
│ DefinitionToDraft      │  └───────────────────────┘          └────────────────────────┘
│ Narrators (Strategy/   │  ┌───────────────────────┐          ┌────────────────────────┐
│   Process)             │  │ Backtest / Capital    │          │ Workflow               │
│ LabBacktestService     │◀─│ engine (Phase B ref   │          │ WorkflowEventRecorder  │
│ (Phase B, house-side)  │  │ backtests)            │          │ (optional clone event) │
└───────────────────────┘  └───────────────────────┘          └────────────────────────┘
                                                                ┌────────────────────────┐
                                                                │ Analytics  (facade)    │
                                                                │ AnalyticsService ONLY  │
                                                                │ (user surfaces only)   │
                                                                └────────────────────────┘
                                                                ┌────────────────────────┐
                                                                │ AI sidecar (FUTURE)    │
                                                                │ V2/V3 consumer of      │
                                                                │ content + genome       │
                                                                └────────────────────────┘
```

## 3 · Dependency contracts (what the Library may call, and how)

| Dependency | Direction | Contract / allowed surface | Rule |
|---|---|---|---|
| `StrategyDefinition` / `StrategyProcess` / `StrategyThesis` | intra-context read+write | Read for catalog; write only via `CloneLibraryStrategyAction` + `StrategyThesis::record()` | Clone is the only writer (ADR-002) |
| `StrategyExpressibility` | intra-context read | Wrapped by the `systematic_single` CapabilityProvider (02 §3) | Do not re-implement expressibility |
| `StrategyCoverageProbe` | intra-context read | `probe(instrument, Granularity): ?array` — the only warehouse touch | **Never read Dataset/candles directly** |
| `DefinitionToDraft` | intra-context read | Reuse for the clone landing where the flat-ruleset wizard is the target | Prefer reuse over new copy logic |
| Narrators (`StrategyNarrator`, `ProcessNarrator`) | intra-context read | Render rules-as-prose on Detail | Reuse; no parallel narrator |
| Backtest/Capital engine + `LabBacktestService` | intra-context read | **House-side only**, for Phase-B reference backtests (`library:reference-backtest`) | Never a user-facing run button (ADR-001) |
| Dataset (warehouse) | cross-context read | **Only** through `StrategyCoverageProbe` | No direct candle/coverage queries |
| Workflow | cross-context write | `WorkflowEventRecorder` with an allowlisted `strategy.cloned_from_library` type, alias `strategy` | Must be in `EVENTS` allowlist (10 §7) |
| Analytics | cross-context read | `AnalyticsService` facade **only**, and only on *user* surfaces (e.g. a cloned strategy's own numbers post-Clone, in the Lab) | **Never bypass the facade**; the Library catalog itself shows house reference backtests, not per-user analytics |

## 4 · Anti-corruption / boundary rules (the "must nots")

These prevent the specific coupling failures this codebase is built to avoid:

1. **No direct warehouse access.** The Library learns "is there data?" *only* from
   `StrategyCoverageProbe`. It never imports Dataset readers or queries `candles`.
2. **No analytics bypass.** Any per-user metric comes from `AnalyticsService`. The catalog's own
   numbers are house `ReferenceBacktest` rows (ADR-004), not analytics queries.
3. **No engine duplication.** Expressibility, coverage, narration, backtest — all reused. The
   Library adds a *resolver* and a *catalog*, not engines (ADR-008).
4. **One writer.** The only mutation the Library performs is Clone (+ its thesis copy + optional
   workflow event). It never edits house entries or user strategies in place (ADR-002).
5. **Shared resolver.** `CapabilityResolver` is the single source of "runnable?" for both the Library
   and `StrategyLabHome` — they must not compute it independently (ADR-003; refactor in Build Order).

## 5 · Integration points summary (for the Blueprint, 12)

| Integration | Concrete surface (existing) | Used by (new) |
|---|---|---|
| Is-runnable check | `StrategyExpressibility::check()`, `StrategyProcess` validity | `SystematicSingleCapabilityProvider`, `SequentialProcessCapabilityProvider` |
| Data presence | `StrategyCoverageProbe::probe()` | `CapabilityResolver` |
| Clone landing (flat) | `DefinitionToDraft::clone()`, `lab.strategy` route | `SystematicSingleCloner` |
| Clone landing (process) | `StrategyBuilder` model + `lab.build` route | `SequentialProcessCloner` |
| Thesis copy | `StrategyThesis::record($s,$u,$data,lock:false)`, `->toData()` | `CloneLibraryStrategyAction` |
| Reference backtest | `LabBacktestService` / capital engine | `library:reference-backtest` command |
| Rules-as-prose | `StrategyNarrator`, `ProcessNarrator` | `StrategyLibraryDetail` |
| Registries home | `DomainServiceProvider::register()` (singleton registries, cf. `CandleAcquisitionRegistry`) | provider + cloner registration |

## 6 · Future context (V2/V3) — the AI sidecar

The planned Python FastAPI AI sidecar (not built) is a **consumer** of the Library's structured
content + genome + knowledge graph (06 items 1, 2, 4, 6). It is drawn here only to record that the
Library's content model is deliberately AI-ready (typed, controlled-vocab) so the sidecar attaches
later with no rearchitecture. No V1 dependency exists in either direction.
