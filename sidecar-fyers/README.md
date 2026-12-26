# Fyers Market-Data Sidecar

Sibling of the Kotak sidecar (`../sidecar/`), **fully isolated**: own venv, own port (8766), own
shared secret. It never touches the Kotak sidecar. Exists because `fyers-apiv3` needs a modern
`websockets` while the Kotak SDK pins `websockets==8.1` — they cannot share a venv.

## Why Fyers
Whitelisted from the prod IP on 2026-07-22. Best data of the three brokers: WS streams OI natively
(5,000 symbols/connection), native `optionchain`, and `history` (the candle gap Kotak lacks).

## Auth (unattended TOTP login — no browser, no human)
Fyers **discontinued refresh tokens on 2026-04-01** (SEBI), so the access token must be minted
daily through a full login. The sidecar does this hands-off from the account's TOTP 2FA seed — the
same pattern the Kotak sidecar uses.

- **Daily (unattended):** `fyers:connect` (scheduled 08:40 IST, gated by `FYERS_AUTO_LOGIN=true`)
  calls `POST /session/login`, which runs `send_login_otp → verify_otp(TOTP) → verify_pin →
  auth_code → access_token` and writes `storage/app/private/fyers/token.json`. Needs
  `FYERS_PIN`, `FYERS_TOTP_SECRET`, and `FYERS_FY_ID` (or a prior token to derive it from).
- **Self-healing:** `token_manager.access_token()` mints on demand too, so the first capture call
  of the day recovers even if the scheduled login didn't run. One mint at a time, 30s failure
  cooldown — no login storm.
- **Fallback (manual, rarely needed):** the one-time browser login at the auth URL still works;
  the `/api/fyers/callback` route stores the code and `/session/activate` consumes it.

> The vagator login host is **undocumented** and has historically moved between `api-t1`/`api-t2`.
> It defaults to `api-t1` and is overridable with `FYERS_VAGATOR_BASE` in `.env` — a wrong host is
> then a one-line fix, not a redeploy. Any login failure surfaces Fyers' raw response.

## Run
    systemctl start tradegenome-sidecar-fyers      # port 8766
    curl -s localhost:8766/health                  # liveness (no auth)
    curl -s -H "X-Sidecar-Key: $FYERS_SIDECAR_SECRET" localhost:8766/session/status

## Env (.env, shared with the app)
    FYERS_API_ID, FYERS_API_SECRECT_ID, FYERS_API_NAME, FYERS_API_REDIRECT_URL   # app creds
    FYERS_PIN            # login PIN — required for unattended login
    FYERS_TOTP_SECRET    # base32 2FA seed — the daily hands-off login
    FYERS_FY_ID          # account login id (recommended; else derived from a prior token once)
    FYERS_AUTO_LOGIN     # =true to enable the scheduled fyers:connect
    FYERS_VAGATOR_BASE   # optional login-host override (default https://api-t1.fyers.in/vagator/v2)
    FYERS_SIDECAR_SECRET # shared secret internal callers must send
    FYERS_SIDECAR_PORT   # default 8766

## Endpoints (all require X-Sidecar-Key except /health)
    POST /session/login                        run the unattended TOTP login (mint a fresh token)
    POST /session/activate                     mint however possible (TOTP / refresh / browser code)
    GET  /session/status                       is the Fyers session live
    GET  /quotes?symbols=NSE:NIFTY50-INDEX,...  LTP/OI per symbol
    GET  /optionchain?symbol=...&strikecount=25 whole chain, OI per strike
    POST /margin {orders:[...]}                 margin of a basket of legs (calculation only, no order)
    GET  /history?symbol=...&resolution=5&range_from=&range_to=   candles
