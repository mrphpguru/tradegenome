# 03 · The Clone Bridge

> The one meaningful new write path. Everything before it is read-only catalog; everything after it
> is the existing Strategy Lab. Clone is the hand-off.

## 1 · Contract

```
CloneLibraryStrategyAction::execute(StrategyDefinition $house, User $user): StrategyDefinition
```

Preconditions (all enforced, fail closed):
- `$house.created_by === null` — you may only clone a house/global entry (never another user's).
- The entry's family has a registered `StrategyCloner` with `supportsClone() === true`
  (`02` §5). Encyclopedia-tier entries have no cloner ⇒ the action is never reachable from the UI
  and rejects if called.
- Standard single-tenant scoping: the created copy is owned by `$user`.

Postcondition: a new **user-owned, editable** `StrategyDefinition` that backtests identically to the
house entry (same binding), carrying provenance and a copy of the pre-registered thesis, with the
trader redirected into the appropriate Lab editor.

## 2 · What gets copied (per family, via the cloner)

| Field | Copied? | Notes |
|---|---|---|
| `ruleset` | ✅ (systematic) | deep copy |
| `process_json` | ✅ (sequential) | deep copy |
| `position_plan` | ✅ | deep copy |
| `metadata_json.library` | ⚠️ partial | keep `thesis`/`claim`/`overview` as a starting reference; strip house-only provenance (`authored_by`, `research_sources`, `last_reviewed`) |
| `StrategyThesis` | ✅ new record | `StrategyThesis::record($clone, $user, <copied thesis data>)` so the clone gets its own Thesis-vs-Reality verdict |
| `name` | transformed | `"EMA Pullback"` → `"My EMA Pullback"` (deduped per user) |
| `created_by` | set | `$user.id` |
| `influencer_id` | null | user-authored now |
| `status` | reset | → `Encoded` (has rules) or `Draft` (encyclopedia — but those can't clone) |
| `cloned_from_id` | set | `$house.id` — provenance (the only new column) |

The thesis copy matters: a cloned strategy that skipped pre-registration would bypass the Pillar-3
spine (pre-register hypothesis → confront with evidence). The clone **inherits** the house thesis as
its starting hypothesis; the trader may adjust it in the Lab before locking.

## 3 · Provenance

Single additive migration:

```
strategy_definitions.cloned_from_id  BIGINT UNSIGNED NULL
    FK → strategy_definitions.id  ON DELETE SET NULL
    INDEX (cloned_from_id)
```

Uses:
- Detail/Lab can show *"Cloned from **EMA Pullback** (Library)"* with a back-link.
- Enables future "N traders started from this strategy" *(computed, not authored — post-PMF)*.
- `ON DELETE SET NULL` so retiring a house entry never orphans user strategies.

No reverse denormalized counter is stored (derive-on-read if ever needed).

## 4 · Reusing what exists

- **`DefinitionToDraft`** already converts a `StrategyDefinition` into the wizard/builder's editable
  draft shape. The sequential cloner leans on it to drop the trader straight into `StrategyBuilder`
  pre-loaded with the cloned Process.
- **`StrategyBuilder::save()`** already demonstrates the create-definition + record-thesis sequence;
  the cloner performs the same two writes with copied data instead of form input.
- **`StrategyThesis::record()`** is the existing thesis writer — reused verbatim.

The cloner is therefore *assembly of existing writers*, not new persistence logic.

## 5 · The hand-off (redirect target by family)

| Family | Lands on | Why |
|---|---|---|
| `sequential_process` | `StrategyBuilder` (`/admin/lab/strategies/build`) pre-loaded | the Process is edited on the sequence canvas |
| `systematic_single` | `StrategyDetail` (`lab.strategy`) definition tab | flat rulesets are edited via the rules editor / advanced editor |

Both then expose the existing Backtest / Verdict / Forward tabs unchanged. **The Library's
responsibility ends at the redirect** (per the brief: "everything ends once the user clicks Clone").

## 6 · Idempotency & edge cases

- **Re-clone** is allowed and produces a *new* copy each time (traders legitimately fork variants);
  name-dedup appends a numeric suffix (`My EMA Pullback 2`). No unique constraint on clones.
- **Reference-tier clone** (expressible, no data): permitted — the clone lands in the Lab's existing
  "awaiting data" state, exactly as a user-authored data-gapped strategy does today. No special case.
- **Encyclopedia-tier**: no cloner ⇒ the action is unreachable; the Detail page shows learn-only
  content and a "not yet runnable in Lab" note (`05`).
- **House entry retired after cloning**: `cloned_from_id` nulls; the user's copy is fully
  independent and unaffected.

## 7 · Workflow event (audit)

Emitting a `strategy.cloned_from_library` workflow event (subject alias `strategy`, context =
`{from: house.id, family}`) is **optional and gated on the existing allowlist**
(`WorkflowEventRecorder::EVENTS`). If added, it must be registered in that constant per the house
invariant. Recommended (cheap, and it makes the Library→Lab funnel measurable) but not required for
the MVP.
