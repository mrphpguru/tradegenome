# Kotak Neo sidecar (KN-1)

A thin FastAPI service that wraps the official `neo_api_client` SDK and exposes a
small internal HTTP API to Laravel. See `docs/KN-1_KOTAK_NEO_FEED.md` for the why.

## Setup (Windows / PowerShell)

The SDK supports **Python 3.10–3.13** (not 3.14), so pin the venv:

```powershell
cd sidecar
py -3.13 -m venv .venv          # or any 3.10–3.13 interpreter
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
Copy-Item .env.example .env     # then fill in real credentials
```

If you don't have 3.13: install it from python.org (or `winget install Python.Python.3.13`),
then re-run the `py -3.13 -m venv` line.

## Run

```powershell
.\.venv\Scripts\Activate.ps1
uvicorn main:app --host 127.0.0.1 --port 8765 --ws none
```

`--ws none` is required: the Kotak SDK pins `websockets==8.1`, which uvicorn's WS
auto-loader can't import (no `websockets.legacy`). The sidecar is REST-only, so we
disable the WS protocol. (KN-3 live websocket will revisit this.)

`GET /health` should return `{"ok": true, ...}` (no secret needed).

## Tests

Normalizer field-mapping tests (fixtures taken from the official API docs, so they
pin our field names to Kotak's documented schema — see `tests/test_normalizer.py`):

```powershell
.\.venv\Scripts\pip install -r requirements-dev.txt   # one-time
.\.venv\Scripts\python -m pytest -q
```

## Daily login

From Laravel: `php artisan kotak:connect` (add `--totp=123456` if you didn't set
`KOTAK_TOTP_SECRET`). With a TOTP secret, login is hands-off.

## Discovering Kotak's real field names

`neo_client.py` normalizes positions/trades with best-effort field fallbacks. To
confirm against your live account, hit the raw endpoints once connected:

```
GET /positions?raw=1
GET /tradebook?raw=1
```

and adjust the `_pick(...)` key lists in `neo_client.py` if anything is missing.

## Endpoints

All except `/health` require header `X-Sidecar-Key: <KOTAK_SIDECAR_SECRET>`.

- `POST /session/login` `{ "totp": "123456"? }`
- `GET  /session/status`
- `POST /session/logout`
- `GET  /positions[?raw=1]`
- `GET  /tradebook[?raw=1]`
- `GET  /orderbook`
- `GET  /orders`, `GET /positions/net`, `GET /funds` (read back, in our own words: doc 115)
- `POST /margin` (what an order would need; asks only, sends nothing)
- `POST /orders/place`, `POST /orders/cancel`: **off** unless `KOTAK_ORDERS_ENABLED=true` in `sidecar/.env` (owner's switch)
- `GET  /holdings`
