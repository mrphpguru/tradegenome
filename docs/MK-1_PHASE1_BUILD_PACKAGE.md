# TradeGenome — MSC Phase 1 Implementation-Design Package

> **Canonical for the Phase-1 build of the Market Structure Coach (design complete, no
> code).** Read before adding the execution-stamping columns, the archetype registry, the
> salience log, or the structure-event taxonomy. Assumes `MK-1_MARKET_STRUCTURE_COACH.md`,
> `MK-1_ARCHETYPE_ENGINE.md`, and `MK-1_SALIENCE_ENGINE.md` are approved.

---

## Shared principles (apply to all four specs)

- **Capture before surface.** Phase 1 builds the *substrate*; the Mirror/DEBRIEF surfaces
  that read it are Phase 2/3. These four make the data start existing.
- **Instrumentation is fire-and-forget.** Stamping and both logs follow the
  `WorkflowEventRecorder` contract: never throw into a trader action, record *after* the
  domain transaction commits, swallow + debug-log failures.
- **Stamping never mutates outcomes.** `realized_pnl` / `realized_r` stay
  orchestrator-only (load-bearing invariant). Stamping is enrichment *outside* the replay
  path, exactly like `ComputeExecutionExcursionAction`.
- **Everything carries a version**, so a config change never silently reinterprets history.
- **The `capture_id` spine.** `OptionChainCapture` is immutable global reference data, so
  every classification, event, score, and stamp is a deterministic function of
  *(capture, version)* — which is what makes all four **backfillable and auditable**.

---

## 1 · Execution Stamping Specification

**Purpose.** Record the market structure active at trade entry onto the execution, so the
Mirror can bucket outcomes by archetype later. The one Phase-1 write that **cannot be
backfilled** for trades taken before the warehouse existed — hence forced into Phase 1.

**Data model.** Additive **nullable** columns on `strategy_executions` (the excursion
precedent — set once, retryable, zero-downtime):

| Column | Type | Meaning |
|---|---|---|
| `entry_archetype` | string, null | Archetype slug active at entry (string, not FK — resilient like `market_regime`) |
| `entry_archetype_version` | string, null | Registry version that produced the label |
| `entry_support` | decimal(16,4), null | Put-wall strike at entry |
| `entry_resistance` | decimal(16,4), null | Call-wall strike at entry |
| `entry_clarity` | decimal(5,4), null | Wall concentration % (not derivable from levels) |
| `entry_dte` | smallint, null | Days to expiry at entry |
| `entry_capture_id` | FK→`option_chain_captures`, null | Exact snapshot used — provenance + recompute path |
| `entry_stamped_at` | timestamp, null | Set only on success; null = unstamped/retryable |

`entry_gap` is **not** stored (derivable: `resistance − support`). Index `entry_archetype`
for Mirror bucketing. *Considered and rejected:* a 1:1 `execution_structure_stamps` table —
rejected for consistency with the excursion/import-traceability precedent and to keep Mirror
queries single-table. Re-open if column count on `strategy_executions` becomes a real
problem.

**Lifecycle.** Fires at the **entry moment** (transition to `open`, or recorded entry time
for imported trades). Reads the `OptionChainCapture` nearest at-or-before the first leg's
`executed_at`, for the symbol's resolved underlying (`InstrumentResolver` — handles the
MK-1 §5b "contract symbol ≠ bare underlying" limitation). Idempotent enrichment action,
queued/after-commit, **outside** the lifecycle orchestrator. `entry_stamped_at` set only on
success; a `structure:stamp-executions` command retries nulls (mirrors the excursion
backfill).

**Versioning.** `entry_archetype_version` pins interpretation. The *levels*
(`support`/`resistance`/`clarity`/`dte`) are version-independent raw facts and survive
registry changes; only the archetype label is version-bound. Because `entry_capture_id` is
immutable, a registry overhaul can **re-derive the archetype from the stored capture under
the new version — no new market data** — the clean re-bucketing migration path.

