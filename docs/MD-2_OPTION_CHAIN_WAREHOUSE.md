# MD-2 — Option-Chain OI Warehouse

> Canonical for the derivatives OI archive: full-chain CE/PE OI/LTP snapshots for
> the watch set, captured forward (intraday) from Kotak and backfilled (EOD) from
> exchange bhavcopy. The substrate for PCR/OI-trend, buildup detection, max-pain and
> backtesting (roadmap Phase 3 — Derivatives Intelligence). Builds on KN-2 (live
> quote seam) and MC-1 (cockpit). Read with `docs/SA-3_MARKET_DATA.md` §4 and
> `docs/marketdataarchitecture.md`.

## 1. Principle

Market data is external fact → **stored** (unlike trader analytics, which stays
derive-on-read). These tables are **global reference data — no `user_id`** (like
`instrument_master`). We persist the **raw** per-strike OI/LTP/volume; **PCR, ΔOI,
buildup classification and max-pain are derived on read**, so formula changes (e.g.
the PCR ±5 definition) never require re-capturing history.

## 2. Locked decisions (owner, 2026-06-10)

- **Full chain** (all strikes), **nearest expiry only, auto-roll** on expiry.
- Underlyings: **Natural Gas, Crude (MCX) · Nifty, Bank Nifty (NSE) · Sensex (BSE)**.
- **Permanent archive — no deletion.** Lens = expiry-to-expiry cycles + trailing 1y.
- **Cadence: every 5 min**, forward, during market hours.
- Two ingestion paths: **Kotak intraday (forward)** + **bhavcopy EOD (history)**.

## 3. The hard constraint

Kotak's feed is **live-only — no historical OI**. Intraday 5-min history can only
accrue from the day capture is switched on. The trailing year comes from **free
exchange bhavcopy** (per-contract **EOD** OI), ingested as one capture/day with
`source='bhavcopy'`. So the archive = EOD daily (past, backfilled) + 5-min intraday
(forward). There is no source for *past intraday* OI.

## 4. Schema

```
option_chain_captures   header: underlying, exchange, expiry_date, captured_at,
                        future_ref (front-future LTP), atm_strike, leg_count,
                        status (ok|partial|failed), source (kotak|bhavcopy)
                        unique(underlying, expiry_date, captured_at, source)
option_chain_strikes    capture_id, strike, ce_oi/ce_ltp/ce_volume,
                        pe_oi/pe_ltp/pe_volume
```

OI/volume are integers; prices decimal(16,4). `status` flags partial/failed captures
so gaps are visible. Partition `option_chain_strikes` by month later if volume
demands (deferred — ~28M rows/yr at full chain × 5 underlyings; indexes suffice for
now). No bcmath money rules here (not P&L).

## 5. Capture mechanism (slice ① — SHIPPED & verified live 2026-06-10)

- `MarketSession` — coarse IST hours gate (NSE 09:15–15:30, MCX 09:00–23:30,
  weekdays). **Holidays not modelled yet** (would capture frozen prior-session OI).
- `OptionChainCaptureService` — per underlying: resolve nearest expiry (auto-roll) +
  front future (ATM ref), batch-quote every CE/PE leg through `MarketQuoteProvider`
  (chunked, `marketdata.capture.chunk_size`=50), fold to per-strike rows, persist a
  capture + strikes in a transaction. Status = ok/partial/failed by quoted-leg count.
- `market:capture-chains` command (`--force` ignores the hours gate); scheduled every
  5 min weekdays 09:00–23:35 IST, `withoutOverlapping`, gated by
  `MARKETDATA_CAPTURE_ENABLED`. Config: `config/marketdata.php`.
- First live run captured all five full chains: NG 91 strikes / Crude 202 / Nifty 225
  / Bank Nifty 406 / Sensex 179. Test: `OptionChainCaptureServiceTest`.

## 6. Status / remaining slices

- **① Schema + forward capture — SHIPPED.** (Also stores `future_oi` for buildup.)
- **② Derivations (read) — SHIPPED & verified live 2026-06-10.** `OptionChainAnalytics`
  builds an `OptionChainView` from the latest capture + that day's opening capture:
  PCR (full / ATM / ±band), **max pain** (Σ writer payout minimised), **expected range**
  (front-future ± ATM straddle), per-strike **ΔOI vs day-open** (→ `topCeAdditions`
  resistance / `topPeAdditions` support), and underlying **OI buildup** (`OiBuildup`:
  Δprice × Δfutures-OI → long/short buildup / unwinding / covering). `market:chain-view
  <underlying>` prints it. Live: NG showed PE building at 260 (+50k) = support, max pain
  305; Nifty max pain 23,300, range 22,893–23,578. Tests: `OptionChainAnalyticsTest`.
