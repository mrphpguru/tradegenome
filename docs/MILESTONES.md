# TradeGenome — Milestones

Short, dated notes marking meaningful checkpoints. Newest first.

## 2026-06-12 — MD-4: Bloomberg-style Price Terminal

**A dark, full-page candlestick terminal over the live SmartAPI historical-candle
source — the first price-chart surface in the product.**

- **Surface**: `/admin/terminal/price` → `App\Livewire\Market\PriceTerminal`
  (`layouts.terminal`, sidebar entry "Price Terminal", cross-linked with the OI Terminal).
- **Data**: uses `SmartApiMarketDataProvider::candlesForRow()` **directly** (real candles
  regardless of `MARKETDATA_CANDLE_PROVIDER`). Instrument search over `source='smartapi'`
  rows (index / future / stock / active option); timeframe `5m/15m/1h/1d`; range
  `1D/1W/1M/3M/1Y`; on-demand fetch, pushed to the chart via a Livewire `chart-data` event.
  Daily bars keyed by date; intraday shifted to IST wall-clock on the time axis.
- **Charting**: TradingView **Lightweight Charts**, **vendored via npm/Vite** (not CDN) —
  dynamically imported so it ships as a separate ~52kb-gzip lazy chunk loaded only on this
  page (`resources/js/price-terminal.js`). Candles + volume pane, crosshair, dark theme.
- **Coverage note**: works for cash/futures/index and active options; expired-option
  symbols don't resolve (scrip master purges them — see the candle coverage finding below).
- **Tests**: `PriceTerminalTest` (4). Full suite **531 passing** (only the PHPUnit-12 baseline fails).

## 2026-06-12 — MFE-2 Step B live + candle coverage finding

**MFE/MAE candle source is live via SmartAPI Historical Data — verified end-to-end —
with a hard, evidence-backed limit on option coverage.**

- **Live activation**: Historical Data key (`SMARTAPI_HISTORICAL_API_KEY`) confirmed and
  wired. Key learning: SmartAPI ties historical entitlement to the **session's app key**,
  so the candle path must *log in* with the historical key (feeds-key login + historical
  header is rejected). `SmartApiMarketDataProvider` now runs its own historical-key login
  (singleton, memoized). `MARKETDATA_CANDLE_PROVIDER=smartapi`. `getCandles()` through the
  real provider returned live RELIANCE daily candles. Suite 527 green.
- **Coverage probe (the decisive finding):**
  - Cash / index / **futures** → ✅ clean candles (RELIANCE: 5 daily bars).
  - **Active** options → ✅ candles return, but **sparse / liquidity-bound** (NIFTY 21200CE:
    5 intraday bars, near-zero volume on deep strikes).
  - **Expired** options → ❌ **unavailable by construction.** SmartAPI's scrip master holds
    **0** expired contracts (earliest expiry `2026-06-16`) — the token is purged at expiry,
    so the provider can't even resolve it. Kotak retains some tokens but has **no historical
    candle API**. (The 98 "expired" Kotak rows are G-Sec parsing artifacts, 0 options.)
- **Implications (binding):**
  1. **MFE/MAE works now** for futures/cash/index, and for options **only if enriched
     before expiry**. A retroactive sweep over already-expired option trades returns nothing.
  2. **Step C must enrich promptly** (same-day / pre-expiry), not as a one-time backfill.
  3. **Historical expired-option analysis needs a vendor** (GDFL / TrueData / similar) —
     SmartAPI cannot supply it. Now an evidence-backed prerequisite for the Expiry Cockpit
     (recorded in `docs/archive/expirycockpit.md`), not speculation.

## 2026-06-12 — MFE-2 Step A: SmartAPI historical-candle provider (built, dark)

**The candle seam now has a real implementation behind it — MFE/MAE is one key
away from going live on past trades.** Built fake-tested / live-the-moment-the-key-
lands, the same pattern as SA-2b.

