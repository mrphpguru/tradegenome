# 02 · Execution & Capability Model — the extensibility spine

> This is the doc that makes "deploy any type, one by one" real. It generalizes the existing
> `StrategyExpressibility` check into a **per-family capability resolver** so that new strategy
> types (SMC, options multi-leg, futures spreads, event-driven) plug in without touching the
> catalog, the content model, or the UI.

## 1 · The core decoupling

```
                          catalog identity (always present, universal content — 01)
                                        │
                         family: ExecutionFamily   ← the single discriminator
                                        │
              ┌─────────────────────────┼─────────────────────────┐
              ▼                         ▼                          ▼
      CapabilityProvider          Cloner                  executable binding
      "can we run this?"     "materialize it as an       (ruleset / process_json /
       → CapabilityVerdict    editable user strategy"     leg_plan / structure_plan …)
              │
              ▼
         Capability Resolver  →  LibraryTier (Deployable | Reference | Encyclopedia)
```

A library entry declares **one** `family`. Everything family-specific — *can it run*, *how to
clone it*, *what its executable binding looks like* — is dispatched through registries keyed by
family. The catalog query, content schema, and Livewire surfaces are **family-agnostic**.

## 2 · `ExecutionFamily`

A registered id (backed enum + a config registry so families are code-as-config, like the MSC
Archetype Registry). Launch families:

| Family id | What it covers | Executable binding | Engine status today |
|---|---|---|---|
| `systematic_single` | Single-bar boolean setups (EMA/RSI/VWAP crossovers) | `ruleset` (flat DSL) | **Live** (existing engine) |
| `sequential_process` | Ordered discretionary setups w/ anchors + glossary (rejection, inside-bar, pullback) | `process_json` (`StrategyProcess`) | **Live** (`SequenceEvaluator`) |
| `structure_smc` | Smart-Money Concepts (BOS, CHoCH, order block, FVG, liquidity sweep) | `structure_plan` (TBD) → MSC primitives | **Planned** — depends on MSC Primitive Layer / Archetype Engine |
| `options_multileg` | Defined-risk & premium options (Iron Condor, Iron Fly, spreads, straddles) | `leg_plan` (TBD) → Option Strategy Lab | **Planned** — depends on options execution engine |
| `futures_spread` | Calendar / inter-commodity / basis spreads | `spread_plan` (TBD) | **Planned** |
| `event_driven` | Earnings / expiry / macro-event setups | `event_plan` (TBD) | **Planned** |

New families are **added, never migrated to** — registering a family is additive.

> **Note on `structure_smc`:** SMC is *not* a far-future guess — the MSC (Market Structure Coach)
> program is already building the primitive/archetype layer that this family will bind to. When the
> MSC engine can classify structure events, `structure_smc` becomes the first Encyclopedia→Deployable
> promotion. This doc's seam is what lets that happen without catalog rework.

## 3 · `CapabilityProvider` (per family)

The generalization of `StrategyExpressibility`. One provider per family; each answers a single
question about a concrete strategy:

```
interface CapabilityProvider
    family(): ExecutionFamily
    // Pure, no candles, no run. Mirrors StrategyExpressibility::check().
    evaluate(StrategyDefinition $s): CapabilityVerdict
```

```
CapabilityVerdict
    executable: bool          // can an engine express/run this binding at all?
    reason: ?string           // when not executable: human sentence ("needs order-block primitive")
    requires: string[]        // named platform capabilities it depends on (for diagnostics/roadmap)
```

- **`systematic_single` provider** = a thin wrapper over the existing `StrategyExpressibility`
  (indicator fns supported, operators parse, refs resolve). Zero new logic.
- **`sequential_process` provider** = "has valid `process_json` with exactly one EnterWhen + an
  Exit; all glossary terms resolve; all anchors referenced before use." (Codifies the checks
  `StrategyBuilder::save()` already performs.)
- **`structure_smc` / `options_multileg` / … providers** = **not registered yet.** Until a provider
  for a family exists, the resolver treats that family as *inexecutable by construction* → the entry
  is Encyclopedia. Shipping the provider is the single act that promotes every entry of that family.

### 3.1 The registry

```
CapabilityProviderRegistry
    register(CapabilityProvider)          // in a service provider, code-as-config
    for(ExecutionFamily): ?CapabilityProvider   // null ⇒ family unsupported ⇒ Encyclopedia
```

Launch registers exactly two providers (`systematic_single`, `sequential_process`). That is the
whole "engine supports X" surface — everything else is Encyclopedia until its provider lands.

## 4 · `CapabilityResolver` → `LibraryTier`

The single read-time decision the whole catalog leans on. Pure composition of a capability verdict
and the existing coverage probe:

