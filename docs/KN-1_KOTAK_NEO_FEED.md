# TradeGenome — Kotak Neo Feed via Python Sidecar (Phase KN-1)

> Canonical for the Kotak Neo integration. Supersedes the SmartAPI feed as the
> **primary** broker (the owner trades on Kotak Neo). Builds on the IMP-1 import
> seam (`NormalizedRow`) and the `BrokerExecutionFetcher` contract. Read with
> `docs/TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md` §8.3 (the A/B fork — we chose **B**).

## 1. Decision: Python sidecar (Option B)

The owner trades on Kotak Neo and wants **trades, positions, and live data**.
Kotak ships an official Python SDK (`neo_api_client`, `Kotak-Neo/Kotak-neo-api-v2`)
that handles the multi-step auth and the live websocket. Re-implementing those in
PHP would be slow and fragile, so a **FastAPI sidecar wraps the SDK** and Laravel
talks to it over internal HTTP. The sidecar also bootstraps the FastAPI service the
AI layer (Tier C) needs anyway.

```
  Kotak Neo  ──REST / WS──►  sidecar/ (FastAPI + neo_api_client)
                                  │  internal HTTP (shared-secret header)
                                  ▼
                            Laravel KotakNeo provider
                            (BrokerExecutionFetcher + BrokerSessionProvider)
                                  ▼
            "Fetch from broker" → compose → dedup gate → cockpit  (reused ✓)
```

Laravel stays the brain (UI, domain, storage, dedup). The sidecar is a thin broker
worker holding **one** Kotak session (single-tenant — one account).

## 2. Auth (better than feared)

The v2 SDK is **TOTP + MPIN**, not a per-day OTP:

```python
client.totp_login(mobile_number=..., ucc=..., totp=<6-digit>)
client.totp_validate(mpin=<MPIN>)
```

So if a **TOTP secret** is set up on the Kotak account (`KOTAK_TOTP_SECRET`), the
sidecar generates the code itself → **hands-off daily login** (like SmartAPI's
TOTP). Without a stored secret, the trader passes the current authenticator code
once per day (`kotak:connect --totp=123456`). MPIN completes 2FA.

## 3. Sidecar API (internal — guarded by `X-Sidecar-Key`)

| Method | Path | Does |
|---|---|---|
| POST | `/session/login` | `totp_login` + `totp_validate`; holds the client in memory |
| GET  | `/session/status` | `{connected: bool, since: iso}` |
| POST | `/session/logout` | drop the session |
| GET  | `/positions` | `client.positions()` → **clean shape** (Kotak quirks stay in Python) |
| GET  | `/tradebook` | `client.trade_report()` → clean fills |
| GET  | `/orderbook` | `client.order_report()` |
| GET  | `/holdings` | `client.holdings()` |

The sidecar **normalizes Kotak's raw field names into a stable JSON contract** so
Laravel never depends on the SDK's field spellings. Positions clean shape:

```json
{ "symbol": "NIFTY 23500 CALL 26 MAY NSE", "exchange": "NSE",
  "buy_qty": 65, "buy_avg": "202.80", "sell_qty": 65, "sell_avg": "216.60",
  "realized_pnl": "897.00", "net_qty": 0, "product": "NRML" }
```

## 4. Laravel side (`app/Domain/BrokerFeed/Providers/KotakNeo/`)

| Piece | Role |
|---|---|
| `KotakNeoSidecarClient` | HTTP wrapper to the sidecar (adds the shared-secret header) |
| `KotakNeoPositionNormalizer` | clean position JSON → `NormalizedRow` (closed round-trips, `net_qty == 0`) |
| `KotakNeoExecutionFetcher` | `implements BrokerExecutionFetcher` — `/positions` → normalize |
| `KotakNeoSessionProvider` | `implements BrokerSessionProvider` — `isConnected()` proxies `/session/status` |

The active provider is **config-switched**: `BROKER_FEED_DEFAULT=kotakneo` binds the
Kotak implementations behind the contracts; everything downstream (the
"Fetch from broker" button, the import workspace, the row-level dedup) is unchanged.
`kotak:connect` performs the daily login; `kotak:status` shows session state.

## 5. Env keys (gitignored — set them yourself, never commit)

```text
BROKER_FEED_DEFAULT=kotakneo
KOTAK_SIDECAR_URL=http://127.0.0.1:8765
KOTAK_SIDECAR_SECRET=<shared secret, same value in sidecar/.env>
# sidecar-only (sidecar/.env):
KOTAK_CONSUMER_KEY / KOTAK_CONSUMER_SECRET   # devportal → DefaultApplication → Production Keys
KOTAK_MOBILE or KOTAK_UCC
KOTAK_MPIN
KOTAK_TOTP_SECRET                            # optional → hands-off login
KOTAK_ENVIRONMENT=prod
```

**Security:** the Consumer Key pasted in chat earlier must be **rotated**. The
sidecar holds the live session in memory only; secrets live in `sidecar/.env`
(gitignored). The shared secret stops anything but Laravel calling the sidecar.

## 6. Phasing

- **KN-1 (this doc):** sidecar + auth + **executions** (positions/tradebook) → import. ✅ connection verified live 2026-06-07.
- **KN-2 · live market data — VIABLE on Kotak** (verified against the official Kotak Neo API
  docs 2026-06-07): **Quotes API** (LTP, current-day OHLC snapshot, market depth, circuit
  limits) + **NEO Websocket** (streaming scrip/index/depth, ≤200 scrips). Feeds cockpit
  market-context tiles + forward candle capture.
- **KN-3 · live websocket** — the same NEO Websocket pushed via Redis → live cockpit.
- **NOT available from Kotak: HISTORICAL candle time-series.** The Quotes `ohlc` is current-day
  only. Historical candles (for MFE/MAE on past trades, backtests) must come from **SmartAPI
  Historical Data** (key-gated) or a **third-party vendor**. See `docs/marketdataarchitecture.md`
  and [[project-smartapi-key-scope]].

## 7. Runtime

- **Dev:** `uvicorn` runs alongside the app (added to `composer dev`). SDK needs
  Python **3.10–3.13** — the dev box has 3.14, so the sidecar uses a pinned venv
  (`py -3.13 -m venv sidecar/.venv`). Live data needs the process alive 09:15–15:30 IST.
- **Prod:** a separate always-on service during market hours.

## 8. Status

KN-1 scaffolding built; **live-pending**: a real Kotak login + a position book to
confirm the SDK's exact field names (the sidecar normalizer has best-effort
fallbacks + logs raw on mismatch). Laravel side is `Http::fake`-tested against the
sidecar contract.
