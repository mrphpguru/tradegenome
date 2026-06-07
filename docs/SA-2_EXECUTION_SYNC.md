# TradeGenome — Broker Execution Sync (Phase SA-2)

> Canonical for SA-2. Builds on SA-1 (`docs/SA-1_SMARTAPI_CONNECTION.md`)
> and reuses the IMP-1 import seam (`docs/IMP-1_BROKER_IMPORT.md`).

## 1. Purpose

Pull the day's executions from the broker feed instead of re-keying / CSV
upload. SA-2's design choice: **fetch from SmartAPI and emit the exact same
`NormalizedRow` the Kotak CSV parser produces**, so feed data flows into the
existing IMP-1 composition + `ImportTradeDraftsAction` materialisation path
unchanged. The seam is `App\Domain\BrokerImport\DTOs\NormalizedRow`.

## 2. Status

**SA-2a (fetch) — built, faked-tested, live-BLOCKED.**

| Piece | File |
|---|---|
| Client methods | `SmartApiClient::getPositionBook()`, `getTradeBook()` |
| Normalizer | `SmartApiPositionNormalizer` — position book → NormalizedRow[] (closed round-trips only, `netqty == 0`) |
| Fetcher | `BrokerExecutionFetcher` contract + `SmartApiExecutionFetcher` |
| Command | `broker:sync-executions {--user=} {--date=} {--raw}` (read-only smoke) |
| Tests | `SmartApiPositionNormalizerTest` (5) + `SmartApiExecutionFetcherTest` (2) |

**SA-2b (materialise + UI) — SHIPPED 2026-06-06 (fake-tested, live-blocked).**
The "Fetch from broker" source is wired into the IMP-1 workspace:

| Piece | File |
|---|---|
| Source value | `BrokerSource::SmartApiPositions` (+ import note in `ImportTradeDraftsAction`) |
| Fetch action | `BrokerImportWorkflow::fetchFromBroker()` — third `uploadMode='broker'`; gated on `BrokerSessionProvider::isConnected()`; fetched rows flow through the same `markAndSerialize` **dedup gate** (§14 of IMP-1) into the compose step |
| Idempotency | reuses the row-level `dedup_key` from IMP-1 §14 — instrument-on-a-trading-day, so a fetch even dedups against prior **CSV** imports of the same day (cross-source). Feed rows leave timestamps null → date-keyed |
| Scheduled opt-in | `broker:sync-executions --all` sweeps every **connected** user (read-only — reports availability, never auto-composes); registered in `routes/console.php`, gated by `config('brokerfeed.auto_sync')` (default off) |
| Tests | `BrokerFetchWorkflowTest` (4) + `BrokerSyncExecutionsCommandTest` (2) |

Design line held (owner decision, option **a**): **automate ingestion only.**
Connecting a broker *is* the automation opt-in; manual users never connect and
keep CSV/PDF upload. Composition + reflection stay human. Goes live on the key
swap below — no code change, the fetcher is already abstracted behind the contract.

## 3. ⚠ Blocker — Trading-API key required

Live verification on 2026-06-06 returned **"Invalid API Key"** on
`getPosition`, even though SA-1 login + `getProfile` succeed with the same
key. Cause: the configured `SMARTAPI_CLIENT_ID` is from a **Market Feeds**
app. SmartAPI scopes keys by app type — order/trade/position endpoints
(Trading API) reject a Market Feeds key.

**Fix:** create a **Trading API** app on the SmartAPI portal and use that
key for REST trading/market calls. Likely shape:

- `SMARTAPI_CLIENT_ID` = **Trading API** key (login + positions/orders/quotes)
- keep the Market Feeds key for SA-4's streaming websocket (future
  `SMARTAPI_FEEDS_KEY`).

Open question being investigated: confirm exactly which key types each
endpoint family needs, and whether one Trading key covers both SA-2 (orders)
and SA-3 (REST market data), leaving the Feeds key solely for SA-4 streaming.

Until a Trading key is in place, `broker:sync-executions` will fail live;
the normaliser/fetcher are already proven against faked SmartAPI payloads,
so SA-2a is "ready on key swap."

## 4. Scope notes

- Position book is **current-day only**; historical days still use IMP-1
  CSV / contract-note import.
- Strike scaling left unmapped until confirmed against a live Trading-API
  position book (underlying / optType / expiry are mapped from discrete
  SmartAPI fields, which are safe).
- Exchange codes normalised to the IMP-1 `{NSE, MCX, BSE}` vocabulary
  (NFO/CDS → NSE, BFO → BSE, MCX → MCX).
