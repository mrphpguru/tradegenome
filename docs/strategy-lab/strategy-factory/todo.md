STATUS: ✅ DONE (2026-07-04). Sequential clones now redirect to `lab.build?strategy=<id>`; the
Builder opens hydrated from `process_json` (inverse-of-save: `loadStrategy()` + `unmap*` helpers,
each mirroring one `map*` in save), edits update the same row in place (no duplicate), and thesis
edits replace an unlocked thesis / leave a locked one untouched. New-strategy behaviour unchanged.
Tests: StrategyBuilderTest 11 (incl. round-trip identity), StrategyLibraryTest 39 — 50 green.

--- original spec below ---

Implement the Builder Edit-Hydration Deep Link described in the architecture.

Goal

After cloning a Sequential Process strategy from the Strategy Library, the user should land directly inside the Strategy Builder with the cloned process fully hydrated and ready for editing.

Current behavior

Library
→ Clone
→ Strategy Detail

Desired behavior

Library
→ Clone
→ Strategy Builder
→ Existing strategy loaded
→ User can immediately edit

Requirements

1. Do NOT create a second hydration implementation.

The builder already knows how to SAVE a process.

Implement the inverse of that save path so the Builder can reconstruct its internal state from an existing StrategyDefinition.

2. The Builder must become capable of opening an existing Sequential Process strategy.

Use the existing process_json as the source of truth.

Do not duplicate business logic.

3. The hydration must reconstruct every builder element:

- steps
- groups
- anchors
- glossary references
- risk blocks
- entry blocks
- exit blocks
- ordering
- metadata

The resulting Builder state should be identical to the state that originally produced process_json.

4. After CloneLibraryStrategyAction completes,

instead of redirecting to the Detail page,

redirect directly into the Builder edit route.

The Builder should receive the cloned strategy id.

5. The Builder should automatically load the strategy during mount().

No additional user action.

No "Load" button.

No second click.

6. Existing "New Strategy" behavior must remain unchanged.

Builder should support two modes:

Mode A

New strategy

↓

Empty Builder

Mode B

Existing strategy

↓

Hydrate Builder from process_json

7. Reuse existing parsing logic wherever possible.

Avoid implementing parallel serializers/deserializers.

The hydration should be the inverse of the existing save pipeline.

8. Preserve all existing tests.

Add tests covering:

- clone redirects to Builder
- builder hydrates cloned strategy
- hydrated builder equals original process
- editing after hydration works normally
- saving hydrated strategy preserves correctness

Acceptance Criteria

- User clicks Clone.
- Builder opens automatically.
- All process blocks appear exactly as authored.
- User can immediately continue editing.
- No manual "Edit" step.
- No duplicated business logic.
- All tests pass.

This feature completes the Clone → Builder workflow envisioned in the frozen Strategy Library architecture.