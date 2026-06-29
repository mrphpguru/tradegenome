# Market Data Policy (permanent)

> The single, consistent policy for **what data we collect, at which level, from which provider,
> with what history expectation** — applied to **every** market we onboard, now and in future.
> Its purpose is to eliminate one-off onboarding decisions that become architectural
> inconsistencies. `market:onboard` should follow this policy by default.
>
> Status: **GOVERNING DOCUMENT** for all market-data work (CTO-requested additions complete
> 2026-06-29: Consumer Matrix §7, Lifecycle & Retention §8, Research-vs-Execution §9, Coverage
> Roadmap §10). Onboarding follows §5 by default; deviations must amend this doc.

---

## 1. The five data levels (defined once, apply everywhere)

| Level | What it is | Storage |
|---|---|---|
| **Underlying** | the abstract market (NIFTY, CRUDEOIL, BTCUSD). **Identity only — never a data series.** | `underlyings` |
| **Spot** | the cash/index price series (index value, equity price). | `market_candles` (`contract_expiry=''`) |
| **Continuous Future** | one stitched front-month series; the canonical tradeable history where there's no spot. | `market_candles` (`contract_expiry='front'`) — derived |
| **Per-expiry Future** | each dated contract individually (30-Jun, 28-Jul, …). | `market_candles` (`contract_expiry='YYYY-MM-DD'`) |
| **Options** | per-strike chain (OI/PCR/IV). **Cross-section, not candles.** | `option_chain_captures` |

---

## 2. Provider capability & history reality (the hard constraints)

| Provider | Supplies | History depth | Notes |
|---|---|---|---|
| **SmartAPI (historical)** | OHLC candles NSE + MCX (index spot, continuous front-token) + live quotes | ~5y d1; m1 shallower (commodity m1 ~47%) | **No history for expired contract tokens** → no retroactive per-expiry |
| **Kotak Neo** | live quotes + live option chain | **none** (live only) | primary live broker |
| **Bhavcopy** | EOD **close + OI** (no OHLC) | EOD archive | feeds the **OI warehouse**, NOT candles |
| **CSV import** | anything in OHLC form | whatever the file holds | manual / vendor bridge |
| **Vendor (future — D4)** | retroactive per-expiry, global markets, forex, crypto | vendor-dependent | not yet licensed |

**Two iron constraints that shape the whole policy:**
1. **Per-expiry futures cannot be back-filled retroactively from broker APIs** (expired tokens vanish). They are **prospective-only** (capture each contract before expiry) unless a vendor supplies history.
2. **Options have no historical source anywhere** — they are **live-capture-only**, accruing forward.

---

## 3. Per-market matrix

Legend — **5y?** = can we get ~5 years of history today · **Live?** = can we keep collecting live ·
**M/O** = Mandatory / Optional default.

### NSE / BSE Index (NIFTY, BANKNIFTY, FINNIFTY, SENSEX…)
| Level | 5y history? | Live? | Provider | Consumers | M/O |
|---|---|---|---|---|---|
| Underlying | — | — | (identity) | all | — |
| **Spot (index)** | ✅ yes | ✅ | SmartAPI | Lab, Backtest, Forward, Replay, MFE/MAE, Charts, Scanner, AI | **Mandatory** |
| Continuous Future | ✅ (front-token) | ✅ | SmartAPI | futures backtest, basis | Optional |
| Per-expiry Future | ⚠️ active-only (prospective) | ✅ | SmartAPI fwd / vendor | execution-accurate backtest, rollover | Optional |
| **Options** | ❌ live-only | ✅ | Kotak Neo (chain) | **Market Structure Coach** (OI/PCR), option strategies | Mandatory *if MSC* |

### MCX Commodity (CRUDEOIL, NATURALGAS, GOLD, SILVER, COPPER)
| Level | 5y history? | Live? | Provider | Consumers | M/O |
|---|---|---|---|---|---|
| Underlying | — | — | (identity) | all | — |
| Spot | **N/A** (no spot market) | — | — | — | — |
| **Continuous Future** | ✅ d1; m1 partial | ✅ | SmartAPI | Lab, Backtest, Forward, Replay, MFE/MAE, Charts | **Mandatory** (the primary series) |
| Per-expiry Future | ⚠️ active-only (prospective) | ✅ | SmartAPI fwd / vendor | rollover, execution | Optional |
| **Options** | ❌ live-only | ✅ | Kotak Neo | MSC (OI/PCR) | Optional (live) |