- **`SmartApiMarketDataProvider`** (`app/Domain/MarketData/Providers/`) implements the
  `MarketDataProvider` candle seam against SmartAPI `getCandleData` (the low-level call
  already existed on `SmartApiClient`). SmartAPI-pinned: resolves a `source='smartapi'`
  token and reuses a SmartAPI session directly (NOT via `BrokerFeedManager`, whose
  `provider()` follows `brokerfeed.default` = Kotak). Returns `[]` on any miss so MFE/MAE
  degrades to null and never errors. Timeframe→interval map; rows→`Candle` DTOs (bcmath).
- **Source-aware resolution**: `InstrumentResolver::resolveInstrument(symbol, market, ref,
  source)` — non-breaking (`resolve()` delegates with `source=null`). Required now that
  Kotak (`source='kotak'`, lowercase `nse_fo`) and SmartAPI (`source='smartapi'`, uppercase
  `NSE/NFO`) instruments coexist; pinning stops a candle call grabbing the wrong token.
- **Config-switched binding** in `DomainServiceProvider::register()`:
  `config('marketdata.candle.provider')` = `fake` (default, dark) | `smartapi`. Plus
  `candle.smartapi_user_id`. `.env` keys added.
- **Instruments loaded**: `instruments:sync` imported **123,903** SmartAPI rows alongside
  the **177,097** Kotak rows.
- **Tests**: 4 new (`SmartApiMarketDataProviderTest`: map candles, empty-on-unresolved,
  source-pinning ignores Kotak token, binding switch). Full suite **526 passing** (only the
  documented PHPUnit-12 `ExecutionStateMachineTest` baseline fails). Dev binding confirmed `fake`.

**Architecture decision recorded same day** (`docs/archive/expirycockpit.md`): the proposed
Expiry Cockpit is deferred to Phase 11/12 and reframed from market-analysis to
*expiry-day execution intelligence*; MFE/MAE (this work) is its prerequisite.

**Next — Step B (live, no code change)**: `php artisan smartapi:probe-candles` to confirm
the **Historical Data** key tier; then set `MARKETDATA_CANDLE_PROVIDER=smartapi` +
`MARKETDATA_CANDLE_USER_ID` + the key. Then a throttled backfill command (MFE-3) and review/
replay display. Known risk: historical candles for **expired option** contracts may be
sparse — validate first on a futures/cash trade.

## 2026-06-07 — Broker feed live + Market Data seam (MFE/MAE)

**The trading day can now flow from broker → execution, and the market-data
foundation has its first working consumer.**

- **Kotak Neo connection verified live end-to-end** (TOTP → MPIN, hands-off) via
  the FastAPI sidecar — Kotak is the primary broker, SmartAPI the alt. Account is
  empty, so live field-name confirmation against a real fill is the one open item.
- **Broker import is provider-correct**: the fetcher declares its own provenance
  (`source()`), the provider switch resolves lazily, and fetched fills materialize
  as native executions with the right environment + provenance + dedup. Sidebar now
  has a Broker section (Fetch / Import).
- **Market Data architecture chosen and seeded**: north-star documented; **Consumer
  #1 = MFE/MAE** built fake-tested — `MarketDataProvider` seam + `MfeMaeAnalyzer`
  (R on the existing planned-risk basis) + stored excursion columns + enrichment
  action/command, all outside the deterministic replay path. Lights up the moment a
  real **historical** candle source is wired (SmartAPI Historical Data key or a data
  vendor — Kotak has live quotes/websocket but no historical candle series).
- **Invariant captured**: execution-environment (how/regime) and import-provenance
  (where/source) are orthogonal — canonical in IMP-1 §15.
- **Health**: 477 tests passing (only the documented PHPUnit-12 baseline fails).

Committed on `feat/broker-feed-market-data`.

**Next**: a real **historical** candle source (SmartAPI Historical Data key or a data
vendor — Kotak has live data but no historical candle series) to activate MFE/MAE on
past trades; then
MFE-3/4/5 (review display → descriptive aggregates → coaching).
