# Mode A — Strategy Validation Lab (design review)

> Source: `docs/backfronttest.md` (owner reply). Scope: **design review only — no code.** The
> core missing capability of Pillar 3: validate a *codified strategy* (not just influencer calls)
> on historical + forward data, and confront its **claimed** result with its **actual** result.
> Builds on Validation V1 seams (`StrategyEvaluator`, `Ruleset`, `Signal`), V4 metrics
> (`MetricsCalculator`, `ValidationScorecard`), and the Dataset SSOT (candles via `DatasetGateway`).

## 0. The use case & what TradeGenome must answer

**Strategy (1-minute):**
- **Entry:** `Close > EMA5` AND `Close > EMA20` AND `Close > EMA50`
- **Exit:** two consecutive closes below EMA5
- **Claim:** 80–90% accuracy

**TradeGenome must produce:** (1) historical win rate · (2) profit factor · (3) expectancy ·
(4) max drawdown · (5) capital growth from ₹100,000 · (6) regime breakdown · (7) forward-test
performance · (8) **claimed vs actual**. The point of the product: *test the claim with evidence*
— "claimed 80–90% win rate; actual 84% win rate **but** profit factor 0.9 and ₹100,000 → ₹94k
after costs, because the exit lets losers run." High win rate ≠ profitable; the Lab shows both.

---

## 1. Strategy DSL design

The existing V1 `Condition` (indicator · operator · float) is too thin: `Close > EMA5` compares
a **series to another computed series**, and the exit is **stateful** (consecutive bars). Mode A
extends the DSL behind the frozen seam (additive). JSON, stored in `strategy_definitions.ruleset`.

**Elements**
- **Series refs:** `close`, `open`, `high`, `low`, `volume`, and named indicator outputs.
- **Indicators** (computed once over the bar series; start small, extend later):
  `ema(input, period)`, `sma(input, period)`, `rsi(period)`, `vwap`, `atr(period)`.
- **Comparison condition:** `{ left: ref, op: gt|lt|gte|lte|crosses_above|crosses_below, right: ref|number }`
  — either side may be a series ref or a literal.
- **Logical composition:** `{ all: [...] }` / `{ any: [...] }` (nestable).
- **Temporal / stateful operators:** `{ consecutive: { condition, bars: N } }` (the exit needs
  this), plus `crosses_*` for edge events. State is tracked by the evaluator across bars.
- **Risk/exit add-ons (V1 `RiskModel`/`ExitRule`):** optional target / stop / max-bars / signal.

**The example, encoded:**
```json
{
  "indicators": {
    "ema5":  { "fn": "ema", "input": "close", "period": 5 },
    "ema20": { "fn": "ema", "input": "close", "period": 20 },
    "ema50": { "fn": "ema", "input": "close", "period": 50 }
  },
  "entry": { "all": [
    { "left": "close", "op": "gt", "right": "ema5" },
    { "left": "close", "op": "gt", "right": "ema20" },
    { "left": "close", "op": "gt", "right": "ema50" }
  ]},
  "exit": { "any": [
    { "consecutive": { "condition": { "left": "close", "op": "lt", "right": "ema5" }, "bars": 2 } }
  ]},
  "risk": { "sizeR": null, "rr": null, "maxBars": null },
  "direction": "bull"
}
```

> DSL note: this evolves V1's `Condition`/`Ruleset` into a series/indicator-aware, composable,
> stateful grammar. It is an **additive extension** of the frozen V1 seam (old single-condition
> rulesets remain valid); the `StrategyEvaluator` interface signature is unchanged.

## 2. Strategy Definition model

**Reuse the existing `strategy_definitions` table (V2)** — no new table:
- `ruleset` (json) = the DSL above. `timeframe` = `1m`. `style` = intraday. `instrument_scope`
  = the instruments to validate on (from the supported 6). `status` draft→encoded→validated.
- **The claim** lives in `metadata_json`: `{ "claim": { "metric": "win_rate", "min": 80,
  "max": 90, "source_url": "https://youtu.be/…" } }` — so claimed-vs-actual needs no schema change.