```
CapabilityResolver::resolve(StrategyDefinition $s): LibraryTier
    family   = s.metadata_json.library.family
    provider = registry.for(family)

    if provider == null:                      return Encyclopedia   // no engine for this family
    verdict = provider.evaluate(s)
    if not verdict.executable:                return Encyclopedia   // engine exists, this instance can't run
    coverage = StrategyCoverageProbe.probe(instrument, granularity)
    return coverage == null ? Reference : Deployable
```

```
enum LibraryTier { Deployable, Reference, Encyclopedia }
```

This is exactly the logic `StrategyLabHome`/`StrategyDetail` already compute inline
(`$runnable = $expressible && $coverage !== null`) — lifted into one reusable resolver so the
Library and the Lab agree, and so **adding a family is a one-file change**.

### 4.1 Automatic promotion (the payoff)

Because the tier is *computed every read*, an entry moves tiers the instant the platform changes —
no data migration, no re-seed:

```
Encyclopedia ──register structure_smc provider──▶ Reference ──ingest candles──▶ Deployable
             (engine gained the family)                     (warehouse got data)
```

## 5 · Cloners (per family) — the write side

Cloning is also family-dispatched (see `03` for the action that wraps this):

```
interface StrategyCloner
    family(): ExecutionFamily
    supportsClone(): bool                          // false for not-yet-executable families
    clone(StrategyDefinition $house, User $u): StrategyDefinition   // user-owned editable copy
```

- **`systematic_single` cloner** deep-copies `ruleset` (+ thesis) into a user-owned
  `StrategyDefinition`. Reuses `DefinitionToDraft` where helpful.
- **`sequential_process` cloner** deep-copies `process_json` (+ thesis). Lands the trader in
  `StrategyBuilder` pre-loaded — the natural editor for a Process.
- **Unsupported families** register a cloner with `supportsClone() = false` (or none) ⇒ the Detail
  page shows **no clone button**, only "learn" content. There is never a clone affordance the
  platform can't honor.

`ClonerRegistry` mirrors `CapabilityProviderRegistry`. A family typically ships its provider and
cloner together.

## 6 · The executable-binding contract per family

Each family names *where* its machine-runnable definition lives on `StrategyDefinition`. Only the
first two are defined today; the rest are **named seams**, not built:

| Family | Binding column/key | Shape |
|---|---|---|
| `systematic_single` | `ruleset` | flat DSL (indicators/entry/exit) — existing |
| `sequential_process` | `process_json` | `StrategyProcess` (steps/anchors/glossary/risk) — existing |
| `structure_smc` | `metadata_json.library.structure_plan` *(future)* | references MSC primitives/archetypes |
| `options_multileg` | `position_plan` / `metadata_json.library.leg_plan` *(future)* | multi-leg construction + adjustment rules |
| `futures_spread` | `metadata_json.library.spread_plan` *(future)* | leg instruments + ratio + roll |
| `event_driven` | `metadata_json.library.event_plan` *(future)* | event trigger + entry/exit windows |

The MVP only reads/writes `ruleset` and `process_json`. Future binding shapes are specified when
their engines are designed — **the content model (`01`) does not change** to accommodate them; they
attach under `metadata_json.library.*`.

## 7 · What is built now vs. seam-only (CTO ledger)

| Element | Now | Deferred | Rationale |
|---|---|---|---|
| `ExecutionFamily` enum + registry | ✅ build | — | The discriminator everything hinges on; trivial |
| `CapabilityVerdict` / `LibraryTier` DTOs | ✅ build | — | Tiny value objects |
| `CapabilityResolver` | ✅ build | — | Replaces inline logic; one source of truth |
| `systematic_single` + `sequential_process` providers | ✅ build | — | Wrap existing checks; needed for the launch 12 |
| Their two cloners | ✅ build | — | The actual clone path (03) |
| `structure_smc` / `options_multileg` / `futures_spread` / `event_driven` providers & cloners | — | ⏸ defer | **Justified deferral** — their engines don't exist. Building empty providers now adds surface with no capability. The *registry seam* is what we build; concrete providers land with their engines |
| Future binding shapes (`leg_plan`, `structure_plan`…) | — | ⏸ defer | Specified with the owning engine's design |

This is the seam-first discipline the house doctrine already mandates (cf. the market-data
"provider interface before warehouse" rule): **build the interface now, the implementations as
they earn their way in.**

## 8 · Invariants

1. **Tier is always computed, never stored.** No `tier` column. Prevents stale "Deployable" claims.
2. **No clone affordance without a supporting cloner.** The UI derives the button from
   `ClonerRegistry.for(family)?.supportsClone()`, not from authored content.
3. **A missing provider ⇒ Encyclopedia, never an error.** An entry of an unknown/unsupported family
   always renders as learn-only; it never breaks the catalog.
4. **The Lab and the Library share the resolver.** `StrategyLabHome` should migrate its inline
   `expressible && coverage` logic onto `CapabilityResolver` so the two surfaces can never disagree.
