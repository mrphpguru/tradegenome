"""CoinDCX's public trades for the live price on the page (docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md §12).

Display only. It holds recent trades in memory for /api/live/ticks: nothing is stored, and the polled feed (live/feed.py)
stays the only source of candles, facts, strategies and alerts. The server here connects because CoinDCX refuses this
stream from a web page (HTTP 400 for another site's Origin; checked 2026-11-03).

The stream is socket.io protocol 3 over a websocket, which CoinDCX requires (its docs: client 2.4.0 only). That protocol
is a few text frames, so it is spoken directly: `0{...}` open, `40` connected, `2` / `3` ping / pong, and
`42["event",{...}]` an event. Any failure, or silence, closes the connection and reconnects with a growing wait.
"""
from __future__ import annotations

import json
import threading
import time
from collections import deque
from collections.abc import Callable
from decimal import Decimal, InvalidOperation

URL = "wss://stream.coindcx.com/socket.io/?EIO=3&transport=websocket"
KEEP = 2000
FIRST_READ = 200  # a page's first read: enough for the current minute, not the whole buffer
READ_TIMEOUT = 5.0
SILENT_SECONDS = 120.0  # connected with no trade for this long: reconnect, a dead connection may not have noticed
MAX_BACKOFF = 30.0


def default_connect(url: str):
    """No Origin header is sent: CoinDCX refuses one from another site."""
    import websocket  # websocket-client; imported here so a machine without it only loses the live price

    return websocket.create_connection(url, timeout=READ_TIMEOUT, suppress_origin=True, enable_multithread=True)


def parse_trade(frame: str, pair: str) -> tuple[int, str] | None:
    """(exchange time in ms, price) of a `new-trade` frame for `pair`, or None for anything else."""
    if not frame.startswith('42["new-trade"'):
        return None
    try:
        _, body = json.loads(frame[2:])
        d = json.loads(body["data"]) if isinstance(body.get("data"), str) else body.get("data") or body
        if d.get("s") != pair:
            return None
        price, at = str(d["p"]), int(d["T"])
        if Decimal(price) <= 0 or at <= 0:
            return None
    except (ValueError, KeyError, TypeError, AttributeError, InvalidOperation):
        return None
    return at, price


class TickStream:
    def __init__(self, pair: str, connect: Callable[[str], object] = default_connect) -> None:
        self.pair = pair
        self.connect = connect
        self.lock = threading.Lock()
        self.trades: deque[tuple[int, int, str]] = deque(maxlen=KEEP)  # (seq, exchange ms, price)
        self.seq = 0
        self.connected = False
        self.error: str | None = None
        self.reconnects = 0
        self.stop_flag = threading.Event()
        self.thread: threading.Thread | None = None

    def start(self) -> None:
        with self.lock:
            if self.thread is None:
                self.thread = threading.Thread(target=self._run, name=f"ticks-{self.pair}", daemon=True)
                self.thread.start()

    def stop(self) -> None:
        self.stop_flag.set()

    def since(self, seq: int) -> dict:
        """Trades after `seq` as [[exchange ms, price], ...], oldest first. A page's first read (0), or a `seq` from
        before this process started, gets the newest few."""
        with self.lock:
            if seq <= 0 or seq > self.seq:
                rows = list(self.trades)[-FIRST_READ:]
            else:
                rows = [t for t in self.trades if t[0] > seq]
            return {"connected": self.connected, "seq": self.seq, "trades": [[t[1], t[2]] for t in rows], "error": self.error}

    def add(self, at: int, price: str) -> None:
        with self.lock:
            self.seq += 1
            self.trades.append((self.seq, at, price))

    def _set(self, connected: bool, error: str | None = None) -> None:
        with self.lock:
            self.connected, self.error = connected, error

    def run_once(self) -> bool:
        """One connection, until it fails or goes silent. True when it reached the stream, so the wait starts over."""
        reached = False
        ws = self.connect(URL)
        try:
            ping_every, last_ping, last_trade = 25.0, time.monotonic(), time.monotonic()
            while not self.stop_flag.is_set():
                now = time.monotonic()
                if now - last_ping >= ping_every:
                    ws.send("2")
                    last_ping = now
                if reached and now - last_trade >= SILENT_SECONDS:
                    raise TimeoutError(f"no trade for {SILENT_SECONDS:.0f} s")
                try:
                    frame = ws.recv()
                except Exception as e:
                    if type(e).__name__ != "WebSocketTimeoutException":  # a quiet moment; anything else ends the connection
                        raise
                    continue
                if not frame:
                    raise ConnectionError("the stream closed")
                if frame.startswith("0{"):
                    ping_every = json.loads(frame[1:]).get("pingInterval", 25000) / 1000
                elif frame.startswith("40"):
                    ws.send(json.dumps({"channelName": f"{self.pair}@trades-futures"}, separators=(",", ":")).join(['42["join",', "]"]))
                    reached = True
                    last_trade = time.monotonic()
                    self._set(True)
                elif trade := parse_trade(frame, self.pair):
                    self.add(*trade)
                    last_trade = time.monotonic()
        finally:
            self._set(False, self.error)
            try:
                ws.close()
            except Exception:
                pass
        return reached

    def _run(self) -> None:
        wait = 1.0
        while not self.stop_flag.is_set():
            try:
                reached = self.run_once()
                error = None
            except Exception as e:  # never reaches the feed, the facts or the alerts; the page shows PRICE DELAYED
                reached, error = False, f"{type(e).__name__}: {e}"[:200]
                if "no trade for" in error:
                    reached = True
            self._set(False, error)
            if self.stop_flag.is_set():
                return
            wait = 1.0 if reached else min(wait * 2, MAX_BACKOFF)
            with self.lock:
                self.reconnects += 1
            self.stop_flag.wait(wait)