- Optional `influencer_id` if the strategy came from a creator (links Pillar-3 supporting →
  the influencer's profile).

## 3. Backtest architecture

```
StrategyDefinition.ruleset ─┐
                            ▼
 BacktestEngine.run(strategy, instrument, window, granularity, CapitalModel)
   1. DatasetPrecondition.has(candle, instrument, window) ──► refuse if coverage insufficient
   2. bars = DatasetGateway.read(candle … contractExpiry: spot|'front')      (SSOT only)
   3. IndicatorEngine.compute(ruleset.indicators, bars) → ema5/ema20/ema50 series
   4. StrategyEvaluator.evaluate(ruleset, bars, indicators) → Signal[]        (V1 seam, extended)
        · stateful walk: flat → (entry all-true) → long → (exit any-true) → flat
        · execution model: signal at close of bar t → FILL at OPEN of bar t+1 (no look-ahead)
        · indicator warmup: no entries until EMA50 has 50 bars
   5. pair entries/exits → ValidationTrade[]  (entry/exit px+ts, gross/net pnl, pct, mfe, mae,
        regime = CandleRegimeClassifier over the trade's bar window, exit_reason)
   6. metrics  = MetricsCalculator(TradeResult[], basis)         (REUSE V4)
      byRegime = ValidationScorecard regime split                (REUSE V4)
      capital  = CapitalSimulator(trades, CapitalModel)          (§5)
   → persist validation_run + validation_trades + validation_metrics (immutable, reproducible)
```

**Run persistence (designed; immutable runs justify storage, unlike derive-on-read live metrics):**
```
validation_runs     id, strategy_definition_id, kind(backtest|forward), instrument, timeframe,
                    granularity, period_start/end, contract_expiry, initial_capital,
                    cost_model(json), clock_seed, dataset_provenance(json), status, completed_at
validation_trades   id, run_id, direction, entry_at/px, exit_at/px, qty, gross_pnl, net_pnl,
                    pct, r_multiple?, mfe, mae, regime, exit_reason, capital_after
validation_metrics  run_id, + V4 fields (winRate, PF, expectancy, maxDD, sample, confidence) +
                    capital fields (final_capital, total_return_pct, max_dd_inr, max_dd_pct,
                    cagr) + by_regime(json) + claim(json) + claimed_vs_actual(json)
```
- **Determinism:** `clock_seed` + append-only candles + recorded `dataset_provenance` → a run is
  exactly reproducible (reuses the SD-1 determinism muscle).
- **Reuses V4 wholesale** — Mode A produces `TradeResult[]`, the same metrics + regime split as
  Mode B. One metrics spine for both modes.

## 4. Forward-test architecture

**Same evaluator, fed forward instead of over fixed history** — this is what makes the overfit
check honest (backtest vs forward, one engine).

```
 ForwardTest (a long-lived validation_run, kind=forward, started_at)
   on each new candle batch (scheduled, e.g. after session / via candle ingest):
     read the rolling window via DatasetGateway → evaluate → append new closed trades
     recompute metrics + capital (incrementally)
   surfaces "live edge vs backtest edge" (decay / overfit detector)
```
- **Data dependency (honest):** a 1-minute forward test needs near-real-time 1-min candles.
  Today candles are historical (SmartAPI, daily-ish cadence). Forward test at 1-min is **gated on
  a live intraday candle feed** (periodic 1-min ingest, or KN-3 websocket → candle aggregation).
  Until then, forward test runs at the granularity the data supports (e.g. daily) or "as data
  lands." Flag this as the key Mode-A-forward prerequisite.

## 5. Capital simulation architecture

Translates the trade *sequence* into a ₹ equity curve — separate from the %/R metrics.

```
 CapitalModel   initialCapital (₹100,000), sizing(full | fixed_fraction f | fixed_qty),
                costs { brokerage_per_trade, slippage_bps, taxes_bps }
 CapitalSimulator.run(ValidationTrade[] in order, CapitalModel) → CapitalResult
     capital = initial
     for each trade (chronological):
        exposure = sizing(capital)                  // e.g. full capital, or f×capital
        gross    = exposure × tradePct/100
        net      = gross − costs(exposure)          // brokerage + slippage + taxes
        capital += net ; record (ts, capital)       // equity-curve point
     → finalCapital, totalReturn%, CAGR, maxDrawdown(₹ and %), equityCurve[]
```
- **Costs are first-class.** A 1-minute strategy fires *many* trades; ignoring brokerage/slippage
  flatters it enormously. The default cost model must be non-zero and labelled; "gross vs net"
  is shown side by side. This is often where an "80–90% accuracy" claim dies.
- Max drawdown is computed two ways and both surfaced: **per-trade-return** drawdown (basis units,
  from V4) and **capital** drawdown (₹/% from the equity curve).

## 6. Validation workflow (the 8 answers)

```
 1. Encode strategy (DSL) + claim ──► StrategyDefinition
 2. Backtest(instrument, window, capital) ──► run + trades + metrics + capital
 3. Read off the 8 answers:
      (1) win rate, (2) profit factor, (3) expectancy        ← MetricsCalculator (V4)
      (4) max drawdown (basis + ₹/%)                          ← V4 + CapitalSimulator
      (5) capital growth ₹100,000 → ₹X (gross & net)          ← CapitalSimulator
      (6) regime breakdown                                    ← ValidationScorecard (V4)
      (8) claimed vs actual (84% actual vs 80–90% claimed,    ← metadata.claim vs computed
          + the profit-factor/capital reality check)
 4. Forward test (optional) ──► (7) forward performance vs backtest (overfit check)
 5. Verdict (descriptive): "Claim within range on win rate; PF 0.9 / net −5.7% — high win rate,
    not profitable after costs. Strong in Trending Up (n=…), weak in Range."
```
The claimed-vs-actual + gross-vs-net is the killer output: it doesn't just score the strategy, it
**adjudicates the claim**.

## 7. UI workflow within Pillar 3 (Strategy Validation Lab)

```
 Strategy Explorer ──► [+ New strategy] (paste rules / DSL form + claim + source video)
        │
        ▼
 Strategy ▸ Backtest (config: instrument · window · timeframe · capital ₹ · cost model)
        │  run
        ▼
 ┌ Backtest Report ─────────────────────────────────────────────────────────────────┐
 │ CLAIM vs ACTUAL   claimed 80–90% win · actual 84% (n=1,240, High) — within range   │
 │   …but PF 0.90 · expectancy −0.02% · ₹100,000 → ₹94,300 net (₹101,800 gross)       │
 │ EQUITY CURVE (₹, net)        ╱╲___╱╲___                                            │
 │ METRICS  win 84% · PF 0.90 · exp −0.02% · maxDD −8.1% (₹8,900)                      │
 │ BY REGIME  ↑Trend 91% PF1.4 · →Range 71% PF0.6 · Volatile 60% PF0.4                │
 │ TRADES (ledger, virtualized) · [Export CSV] · [Forward-test ▸] · [Compare ▸]       │
 └─────────────────────────────────────────────────────────────────────────────────────┘
        │
        ▼
 Forward Test (live/rolling) ──► backtest-vs-forward overfit panel
 Compare ──► this strategy vs other strategies / influencers on the regime heatmap
```
Sits inside Pillar 3 alongside the Influencer Dashboard; both render via the same metrics/regime
spine and the descriptive-language discipline.

## 8. Risks & honest constraints (must be designed in, not bolted on)

1. **Win rate ≠ profitability.** This very strategy (tight EMA5 exit) likely shows a high win rate
   with a sub-1 profit factor — the Lab must lead with PF + expectancy + **net capital**, or it
   would *confirm* a misleading claim. The claimed-vs-actual panel pairs win-rate with PF/capital.
2. **Costs dominate intraday.** Brokerage/slippage/taxes on a 1-min strategy's many trades can flip
   gross-positive to net-negative. Cost model is mandatory; gross-vs-net shown.
3. **Look-ahead bias.** Signals act on the *closed* bar; fills at the **next bar's open**. No same-
   bar fills, no future data. Indicator warmup (EMA50 ⇒ first 50 bars produce no entries).
4. **1-min data availability.** Historical 1-min via SmartAPI is chunked (built); a *forward* 1-min
   test needs a live intraday candle feed (not yet) — the §4 gate. MCX uses the continuous front-month.
5. **Regime at 1-min.** Classify regime over each trade's own bar window (the Validation
   `CandleRegimeClassifier`); document that 1-min regimes are noisier than daily.
