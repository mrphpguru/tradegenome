#!/usr/bin/env python3
"""
WS SHADOW consumer (SmartAPI) — validation capture, runs PARALLEL to polling, trusted by no one.

Streams the SmartAPI SnapQuote feed for a chosen underlying's chain, aggregates ticks into 1-minute
snapshots, and writes them to the SAME warehouse tables but tagged source='ws_shadow' — so it never
mixes with real ('kotak'/'smartapi') captures and the analyst/scorer (which read only kotak/smartapi)
ignore it entirely. We then compare ws_shadow vs the polled capture minute-by-minute (compare.sql) to
decide whether WS is trustworthy enough to become primary.

STATUS: skeleton for Monday 2026-07-20 live validation. Core loop works (proven by ws_spike/ws_cap).
NOT hardened — see TODOs (reconnect backoff, expiry roll, futures ref/atm, multi-connection sharding).
Do NOT let this become the primary capture until it matches polling across full live sessions.

DB writes go through the `mysql` CLI (root socket auth on prod) — no extra driver needed. Run on prod in
the isolated spike venv (has smartapi-python + pyotp already):
  cd /var/www/tradegenome
  UNDERLYING=NIFTY EXPIRY=2026-07-21 /tmp/wsspike/bin/python sidecar/ws_shadow_smartapi.py
Then validate with sidecar/ws_shadow_compare.sql.
"""
import os, re, sys, time, threading, subprocess
from datetime import datetime, timezone, timedelta

UNDERLYING = os.environ.get("UNDERLYING", "NIFTY")
EXPIRY = os.environ.get("EXPIRY")           # e.g. 2026-07-21; None = nearest
APP = "/var/www/tradegenome"
IST = timezone(timedelta(hours=5, minutes=30))

def env(key):
    for line in open(f"{APP}/.env"):
        m = re.match(rf'^{key}=(.*)$', line.strip())
        if m:
            return m.group(1).strip().strip('"').strip("'")
    return None

def sql(q):
    return subprocess.check_output(["mysql", "-N", "tradegenome", "-e", q]).decode()

# --- token map: SmartAPI token -> (strike, option_type, expiry) for this chain ---
exp_filter = f"AND expiry_date='{EXPIRY}'" if EXPIRY else \
    "AND expiry_date=(SELECT MIN(expiry_date) FROM instrument_master WHERE source='smartapi' " \
    f"AND name='{UNDERLYING}' AND option_type IN('CE','PE') AND expiry_date>=CURDATE())"
rows = sql(f"SELECT instrument_token, strike_price, option_type, expiry_date FROM instrument_master "
           f"WHERE source='smartapi' AND name='{UNDERLYING}' AND option_type IN('CE','PE') {exp_filter}")
meta = {}
for line in rows.splitlines():
    tok, strike, otype, exp = line.split("\t")
    meta[tok] = (float(strike), otype, exp)
if not meta:
    print("no tokens found for", UNDERLYING, EXPIRY); sys.exit(1)
expiry = next(iter(meta.values()))[2]
print(f"shadowing {UNDERLYING} {expiry}: {len(meta)} tokens")

import pyotp
from SmartApi import SmartConnect
from SmartApi.smartWebSocketV2 import SmartWebSocketV2

api_key = env("SMARTAPI_HISTORICAL_API_KEY")
obj = SmartConnect(api_key=api_key)
sess = obj.generateSession(env("SMARTAPI_CLIENT_CODE"), env("SMARTAPI_MPIN"),
                           pyotp.TOTP(env("SMARTAPI_TOTP_SECRET")).now())
jwt = sess["data"]["jwtToken"].replace("Bearer ", "")
feed = obj.getfeedToken()

latest = {}            # token -> {oi, ltp, vol} last tick
lock = threading.Lock()

def on_data(wsapp, msg):
    if isinstance(msg, dict) and "token" in msg and msg["token"] in meta:
        with lock:
            latest[msg["token"]] = {
                "oi": int(msg.get("open_interest") or 0),
                "ltp": (msg.get("last_traded_price") or 0) / 100.0,      # paise -> rupees
                "vol": int(msg.get("volume_trade_for_the_day") or 0),
            }

def on_open(wsapp):
    print("WS open -> subscribe", len(meta), "tokens (SnapQuote)")
    sws.subscribe("shadow", 3, [{"exchangeType": 2, "tokens": list(meta.keys())}])

sws = SmartWebSocketV2(jwt, api_key, env("SMARTAPI_CLIENT_CODE"), feed)
sws.on_open = on_open
sws.on_data = on_data
sws.on_error = lambda w, e: print("WS error:", e)
sws.on_close = lambda w: print("WS closed")   # TODO: reconnect with backoff

def flush_minute():
    """Every minute, fold the latest ticks into one shadow snapshot and persist."""
    while True:
        now = datetime.now(IST)
        time.sleep(60 - now.second)            # align to minute boundary
        minute = datetime.now(IST).replace(second=0, microsecond=0)
        with lock:
            snap = dict(latest)
        if not snap:
            continue
        strikes = {}   # strike -> row
        for tok, t in snap.items():
            strike, otype, _ = meta[tok]
            r = strikes.setdefault(strike, {"ce_oi": 0, "ce_ltp": None, "ce_volume": 0,
                                            "pe_oi": 0, "pe_ltp": None, "pe_volume": 0})
            side = "ce" if otype == "CE" else "pe"
            r[f"{side}_oi"], r[f"{side}_ltp"], r[f"{side}_volume"] = t["oi"], t["ltp"], t["vol"]
        write_snapshot(minute, strikes)
        print(minute.strftime("%H:%M"), "shadow flushed:", len(strikes), "strikes")

def write_snapshot(minute, strikes):
    cap_at = minute.astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:00")
    seg = "nse_fo" if UNDERLYING != "SENSEX" else "bse_fo"
    # capture row (idempotent per underlying+expiry+minute+source)
    sql(f"INSERT INTO option_chain_captures (underlying,exchange,expiry_date,captured_at,leg_count,"
        f"status,source,created_at,updated_at) VALUES ('{UNDERLYING}','{seg}','{expiry}','{cap_at}',"
        f"{len(strikes)*2},'ok','ws_shadow',NOW(),NOW()) ON DUPLICATE KEY UPDATE leg_count=VALUES(leg_count)")
    cid = sql(f"SELECT id FROM option_chain_captures WHERE underlying='{UNDERLYING}' AND expiry_date="
              f"'{expiry}' AND captured_at='{cap_at}' AND source='ws_shadow' LIMIT 1").strip()
    if not cid:
        return
    sql(f"DELETE FROM option_chain_strikes WHERE capture_id={cid}")
    vals = ",".join(
        f"({cid},{s},{r['ce_oi']},{r['ce_ltp'] or 'NULL'},{r['ce_volume']},"
        f"{r['pe_oi']},{r['pe_ltp'] or 'NULL'},{r['pe_volume']})"
        for s, r in strikes.items())
    sql(f"INSERT INTO option_chain_strikes (capture_id,strike,ce_oi,ce_ltp,ce_volume,pe_oi,pe_ltp,"
        f"pe_volume) VALUES {vals}")

threading.Thread(target=flush_minute, daemon=True).start()
sws.connect()
