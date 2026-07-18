# WebSocket Spike — SmartAPI (and Neo) streaming feed for option chains

## ✅ SPIKE RESULT — PASSED (run live 2026-07-17 on prod, isolated /tmp/wsspike venv)
Ran against real SmartAPI creds (login via `SMARTAPI_HISTORICAL_API_KEY` + MPIN + TOTP → jwt + feed_token).
- **Connects:** `SmartWebSocketV2` opened, authed, subscribed — no issue.
- **OI IS in the stream:** SnapQuote (mode 3) message carries `open_interest`, `open_interest_change_percentage`,
  `last_traded_price`, `volume_trade_for_the_day`, `best_5_buy_data`/`best_5_sell_data` (5-level depth) per
  token. Exactly what chain capture needs — not just LTP. (Sample tick: NIFTY 24350CE ltp=115.30 oi=3,570,385.)
- **Token cap ≥ 582 on ONE connection:** subscribed all 582 NIFTY tokens across 3 expiries at once →
  **582/582 streamed.** (Angel's documented ceiling is ~1,000/connection, up to 3 connections/session ≈
  ~3,000 tokens — enough for NIFTY ×4 + SENSEX ×4 streaming on a single session.)
- **Verdict: WebSocket is a viable capture backbone.** Push eliminates the per-minute request → no cURL-28
  timeouts, no 60s cadence, no missing minutes, and no per-request rate ceiling. This is the real fix.

**Still to verify before building the pipeline:** tick freshness/rate during LIVE market (test was after
close, so ticks were last-state snapshots), reconnect/missed-tick behaviour, and whether a fresh WS login
disturbs the capture SmartAPI session (mitigated in the spike by running `feed:ensure` after — session
stayed "already live", so no conflict observed). Spike artifacts left on prod: `/tmp/wsspike` venv,
`/tmp/ws_spike.py`, `/tmp/ws_cap.py`.

---


> Goal: decide whether a **push** (websocket) feed can replace/augment **poll** capture and eliminate
> the whole class of loss (cURL-28 timeouts, cadence overruns, missing minutes) that polling suffers.
> This is a DISCOVERY spike — answer the open questions, don't build the pipeline yet.

## Why this matters
Every capture loss we have is a *polling* artifact: one request per minute per chain, which can time out
or push the cycle past 60s. A websocket streams ticks continuously; we aggregate minute snapshots
locally, so there is **no per-minute request to fail and no cadence to overrun.** It is the only path
that beats the per-account rate ceiling (a stream is one subscription, not N requests/min).

## The open questions the spike must answer
1. **Token cap per connection.** Kotak Neo WS ≈ 200 scrips (too small for full chains). **SmartAPI WS
   (SmartWebSocketV2) cap = ?** — the single most important number. If it's ~1,000+, one connection can
   carry a full NIFTY chain (448) or several near-ATM chains. Verify empirically.
2. **Multiple connections.** Can we open N concurrent WS sessions (per account) to multiply the cap? Any
   per-account connection limit?
3. **Data completeness.** Does the WS quote/depth message carry OI, LTP, volume per strike (what capture
   needs), or only LTP? (Angel modes: LTP / Quote / SnapQuote — SnapQuote has OI+depth.)
4. **Latency & tick rate.** How fresh are ticks; can we build clean 1-min snapshots?
5. **Reconnect behaviour.** Drop/resume, missed ticks on reconnect, heartbeat needs.
6. **Auth/session lifetime.** feed_token lifetime; does it share the daily session or need its own?

## Success criteria (spike passes if)
- We connect SmartWebSocketV2 with a live session, subscribe to a real NIFTY option token in SnapQuote
  mode, and observe streaming OI/LTP ticks.
- We establish the real token cap (subscribe increasing counts until it refuses).
- We confirm OI is present in the stream (not just LTP).

## How (isolated, no impact on the Kotak sidecar)
- Fresh venv `/tmp/wsspike` (do NOT touch `sidecar/.venv`). `pip install smartapi-python websocket-client pyotp logzero`.
- Login: `SmartConnect(api_key=SMARTAPI_HISTORICAL_API_KEY).generateSession(CLIENT_CODE, MPIN, TOTP)` →
  jwt (auth_token) + feed_token. TOTP from `SMARTAPI_TOTP_SECRET` via pyotp.
- Pull a NIFTY 21 Jul ATM token from `instrument_master WHERE source='smartapi'` for the subscribe.
- `SmartWebSocketV2(auth_token, api_key, client_code, feed_token)` → subscribe mode 3 (SnapQuote) →
  print first ticks → then ramp subscription count to find the cap.

## Decision this spike feeds
- **If SmartAPI WS cap is large + OI present:** WS becomes the strategic capture backbone (design the
  persistent consumer + tick→minute aggregator + reconnect). Polling stays as fallback.
- **If cap is small / no OI:** WS is only good for underlying prices / candles (as Neo WS already is),
  and chains stay on hardened dual-provider polling per MONDAY_CAPTURE_CONFIG.md.

## Effort
Spike: ~½ day (mostly login + subscribe-format iteration). Full pipeline (if the spike passes): a
separate, larger build — persistent consumer, aggregation, backpressure, reconnect, snapshot writer.
Not before the polling split (Monday) is stable.