6. **Overfitting / single-instrument.** One instrument + one window proves little; the Lab should
   encourage multi-instrument/multi-window runs and show per-run sample + confidence (V4 tiers).
7. **No survivorship handling for futures rolls** beyond the front-month continuous series already
   built; a multi-month 1-min futures backtest inherits the roll-gap caveat.

## 9. Build sequencing (when approved — Mode A only)

1. **IndicatorEngine** (ema/sma/rsi/vwap/atr over `Bar[]`) — pure, unit-tested.
2. **DSL evaluation** — extend `Condition`/`Ruleset`, implement `StrategyEvaluator` (stateful walk
   + execution model). Pure over bars+indicators.
3. **BacktestEngine** — gateway read + precondition + evaluate + trade pairing → `TradeResult[]`;
   reuse V4 metrics/scorecard. `validation_runs/_trades/_metrics` persistence.
4. **CapitalSimulator** — equity curve + costs + ₹ drawdown.
5. **`validation:backtest` command** — run + print the 8 answers + claimed-vs-actual (CLI first,
   mirroring Mode B's CLI-before-UI discipline).
6. **Forward test** — same engine, rolling; gated on a live 1-min candle feed.
7. **UI** — Backtest Report + Compare surfaces (after the CLI proves the numbers).

> Design review only — **no code, no implementation.** Deliverable: the Mode A DSL, the
> (reused) definition model, backtest + forward + capital-simulation architectures, the validation
> workflow that answers the 8 questions incl. claimed-vs-actual, and the Pillar-3 UI workflow —
> with the honest constraints (costs, look-ahead, 1-min data) designed in. Reuses V4 metrics and
> the Dataset SSOT; awaiting review before any Mode A code.