### Global Commodity (COMEX Gold, CME, Brent/WTI, Henry Hub)
| Level | 5y history? | Live? | Provider | Consumers | M/O |
|---|---|---|---|---|---|
| All levels | ⛔ **vendor-gated** | vendor | **none today** (Polygon/CME vendor — D4) | global correlation, research | **Future** (blocked on vendor) |

### Forex
| Level | 5y history? | Live? | Provider | Consumers | M/O |
|---|---|---|---|---|---|
| INR pairs (USDINR…) futures | ⚠️ via SmartAPI CDS (verify depth) | ✅ | SmartAPI (CDS) | forex strategies, correlation | Optional |
| Global spot (EURUSD…) | ✅ (vendor) | ✅ | vendor (TwelveData/Yahoo — D4) | correlation, research | Future |

### Crypto (BTCUSD…)
| Level | 5y history? | Live? | Provider | Consumers | M/O |
|---|---|---|---|---|---|
| Spot / perpetual | ✅ (deep, 24/7, vendor) | ✅ (ws) | crypto exchange/vendor (D4) | crypto strategies, correlation | Future |

---

## 4. The Policy (the consistent rules)

**P1 — Underlying is identity-only.** Always created; never a series.

**P2 — Pick the canonical price series by market type:**
- Index/Equity → **Spot** is the canonical mandatory series.
- Commodity (no spot) → **Continuous Future** is the canonical mandatory series.

**P3 — Continuous Future is the default tradeable-history series; per-expiry is opt-in.**
Continuous gives depth now; per-expiry is added only when execution-accuracy/rollover analysis needs it.

**P4 — Per-expiry futures are prospective-by-default.** We capture currently-listed contracts going
forward; we never assume retroactive history. Retroactive per-expiry = a vendor decision (D4).

**P5 — Options are live-capture-only.** No historical backfill is attempted (none exists). Mandatory
for Market-Structure-Coach markets; optional otherwise. They accrue forward from first capture.

**P6 — Provider precedence:** SmartAPI (NSE/MCX historical candles + quotes) → Kotak Neo (live
quotes + option chain) → Bhavcopy (EOD close/OI → OI warehouse only) → CSV (bridge) → Vendor (global,
retroactive per-expiry, forex, crypto — when licensed).

**P7 — Bhavcopy never writes the candle store** (close-only). It is an OI/EOD source.

**P8 — Global / Forex / Crypto are vendor-gated and deferred** until a vendor is licensed (D4). The
platform already supports them by config — only the provider adapter + data licence are missing.

---

## 5. Default onboarding profile (what `market:onboard` collects, per market type)

| Market type | Mandatory (auto) | Optional (explicit opt-in) | Not attempted |
|---|---|---|---|
| Indian Index | Spot candles; Options (if MSC) | Continuous Future; Per-expiry (prospective) | Retroactive per-expiry |
| Indian Commodity | Continuous Future candles | Per-expiry (prospective); Options (live) | Spot (N/A); retroactive per-expiry |
| Equity | Spot candles | Options (live) | — |
| Global / Forex / Crypto | — (deferred) | — | all until vendor (D4) |

This makes every future onboarding **predictable**: the market type determines the levels, history
expectations, and providers — no per-instrument judgement calls.

---

## 6. Implications for what we hold today (consistency check)
- NIFTY/BANKNIFTY/SENSEX → **Spot only** = policy-correct (continuous/per-expiry are Optional).
- CRUDEOIL/NATURALGAS/GOLD/SILVER → **Continuous Future** = policy-correct (the mandatory commodity series).
- Options (NIFTY/commodity) → not yet captured = a **gap only if MSC is active** (live-capture, forward-only).
- No global/forex/crypto = policy-correct (vendor-gated).

## 7. Consumer Matrix — who consumes each data level

Every consumer reads through the canonical door (`MarketDataRepository` for candles; the
option-chain read surface for chains) — never a provider.

| Data level | Consuming features | Read via |
|---|---|---|
| Underlying (identity) | every feature (the universal join key) | `instruments.id` |
| **Spot candles** | Strategy Lab · Backtest · Forward Test · Replay · MFE/MAE · Journal charts · Scanner · AI · Behavioral Analytics | `MarketDataRepository` |
| **Continuous Future candles** | (same as Spot — the tradeable series for commodities) | `MarketDataRepository` |
| **Per-expiry Future candles** | Execution-accurate backtest · rollover/basis analysis · live-trade reconciliation (future) | `MarketDataRepository` |
| **Options (chain/OI)** | Market Structure Coach (OI/PCR/walls) · option-strategy validation · Greeks (future) | option-chain read surface |

