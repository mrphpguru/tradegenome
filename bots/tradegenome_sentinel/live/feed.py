"""Live, read-only CoinDCX B-XAU_USDT 1M feed for the replay viewer (docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md).

Polls the same public candlestick endpoint the archive uses (no credentials, GET only). The documented public
interface for candles is this REST endpoint; it returns the still-forming minute as its last row, so polling every
POLL_SECONDS gives sub-minute freshness without a streaming client.

  · incremental: each poll asks only from the newest stored completed minute − OVERLAP (a full backfill happens once,
    from the end of the stored history, in pages of PAGE_MINUTES);
  · every row is validated by store/candles.parse (alignment, OHLC consistency, precision); a minute is stored only
    once it closed at least SETTLE_SECONDS before the response — CoinDCX keeps updating a closed minute for ~10 s
    (late trades change volume, close, low; observed 2026-10-13). Younger minutes — the FORMING one and any closed
    but still SETTLING one — are PROVISIONAL: shown faded, never stored, never used for facts;
  · completed minutes are keyed by open time: repeats and out-of-order rows are absorbed; a re-fetch with different
    content is a REVISION — counted and kept in the cache, never applied (first observation wins);
  · failures (timeout, HTTP error, 429, malformed body) back off exponentially and never produce or alter a candle.
"""
from __future__ import annotations

import json
import os
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.store.candles import Candle, parse

UTC = timezone.utc
PAIR, RESOLUTION = native.PAIR, "1"
MINUTE_MS = 60_000
POLL_SECONDS = 10
SETTLE_SECONDS = 20  # a closed minute is final only after this; revisions were seen up to ~11 s after the close
OVERLAP_MINUTES = 5
PAGE_MINUTES = 10_000
MAX_PAGES_PER_POLL = 20
MAX_BACKOFF_SECONDS = 120
REFILL_DAYS = 10  # startup looks this far back for holes in the recording
LIVE_POLL_AGE = timedelta(seconds=30)  # last successful poll at most this old for LIVE
DISCONNECTED_AFTER = timedelta(seconds=90)  # no successful poll for this long → DISCONNECTED
STALE_CANDLE_AGE = timedelta(minutes=3)  # newest completed minute closed longer ago than this → not LIVE
LIVE_DIR = native.STORAGE / "live" / "1m"
LIVE, STALE, DISCONNECTED, MARKET_CLOSED = "LIVE", "STALE", "DISCONNECTED", "MARKET_CLOSED"
# Fresh feed while the spot session is closed: CoinDCX B-XAU_USDT keeps printing through weekends and breaks, but those
# minutes never complete a session bar (data/session_series.py), so the feed is fresh while the session context is not.
LIVE_OFF_SESSION = "LIVE_OFF_SESSION"


@dataclass(frozen=True)
class Fetch:
    status: int | None  # HTTP status; None: no response
    payload: dict | None
    error: str | None = None
    retry_after: float | None = None


def http_get(start: datetime, end: datetime, pair: str = PAIR) -> Fetch:
    query = urllib.parse.urlencode({"pair": pair, "from": int(start.timestamp()), "to": int(end.timestamp()),
                                    "resolution": RESOLUTION, "pcode": "f"})
    req = urllib.request.Request(f"{native.URL}?{query}",
                                 headers={"Accept": "application/json", "User-Agent": "tradegenome-sentinel-live/1"})
    try:
        with urllib.request.urlopen(req, timeout=15) as r:
            return Fetch(r.status, json.loads(r.read().decode("utf-8"), parse_float=Decimal))
    except urllib.error.HTTPError as e:
        ra = e.headers.get("Retry-After") if e.headers else None
        return Fetch(e.code, None, f"HTTP {e.code} {e.reason}", float(ra) if ra and ra.isdigit() else None)
    except (urllib.error.URLError, TimeoutError, OSError, json.JSONDecodeError, UnicodeDecodeError) as e:
        return Fetch(None, None, f"{type(e).__name__}: {e}"[:300])


def _row(c: Candle, fetched_at_ms: int) -> dict:
    return {"t": c.open_ms, "o": str(c.open), "h": str(c.high), "l": str(c.low), "c": str(c.close),
            "v": None if c.volume is None else str(c.volume), "sha": c.content_sha256, "fetched_at_ms": fetched_at_ms}


