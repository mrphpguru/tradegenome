# Mode A — Strategy Validation Lab

Mode A design approved.

Before implementing the full BacktestEngine, an intermediate milestone was
added:

## Phase A2 — Signal Explorer · **SHIPPED** (commit `24402cb`, 2026-06-13)

**Goal:** validate the Strategy DSL and IndicatorEngine before any trade
simulation — no trades, no PnL, no capital.

The original brief (count entry signals over real candles and present
architecture / tests / performance / signal statistics) is delivered. The
review gate before the StrategyEvaluator is now **open** — see the bottom of
this doc.

---

### What shipped

**1. IndicatorEngine** — `app/Domain/Validation/Indicators/IndicatorEngine.php`

Pure, deterministic. Returns arrays index-aligned to the bars, `null` during
warmup (a strategy can't act before an indicator is valid — EMA50 needs 50
bars). One `compute(IndicatorSpec, Bar[])` entry point dispatching on `fn`:

| Indicator | Notes |
|---|---|
| `ema` | SMA-seeded, `k = 2/(period+1)` |
| `sma` | trailing window mean |
| `rsi` | Wilder smoothing; `avgLoss == 0 → 100` |
| `vwap` | **session-anchored** — resets each calendar day (intraday correctness), typical price `(H+L+C)/3` weighted by volume |
| `atr` | Wilder smoothing over true range |

**2. Strategy DSL** — `app/Domain/Validation/Strategy/`

Parses `strategy_definitions.ruleset` (JSON) into typed structures. Phase A2
parses the **indicators + entry tree only**; exits are a later phase.

- `IndicatorSpec` — name / fn / input field / period
- `Comparison` — left ref, `Operator`, right (series ref **or** numeric literal)
- `ConditionGroup` — `all` / `any`, nestable
- `RulesetParser` — ruleset → indicator specs + entry `ConditionGroup`
- `ConditionEvaluator` — evaluates the tree at a single bar index. Null-safe
  (either side null during warmup → false, so a strategy can't fire before its
  indicators are valid). `crosses_above` / `crosses_below` look back one bar.

**3. SignalExplorer** — `app/Domain/Validation/Services/SignalExplorer.php`

Evaluates **ENTRY conditions only** and reports the signal stream. A "signal"
is a fresh entry trigger — the bar where the entry condition becomes true after
being false (a `false→true` edge), **not** every bar it holds. Pure (no I/O):
the command reads candles and passes them in. Produces a `SignalReport` DTO:
strategy, instrument, window, bars scanned, signal count, signals/month,
first/last signal, full signal timestamps.

**4. `strategy:signals` command** —
`app/Console/Commands/StrategySignalsCommand.php`

Gateway I/O lives here only — reads candles via `DatasetGateway` (SSOT) and
hands them to the pure `SignalExplorer`. MCX futures resolve to the front
contract; everything else is the raw instrument.

```
php artisan strategy:signals "EMA Triple Trend" \
    --instrument=NIFTY --from=2025-01-01 --to=2025-12-31 --granularity=m1
```

---

### Architecture

```
strategy:signals (command — DatasetGateway I/O only)
        │  Bar[]
        ▼
SignalExplorer (pure)
    ├── RulesetParser ──► IndicatorSpec[] + entry ConditionGroup
    ├── IndicatorEngine ─► series map (name → float|null[], index-aligned)
    └── ConditionEvaluator ─► per-bar boolean ──► false→true edges = signals
        │
        ▼
   SignalReport (DTO)
```

Boundary discipline: indicators / parser / evaluator / explorer are all pure
and unit-tested on in-memory `Bar[]`; the command is the only thing that
touches the gateway. This is the same seam the StrategyEvaluator will plug
into — it adds trade simulation downstream of the entry edges, nothing
upstream changes.

### Tests

**51 Validation tests green.**

- `tests/Unit/Domain/Validation/IndicatorEngineTest.php` — EMA/SMA/RSI/VWAP/ATR
  values + warmup-null behavior + session reset.
- `tests/Unit/Domain/Validation/SignalExplorerTest.php` — edge counting (holds
  ≠ re-fire), density math, first/last, empty window.

### Performance

Live on **real NIFTY 1-min candles, 7,500 bars**: full scan (5 indicator
series + per-bar entry-tree evaluation) in **43.9 ms**. Linear in bars; no
per-bar allocation hot spots.

### Signal statistics (real NIFTY data)

```
Strategy:        EMA Triple Trend
Instrument:      NIFTY
Bars scanned:    7,500   (1-min)
Signals:         577     (fresh entry edges)
Signals / day:   ~29
```

Sanity-checks out: a triple-EMA trend entry on 1-min firing ~29×/day is in the
plausible band for an intraday trend trigger (not firing every bar, not silent).

---

## Review gate — before `StrategyEvaluator`

Phase A2 stops here by design. **No trades. No PnL. No capital simulation.**

The DSL + IndicatorEngine are now validated against real data, so the next
phase (`StrategyEvaluator` → trade simulation → backtest) is unblocked
**pending review** of the above. Open questions to settle before that phase:

- Exit-rule DSL (parser currently handles entry only).
- Fill model / slippage assumptions for simulation.
- Position sizing + capital model.