# ---- a venue without a trade stream of its own (NSE, 11 Dec 2026): ticks from the bus --------------------------------
BUS_PREFIX = "md:ticks"   # sidecar-fyers/ticks.py writes md:ticks:<pair> {"T": exchange ms, "p": price, "src": provider}
BUS_SILENT_S = 30.0       # no tick on the bus for this long: "not connected" (the page then shows the minute candles)


class BusTicks:
    """The same answer as TickStream.since(), read from the Redis bus that the broker tick job fills. Display only.
    `r` is a redis client (decode_responses=True); `now_ms` is injectable for tests."""

    def __init__(self, pair: str, r=None, now_ms: Callable[[], int] | None = None, source: str = "fyers") -> None:
        self.pair, self.source = pair, source
        self.r = r if r is not None else _redis()
        self.now_ms = now_ms or (lambda: int(time.time() * 1000))
        self.lock = threading.Lock()
        self.seq, self.last_id = 0, None
        self.trades: deque[tuple[int, int, str]] = deque(maxlen=KEEP)
        self.error: str | None = None

    def start(self) -> None:  # nothing to run: the tick job owns the connection
        return None

    def _pull(self) -> None:
        key = f"{BUS_PREFIX}:{self.pair}"
        try:
            if self.last_id is None:
                rows = list(reversed(self.r.xrevrange(key, count=FIRST_READ)))
            else:
                got = self.r.xread({key: self.last_id}, count=KEEP)  # entries after last_id (Redis 6.0: no "(" ranges)
                rows = [e for _, entries in got or [] for e in entries]
            self.error = None
        except Exception as e:  # noqa: BLE001 - Redis away: the page falls back to the minute candles
            self.error = f"{type(e).__name__}: {e}"[:200]
            return
        for rid, f in rows:
            self.last_id = rid
            try:
                at, price = int(f["T"]), str(f["p"])
                if Decimal(price) <= 0 or at <= 0:
                    continue
            except (KeyError, ValueError, TypeError, InvalidOperation):
                continue
            self.seq += 1
            self.trades.append((self.seq, at, price))

    def since(self, seq: int) -> dict:
        with self.lock:
            self._pull()
            if seq <= 0 or seq > self.seq:
                rows = list(self.trades)[-FIRST_READ:]
            else:
                rows = [t for t in self.trades if t[0] > seq]
            newest = self.trades[-1][1] if self.trades else 0
            connected = self.error is None and bool(self.trades) and self.now_ms() - newest < BUS_SILENT_S * 1000
            return {"connected": connected, "seq": self.seq, "trades": [[t[1], t[2]] for t in rows],
                    "error": self.error if self.error or connected else f"no {self.source} tick for {BUS_SILENT_S:.0f} s",
                    "source": self.source}


def _redis():
    import redis
    from bots.tradegenome_sentinel.store import db
    e = db._read_env(db.LARAVEL_ENV)
    return redis.Redis(host=e.get("REDIS_HOST") or "127.0.0.1", port=int(e.get("REDIS_PORT") or 6379),
                       password=e.get("REDIS_PASSWORD") or None, decode_responses=True, socket_timeout=5)
