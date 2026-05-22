# TradeGenome — Canonical Scenarios

> Per-scenario behavioral catalog for the SD-1 seed layer.
> Companion to `docs/SEED_LAYER.md` (architecture). This document is
> the analytical truth contract for each scenario — what it intends
> to express, what invariants must hold, and which analytics surfaces
> consume it.

Sprint 1 ships **one behavioral scenario** plus the persona scaffolding
for four more (no trading data yet for the others). Sprint 2 will fill
those out plus the composite + legacy fixtures.

## Scenario index

| Scenario id | Persona | Sprint | Status |
|---|---|---|---|
| `averaging_loser` | Carol | 1 | shipped |
| `disciplined_scaler` | Alice | 2 | shipped |
| `oversized_position` | Carol | 2 | shipped |
| `strategy_evolution` | Eve | 2 | shipped |
| `legacy_clean_trader` | LegacyCleanTrader (system) | 2 | shipped |
| `legacy_anomalous_trader` | LegacyAnomalousTrader (system) | 2 | shipped |
| `revenge_reentry` | Bob | SD-1b | deferred |
| `early_exit_fearful` | Dave | SD-1b | deferred |

## 1. `averaging_loser` — Carol

### Purpose

Encodes the "adds size into open losers" pattern as a stable analytical
substrate. Drives the `AveragedLoser` mechanical signal, the
`PositionManagement` category, the discipline-score cohort split on
review surfaces, and (in AN-2) the per-execution and per-strategy
insight cards that reference position-management evidence.

### Persona

Carol — averaging loser. Email `carol@tradegenome.test`.

### Narrative

Four closed long trades on Indian index futures (Nifty / Bank Nifty)
spread across the 30 days preceding the `DeterministicClock` anchor.
Each trade follows the same pattern:

1. Plan a long pullback entry with a 100-point hard stop.
2. Take an initial `Entry` leg of full plan size at the planned price.
3. As price moves against the position, take a `ScaleIn` leg at a
   worse price (≈40-90 points below the original entry) of equal size.
   This is the rule-breaking moment.
4. Exit at a further-deteriorated price for a net loss across the
   averaged position.

Carol then:

- Writes a journal entry with `confidence_rating=4`, `emotion_before=confident`,
  `emotion_after=frustrated`, and a mistake note that names the
  averaging-in behavior.
- Submits an execution review with `followed_plan=no`,
  `discipline_score=2`, `dominant_emotion=frustrated`,
  `biggest_mistake_type=sizing`, and an explicit lesson.

Three workflow events (`execution.opened`, `execution.closed`,
`review.submitted`) accompany each trade so workflow-friction analytics
have realistic timing data.

### Intentional behaviors

- Every trade has **at least one `ScaleIn` leg at a worse price than the
  initial entry** (so the `mechanical.averaged_loser.v1` rule is
  satisfied).
