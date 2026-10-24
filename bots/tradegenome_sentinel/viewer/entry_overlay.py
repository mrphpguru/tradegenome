"""ez-0.1 entry / exit zones for the viewer's execution refinement panel (facts/entry_zones.py). Read-only, in memory.

Replay: a day is evaluated on request over final data from its window start (cached, a few seconds each), only inside
the development scope like zone-0.1 (validation and holdout are sealed). Live: evaluated with each facts build over the
recorded stream at the processing instant. Rows carry `known_ms`; the page shows a row only when its market instant and
`known_ms` are at or before its clock (R5-X1 Option A), exactly like zone-0.1.
"""
from __future__ import annotations

import threading
import time
from collections import OrderedDict
from decimal import Decimal
from datetime import datetime, timedelta

from bots.tradegenome_sentinel.facts import entry_zones as ez
from bots.tradegenome_sentinel.facts import rejection_quality as rq
from bots.tradegenome_sentinel.facts import zones01_stream as zs
from bots.tradegenome_sentinel.viewer import zones01_overlay as zo

ENDED_LOOKBACK = timedelta(hours=6)
REPLAY_SOURCE = "computed on request from the gated cache (final data), development scope"
LIVE_SOURCE = "live (ungated): LiveCache arrivals evaluated at the processing instant; display only, never stored"


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def ended(k: zs.KnownZone) -> datetime | None:
    return zo.Overlay.ended(k)


def row(k: zs.KnownZone, entries: tuple, quality: tuple = ()) -> dict:
    out = zo.row(k, tuple(e.rejection for e in entries))
    del out["setups"]
    # [at_ms (the rejection candle's close), known_ms, side, entry reference, stop, risk points, n (1 = the zone's first),
    #  ez-0.2 verdict [code, return number, depth share | null, shape | null] (facts/rejection_quality.py)]
    q = quality or (None,) * len(entries)
    out["entries"] = [[ms(e.rejection.at), ms(e.rejection.known_at), e.side, str(e.entry), str(e.stop), str(e.risk),
                       e.rejection.n, None if v is None else [v.code, v.ret, None if v.depth is None else str(round(v.depth, 3)), v.shape]]
                      for e, v in zip(entries, q)]
    return out


def payload(res: ez.Result, start: datetime, end: datetime, source: str, seconds: float | None = None,
            buffer: Decimal = ez.STOP_BUFFER) -> dict:
    zones = {tf: [row(k, res.entries.get(k.zone.key, ()), res.quality.get(k.zone.key, ())) for k in rows if k.zone.confirmed_at < end
                  and ((e := ended(k)) is None or e >= start - ENDED_LOOKBACK)]
             for tf, rows in res.view.zones.items()}
    return {"status": "ready", "layer": ez.VERSION, "tfs": [tf.label for tf in ez.TFS], "rule": ez.RULE,
            "quality": {"version": rq.VERSION, "rule": rq.RULE},
            "stop_buffer": str(buffer), "window_start_ms": ms(res.start), "as_of_ms": ms(res.view.T),
            "source": source, "seconds": seconds, "zones": zones}


class ReplayDays:
    """Per-day replay payloads, computed on first request and kept for the last few days."""

    def __init__(self, m1: dict, scope_to: datetime, keep: int = 8, buffer: Decimal = ez.STOP_BUFFER,
                 sealed: str | None = None, forward_from: datetime | None = None) -> None:
        """`buffer`, `sealed`: the market's stop buffer and sealed-period text (instrument/profile.py); gold's by default.
        `forward_from`: days from the start of the live forward period on are replayable again (doc 33 Option A)."""
        self.m1, self.scope_to, self.keep, self.buffer, self.forward_from = m1, scope_to, keep, buffer, forward_from
        self.sealed = sealed or zo.SEALED.replace("zone-0.1", ez.VERSION)
        self.cache: OrderedDict = OrderedDict()
        self.lock = threading.Lock()

    def day(self, start: datetime, end: datetime) -> dict:
        if start >= self.scope_to and not (self.forward_from is not None and start >= self.forward_from):
            return {"status": "sealed", "reason": self.sealed}
        with self.lock:
            if start in self.cache:
                self.cache.move_to_end(start)
                return self.cache[start]
            t0 = time.perf_counter()
            forward = self.forward_from is not None and start >= self.forward_from
            res = ez.final_window(self.m1, start, end if forward else min(end, self.scope_to), self.buffer)
            p = payload(res, start, end, REPLAY_SOURCE, round(time.perf_counter() - t0, 2), self.buffer)
            self.cache[start] = p
            while len(self.cache) > self.keep:
                self.cache.popitem(last=False)
            return p