If a consumer needs a level we don't yet collect, that is an **onboarding/policy** action (add the
level per §5), never a new read path.

## 8. Data Lifecycle & Retention Policy

| Data type | Cadence | Retention | Tier / rule |
|---|---|---|---|
| **Candles** (`market_candles`) | 1-min base | **permanent, append-only, never purged** | historical is a strategic asset; 1-min is the SSOT, higher TFs **resampled on read** |
| **Continuous-future candles** | derived | permanent, but **reproducible** from per-expiry | derived series — re-derivable on roll-rule change |
| **Indicators** (RSI/EMA/VWAP…) | — | **never stored** | always computed on read |
| **Option-chain snapshots** | 5-min (live) | fine-grained for **N days**, then **roll up** (15-min/EOD) | controls warehouse size; rollup policy defined when capture scales |
| **Live quotes** | real-time | **ephemeral** (not persisted as history) | UI/alerts only |
| **Ticks** (future) | stream | **never written raw to MySQL**; aggregated → 1-min candles | per north-star; raw ticks only if a feature needs them — partitioned, short retention |
| **Sync audit** (`sync_runs`, `data_gaps`) | per run | retained (operational history) | the platform's memory of what happened |

**Principle:** persist *facts* (candles, snapshots) and *audit*; never persist *derivations*
(indicators) or *firehose* (ticks/quotes) as history.

## 9. Research vs Execution Series (conceptual guide for product developers)

Two distinct **uses** of a price series — developers must pick the right one:

| | **Research series** | **Execution series** |
|---|---|---|
| Question | "what *could* have happened?" | "what *actually* happened / will happen?" |
| Series | **Spot** (index) / **Continuous Future** (commodity) | **Per-expiry Future** (the real contract traded) |
| Priorities | continuity + depth; approximation OK (stitch/back-adjust) | exactness; the actual contract, no approximation |
| Used by | Strategy Lab, Backtest, Forward Test, Scanner, AI research | Live trading, execution-accurate Replay, P&L reconciliation, MFE/MAE on real executions |

**Rules:** backtests/research **default to the Research series**. Anything tied to a *real trade*
(MFE/MAE on a closed execution, live reconciliation) uses the **Execution series** — the execution's
actual instrument — and falls back to the Research proxy only when the real contract isn't held,
**flagged as a proxy**. This keeps "research convenience" from contaminating "execution truth".

## 10. Market Coverage Roadmap (Indian → Global → Forex → Crypto)

| Phase | Scope | Provider | Gate |
|---|---|---|---|
| **1 (now)** | Indian Index spot (NIFTY/BANKNIFTY/SENSEX) + Indian Commodity continuous (CRUDE/NATGAS/GOLD/SILVER/COPPER) | SmartAPI | ✅ shipped |
| **2** | Indian Options live capture (MSC) + prospective per-expiry futures | Kotak Neo (chain) / SmartAPI fwd | MSC activation |
| **3** | Global Commodities (COMEX gold, Brent/WTI, Henry Hub) | Vendor | **D4** (licence) |
| **4** | Forex — INR pairs (SmartAPI CDS) then global spot | SmartAPI / Vendor | partial now; global = D4 |
| **5** | Crypto (spot + perpetual, 24/7) | Crypto exchange/vendor | D4 |

Each phase is **config + (for non-India) one provider adapter + a data licence** — no platform
redesign. The roadmap order reflects data availability and product priority, not architectural effort.

## 11. Decisions (ratified 2026-06-29)
- ✅ **Index futures default:** Continuous Future stays **Optional** for indices — **spot-only is the index default**.
- ✅ **Options capture scope:** options are **live-capture-only, Mandatory for MSC-activated underlyings, Optional otherwise** (tied to MSC activation, Phase 2).
- ✅ **Global / Forex / Crypto:** **deferred to a licensed vendor (D4)** — stay "Future" until then.
- ⏳ **D4 (vendor) selection** remains the one open sourcing decision (the gate for retroactive per-expiry + non-India markets).

> This policy now **governs** `market:onboard` defaults and every future market. Onboarding
> decisions are lookups in §5, not debates; deviations must amend this document.
