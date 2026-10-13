"""Replay viewer for the visual fact review (Phase 1.8). Python standard library only; binds to 127.0.0.1.

    python -m bots.tradegenome_sentinel.viewer [lq-0.2|lq-0.3]   → http://127.0.0.1:8765/   (default: the latest)

Reads the Observer facts, events and regime labels loaded into MySQL (dataset 1bc363b5ff5c, viewer/db_source.py)
and the lq-0.2 session series of the same CoinDCX XAU-USDT dataset; it refuses to start if the two do not match.
The page shows
only bars closed and facts confirmed at or before the chosen replay time; future events are sent with their
timestamps and hidden by the page until the replay time reaches them (stated on screen). Review notes are saved as
new files under storage/bot-sentinel/reviews/ — never overwritten.
"""
from __future__ import annotations

import json
import re
import sys
from datetime import date, datetime, timedelta
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import definition, observer  # noqa: E402
from bots.tradegenome_sentinel.data import gate  # noqa: E402
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.data.gate_lq02 import identity  # noqa: E402
from bots.tradegenome_sentinel.data.identity import file_identity  # noqa: E402
from bots.tradegenome_sentinel.store.db import connect  # noqa: E402
from bots.tradegenome_sentinel.viewer import db_source  # noqa: E402

HOST, PORT = "127.0.0.1", 8765
STATIC = Path(__file__).resolve().parent / "static"
REVIEW_DIR = observer.OBSERVER_DIR.parent / "reviews"
WINDOWS = {Timeframe.M3: timedelta(hours=8), Timeframe.M5: timedelta(hours=12), Timeframe.M15: timedelta(days=2),
           Timeframe.H1: timedelta(days=7), Timeframe.H4: timedelta(days=30)}
REVIEW_DAYS = [
    ("2026-02-19", "Development start"),
    ("2026-02-20", "Strongest one-way trend"),
    ("2026-03-03", "Very large trending range"),
    ("2026-03-09", "First session after the US DST change"),
    ("2026-03-23", "Largest range, two-way whipsaw"),
    ("2026-03-27", "CoinDCX native outage day (1M complete)"),
    ("2026-04-03", "Good Friday — thin-market session excluded in lq-0.3"),
    ("2026-04-13", "Monday after the weekend 1M gap"),
    ("2026-04-16", "Most 1H 'ranging' bars"),
    ("2026-06-09", "Most liquidity sweeps"),
]
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")
MAX_BODY = 64_000


class State:
    def __init__(self) -> None:
        candle_identity = identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                                             "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})
        conn = connect()
        try:
            self.source = db_source.read(conn, candle_identity, candle_identity["lq02_dataset_id"])
        finally:
            conn.close()
        series, _, _ = observer.build_all()
        self.bars = {tf: [(e.opened_at, e.closes_at, e.bar) for e in series[tf].entries if e.valid]
                     for tf in WINDOWS}

    def meta(self) -> dict:
        s = self.source
        return {"identity": s["identity"], "definition": s["definition"], "regime_version": s["regime_version"],
                "facts_sha256": s["facts_sha256"], "snapshot": Path(s["snapshot_file"]).name, "periods": s["periods"],
                "source": {"store": "MySQL tradegenome · sentinel_*", "dataset_key": s["dataset_key"],
                           "snapshot_key": s["snapshot_key"], "counts": s["counts"]},
                "review_days": [{"date": d, "why": w} for d, w in REVIEW_DAYS], "reviews": reviews_saved()}

    def day(self, d: date) -> dict:
        start = datetime.combine(d, datetime.min.time(), UTC)
        end = start + timedelta(days=1)
        bars = {}
        for tf, window in WINDOWS.items():
            bars[tf.label] = [{"t": int(o.timestamp()), "ct": int(c.timestamp()), "o": str(b.open), "h": str(b.high),
                               "l": str(b.low), "c": str(b.close)}
                              for o, c, b in self.bars[tf] if start - window <= o and c <= end]
        view = db_source.day_view(self.source, int(start.timestamp() * 1000), int(end.timestamp() * 1000),
                                  int(WINDOWS[Timeframe.H4].total_seconds() * 1000))
        return {"date": d.isoformat(), "start": int(start.timestamp()), "end": int(end.timestamp()), "bars": bars,
                **view}


def reviews_saved() -> dict:
    out = {}
    for p in sorted(REVIEW_DIR.glob("*.json")) if REVIEW_DIR.exists() else []:
        out[p.name[:10]] = p.name
    return out


def save_review(body: dict) -> str:
    d = body.get("date", "")
    if not DATE_RE.match(d):
        raise ValueError("bad date")
    REVIEW_DIR.mkdir(parents=True, exist_ok=True)
    stamp = datetime.now(UTC).strftime("%Y%m%dT%H%M%S%f")
    path = REVIEW_DIR / f"{d}_{stamp}.json"
    record = {"saved_at": datetime.now(UTC).isoformat(), **{k: body.get(k) for k in
              ("date", "verdict", "families", "notes", "as_of_utc", "snapshot", "facts_sha256", "snapshot_key")}}
    with open(path, "x", encoding="utf-8") as f:
        json.dump(record, f, indent=1)
    return path.name


class Handler(BaseHTTPRequestHandler):
    state: State

    def _send(self, status: int, body: bytes, ctype: str) -> None:
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def _json(self, obj, status: int = 200) -> None:
        self._send(status, json.dumps(obj, default=str).encode(), "application/json")

    def do_GET(self) -> None:
        url = urlparse(self.path)
        if url.path in ("/", "/index.html"):
            return self._send(200, (STATIC / "index.html").read_bytes(), "text/html; charset=utf-8")
        if url.path == "/sentinel-logo.svg":
            return self._send(200, (STATIC / "sentinel-logo.svg").read_bytes(), "image/svg+xml")
        if url.path == "/app.js":
            return self._send(200, (STATIC / "app.js").read_bytes(), "text/javascript; charset=utf-8")
        if url.path == "/api/meta":
            return self._json(self.state.meta())
        if url.path == "/api/day":
            d = (parse_qs(url.query).get("date") or [""])[0]
            if not DATE_RE.match(d):
                return self._json({"error": "date must be YYYY-MM-DD"}, 400)
            return self._json(self.state.day(date.fromisoformat(d)))
        self._json({"error": "not found"}, 404)

    def do_POST(self) -> None:
        if urlparse(self.path).path != "/api/review":
            return self._json({"error": "not found"}, 404)
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0 or length > MAX_BODY:
            return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
        try:
            name = save_review(json.loads(self.rfile.read(length)))
        except (ValueError, json.JSONDecodeError) as e:
            return self._json({"error": str(e)}, 400)
        self._json({"saved": name})

    def log_message(self, fmt, *args) -> None:  # quiet
        pass


def main() -> None:
    definition.use(sys.argv[1] if len(sys.argv) > 1 else definition.LATEST)
    print(f"Definition {definition.current()}", flush=True)
    print("Loading Observer facts from MySQL and the session series (about 30 s)…", flush=True)
    Handler.state = State()
    server = ThreadingHTTPServer((HOST, PORT), Handler)
    print(f"TradeGenome Sentinel replay viewer: http://{HOST}:{PORT}/  (Ctrl+C to stop)", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
