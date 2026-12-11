"""Live index / futures ticks from the Fyers data socket onto the T40's Redis bus (owner 11 Dec 2026: "Nifty live yes").

Display only (docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md §12): the NIFTY chart's forming candle and price line move
with these ticks, as the CoinDCX charts move with CoinDCX trades. Candles, facts, strategies and alerts stay on the
checked 1-minute bars (doc 18: no vendor mixing); nothing here is stored beyond the bus's short buffer.

One process, one websocket, every page: the job subscribes every market in config/markets.json with
`"live_ticks": {"provider": "fyers", "symbol": ...}` and XADDs each tick to `md:ticks:<pair>` as
{"T": exchange ms, "p": price, "src": "fyers"}. The viewer (live/ticks.py BusTicks) answers /api/live/ticks from it.
The access token is the Fyers sidecar's own token file (token_manager, refreshed daily there); it is re-read at every
reconnect, never copied. Runs in this sidecar's venv (fyers-apiv3 pins old libraries Sentinel's venv cannot take).
"""
from __future__ import annotations

import json
import os
import sys
import threading
import time
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
PREFIX = "md:ticks"
MAXLEN = 5000            # ~10 min of a busy index; the page reads only the newest
SILENT_S = 90            # a market-hours silence this long: reconnect (a dead socket may not notice)
MAX_BACKOFF = 60


def subscriptions(repo: Path = REPO) -> dict[str, str]:
    """Fyers symbol → Sentinel pair, for every market whose live ticks come from Fyers."""
    rows = json.loads((repo / "config" / "markets.json").read_text(encoding="utf-8"))["markets"]
    out = {}
    for r in rows:
        lt = r.get("live_ticks") or {}
        if lt.get("provider") != "fyers" or not lt.get("symbol"):
            continue
        venue = json.loads((repo / "contracts" / "venues" / f"{r['venue']}.json").read_text(encoding="utf-8"))
        out[lt["symbol"]] = next(m["pair"] for m in venue["markets"] if m["key"] == r["key"])
    return out


def tick_of(msg, subs: dict[str, str]) -> tuple[str, int, str] | None:
    """(pair, exchange ms, price) of a Fyers SymbolUpdate, or None for acks, errors and other symbols."""
    if not isinstance(msg, dict) or msg.get("symbol") not in subs:
        return None
    try:
        price, at = float(msg["ltp"]), int(msg["exch_feed_time"])
    except (KeyError, TypeError, ValueError):
        return None
    if price <= 0 or at <= 0:
        return None
    return subs[msg["symbol"]], at * 1000 if at < 10**11 else at, repr(price)


def stream(pair: str) -> str:
    return f"{PREFIX}:{pair}"


def _redis():
    import redis
    env = _env()
    return redis.Redis(host=env.get("REDIS_HOST") or "127.0.0.1", port=int(env.get("REDIS_PORT") or 6379),
                       password=env.get("REDIS_PASSWORD") or None, decode_responses=True, socket_timeout=10)


def _env() -> dict:
    out = {}
    for line in (REPO / ".env").read_text(encoding="utf-8").splitlines():
        k, sep, v = line.partition("=")
        if sep and not k.strip().startswith("#"):
            out[k.strip()] = v.strip().strip('"').strip("'")
    return out


def log(*a) -> None:
    print(time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), *a, flush=True)


def run_once(subs: dict[str, str], r) -> None:
    """One socket until it closes or goes silent."""
    sys.path.insert(0, str(Path(__file__).resolve().parent))
    import config
    from fyers_apiv3.FyersWebsocket import data_ws
    token = json.loads(config.TOKEN_FILE.read_text())["access_token"]
    last = {"t": time.monotonic(), "n": 0}
    closed = threading.Event()

    def on_message(msg):
        t = tick_of(msg, subs)
        if t is None:
            if isinstance(msg, dict) and msg.get("s") == "error":
                log("fyers says:", json.dumps(msg)[:200])
            return
        pair, at, price = t
        r.xadd(stream(pair), {"T": at, "p": price, "src": "fyers"}, maxlen=MAXLEN, approximate=True)
        last["t"], last["n"] = time.monotonic(), last["n"] + 1

    def on_open():
        sock.subscribe(symbols=list(subs), data_type="SymbolUpdate")
        log("connected, subscribed", ", ".join(subs))

    sock = data_ws.FyersDataSocket(access_token=f"{config.CLIENT_ID}:{token}", log_path=str(config.STORAGE), litemode=False,
                                   write_to_file=False, reconnect=False, on_connect=on_open, on_message=on_message,
                                   on_error=lambda e: log("error:", str(e)[:200]),
                                   on_close=lambda e: (log("closed:", str(e)[:200]), closed.set()))
    sock.connect()
    try:
        while not closed.wait(5):
            if time.monotonic() - last["t"] > SILENT_S and _market_hours():
                log(f"no tick for {SILENT_S} s in market hours: reconnecting")
                break
    finally:
        try:
            sock.close_connection()
        except Exception:  # noqa: BLE001 - already closed
            pass
        log(f"{last['n']} ticks this connection")


def _market_hours() -> bool:
    """NSE cash 09:15-15:30 IST on weekdays; outside it silence is normal (holidays only cost a reconnect)."""
    t = time.gmtime(time.time() + 5.5 * 3600)
    return t.tm_wday < 5 and (9, 15) <= (t.tm_hour, t.tm_min) < (15, 30)


def main() -> None:
    subs = subscriptions()
    if not subs:
        log("no market asks for Fyers ticks (config/markets.json live_ticks): idle")
        while True:
            time.sleep(3600)
    r = _redis()
    wait = 1.0
    while True:
        t0 = time.monotonic()
        try:
            run_once(subs, r)
        except Exception as e:  # noqa: BLE001 - never stops: the page falls back to the minute candles meanwhile
            log(f"failed: {type(e).__name__}: {e}"[:300])
        wait = 1.0 if time.monotonic() - t0 > 120 else min(MAX_BACKOFF, wait * 2)
        if not _market_hours():
            wait = max(wait, 30.0)
        time.sleep(wait)


if __name__ == "__main__":
    os.environ.setdefault("PYTHONUNBUFFERED", "1")
    main()