**Failure modes.** No capture near fill → null, excluded from Mirror ("based on N trades
since tracking began"). Underlying resolution fails → null, retryable. Degraded capture
(`CaptureHealth` / low `leg_count`) → **skip + retry, never stamp bad structure**. Multiple
expiries → stamp the traded expiry if derivable, else nearest weekly (tactical);
`entry_capture_id` makes the choice auditable. A stamping bug must never 500 an order entry
(after-commit / queued).

**Backward compatibility.** All-nullable additive migration → existing rows untouched.
Legacy/pre-warehouse trades stay null permanently (acceptable — Mirror is forward-looking).
`market_regime` (coarse) and `entry_archetype` (fine) coexist; archetype is the finer
successor.

---

## 2 · Archetype Registry Specification

**Purpose.** Single source of truth for archetype definitions — configurable, not hardcoded
in 50 places. The classifier is a generic cascade evaluator over the registry; adding an
archetype is a registry edit, zero classifier code change.

**Data model.** Phase 1 = **code-as-config** (an `ArchetypeRegistry` returning immutable
definition objects), *not* a DB table — version-controlled, PR-reviewable, identical across
environments. DB-backed runtime editing deferred to Phase 3 (until we know the archetypes
are stable). Each definition:

| Field | Meaning |
|---|---|
| `id` | Stable slug (`compression`) — **append-only, never repurposed**; this is what gets stamped |
| `label`, `gloss` | Display |
| `order` | Cascade priority (first match wins) |
| `conditions` | Declarative predicates over named primitives (`spotPos`, `gap`, `gapTrend`, `callWallΔOI`, `putWallΔOI`, `concentration`, `dte`, `maxPainDistance`) — **data, not inline code** |
| `thresholds` | References to named tunables (resolved from a versioned thresholds config) |
| `tags` | Context tags emitted (dte-band, clarity) |
| `terminal` | The `diffuse` fallback flag |

`classify(primitives) → {id, version, tags}` is a **pure function** — deterministic,
stateless. Hysteresis (`θ_persist`) lives in the consumer (the live cockpit), never here.

**Lifecycle.** Loaded at boot (config-cache friendly). Classification at capture-time
(every 10 min) and at stamp-time (entry). Pure function of (primitives, registry version).

**Versioning.** Monotonic `version`; **any** change to conditions/thresholds/order/id-set
bumps it. Threshold tuning = minor (analytics may pool); structural change = major
(analytics must split). **Cardinal rule: `id`s are append-only, never reused for a
different meaning** — else historical stamps corrupt.

**Failure modes.** No primitives → terminal `diffuse` + reason, never throws. Overlapping
conditions → impossible by construction (ordered cascade + terminal fallback = MECE). A **CI
config-lint** asserts: exactly one terminal, strictly ordered, every referenced
primitive/threshold exists — misconfig fails the build, not runtime. Registry/stamp version
drift → analytics filters by version; unknown/retired version shown as "definition retired",
never silently rebucketed.

**Backward compatibility.** Add archetype → new id + major bump; old stamps untouched.
Remove/merge → *deprecate* (stop matching) but **retain the definition** for historical
interpretation; never hard-delete a referenced definition. Pure-function + immutable
captures = any execution re-classifiable under any version for clean re-bucketing.

---

## 3 · Salience Logging Specification

**Purpose.** Persist *why* each fact was surfaced — score + component breakdown + weights
version — so salience is a **logged model, not a truth**, analyzable later against
attention/action. The same data is the doctrine's "why surfaced" disclosure.

**Data model.** New append-only table `structure_salience_logs` (instrumentation, like
`workflow_events` — not an analytics rollup):

| Column | Type | Meaning |
|---|---|---|
| `id`, `created_at` | | |
| `underlying`, `expiry_date` | string/date | Instrument / structure |
| `capture_id` | FK | Snapshot scored |
| `subject_kind` / `subject_ref` | string | `level`/`event`/`slot` + its key (strike, event_type, slot name) |
| `salience_score` | decimal | |
| `components` | **JSON** | `{proximity, delta_oi, strength, breaking, persistence}`, each 0–1 |
| `weights_version` | string | Weight-set that produced the score |
| `why_surfaced` | string | Dominant component (the disclosure tag) |
| `archetype` / `archetype_version` | string | Structure context |
| `surfaced` | bool | Made the top-K cut, vs merely scored |
| `user_id` / `session_hash` | null | For later click/action correlation (mirrors `WorkflowEventRecorder`) |

**Volume control (this table can flood):** persist **surfaced facts only by default** (low
volume — top-K per slot), plus a config-gated sampled dump of non-surfaced scores during
explicit calibration windows.

**Lifecycle.** Written at surface-assembly time, **after** the response computes,
fire-and-forget (a salience-log failure must never break the cockpit render). Append-only;
click/action correlation is a **JOIN to `workflow_events` on `session_hash` + time**, never
a mutation. Prunable after the calibration window (~180d) — instrumentation, not a financial
record.

**Versioning.** `weights_version` pins the weight-set (compare v1 vs v2 attention curves).
Adding a 6th component = major bump; the JSON is forward-compatible (new key; old rows treat
missing as null, **not zero**). A **CI guard hashes the weights config** and asserts the
version constant changed when the weights change.

**Failure modes.** Write fail → swallowed, only calibration data lost. Volume blowup →
surfaced-only + sampling + prune. No session context → null user/session, structure-level
analysis still works. Silent weight drift → caught by the hash guard.

**Backward compatibility.** New table → zero schema impact. JSON `components` extends
without migration. Disabling logging (config flag) leaves the cockpit fully functional —
non-load-bearing. Keyed by `capture_id` + versions, survives any engine re-architecture.

---

## 4 · Structure Event Taxonomy

**Purpose.** The closed, allow-listed vocabulary of *structural change events* (Layer 0
Change Engine), mirroring `WorkflowEventRecorder::EVENTS` discipline — small, explicit,
enforced, unknown types dropped. Powers the Change feed, the archetype-transition banner,
and (Phase 3) "last N times this happened, your edge…".

**Data model.** New append-only table `structure_events` (derived market fact — **global,
no `user_id`**):

| Column | Type | Meaning |
|---|---|---|
| `id`, `created_at` | | |
| `underlying`, `expiry_date` | | |
| `capture_id` / `prev_capture_id` | FK | Snapshot + the baseline diffed against |
| `event_type` | string | **Allow-listed** (below) |
| `from_value` / `to_value` | string | Generic before/after (25000→24900; roof→compression) |
| `magnitude` | decimal | Normalized (\|ΔOI\| or points) for ordering/salience |
| `archetype` / `archetype_version` | string | Context |
| `salience_score` | decimal, null | Denormalized for feed ordering |
| `occurred_at` | datetime | The capture's `captured_at` |

**Unique `(capture_id, event_type, subject_ref)`** → idempotent on retry.

**The allowlist (factual OI verbs — pass the forbidden-vocabulary guard):**

```
structure.archetype_changed      (the banner — highest-order)
structure.resistance_migrated    structure.support_migrated
structure.resistance_covered     structure.support_covered     (OI fell at the wall)
structure.resistance_added       structure.support_added       (OI rose)
structure.compression_narrowed   structure.compression_widened
structure.pcr_shifted            structure.maxpain_migrated
```

The `event_type` slug is **mechanical/factual** (covered/added/migrated = OI movements,
never "bullish/breakout"); the *display copy* is a separate layer and is itself guard-tested.

**Lifecycle.** Emitted each 10-min snapshot by diffing current vs prev capture, **after**
the capture persists. Deterministic + idempotent (the unique constraint). Allowlist-enforced
recorder (drop unknowns, never throw, fire-and-forget). **Threshold-gated** — only past-θ
changes emit, suppressing noise. Frozen into the DEBRIEF narrative at close (Phase 3).

**Versioning.** Allowlist is a versioned constant (`STRUCTURE_EVENTS` + taxonomy version),
like the workflow allowlist. Emission thresholds are the registry's versioned thresholds.
Deterministic from (capture pair, thresholds) → a taxonomy expansion can **recompute past
events from immutable captures** without new market data.

**Failure modes.** Missing `prev_capture` → diff against actual last available + record the
gap; no baseline (first capture) → no events (the empty state). Degraded capture → skip
emission (`CaptureHealth`). Recorder failure → swallowed. Event storms → gating + unique
constraint. Unknown type → dropped.

**Backward compatibility.** New table, additive. Allowlist additive. Generic
`from/to/magnitude` absorb new types without schema change. Deterministic recomputation =
clean backfill for any taxonomy evolution. Independent of the registry + salience tables;
joined only by `capture_id` + versions.

---

## Cross-cutting sign-off notes

- **Three new tables + one column-set.** `structure_salience_logs`, `structure_events`
  (global instrumentation), the registry as code-config; the only write into user data is
  the additive `strategy_executions` stamp columns.
- **The `capture_id` spine** makes all four backfillable and auditable — the single most
  important property for surviving the taxonomy churn the archetypes will inevitably undergo.
- **Invariants honored:** orchestrator-only outcome mutation; fire-and-forget
  instrumentation; single-tenant on the user-scoped stamp (the two log tables are global
  market facts); factual taxonomy under the vocab guard; zero-downtime additive migrations.
- **Explicitly NOT in Phase 1:** the Mirror read surface, DEBRIEF, replay overlay, archetype
  analytics, the heatmap, runtime-editable registry. Phase 1 only makes the data exist.
- **Open calibration values** (need data, not a guess; all config, versioned): emission
  thresholds θ · salience weights v1 · per-archetype Mirror n-gate. None block Phase 1.
