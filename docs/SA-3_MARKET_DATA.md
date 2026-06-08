# TradeGenome — Market Data Sync (Phase SA-3)

> Canonical for SA-3 — instruments, spot/futures quotes, option chain, OI,
> PCR, and the snapshots that feed analysis. Builds on SA-1 (auth/session).
> Read with `docs/TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md` §7 (M3 pipe) /
> §8, and [[project-smartapi-key-scope]] for the key requirement.

## 1. Purpose

Pull everything the analysis layer needs about the *market* (not the
trader's executions): the instrument universe, live/last spot and futures
prices, and the full option chain (strike-wise CE/PE OI, change in OI,
LTP) — from which PCR, max pain, and expected range are derived. This is
roadmap **Phase 3 (Derivatives Intelligence)** + the market-context tiles
of the dashboard, and the substrate for Phase 4 (liquidity) later.

## 2. Status: NOT STARTED. Scrip master unblocked; REST data needs a Trading key.

Nothing built yet. Live probes 2026-06-06 established the data surfaces and
the key requirement below.

## 3. The data inventory (what you asked for → how we get it)

| Data | SmartAPI surface | Key needed | Notes |
|---|---|---|---|
| **Instruments** (token, symbol, name, expiry, strike, lotsize, instrumenttype, exch_seg) | public **scrip master** JSON dump | **none** (public) | ✅ works now — 163,637 rows. The token map every other call needs. |
| **Spot / index LTP** (NIFTY, BANKNIFTY, …) | REST `market/v1/quote/` mode `LTP`/`FULL` | **Trading** | NIFTY token `99926000` (NSE). |
| **Futures price** | same quote endpoint (FUTIDX/FUTSTK/FUTCOM tokens) | **Trading** | futures are just instruments in scrip master. |
| **Option chain** (per-strike LTP + **OI**, **change in OI**) | scrip master (option tokens for underlying+expiry) → batch `quote/` mode `FULL` | **Trading** | No single "option chain" endpoint — we assemble it: filter strikes from scrip master, batch-quote, read `opnInterest` per token. |
| **PCR, max pain, expected range** | **derived** from the assembled chain | n/a | computed by us, stored on the snapshot. |
| **Live ticks** (real-time spot/option stream) | **SmartWebSocketV2** | **Market Feeds** (have) | this is **SA-4**, not SA-3. |
| **Historical candles** (backtest/analysis) | `getCandleData` | **Historical Data** key | optional, separate app. |

**Key takeaway:** create a **Trading API key** → it unblocks SA-2 (executions)
*and* all of SA-3's REST market data. The Market Feeds key you have is for
SA-4 streaming only. (Login works with any key, which is why SA-1 passed.)

## 4. Storage — raw external truth, time-series snapshots

Market data is external fact, so unlike analytics it **is stored** (this
does not violate the analytics derive-on-read invariant — analytics still
derives *from* these raw rows). Proposed new tables:

```text
instruments              # mirror of the scrip master, refreshed daily; token-indexed
market_quote_snapshots   # spot/futures LTP+OHLC+OI at a captured_at
option_chain_snapshots   # per underlying+expiry+captured_at: strikes, CE/PE OI, chgOI, LTP
                         #   + derived PCR, max_pain, expected_range
```

Snapshots are time-stamped so intraday OI build-up / unwinding and PCR
drift are analysable later. Cadence (e.g. every N minutes during market
hours) runs on the always-on worker (§8.5 hosting dependency).

## 5. Proposed slices

- **SA-3a · Instruments ingestion** — fetch scrip master → upsert
  `instruments`, daily refresh command. **Unblocked, buildable now** (no
  key); everything else needs the token map this produces.
- **SA-3b · Quote sync** — spot + futures LTP/OHLC/OI snapshots (Trading key).
- **SA-3c · Option chain assembly** — build the chain from scrip master +
  batch quotes; compute + store PCR / max pain / range (Trading key).
- **SA-3d · Scheduling** — periodic capture during market hours.

## 6. Bounded context

Extend `app/Domain/BrokerFeed/` with a market-data side:
`Providers/SmartApi/SmartApiMarketClient` (quote/batch-quote),
`SmartApiScripMasterClient` (public dump), `Services/OptionChainAssembler`,
`Services/MarketDataSync`, snapshot models + repositories, and a
provider-agnostic `MarketDataProvider` contract (Kotak/other later).

## 7. Open questions

1. Confirm one **Trading** key covers both SA-2 and SA-3 REST (expected yes).
2. Quote batch size limit per request (affects chain assembly chunking).
3. Snapshot cadence + retention (how granular for analysis vs storage cost).
4. Underlyings/expiries to track by default (NIFTY, BANKNIFTY, FINNIFTY,
   CRUDEOIL, NATURALGAS, GOLD, SILVER per the roadmap watchlist).
