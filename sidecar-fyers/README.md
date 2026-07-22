# Fyers Market-Data Sidecar

Sibling of the Kotak sidecar (`../sidecar/`), **fully isolated**: own venv, own port (8766), own
shared secret. It never touches the Kotak sidecar. Exists because `fyers-apiv3` needs a modern
`websockets` while the Kotak SDK pins `websockets==8.1` — they cannot share a venv.

## Why Fyers
Whitelisted from the prod IP on 2026-07-22. Best data of the three brokers: WS streams OI natively
(5,000 symbols/connection), native `optionchain`, and `history` (the candle gap Kotak lacks).

## Auth (refresh-token flow — no daily browser step after the first)
1. **First token (one-time, needs the owner):** open the auth URL, log in. Fyers redirects to
   `/api/fyers/callback`, which stores the code in `storage/app/fyers/authcode.json`. The sidecar
   exchanges it on first call into `storage/app/fyers/token.json` (access + refresh token).
2. **Daily refresh (unattended):** the sidecar refreshes the access token from the refresh token +
   `FYERS_PIN`. Refresh tokens last ~15 days, so the browser step recurs only fortnightly.

## Run
    systemctl start tradegenome-sidecar-fyers      # port 8766
    curl -s localhost:8766/health                  # liveness (no auth)
    curl -s -H "X-Sidecar-Key: $FYERS_SIDECAR_SECRET" localhost:8766/session/status

## Env (.env, shared with the app)
    FYERS_API_ID, FYERS_API_SECRECT_ID, FYERS_API_NAME, FYERS_API_REDIRECT_URL   # app creds
    FYERS_PIN            # login PIN — required for unattended refresh
    FYERS_SIDECAR_SECRET # shared secret internal callers must send
    FYERS_SIDECAR_PORT   # default 8766

## Endpoints (all require X-Sidecar-Key except /health)
    GET /session/status                       is the Fyers session live
    GET /quotes?symbols=NSE:NIFTY50-INDEX,...  LTP/OI per symbol
    GET /optionchain?symbol=...&strikecount=25 whole chain, OI per strike
    GET /history?symbol=...&resolution=5&range_from=&range_to=   candles
