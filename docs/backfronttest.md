# Mode A — BacktestEngine

StrategyEvaluator approved. This phase (a) removed the superseded strategy
architecture so there is **one** Strategy DSL path, and (b) built the
**BacktestEngine**: a completed-trade stream → realized `TradeOutcome` stream.

**Status: SHIPPED — stop here, review before the CapitalSimulator.**

Per-trade delivered exactly as briefed: entry price, exit price, **return %**,
**MFE**, **MAE**, holding bars. Deliberately **not** built: profit factor, win
rate, expectancy, equity curve, capital growth, brokerage, taxes,
CapitalSimulator, forward testing, UI.

---

## 0. Superseded architecture removed (single DSL path)

The old, never-wired strategy design (predating Phase A2) is deleted now that
the `Strategy/` DSL is the only path. Removed (each was referenced only by one
unit test, never by app code or the container):

- `Contracts/StrategyEvaluator` (returned `Signal[]` over a `ValueObjects\Ruleset`)
- `ValueObjects/{Ruleset, Condition, ExitRule, RiskModel, Signal}`
- `Enums/SignalKind` (used only by the deleted `Signal`)

`ValueObjectsTest` trimmed to drop the `Ruleset` case; its `CallSpec` and
`TradeResult` cases stay (those VOs remain in use by the Mode-B / metrics
layer). **Kept and unaffected:** `ValueObjects\{CallSpec, SupportedInstruments,
TradeResult}` and the whole Mode-B call-scoring path.

**The one Strategy DSL path** is now unambiguous:

```
strategy_definitions.ruleset (JSON)
  → RulesetParser → IndicatorSpec[] · entry ConditionGroup · ExitSpec · Direction
  → IndicatorEngine (series) + ConditionEvaluator (per-bar)
  → SignalExplorer (A2: entry edges) | StrategyEvaluator (trade events) | BacktestEngine (outcomes)
```

---

## 1. Architecture

The BacktestEngine sits one step past the StrategyEvaluator and is pure; I/O
stays in the command.

```
strategy:backtest (command — DatasetGateway I/O only)
        │  Bar[]
        ▼
StrategyEvaluator ──► EvaluationReport (TradeEvent[])
        │                    │
        │  Bar[] ────────────┤   (MFE/MAE are path properties — need the bars)
        ▼                    ▼
            BacktestEngine (pure)
                per TradeEvent: locate its bar slice [entry+1 … exit]
                → return % (direction-aware)
                → MFE % (max favorable excursion), MAE % (max adverse, ≤ 0)
        ▼
   TradeOutcome[]  →  BacktestReport (per-trade + descriptive distributions)
```

**New types**

- `DTOs/TradeOutcome` — a `TradeEvent` + `returnPct`, `mfePct`, `maePct`. No
  money fields. Named to avoid clashing with the metrics-layer
  `ValueObjects\TradeResult`.
- `DTOs/BacktestReport` — outcomes + descriptive distributions (avg/min/max
  return %, avg MFE %, avg MAE %, avg holding).
- `Services/BacktestEngine` — `run(EvaluationReport, Bar[]): BacktestReport`.
- `Console/Commands/StrategyBacktestCommand` (`strategy:backtest`, `--trades`).

**Definitions.** Return % is direction-aware: `sign · (exit − entry) / entry ·
100` (sign +1 long, −1 short). MFE/MAE are measured over the bars the position
was actually open — `[entryIndex+1 … exitIndex]` (entry fills at the entry
bar's close, so that bar's pre-close range is excluded). Per bar, the favorable
extreme is the high (long) / low (short) and the adverse extreme is the
opposite; **MFE = max favorable excursion %, MAE = min adverse excursion %
(≤ 0)** across the path. The bars are a required input precisely because these
are path properties the entry/exit prices can't reveal.

---

## 2. Tests

`tests/Unit/Domain/Validation/BacktestEngineTest.php` — **5 tests**, exercising
the real StrategyEvaluator → BacktestEngine pipeline on in-memory OHLC bars:

- long return % + MFE/MAE over a known path (exact values)
- short inverts both the return sign and the favorable/adverse extremes
- **MAE captures an intrabar low beyond the exit price** (invisible to
  entry/exit endpoints — the reason bars are required)
- aggregates over multiple trades (min/max return, avg MFE > 0, avg MAE < 0)
- empty report when no trades

Full Validation unit suite green: **45 passed / 150 assertions** (5 new + the
StrategyEvaluator/A2/Mode-B suites; one obsolete `Ruleset` test removed).

---

## 3. Real statistics (real NIFTY 1-minute data)

`strategy:backtest "EMA Triple Trend" --instrument=NIFTY --from=2026-05-14 --to=2026-06-12 --granularity=m1`
(7,500 bars — the only NIFTY m1 window ingested):

```
Trades:          371
Return % /trade: avg 0.0043 · min -1.1327 · max 0.9782
MFE % (avg):     0.089
MAE % (avg):     -0.0501
Holding (bars):  avg 8.1
```

Engine cost: a single linear pass over the ~3k held bars — negligible next to
the evaluator's ~26 ms scan.

Reading it: a razor-thin **+0.0043 % average gross** return per trade, with
average favorable excursion (0.089 %) only ~1.8× the average adverse (0.050 %).
This is a finding, not a verdict — see risk 1.

---

## 4. Risks discovered

1. **Near-zero gross edge — costs will likely flip it negative.** +0.0043 %
   per trade over 371 trades is gross of brokerage, slippage, taxes, and the
   optimistic fills inherited from the StrategyEvaluator (entry at signal-bar
   close, barriers at exact level). The CapitalSimulator must apply costs
   before any "is this strategy viable" claim — at this edge they dominate.
2. **MFE/MAE depend on candle resolution.** On 1-min bars the true intrabar
   path is unknown; a finer feed would widen MAE/MFE. The numbers are
   lower-bound excursions at m1, not tick-true.
3. **Entry-bar excursion excluded by construction.** Measuring from
   `entryIndex+1` ignores any adverse move on the entry bar after the fill —
   defensible (no intrabar timing at m1) but a modeling choice to revisit.
4. **Open trailing position carries no outcome.** The evaluator's 372nd
   (still-open) position is not a `TradeOutcome`; the engine reports 371. The
   metrics phase must decide mark-to-window-close vs. drop.
5. **Return % is unweighted and size-agnostic.** Every trade counts equally;
   there is no position sizing or compounding yet (by design — that is the
   CapitalSimulator). Avg return % here is descriptive, **not** expectancy.

---

**Next (pending review):** TradeOutcome stream → CapitalSimulator (sizing,
costs, equity curve) and the metrics layer (PF / win rate / expectancy /
drawdown). Do not start automatically.
