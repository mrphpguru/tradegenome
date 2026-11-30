# 19 · Broker connections: every API key in one place (design + phase 1 build)

Owner, 30 Nov 2026: "In my TradeGenome, where we can put all API details — that will be better." → "Do it".

**Why now.** Both CoinDCX keys were refused for ~40 h (29–30 Nov) after the home line's IP changed (the keys are bound to
one IP). The keys lived in a hidden `.env` on the T40 and nothing showed whether they worked. Today the secrets live in
**three files** with no page, no status and no history:

| Key | Lives in | Read by | Used for |
|---|---|---|---|
| CoinDCX read (`COINDCX_API_KEY/SECRET`) | `bots/tradegenome_sentinel/.env` | Sentinel `account/client.py` | balances, positions, orders, ledger |
| CoinDCX trade (`COINDCX_TRADE_KEY/SECRET`) | same | Sentinel `protect/orders.py`, `auto/orders.py` | Place SL, Close, trailing SL, ▶ Place |
| SmartAPI (`SMARTAPI_CLIENT_ID/CODE/MPIN/TOTP_SECRET/HISTORICAL_API_KEY`) | Laravel `.env` | `app/Domain/BrokerFeed` | bars, quotes, chains (primary feed) |
| Kotak Neo (`KOTAK_CONSUMER_KEY/SECRET`, `NEO_FIN_KEY`, `MOBILE`, `UCC`, `MPIN`, `TOTP_SECRET`) | `sidecar/.env` | Python sidecar | quotes, chains, positions |
| Fyers (`FYERS_API_ID/SECRET`, `PIN`, `TOTP_SECRET`) | `sidecar/.env` + Laravel `.env` | sidecar + Laravel | bars, chains (backup) |
| TwelveData (`TWELVEDATA_API_KEY`) | Laravel `.env` | Laravel | spare data |
| Telegram bots (trade, ops, Lens) | Sentinel `.env` | Sentinel | alerts |

## 1 · The page: `/admin/connections` (sidebar "Connections")

One row per key, the same look as the auto trade panel (DS-1, checked at 400 and 1366 px):

```
┌ Broker connections ────────────────────────────────────────────────┐
│ CoinDCX · read key            🔴 refused since 29 Nov 00:23 IST     │
│   balances, positions, orders · bound IP must be 49.37.3.187 (now)  │
│   ····a91F · saved 30 Nov 17:40 by you · in TradeGenome             │
│   [Replace key…]                                                    │
│ CoinDCX · trade key           🟢 works (checked 17:41)              │
│   Place SL, Close, trailing SL, ▶ Place                             │
│ SmartAPI                      🟢 feed answering · in .env (phase 2) │
│ Kotak Neo / Fyers / TwelveData / Telegram   … in .env (phase 2/3)   │
│ History: who changed which key, when (never the value)              │
└─────────────────────────────────────────────────────────────────────┘
```

- **Status** comes from the checks that already run: the Feed Guard's key watch (CoinDCX, every 60 s,
  `storage/bot-sentinel/logs/keys_health.json`) and, in phase 2, each feed's own health.
- **This line's IP now** is shown next to every IP-bound key: a mismatch is visible at a glance.
- **Replace key…**: paste the key and secret → your account password again → saved. The page then shows
  "checking…" until the Feed Guard's next look (≤ 60 s) says 🟢 or the exact refusal.

## 2 · Security rules (binding)

1. **Write-only.** A saved secret is never shown again, on any page or endpoint for a browser — not even to you.
   The page shows only the last 4 characters of the key (never of the secret) and when / by whom it was saved.
2. **Encrypted at rest** with Laravel's `encrypted` cast (APP_KEY), like `broker_sessions` tokens today.
3. **Password on every change** (the same re-check and 5-a-minute limit as the auto trade panel). Every change is
   written to `broker_credential_changes` (who, when, which key, old → new last-4, channel) — never the value.
4. **Sentinel reads them only from the T40 itself:** `GET internal/sentinel/credentials/{slot}` needs the Sentinel key
   (`X-Sentinel-Key`) **and** a request from 127.0.0.1. Anything else → 404.
5. **Fallback:** while a key has no row in TradeGenome, its reader keeps using its `.env` value (so moving a key can
   never break a feed). Once a key is saved here and seen working, its `.env` line is removed (owner's yes, per key).
6. Never in chat, git, logs or Telegram. A changed key never leaves the T40.

## 3 · Phases

| Phase | What | Risk |
|---|---|---|
| **1 (built 30 Nov)** | the page, the two tables, CoinDCX read + trade keys managed here, Sentinel reads them (`.env` fallback), the Feed Guard's status shown | none for feeds: CoinDCX is account/orders only |
| 2 | SmartAPI, Fyers, TwelveData into the page (Laravel reads its own table; config fallback); status from `market:health-json` | live feeds: one provider at a time, proven over a session |
| 3 | Kotak + Fyers sidecar (reads from Laravel at start), Telegram tokens | the sidecar restarts with the new source |
| later | a fixed IP for broker calls (doc 16 options A/B) so an IP change never breaks a key again | |