def read_rows(path: Path) -> tuple[list[dict], int]:
    """The usable rows of one recording file, and how many lines were damaged. A power cut can leave NUL bytes or half
    a line: NULs are removed, because a good row may have been appended straight after them; what still does not parse
    is skipped. Raises OSError if the file cannot be read."""
    rows, bad = [], 0
    for raw in path.read_bytes().split(b"\n"):
        line = raw.replace(b"\0", b"").strip()
        if not line:
            bad += b"\0" in raw
            continue
        try:
            r = json.loads(line)
            int(r["t"]), int(r["fetched_at_ms"]), [Decimal(r[x]) for x in "ohlc"]
            rows.append(r)
        except (ValueError, KeyError, TypeError, ArithmeticError):
            bad += 1
    return rows, bad


def _ends_with_newline(path: Path) -> bool:
    try:
        with open(path, "rb") as f:
            f.seek(-1, os.SEEK_END)
            return f.read(1) == b"\n"
    except OSError:  # missing or empty
        return True


class LiveCache:
    """Append-only local cache of completed live 1M candles: one JSONL file per UTC day. Lines are never rewritten;
    a later line with different content for the same minute is a revision and loses to the first."""

    def __init__(self, root: Path = LIVE_DIR, pair: str = PAIR) -> None:
        self.root, self.pair = root, pair
        self.available: dict[int, int] = {}  # set by load: per minute, when its canonical observation was fetched
        self.damaged = 0  # set by load: lines that could not be read

    def append(self, candles: list[Candle], fetched_at_ms: int) -> None:
        by_day: dict[str, list[str]] = {}
        for c in candles:
            day = datetime.fromtimestamp(c.open_ms / 1000, UTC).strftime("%Y-%m-%d")
            by_day.setdefault(day, []).append(json.dumps(_row(c, fetched_at_ms)))
        self.root.mkdir(parents=True, exist_ok=True)
        for day, lines in by_day.items():
            path = self.root / f"{day}.jsonl"
            start = "" if _ends_with_newline(path) else "\n"  # never glue a row onto a line torn by a power cut
            with open(path, "a", encoding="utf-8") as f:
                f.write(start + "\n".join(lines) + "\n")
                f.flush()
                os.fsync(f.fileno())

    def load(self) -> tuple[dict[int, Candle], set[str]]:
        """Per minute, the canonical candle is the first observation fetched at least SETTLE_SECONDS after the minute
        closed (lines written before the settle rule existed may be premature); if none was, the latest observation.
        Settled observations that differ from it are revisions."""
        lines: dict[int, list[tuple[int, Candle]]] = {}
        pool: dict[str, Decimal] = {}  # one Decimal per distinct number text, as data/loader.read_cache (doc 96 §7)

        def num(text) -> Decimal:
            text = str(text)
            d = pool.get(text)
            if d is None:
                d = pool[text] = Decimal(text)
            return d

        self.damaged = 0
        for p in sorted(self.root.glob("*.jsonl")) if self.root.exists() else []:
            rows, bad = read_rows(p)
            if bad:
                self.damaged += bad
                print(f"live recording {p.name}: skipped {bad} damaged line(s)", file=sys.stderr, flush=True)
            for r in rows:
                c = Candle(self.pair, RESOLUTION, r["t"], num(r["o"]), num(r["h"]), num(r["l"]), num(r["c"]),
                           None if r["v"] is None else num(r["v"]))
                lines.setdefault(r["t"], []).append((r["fetched_at_ms"], c))
        out: dict[int, Candle] = {}
        revisions: set[str] = set()
        self.available = {}
        for t, obs in lines.items():
            settled = [(f, c) for f, c in obs if f - (t + MINUTE_MS) >= SETTLE_SECONDS * 1000]
            self.available[t], out[t] = settled[0] if settled else obs[-1]
            revisions |= {c.content_sha256 for _, c in settled if c.content_sha256 != out[t].content_sha256}
        return out, revisions