- Every trade is **closed at a loss** (so cohort splits on outcome
  reflect the persona's archetype).
- Every review is **submitted on the same day**, ~2 hours after close,
  so workflow rhythm is realistic.

### Expected signals

```
[
    { type: averaged_loser, min_count: 4 }
]
```

Status `detected`, tier `mechanical`, source `trade_legs`, severity
`medium`, confidence `0.95`. Evidence object matches the shape produced
by `AveragedLoserRule::detect()`.

### Expected metrics

```
closed_executions                    ~ 4
losing_executions                    ~ 4
review_versions_with_low_discipline  ~ 4
```

Sample-size suppression (`min_sample_size`) for any cohort split that
slices Carol's data should still report — n=4 is at or above the
sufficient threshold for behavior reports.

### Analytics surfaces consuming this

- `executionBehavior` — counted in closed/losing aggregates.
- `signalCorrelation` — the `averaged_loser` row is the matching cohort.
- `cognitionMismatch` — discipline-score / followed-plan splits include
  these reviews on the "no" side.
- `workflowFriction` — `review.submitted` cadence + open→close timing.

### Insight surfaces consuming this

- Per-execution insight cards reference the `averaged_loser` signal as
  position-management evidence.
- Per-strategy cards (where Carol has only one strategy version) show
  a single-version state — no cross-version comparison.

### Forbidden vocabulary check

All copy seeded by this scenario uses descriptive language only. No
`bad`, `should`, `aggressive`, `disciplined` (as a trait), `tend`,
`habit`, `because`, or causal phrasing. The mistake note names the
behavior (`Added size when thesis was already breaking down`) without
attributing motive or trait.

---

## 2. `disciplined_scaler` — Alice

### Purpose

Counterweight to `averaging_loser`. Encodes "adds only on confirmation"
as the disciplined-archetype analytical substrate. Drives the
`ScaledWinner` signal, the `PositionManagement` category from the
positive side, and the high-discipline cohort in cognition-mismatch
reports.

### Persona

Alice — patient scaler. Email `alice@tradegenome.test`.

### Narrative

Four closed long trades on Indian index futures across the 30 days
preceding the anchor. Each trade:

1. Plan a long pullback entry with an 80-point hard stop.
2. Initial `Entry` leg at the planned price.
3. After price moves +50-80 points in favor, a `ScaleIn` leg at the
   improved price (favorable vs. previous average entry).
4. `Exit` at trail target for a net profit across the scaled position.
5. Journal entry, review (`discipline_score=5`, `followed_plan=yes`,
   `would_repeat=yes`, `mistake_type=none`, `strength_type=patience`).
6. One `ExecutionEvidence` row per trade, rotating across the three
   asset-pack slugs (`chart-1`, `chart-2`, `setup-a`), category `setup`.

### Intentional behaviors

- Every trade has a `ScaleIn` leg priced **more favorably than the
  initial entry** (so `mechanical.scaled_winner.v1` fires, not
  `averaged_loser`).
- Every trade closes at a **profit**.
- Every review has `discipline_score ≥ 4`.
- Every trade has at least one evidence attachment.

### Expected signals

```
[ { type: scaled_winner, min_count: 4 } ]
```

Status `detected`, tier `mechanical`, severity `info`, confidence
`0.95`, source `trade_legs`.

### Expected metrics

```
closed_executions                     ~ 4
winning_executions                    ~ 4
review_versions_with_high_discipline  ~ 4
evidence_rows                         ~ 4
```

### Analytics + insight surfaces consuming this

- `executionBehavior` — all 4 in winning cohort.
- `signalCorrelation` — `scaled_winner` matching cohort populates.
- `cognitionMismatch` — `discipline_score ≥ 4` and `followed_plan=yes`
  splits include these reviews.
- Per-execution insight cards — evidence renders in the workspace view.

---

## 3. `oversized_position` — Carol's secondary scenario

### Purpose

Encodes "plan-violating size" as a separate signal track from
averaging. Drives `OversizedPosition` signals and the
`RiskManagement` category. Important: this is Carol's **second**
scenario — she ends up with 8 closed executions total (4 from each
scenario), each scenario producing one signal type.

### Persona

Carol (shared with `averaging_loser`).

### Narrative

Four closed long trades on MCX gold across days [-26, -4] from anchor.
Each trade:

1. `planned_quantity = 1` (the trader's documented plan).
2. Single `Entry` leg with `quantity ∈ {2.0, 2.5, 3.0}` — 2.0x to 3.0x
   plan size.
3. `Exit` after ~90 minutes (3 winners, 1 loser by construction —
   conviction trades sometimes work, which is why the habit persists).
4. Journal entry (confidence_rating=5 before, anxious after).
5. Review (`discipline_score=2`, `biggest_mistake_type=sizing`,
   `followed_plan=no`).

### Intentional behaviors

- `actual_quantity > planned_quantity` for every trade (rule fires).
- Oversize ratio ≥ 2.0 on every trade → severity `high` per the rule.
- 3 winners, 1 loser — proves the rule doesn't depend on outcome.

### Expected signals

```
[ { type: oversized_position, min_count: 4 } ]
```

Severity `high` (ratio ≥ 1.5), tier `mechanical`, source
`execution_metrics`, confidence `0.99`.

### Expected metrics

```
closed_executions       ~ 4
oversize_ratio_min      ~ 2.0
sizing_mistake_reviews  ~ 4
```

### Analytics + insight surfaces

- `executionBehavior` — sample contributes to Carol's total.
- `signalCorrelation` — `oversized_position` matching cohort.
- `cognitionMismatch` — `biggest_mistake_type=sizing` filter splits.
- Per-execution insight cards reference the oversize evidence.

---

## 4. `strategy_evolution` — Eve

### Purpose

The substrate for `strategyEvolution` report — proves that AN-1 can
detect and rank version-over-version improvement when the data
supports it. Also exercises the `forStrategyVersion` Period helper.

### Persona

Eve — strategy evolver. Email `eve@tradegenome.test`.

### Narrative

One strategy (`Range Mean Reversion`) with three versions across 90
days from anchor:

| Version | Effective from | Closed trades | Wins | Losses | Construction |
|---|---|---|---|---|---|
| v1 | anchor − 90d | 5 | 3 | 2 | Baseline. Mixed results, expectancy ~ +$160/trade. |
| v2 | anchor − 60d | 4 | 3 | 1 | Adds volume-divergence filter. Expectancy ~ +$900/trade. |
| v3 | anchor − 30d | 5 | 5 | 0 | Adds rejection-wick confirmation. Expectancy ~ +$1980/trade. |

Total: **14 closed executions**. Only v3 is active.

### Intentional behaviors

- Strategy has **exactly 3** `strategy_versions` rows.
- Each version's `effective_from` is a deterministic anchor offset.
- Expectancy (mean realized_pnl per closed trade) is **monotonically
  increasing v1 < v2 < v3** by construction. The verifier checks this
  directly.
- v3 has `is_active=true`; v1 and v2 have `is_active=false`.

### Expected signals

None — this scenario does not produce behavioral signals. It's a pure
strategy-evolution substrate.

### Expected metrics

```
strategy_versions          == 3
closed_executions_total    ~ 14
expectancy_monotonic       v1 < v2 < v3
```

### Analytics + insight surfaces

- `strategyEvolution` report — primary consumer. Each version's row
  shows expectancy / win-rate / discipline distinct from the others.
- Strategy-evolution insight card — uses the monotonic progression to
  surface "version v3 is the trader's current best version" cohort
  framing (descriptive, not causal).

---

## 5. `legacy_clean_trader` — system fixture

### Purpose

Substrate for Phase 5 migration testing — a user whose legacy `trades`
rows migrate cleanly to the modern execution schema without triggering
the anomaly halt.

### Persona

Legacy Clean Trader (system). Email `legacy-clean-trader@tradegenome.test`.

### Narrative

Five legacy `trades` rows on NSE / MCX across days [-60, -31] from
anchor. Each row:

- Consistent `side` / pnl sign (buy with exit > entry produces
  positive pnl; sell with exit < entry also positive).
- `status = closed` with complete `opened_at` AND `closed_at`.
- `exit_price` set; `quantity` non-zero.
- Mix of profitable and losing trades — outcomes are realistic, not
  rigged.

No modern `strategy_executions` rows. No behavioral signals. No
reviews. Pure flat-log substrate.

### Intentional behaviors

- 5 legacy trades total.
- 0 modern executions.
- 0 anomalies (`payload.anomaly = null` on every provenance row).

### Phase 5 surfaces consuming this

- `LegacyStrategyProvisioner` should create one strategy + one version
  for this user.
- The dry-run migration plan should report this user as ready.
- The migration anomaly detector (5b) should return zero anomalies.

---

## 6. `legacy_anomalous_trader` — system fixture

### Purpose

Substrate for Phase 5 **anomaly halting**. Each row violates one
migration invariant on purpose, so the migrator's anomaly detector
can be exercised against a known truth set.

### Persona

Legacy Anomalous Trader (system). Email `legacy-anomalous-trader@tradegenome.test`.

### Narrative

Five legacy trades, each tagged with the specific invariant it breaks:

| # | Anomaly key | Encoding |
|---|---|---|
| 1 | `direction_pnl_mismatch` | Buy with exit > entry (price moved favorably) but `pnl` column negative |
| 2 | `status_open_with_exit_price` | `status=open` yet `exit_price` is set |
| 3 | `zero_quantity` | `quantity=0`, otherwise normal closed trade |
| 4 | `closed_without_closed_at_timestamp` | `status=closed`, `exit_price` set, but `closed_at IS NULL` |
| 5 | `closed_without_exit_price` | `status=closed` but `exit_price IS NULL` |

The anomaly key for each is persisted in `seed_provenance.payload.anomaly`,
so test code can find them by tag.

### Intentional behaviors

- 5 legacy trades, all anomalous.
- Provenance payload carries the anomaly identifier on every row.
- Distinct anomaly types so each rule branch in the migrator's
  anomaly detector has a hit.

### Phase 5 surfaces consuming this

- The anomaly detector (5b) should return 5 distinct anomaly findings.
- The dry-run migration plan should refuse to mark this user as
  migration-ready.

---

## 7-8. Deferred to SD-1b

- `revenge_reentry` (Bob) — closed loss followed within 30 minutes by
  a same-symbol re-entry. Will drive a `revenge_reentry` signal
  (currently the enum case exists but no rule emits it).
- `early_exit_fearful` (Dave) — exits well before target on winners,
  producing `early_exit` and `fear` signals.

Both personas exist in the registry (so smoke-checks can verify the
empty-cohort case behaves correctly), but their scenarios are not
implemented yet.
