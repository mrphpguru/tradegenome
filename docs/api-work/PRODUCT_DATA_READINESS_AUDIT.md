# Product Data Readiness Audit

> Market Data Platform is **v1.0 (architecture frozen)**. This audit reviews every major
> TradeGenome product against the data it needs, to select the next sprint by **product value**,
> not the next infrastructure component. For each product: **Requires · Available · Missing ·
> Blocks MVP or Deferrable.**
>
> Data reference: `MARKET_DATA_POLICY.md` (governing) + the shipped platform — `market_candles`
> (NIFTY/BANKNIFTY/SENSEX spot, CRUDE/NATGAS/GOLD/SILVER continuous; m1 + d1; daily sync + gap
> repair + health) and `option_chain_captures` (live, 5-min, forward-only).

---

## Readiness summary

| Product | Data readiness | Blocks MVP? | Limiting factor |
|---|---|---|---|
| **Strategy Factory** | 🟢 Ready | No | — (authoring uses identity + candles we have) |
| **Strategy Lab** | 🟢 Ready (index/daily); 🟡 commodity intraday | No | commodity m1 depth (~47%) — repairable/deferrable |
| **Forward Testing** | 🟢 Ready | No | needs the daily sync enabled (built) |
| **Journal** | 🟢 Ready | No | real executions on onboarded instruments |
| **MFE / MAE** | 🟢 Ready | No | per-expiry/option trades (policy-deferred) |
| **Replay** | 🟡 Mostly ready | No | option/dated-future trades lack candles (policy-deferred) |
| **AI Coach** | 🟢 Data ready | No (data); blocked on **engine** | AI sidecar not built — not a data gap |
| **Automation** | 🔴 Not ready | Yes — far future | live-trading engine + real-time pipeline (not data) |
| **Market Structure Coach** | 🔴 **Data-blocked** | **Yes** | **continuous option-chain capture (Gate 0)** |

**Headline:** the candle platform makes **Strategy Factory + Strategy Lab + Forward + Journal +
MFE/MAE fully MVP-ready now.** Only **MSC** is genuinely *data-blocked* (option-chain capture
continuity). AI Coach and Automation are **engine-blocked, not data-blocked**.

---

## Per-product detail

### Strategy Factory (authoring / cataloguing strategies)
- **Requires:** instrument identity; the strategy/process model (own tables); candles for the
  backtest preview.
- **Available:** identity ✅ (instruments incl. Gold/Silver/Sensex); Strategy Builder + Process
  model ✅; candles for onboarded instruments ✅.
- **Missing:** nothing structural. Options/per-expiry only for those strategy *types* (deferred).
- **Verdict:** 🟢 **MVP-ready.** Authoring a strategy needs no data we lack.

### Strategy Lab (backtest → verdict → ledger)
- **Requires:** historical candles (1-min SSOT, resampled) for the strategy's instrument/timeframe,
  read via `MarketDataRepository` (already converged).
- **Available:** NIFTY/BANKNIFTY m1 ~97% + d1 100%; commodity continuous d1 ~99% + m1 ~47%;
  Gold/Silver/Sensex onboarded.
- **Missing:** commodity **m1 depth** (~47%) limits *intraday commodity* backtests; per-expiry &
  options for those strategy types (policy-deferred).
- **Verdict:** 🟢 **MVP-ready for index & daily strategies** (the bulk); 🟡 commodity intraday is
  partial — repairable via gap-repair or accept daily. **Does not block MVP.**

### Forward Testing (FT-1)
- **Requires:** fresh daily candles for active tests' instruments.
- **Available:** the acquisition backbone (`market:sync-candles`, scheduled) keeps candles current ✅.
- **Missing:** just enabling the schedule (`MARKETDATA_SYNC_ENABLED`) — built, not a gap.
- **Verdict:** 🟢 **MVP-ready.**

### Journal (execution review, charts, MFE/MAE)
- **Requires:** candles for chart alignment + MFE/MAE over the trade window.
- **Available:** for onboarded instruments; MFE/MAE now reads the warehouse (converged).
- **Missing:** **real executions on onboarded instruments** (seed execs are synthetic — V3 finding);
  option/dated-future trades lack candles (deferred).
- **Verdict:** 🟢 **MVP-ready** for index/commodity-continuous trades.

### MFE / MAE
- **Requires:** historical candles over `[opened_at, closed_at]` for the execution's instrument.
- **Available:** warehouse via `MarketDataRepository`; correct for onboarded instruments
  (validated: NIFTY 45.45/−172.75).
- **Missing:** trades on per-expiry/options instruments (policy-deferred, prospective).
- **Verdict:** 🟢 **MVP-ready.**

### Replay (REF-1A)
- **Requires:** candles for the traded instrument over the trade window + execution timeline (own data).
- **Available:** candles for onboarded instruments; timeline data ✅.
- **Missing:** option/dated-future-contract trades have no candle context (per policy, those series
  aren't collected); real executions on onboarded instruments.
- **Verdict:** 🟡 **Mostly ready** — full for index/commodity-continuous; option/futures-contract
  replays lack market context (deferred). **Does not block a Replay MVP.**

### AI Coach
- **Requires:** execution data + market data + analytics (all present).
- **Available:** analytics layer, market data, behavioural signals.
- **Missing:** the **AI sidecar/engine** (FastAPI, planned, not built) — **not a data gap**.
- **Verdict:** 🟢 data-ready; **engine-blocked.** Defer on engine, not data.

### Automation (live execution)
- **Requires:** real-time data pipeline + live trading/execution engine + broker order routing.
- **Available:** live quotes (Kotak/SmartAPI); broker session/import.
- **Missing:** the live-trading engine and real-time pipeline — **not primarily a data gap**.
- **Verdict:** 🔴 far-future; engine-blocked.

### Market Structure Coach (MSC)
- **Requires:** **continuous** option-chain capture (OI/PCR/walls), per-instrument band calibration,
  capture continuity (the **Gate 0 / MSC-0** prerequisite). No historical option chains exist anywhere.
- **Available:** `option_chain_captures` + the 5-min capture command + primitives/archetype design.
- **Missing:** **continuous capture continuity** — only sparse sessions captured so far; depends on the
  Kotak sidecar running every session. This is the documented Gate 0 blocker.
- **Verdict:** 🔴 **Data-blocked.** MSC's value needs weeks of continuous capture before it can be
  calibrated/surfaced. This is the one product where data is the hard MVP blocker — and it's a
  *capture-continuity* (operations) problem, not a platform-architecture one.

---

## Recommendation

The data platform has made the **candle-consuming products MVP-ready now**. Confirming the CTO's
prediction: the **highest product value, lowest data risk** next sprint is

> **Strategy Factory + Strategy Lab** — author a real strategy, backtest it on the robust 5-year
> index/daily data, see a verdict. Fastest path to a compelling product on the platform we built.

Sequencing rationale:
- **Now (data-ready, high value):** Strategy Factory + Strategy Lab → then Forward + Journal/Replay/MFE
  ride the same data.
- **Parallel ops track (data-blocked):** **MSC-0 capture continuity** — keep the 5-min option-chain
  capture running every session so MSC becomes *un*-blocked over the coming weeks (operations, not a sprint).
- **Deferred (engine-blocked, not data):** AI Coach, Automation — schedule when their engines are built.
- **Deferred (sourcing):** commodity m1 depth + per-expiry/global/forex/crypto → **D4 vendor**.

**One data action that lifts multiple products:** run `market:gap-repair` to completion on the
existing watch set (indices to ~100% m1, commodities as far as SmartAPI allows) — directly improves
Strategy Lab intraday backtests, with zero new architecture.
