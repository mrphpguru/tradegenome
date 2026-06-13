# Mode A — CapitalSimulator

BacktestEngine approved. This phase answers the only question that matters
before risking money: **does the strategy actually make money after realistic
trading costs?**

**Status: SHIPPED — stop here.** This completes the Mode-A validation pipeline
(`evaluate → backtest → simulate`).

Delivered as briefed: from a `TradeOutcome` stream + starting capital + cost
model → **gross** and **net** capital curves, final capital, max drawdown, a
CAGR-style return, and a cost-impact summary, with mandatory costs (brokerage,
exchange fees, STT, slippage) and gross-vs-net always shown side by side.
**Not** built: forward testing, UI, dashboards, strategy comparison.

---

## 1. Architecture

The CapitalSimulator is the last pure stage; the command runs the whole
pipeline and does the only I/O.

```
strategy:simulate (command — DatasetGateway I/O only)
        │  Bar[]
        ▼
StrategyEvaluator → EvaluationReport (TradeEvent[])
        ▼
BacktestEngine    → BacktestReport (TradeOutcome[])
        │  + startingCapital + CostModel
        ▼
CapitalSimulator (pure)
    walk outcomes in order, one position at a time:
      size qty off running NET capital (compounding)
      gross capital += qty·Δprice·sign         (zero-cost path)
      net   capital += grossPnl − costs        (brokerage+exchange+STT+slippage)
      stop on ruin (net ≤ 0)
        ▼
   SimulationReport — gross/net curves, finals, max DD, CAGR-style, cost breakdown
```

**New types**

- `DTOs/CostModel` — the four mandatory costs, all overridable.
- `DTOs/SimulationReport` — gross/net curves + finals, returns, max drawdowns,
  net CAGR-style, per-component cost totals, `ruin`; `totalCosts()` and
  `costDragPct()` helpers.
- `Services/CapitalSimulator` — `run(BacktestReport, capital, CostModel, fraction)`.
- `Console/Commands/StrategySimulateCommand` (`strategy:simulate`) — all cost
  params are flags.

**Key design choice — same positions, two curves.** Quantity is sized once per
trade off the running **net** capital, then drives *both* curves, so gross and
net differ **only by cost** — the cost drag is read directly, not confounded by
different sizing.

---

## 2. Cost model assumptions

Defaults approximate an Indian **NIFTY-futures-style discount-broker** profile;
every value is a CLI flag (`--brokerage`, `--exchange-bps`, `--stt-bps`,
`--slippage-bps`, `--capital`, `--fraction`). 1 bp = 0.01%.

| Cost | Default | Basis | Note |
|---|---|---|---|
| Brokerage | ₹20 / order (₹40 round trip) | flat | discount-broker norm |
| Exchange + regulatory | 0.5 bps | turnover | NSE txn + SEBI + stamp, bundled |
| STT | 1.25 bps | **sell-side** notional | futures sell-side convention |
| Slippage | 1.0 bps / side | turnover | assumed adverse fill, liquid instrument |

**Sizing assumption:** the instrument price is treated as a per-unit tradable
price with cash-style sizing (`qty = floor(deployable / entryPrice)`), full
capital deployed (`fraction 1.0`), compounding. **GST (18% on brokerage +
exchange) is deliberately not modelled** — so real costs are slightly *higher*
than shown. Lot sizes / SPAN margin are out of scope (see risks).

---

## 3. Real EMA strategy results (real NIFTY 1-minute data)

`strategy:simulate "EMA Triple Trend" --instrument=NIFTY --from=2026-05-14 --to=2026-06-12 --granularity=m1`
(₹100,000 start, default cost model, 7,500 bars / 371 trades):

```
GROSS final: ₹101,249.10  (+1.25%)  · maxDD  1.37%
NET   final: ₹ 74,558.43  (−25.44%) · maxDD 25.81%
CAGR-style (net): −97.52%

Cost impact: ₹26,690.67 over 371 trades  (2,137% of gross profit)
  Brokerage ₹14,840  ·  Exchange+reg ₹2,788  ·  STT ₹3,486  ·  Slippage ₹5,577
```

**The headline finding:** the strategy is **gross-profitable (+1.25%) but
net-losing (−25.44%)**. Costs are **21× the gross profit** — they don't trim the
edge, they erase it and dig a hole. Brokerage alone (₹14,840 = 371 × ₹40) is the
single largest drag, a direct consequence of trading **371 times** on a thin
per-trade edge. This is the entire reason the CapitalSimulator exists: the
backtest's "+0.0043% per trade gross" looked alive; after costs it is firmly
dead.

---

## 4. Risks discovered

1. **Cost realism cuts both ways — brokerage here is *overstated* by the sizing
   simplification.** With ₹100k on NIFTY (~₹25k/unit) sizing buys only ~4 units,
   so the ₹40 flat round-trip is huge per unit of notional. Real NIFTY futures
   trade in lots (25–75 units, ₹6–18L notional) where flat fees are a far
   smaller % — but turnover-scaled costs (STT, slippage, exchange) **don't**
   shrink. The qualitative verdict (a 371-trade thin-edge scalper is
   cost-dominated) is robust; the exact ₹ are sizing-model-dependent.
2. **Single-instrument sizing model.** Cash-style `floor(capital/price)` with no
   lot size, no margin/leverage, no per-trade risk cap. A real F&O model changes
   both position size and the capital-at-risk profile.
3. **CAGR-style annualizes ~29 days.** Mathematically extrapolating a one-month
   intraday window to a year is directional only — treat −97.52% as "this loses
   money fast", not a literal annual figure.
4. **Costs assume every fill is achievable.** Slippage is a flat bps assumption;
   real slippage is regime- and size-dependent and worse in fast markets — the
   very moments a trend scalper trades.
5. **GST omitted** — net results are modestly optimistic versus a real bill.
6. **One window, one instrument, no comparison.** Per the brief: no forward
   test, no out-of-sample, no cross-strategy ranking. A single in-sample month
   is not evidence of a persistent (or persistently bad) edge — only that *this*
   month, after costs, lost money.

---

**Mode-A validation pipeline is complete** (evaluate → backtest → simulate).
Natural next steps, all explicitly deferred and not started: a realistic F&O
sizing/margin model, out-of-sample / forward testing, GST, and multi-strategy
comparison.
