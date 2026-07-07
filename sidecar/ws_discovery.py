"""Neo WS discovery + validation spike (Step 4 live — NOT the ingestion pipeline).

Subscribes CRUDEOIL + NATURALGAS on the EXISTING sidecar session, logs every raw frame, feeds ticks
into the OHLC aggregator, and logs the generated per-minute candle. It writes NOTHING to the
warehouse — the objective is only to understand the live feed and prove candle correctness against
SmartAPI historical afterwards.

Defensive by design: any parse error is swallowed and logged, so a malformed frame can never crash
the sidecar or disturb the live option-chain capture sharing this process.
"""
from __future__ import annotations

import json
import logging
import os
import threading
import time
from datetime import datetime, timezone
from typing import Any, Optional

from candle_aggregator import OhlcAggregator, Tick

log = logging.getLogger("ws_discovery")
UTC = timezone.utc

_DIR = os.path.dirname(__file__)
RAW_LOG = os.path.join(_DIR, "ws_discovery_raw.log")       # every raw frame (schema discovery)
CANDLE_LOG = os.path.join(_DIR, "ws_discovery_candles.log")  # generated per-minute candles

# Front-month MCX futures (verified from instrument_master 2026-07-06).
TOKENS = {"520702": "CRUDEOIL", "538685": "NATURALGAS"}
SUBSCRIBE = [{"instrument_token": t, "exchange_segment": "mcx_fo"} for t in TOKENS]


def _int(v: Any) -> Optional[int]:
    try:
        return int(v)
    except (TypeError, ValueError):
        return None


# Live Neo frame shape (verified 2026-07-07): {"type": "stock_feed", "data": [ {tick}, ... ]}.
# Each tick: ltp / v (cum volume) / oi as strings, ltt = "dd/mm/YYYY HH:MM:SS" (UTC), tk = token.
def frame_ticks(message: Any) -> list:
    """Extract the list of tick dicts from a Neo WS frame (envelope-aware)."""
    if isinstance(message, dict):
        data = message.get("data")
        if isinstance(data, list):
            return [t for t in data if isinstance(t, dict)]
        return [message] if "ltp" in message else []
    if isinstance(message, list):
        return [t for t in message if isinstance(t, dict)]
    return []


def parse_ltt(raw: Any) -> Optional[datetime]:
    """Parse Neo's last-traded-time. String 'dd/mm/YYYY HH:MM:SS' (UTC), or epoch seconds."""
    if raw is None:
        return None
    s = str(raw).strip()
    if s.isdigit():
        try:
            return datetime.fromtimestamp(int(s), UTC)
        except (ValueError, OSError):
            return None
    for fmt in ("%d/%m/%Y %H:%M:%S", "%d/%m/%Y %H:%M:%S.%f"):
        try:
            return datetime.strptime(s, fmt).replace(tzinfo=UTC)
        except ValueError:
            continue
    return None


class Discovery:
    def __init__(self, client: Any) -> None:
        self.client = client
        self.agg = OhlcAggregator(grace_seconds=2)
        self.raw_count = 0
        self.tick_count = 0
        self.candle_count = 0
        self.events: list[str] = []          # open/close/error observations (reconnect + heartbeat)
        self.first_frame_keys: Optional[list[str]] = None
        self._stop = threading.Event()

    # -- raw capture -------------------------------------------------------
    def _write_raw(self, obj: Any) -> None:
        try:
            with open(RAW_LOG, "a") as f:
                f.write(json.dumps({"at": datetime.now(UTC).isoformat(), "frame": obj}, default=str) + "\n")
        except Exception:  # never let logging break the feed
            pass

    # -- callbacks ---------------------------------------------------------
    def on_message(self, message: Any) -> None:
        self.raw_count += 1
        self._write_raw(message)
        for row in frame_ticks(message):
            if self.first_frame_keys is None:
                self.first_frame_keys = sorted(row.keys())
                log.info("FIRST TICK KEYS: %s", self.first_frame_keys)
            self._ingest(row)

    def _ingest(self, row: dict) -> None:
        tk = str(row.get("tk") or row.get("instrument_token") or "")
        name = TOKENS.get(tk)
        ltp = row.get("ltp")
        if name is None or ltp is None:
            return  # not our scrip, or a non-quote frame (e.g. ack/heartbeat)
        try:
            tick = Tick(
                instrument=name,
                exchange_ts=self._parse_ts(row),
                ltp=float(ltp),
                cum_volume=_int(row.get("v")),
                oi=_int(row.get("oi")),
            )
            self.agg.add_tick(tick)
            self.tick_count += 1
        except Exception as e:  # defensive: bad frame must not stop the feed
            log.warning("tick parse failed for %s: %s", tk, e)

    def _parse_ts(self, row: dict) -> datetime:
        return parse_ltt(row.get("ltt")) or datetime.now(UTC)

    def on_open(self, message: Any = None) -> None:
        self.events.append(f"OPEN@{datetime.now(UTC).isoformat()}")
        self._write_raw({"_event": "open", "message": str(message)})

    def on_close(self, message: Any = None) -> None:
        self.events.append(f"CLOSE@{datetime.now(UTC).isoformat()}")
        self._write_raw({"_event": "close", "message": str(message)})

    def on_error(self, message: Any = None) -> None:
        self.events.append(f"ERROR@{datetime.now(UTC).isoformat()}")
        self._write_raw({"_event": "error", "message": str(message)})

    # -- minute close loop -------------------------------------------------
    def _minute_loop(self) -> None:
        while not self._stop.is_set():
            time.sleep(5)
            try:
                for c in self.agg.close_due(datetime.now(UTC)):
                    self.candle_count += 1
                    line = json.dumps({
                        "instrument": c.instrument, "ts": c.ts.isoformat(),
                        "o": c.open, "h": c.high, "l": c.low, "c": c.close, "v": c.volume, "oi": c.oi,
                    })
                    log.info("CANDLE %s", line)
                    with open(CANDLE_LOG, "a") as f:
                        f.write(line + "\n")
            except Exception as e:
                log.warning("minute loop error: %s", e)

    def start(self) -> None:
        self.client.on_message = self.on_message
        self.client.on_open = self.on_open
        self.client.on_close = self.on_close
        self.client.on_error = self.on_error
        threading.Thread(target=self._minute_loop, daemon=True).start()
        self.client.subscribe(instrument_tokens=SUBSCRIBE, isIndex=False, isDepth=False)
        log.info("WS discovery subscribed: %s", SUBSCRIBE)

    def status(self) -> dict:
        return {
            "raw_frames": self.raw_count, "ticks": self.tick_count, "candles": self.candle_count,
            "events": self.events[-10:], "first_frame_keys": self.first_frame_keys,
            "late_ticks": self.agg.late_ticks,
        }

    def stop(self) -> None:
        self._stop.set()