- **③ Bhavcopy EOD backfill — SHIPPED; NSE verified live 2026-06-10.** `BhavcopySource`
  per exchange (`UdiffFoBhavcopy` for NSE+BSE — shared SEBI UDiFF schema, different
  URL; `McxBhavcopy` for MCX), a `BhavcopyDownloader` seam (`HttpBhavcopyDownloader`:
  browser UA + zip extraction, with a **pure-PHP `gzinflate` fallback since ext-zip
  isn't loaded here**), and `BhavcopyBackfillService` (per weekday × underlying →
  one `source='bhavcopy'` capture at nearest expiry, auto-roll, idempotent,
  `--overwrite`). `market:backfill-bhavcopy --from --to --underlying`.
  - **NSE + BSE verified end-to-end live (2026-06-10):**
    - NSE: 2026-06-09 → Nifty 101 strikes (fut 23,331, PCR 0.83), Bank Nifty 190.
    - BSE: Sensex 178 strikes (fut 74,264, PCR 1.13). BSE serves the **uncompressed
      `.CSV`** (uppercase path/ext, `zipped=false`) at `bseindia.com/download/BhavCopy/
      Derivative/...`, gated on a same-origin Referer (the downloader sends one).
    - Future is resolved as the **front-month** (monthly) independent of the option
      expiry, since NSE index options are weekly.
  - **MCX is NOT auto-downloadable.** `mcxindia.com` sits behind Akamai bot protection
    — 403 to server requests even with full browser headers (NSE/BSE return 200), so
    it's an MCX-specific TLS-fingerprint/IP gate, not fixable via headers. **Forward
    MCX OI (NG, Crude) is already captured via Kotak (slice ①); only MCX *historical*
    backfill is blocked.** Paths if needed: a headless browser to pass Akamai, a local
    manually-downloaded-CSV ingest (parser is fixture-tested but its real column layout
    is unconfirmed without a sample file), or a third-party MCX EOD vendor.
  - Tests: `BhavcopyParserTest` (UDiFF + MCX), `BhavcopyBackfillServiceTest`
    (nearest-expiry fold + idempotency).
- **④ Cockpit surfacing — SHIPPED & verified live 2026-06-10.** The cockpit's option
  section now reads from the latest stored capture via `OptionChainAnalytics`
  (compact `ChainSummary` DTO) instead of re-quoting the chain live every poll — PCR
  (ATM / ±band), **max pain**, **expected range**, **OI buildup** pill, and
  **support/resistance** (top ΔOI strikes), with a "chain as of HH:MM" stamp. Price
  stays live; this also removes ~88 live option quotes per 30s poll. Crude's chain
  price-fields are restated in USD alongside its price. `PcrCalculator` (live path)
  is retained but no longer used by the cockpit.

- **⑤ History explorer + UI — SHIPPED 2026-06-11.** `OptionChainHistory::series()`
  returns a per-trading-day `ChainHistoryPoint[]` (price, ATM, PCR full/±band, max
  pain, max-pain gap %, OI totals) over a date range from the EOD captures — the
  PCR/max-pain backtesting read model. Shared pure math extracted to `ChainMath`
  (PCR / max pain / band; `OptionChainAnalytics` now uses it too). UI: `App\Livewire\
  Market\OptionHistory` at **`/admin/option-history`** (sidebar "Option History") —
  underlying tabs + **1D/1W/1M/3M/6M/1Y** range, summary tiles, **server-rendered SVG
  charts** (Price vs Max-pain, PCR with a 1.0 baseline — no JS-charting dependency,
  Livewire-safe), and a modern daily table (PCR regime pills, coloured next-day column).
  Tests: `OptionChainHistoryTest`.
  - **Edge overlay**: each point carries the realized **next-day return**
    (`ChainHistoryPoint::nextReturn`); the UI buckets avg next-day return + up-day rate
    by signal (PCR <0.9 / 0.9–1.1 / >1.1, pin above/below price) vs an "All days"
    baseline. Descriptive, not predictive. On the backfilled year (Nifty): pin-above
    days were **58% up** vs pin-below **42%** — a visible directional tilt.
  - Edge/table display rows are shaped in the **component**, so the view has **no
    `@php` blocks**: mixing inline `@php(...)` with `@php…@endphp` blocks makes Blade's
    block matcher pair the first `@php` with the first `@endphp` and swallow everything
    between (silent mis-compile). Keep one style per template.

## 7. Operational prerequisite

A gap-free forward archive needs the **server scheduler + an unattended live Kotak
session** (sidecar auto-login via `KOTAK_TOTP_SECRET`, per KN-1) alive through each
session. A dropped session = a logged `failed`/missing capture = a hole. Set
`MARKETDATA_CAPTURE_ENABLED=true` only once that's running.

**Health check.** Shared `CaptureHealth::snapshot()` backs two surfaces:
- CLI `php artisan market:capture-status` — last capture per underlying + age/status,
  **exits non-zero** when the broker session is down or an open market has no capture
  within the 12-min window, so it can drive alerting (`market:capture-status || notify…`).
- Admin page **`/admin/capture-status`** (sidebar "Capture Health") — a 30s-polling
  live monitor: broker + overall-health badges and per-underlying cards (Live / Stale /
  Idle, last time, age, strikes, status). Tests: `CaptureStatusCommandTest`.