@dataclass
class LiveFeed:
    start_ms: int  # first minute wanted (the end of the stored history)
    get: Callable[[datetime, datetime], Fetch] = http_get
    clock: Callable[[], datetime] = lambda: datetime.now(UTC)
    cache: LiveCache | None = None
    pair: str = PAIR  # the market (instrument/profile.py feed_pair); `get` must fetch the same pair
    candles: dict[int, Candle] = field(default_factory=dict)
    forming: Candle | None = None  # the newest provisional minute (normally the one still forming)
    pending: list[Candle] = field(default_factory=list)  # provisional minutes newer than the newest stored one
    last_attempt: datetime | None = None
    last_success: datetime | None = None
    last_error: str | None = None
    failures: int = 0
    next_due: datetime | None = None
    revisions: int = 0
    rejected: int = 0
    polls: int = 0
    version: int = 0  # increments whenever a new completed minute is stored
    revision_shas: set = field(default_factory=set)
    # per stored minute: fetched_at (ms) of the observation that made it canonical — the zone-0.1 stream's arrival
    # (zones01_stream.recorded, A-1); in memory only, the cache lines already carry it
    available_ms: dict[int, int] = field(default_factory=dict)
    lock: threading.Lock = field(default_factory=threading.Lock, repr=False)
    recorded: set = field(default_factory=set, repr=False)  # every minute in the recording, older than start_ms too
    refilled: int = 0
    always_open: bool = False  # crypto (instrument/profile.py always_open): trades 24/7, no session window
    # what the last poll / refill stored, as (candle, fetched_ms): the feed worker publishes it (live/bus.py)
    last_added: list = field(default_factory=list, repr=False)
    last_revised: list = field(default_factory=list, repr=False)
    poll_seconds: int = POLL_SECONDS
    stale_after: timedelta = STALE_CANDLE_AGE  # newest completed minute closed longer ago than this → not LIVE

    def __post_init__(self) -> None:
        if self.cache is not None:
            self.candles, self.revision_shas = self.cache.load()
            self.recorded = set(self.candles)
            self.revisions = len(self.revision_shas)
            self.candles = {k: v for k, v in self.candles.items() if k >= self.start_ms}
            self.available_ms = {k: v for k, v in self.cache.available.items() if k in self.candles}

    def newest_ms(self) -> int | None:
        return max(self.candles) if self.candles else None

    def refill_holes(self) -> int:
        """Fetch the minutes missing inside the recording, once, before anything is built from the feed. poll() only
        moves forward from start_ms, but the strategy engines read the files: if the machine was off while the archive
        moved start_ms past the outage, nothing else would ever fill that hole. A fresh recording is left alone, and a
        minute CoinDCX has no row for (no trades) stays missing. Failing here costs nothing but the refill."""
        if not self.recorded:
            return 0
        hi = max(max(self.recorded) + MINUTE_MS, self.start_ms)
        lo = max(min(self.recorded), hi - REFILL_DAYS * 1440 * MINUTE_MS)
        holes = {t for t in range(lo, hi, MINUTE_MS) if t not in self.recorded}
        if not holes:
            return 0
        wanted, added = len(holes), []
        cursor, stop = min(holes), max(holes) + MINUTE_MS
        fetched_ms = int(self.clock().timestamp() * 1000)
        try:
            while cursor < stop:
                page_end = min(stop, cursor + PAGE_MINUTES * MINUTE_MS)
                r = self.get(datetime.fromtimestamp(cursor / 1000, UTC), datetime.fromtimestamp(page_end / 1000, UTC))
                fetched_ms = int(self.clock().timestamp() * 1000)
                if not isinstance(r.payload, dict) or r.payload.get("s") not in ("ok", "no_data"):
                    raise ValueError(r.error or f"HTTP {r.status}: unexpected response")
                done, _, _ = parse(r.payload.get("data") or [], self.pair, RESOLUTION, fetched_ms - SETTLE_SECONDS * 1000)
                for c in done:
                    if c.open_ms in holes:
                        holes.discard(c.open_ms)
                        added.append(c)
                        if c.open_ms >= self.start_ms:
                            self.candles[c.open_ms] = c
                            self.available_ms[c.open_ms] = fetched_ms
                cursor = page_end
        except Exception as e:
            print(f"live recording refill stopped: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)
        self._store(added, [], fetched_ms)
        self.refilled = len(added)
        print(f"live recording {self.pair}: refilled {len(added)} of {wanted} missing minutes", file=sys.stderr, flush=True)
        return len(added)

    def _fail(self, now: datetime, error: str, retry_after: float | None = None) -> None:
        self.failures += 1
        self.last_error = error
        wait = min(POLL_SECONDS * 2 ** self.failures, MAX_BACKOFF_SECONDS)
        self.next_due = now + timedelta(seconds=max(wait, retry_after or 0))

    def poll(self) -> int:
        """One poll (several pages while catching up). Returns the number of new completed minutes."""
        now = self.clock()
        self.last_attempt, self.polls = now, self.polls + 1
        newest = self.newest_ms()
        cursor = self.start_ms if newest is None else max(self.start_ms, newest + MINUTE_MS - OVERLAP_MINUTES * MINUTE_MS)
        stop = int(now.timestamp() * 1000) + MINUTE_MS
        added: list[Candle] = []
        revised: list[Candle] = []
        provisional: dict[int, Candle] = {}
        fetched_ms = int(now.timestamp() * 1000)
        for _ in range(MAX_PAGES_PER_POLL):
            page_end = min(stop, cursor + PAGE_MINUTES * MINUTE_MS)
            r = self.get(datetime.fromtimestamp(cursor / 1000, UTC), datetime.fromtimestamp(page_end / 1000, UTC))
            fetched_ms = int(self.clock().timestamp() * 1000)
            if r.payload is None or not isinstance(r.payload, dict):
                self._fail(now, r.error or f"HTTP {r.status}: no body", r.retry_after if r.status == 429 else None)
                self._store(added, revised, fetched_ms)
                return len(added)
            s = r.payload.get("s")
            rows = r.payload.get("data") or []
            if s not in ("ok", "no_data") or not isinstance(rows, list):
                self._fail(now, f"unexpected payload: {str(r.payload)[:200]}")
                self._store(added, revised, fetched_ms)
                return len(added)
            done, rejected, _ = parse(rows, self.pair, RESOLUTION, fetched_ms - SETTLE_SECONDS * 1000)
            for rej in rejected:
                if rej.reason == "unfinished_at_fetch":  # forming, or closed but not yet settled
                    c, bad, _ = parse([rows[rej.row_index]], self.pair, RESOLUTION, 2 ** 62)  # validate all but closure
                    if c:
                        provisional[c[0].open_ms] = c[0]
                    else:
                        self.rejected += 1
                else:
                    self.rejected += 1
            with self.lock:
                for c in done:
                    if c.open_ms < self.start_ms:
                        continue
                    have = self.candles.get(c.open_ms)
                    if have is None:
                        self.candles[c.open_ms] = c
                        self.available_ms[c.open_ms] = fetched_ms
                        added.append(c)
                    elif have.content_sha256 != c.content_sha256 and c.content_sha256 not in self.revision_shas:
                        self.revision_shas.add(c.content_sha256)
                        self.revisions += 1
                        revised.append(c)
            if page_end >= stop:
                break
            cursor = page_end
        with self.lock:
            newest = self.newest_ms()
            self.pending = [c for t, c in sorted(provisional.items()) if newest is None or t > newest]
            self.forming = self.pending[-1] if self.pending else None
        self.failures, self.last_error = 0, None
        self.last_success = now
        self.next_due = now + timedelta(seconds=self.poll_seconds)
        self._store(added, revised, fetched_ms)
        return len(added)

    def _store(self, added: list[Candle], revised: list[Candle], fetched_ms: int) -> None:
        self.last_added = [(c, self.available_ms.get(c.open_ms, fetched_ms)) for c in added]
        self.last_revised = [(c, fetched_ms) for c in revised]
        if added:
            self.version += 1
        if self.cache is not None and (added or revised):
            self.cache.append(sorted(added + revised, key=lambda c: c.open_ms), fetched_ms)

    def status(self, now: datetime | None = None) -> dict:
        now = now or self.clock()
        newest = self.newest_ms()
        newest_close = None if newest is None else datetime.fromtimestamp((newest + MINUTE_MS) / 1000, UTC)
        fresh_poll = self.last_success is not None and now - self.last_success <= LIVE_POLL_AGE
        fresh_candle = newest_close is not None and now - newest_close <= self.stale_after
        window = None if self.always_open else closed(now)
        if self.last_success is None or now - self.last_success > DISCONNECTED_AFTER:
            state = DISCONNECTED
        elif fresh_poll and fresh_candle:
            state = LIVE if window is None else LIVE_OFF_SESSION
        elif window is not None:
            state = MARKET_CLOSED
        else:
            state = STALE
        iso = lambda t: None if t is None else t.isoformat()  # noqa: E731
        return {"state": state, "now": iso(now), "last_success": iso(self.last_success),
                "last_attempt": iso(self.last_attempt), "last_error": self.last_error, "failures": self.failures,
                "latest_completed_open": None if newest is None else iso(datetime.fromtimestamp(newest / 1000, UTC)),
                "latest_completed_close": iso(newest_close),
                "forming_open": None if self.forming is None else iso(datetime.fromtimestamp(self.forming.open_ms / 1000, UTC)),
                "provisional_minutes": len(self.pending), "settle_seconds": SETTLE_SECONDS,
                "market_window": window, "session_open": window is None,
                "feed_fresh": fresh_poll and fresh_candle, "revisions": self.revisions, "rejected": self.rejected,
                "poll_seconds": self.poll_seconds, "completed_minutes": len(self.candles), "refilled_minutes": self.refilled,
                "damaged_lines": self.cache.damaged if self.cache is not None else 0}

    def apply(self, msg: dict) -> int:
        """One poll of the feed worker (live/bus.py), applied exactly as poll() applies its own response: new completed
        minutes stored with the fetch time they became known, a different later copy counted as a revision and never
        applied, the provisional minutes replaced, the poll's health copied. The worker wrote the recording; this
        never writes it. Returns the number of new completed minutes."""
        from bots.tradegenome_sentinel.live import bus
        added = 0
        with self.lock:
            for rec in msg["final"]:
                c = bus.candle(rec, self.pair, RESOLUTION)
                if c.open_ms < self.start_ms:
                    continue
                have = self.candles.get(c.open_ms)
                if have is None:
                    self.candles[c.open_ms] = c
                    self.available_ms[c.open_ms] = bus.ms_of(rec["received_at"])
                    added += 1
                elif have.content_sha256 != c.content_sha256 and c.content_sha256 not in self.revision_shas:
                    self.revision_shas.add(c.content_sha256)
                    self.revisions += 1
            newest = self.newest_ms()
            provisional = sorted((bus.candle(r, self.pair, RESOLUTION) for r in msg["provisional"]), key=lambda c: c.open_ms)
            self.pending = [c for c in provisional if newest is None or c.open_ms > newest]
            self.forming = self.pending[-1] if self.pending else None
        st = msg["status"]
        when = lambda v: None if v is None else datetime.fromisoformat(v)  # noqa: E731
        self.last_attempt, self.last_success = when(st["last_attempt"]), when(st["last_success"])
        self.last_error, self.failures, self.rejected, self.refilled = st["last_error"], st["failures"], st["rejected"], st["refilled"]
        if added:
            self.version += 1
        return added

    def follow(self, on_new: Callable[[], None], stop: threading.Event, bus_=None) -> None:
        """Subscribe instead of polling (the market is in live/feed_worker_markets.json): read the worker's polls from
        the start of the stream (applying one twice changes nothing), then each new one as it comes."""
        from bots.tradegenome_sentinel.live import bus
        b, after = bus_, "0"
        while not stop.is_set():
            try:
                b = b or bus.RedisBus()
                entries = b.read(self.pair, after, 1000)
            except Exception as e:  # the bus is down: the status ages to DISCONNECTED on its own
                self.last_error = f"bus: {type(e).__name__}: {e}"[:300]
                b = None if bus_ is None else bus_
                stop.wait(5)
                continue
            new = 0
            for after, msg in entries:
                new += self.apply(msg)
            if new:
                on_new()
            if not entries and bus_ is not None:
                stop.wait(0.05)

    def run(self, on_new: Callable[[], None], stop: threading.Event) -> None:
        while not stop.is_set():
            if self.next_due is None or self.clock() >= self.next_due:
                try:
                    if self.poll():
                        on_new()
                except Exception as e:  # never let the feed thread die silently
                    self._fail(self.clock(), f"{type(e).__name__}: {e}"[:300])
            stop.wait(1)
