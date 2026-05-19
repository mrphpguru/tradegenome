We are now implementing:

Phase SD-1 — Canonical Behavioral Scenario Seeds

This is NOT demo/faker data.

TradeGenome seed architecture is now becoming a deterministic analytical verification substrate.

The purpose of SD-1 is to provide:

* replay-safe behavioral fixtures
* analytics verification fixtures
* insight-generation validation
* migration/reconciliation test fixtures
* workflow cognition fixtures
* future AI grounding datasets

Core principle:

The same seed run must always produce:

* identical analytics
* identical workflow timing
* identical insights
* identical cognition surfaces

No unstable randomness.

---

## IMPLEMENTATION DECISIONS

1. PERSONAS

Ship 5 canonical personas:

* Alice — disciplined scaler
* Bob — revenge re-entry
* Carol — averaging loser
* Dave — fearful early exit
* Eve — strategy evolver

Each persona must represent a distinct behavioral archetype.

---

2. INITIAL SCENARIOS

Initial SD-1 ship includes:

Behavioral:

* DisciplinedScalerScenario
* AveragingLoserScenario
* OversizedPositionScenario
* StrategyEvolutionScenario

Composite:

* GoldenAnalyticalSet

Additional scenarios deferred to SD-1b.

---

3. DETERMINISTIC CLOCK

Use fixed anchor:

2026-05-15 09:00:00 Asia/Kolkata

NEVER use:

* now()
* rand()
* fake()
* Str::random()

inside SD-1 domain logic.

All time generation must flow through:

DeterministicClock

Must support:

* sessionOpen()
* sessionClose()
* nextTradingDay()
* dayOffsetAt()
* weekend skipping
* deterministic offsets

CLI may optionally override anchor date for demos.

---

4. SIGNAL GENERATION

Default behavior:

Signals are seeded directly via DB writes.

Reason:
Canonical fixtures must remain stable even while detector heuristics evolve.

However:
Architecture MUST support optional detector execution later.

Example:
->runDetectors()

Scenarios needing replay/detector validation may opt into that explicitly.

---

5. REPLAY BEHAVIOR

Default:
NO replay after seed creation.

Scenarios persist directly.

However:
Support optional replay validation mode later.

Example:
Scenario::withReplayVerification()

---

6. EVIDENCE FILES

DO NOT use broken placeholder paths.

Instead:
Seed a tiny deterministic reusable evidence asset pack.

Example:
storage/app/seed-evidence/

* chart-1.png
* chart-2.png
* setup-a.png

These may be reused across scenarios.

Purpose:

* browser UX realism
* workflow validation
* AI grounding preparation
* screenshot surface testing

---

7. PROVENANCE TRACKING

Every seeded entity should contain provenance metadata.

Need:

* seed_source
* seed_persona
* seed_scenario
* seed_version

Can live in metadata JSON initially.

This is important for:

* debugging
* analytics segmentation
* future AI training filters
* cleanup tooling

---

8. DETERMINISTIC UUIDS

Use deterministic UUID generation.

Example:

DeterministicUuid::from(
scenario: 'AVERAGING_LOSER',
entity: 'execution',
ordinal: 4
)

Avoid unstable UUID generation where possible.

---

9. SCENARIO METADATA CONTRACT

Every scenario should expose metadata.

Need:

* id()
* description()
* expectedSignals()
* expectedMetrics()
* tags()

This metadata will later power:

* verification tooling
* AI evaluation harnesses
* scenario introspection
* analytics regression reporting

---

10. LEGACY MIGRATION FIXTURES

SD-1 MUST include:

* LegacyTradeFixture
* LegacyCleanTraderScenario
* LegacyAnomalousTraderScenario

These will become the analytical substrate for:
Phase 5 migration/reconciliation testing.

Need realistic anomalies:

* orphan legs
* pnl inconsistencies
* missing exits
* timestamp gaps
* malformed lifecycle states

---

11. SEEDER INTEGRATION

Golden seeds are opt-in only.

Do NOT wire SD-1 into DatabaseSeeder by default.

Provide explicit commands:

php artisan seed:golden-set
php artisan seed:scenario
php artisan seed:list

---

12. DOCUMENTATION

Create:

docs/SEED_LAYER.md

Also create:

docs/CANONICAL_SCENARIOS.md

CANONICAL_SCENARIOS.md should document:

* scenario purpose
* intentional behaviors
* expected insights
* expected metrics

---

13. VERIFICATION TOOLING

Add:

php artisan seed:verify-golden

This should validate:

* signal counts
* workflow events
* analytics invariants
* strategy version counts
* replay integrity expectations

This will later become a CI gate.

---

14. IMPLEMENTATION PRIORITY

SPRINT 1:

* DeterministicClock
* deterministic UUID support
* base fixture builders
* provenance metadata support
* CanonicalScenario contract
* AveragingLoserScenario
* minimal GoldenAnalyticalSet
* CLI scaffolding
* verification tests
* SEED_LAYER.md

SPRINT 2:

* StrategyEvolutionScenario
* OversizedPositionScenario
* replay validation mode
* legacy migration fixtures
* evidence asset pack
* analytics snapshot testing

---

IMPORTANT IMPLEMENTATION PRINCIPLES

1. Scenarios are analytical truth fixtures.

NOT demo rows.

2. Builders must be composable and explicit.

3. Scenarios must be deterministic and replay-safe.

4. Analytics regression stability matters more than realism randomness.

5. Workflow timing realism matters:

* review lag
* journaling delay
* execution spacing
* strategy evolution timing

6. Architecture should prepare for future:

* AI evaluation harnesses
* cognition scoring
* replay simulation
* analytical regression locking

Proceed with implementation incrementally.
Start with Sprint 1 only.
