"""zone-0.1 overlay for the viewer (doc 28 step 8 / 2C; doc 30 Stage 1). Read-only, in memory, no loader.

Replay: at viewer start the zone-0.1 stream evaluation (facts/zones01_stream.py, R5-X1 Option A) runs once over the
gated 1M cache truncated before the end of the development period, exactly the G5 scope (research/zones01/build.py
DEV_TO; validation and holdout are sealed and never read). Its rows are re-serialised in the G5 artifact's row form and
hashed; the overlay is served only if the hash equals the accepted artifact's `rows_sha256`.

The page receives a day's rows with their market instants and `known_at`. At replay time t it shows a row only when
`at <= t` and `known_at <= t` and derives the state from the visible events alone (viewer/static/zones01.js, the same
projection as `zones01.state_at`). Minutes that were not present at their close (`holes`: missing, or arrived later)
are sent with their arrival and deadline, so the page can say when a lifecycle is paused or rows are withheld.
"""
from __future__ import annotations

import hashlib
import json
import time
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, build
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts import zones01_reject as zr
from bots.tradegenome_sentinel.facts import zones01_stream as zs
from bots.tradegenome_sentinel.research.zones01 import build as g5
from bots.tradegenome_sentinel.setups import zone_setup as zsu

UTC = timezone.utc
SCOPE_TO = g5.DEV_TO
REPLAY_SOURCE = "computed at viewer start from the gated cache, development scope (not a loaded artifact)"
SEALED = ("zone-0.1 replay covers the warm-up and development periods only (data before 2026-06-24 00:00 IST); "
          "validation and holdout are sealed")
# How far before a day's start a zone that has already ended is still sent (the page hides ended zones by default).
ENDED_LOOKBACK = timedelta(days=1)


class OverlayRefused(RuntimeError):
    pass


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


@dataclass
class Hole:
    """A calendar minute not present at its close: `available_at` None = never present by T."""
    minute: datetime
    available_at: datetime | None
    deadline: datetime


@dataclass
class Overlay:
    view: zs.View
    holes: list[Hole]
    seconds: float
    source: str
    rows_sha256: str | None = None
    rejections: dict | None = None  # rej-0.1 by zone key
    reject_seconds: float | None = None
    setups: dict | None = None  # zsu assessments by zone key (setups/zone_setup.py)
    setup_seconds: float | None = None
    setup_inputs_end: datetime | None = None

    def add_setups(self, facts: list[dict], regime: dict, inputs_end: datetime, fast: bool = True) -> None:
        t0 = time.perf_counter()
        self.setups = zsu.assess_all(self.view, self.rejections or {}, facts, regime, inputs_end, fast)
        self.setup_inputs_end = inputs_end
        self.setup_seconds = round(time.perf_counter() - t0, 1)

    @staticmethod
    def ended(k: zs.KnownZone) -> datetime | None:
        return next((e.event.at for e in k.events if e.event.kind in z.TERMINAL), None)

    def day(self, start: datetime, end: datetime) -> dict:
        """Rows a page may need for [start, end): every zone confirmed before `end` that has not ended before
        `start - ENDED_LOOKBACK`, with all its events (the page hides each one until its `at` and `known_at`)."""
        out = {}
        for tf, rows in self.view.zones.items():
            out[tf] = [row(k, (self.rejections or {}).get(k.zone.key, ()), (self.setups or {}).get(k.zone.key, ()))
                       for k in rows if k.zone.confirmed_at < end
                       and ((e := self.ended(k)) is None or e >= start - ENDED_LOOKBACK)]
        holes = [[ms(h.minute), None if h.available_at is None else ms(h.available_at), ms(h.deadline)]
                 for h in self.holes if h.minute < end and h.deadline >= start - ENDED_LOOKBACK]
        return {"status": "ready", "layer": z.VERSION, "params_hash": z.params_hash(), "source": self.source,
                "rejection": {"version": zr.VERSION, "tf": zr.CONFIRM_TF.label},
                "setup": None if self.setups is None else {
                    **zsu.contract(), "inputs_end_ms": ms(self.setup_inputs_end)},
                "as_of_ms": ms(self.view.T), "rows_sha256": self.rows_sha256, "zones": out, "holes": holes,
                "late": self.late(start, end)}

    def late(self, start: datetime, end: datetime) -> dict:
        """Disclosure of what R5-X1 did not apply: minutes that arrived after their deadline (A-3; typically a catch-up
        poll after a sleep or restart) and late revisions (A-2), each with when it arrived. Rows with
        `known_ms <= t` only, like every row; `in_day` counts the minutes of [start, end)."""
        rows = [(c.count.kind, c.count.key, ms(c.known_at)) for c in self.view.late]
        minutes = [r for r in rows if r[0] == zs.LATE_MINUTE]
        day = [r for r in minutes if start <= datetime.fromisoformat(r[1]) < end]
        return {"minutes_total": len(minutes), "revisions_total": sum(1 for r in rows if r[0] == zs.LATE_REVISION),
                "in_day": [[ms(datetime.fromisoformat(key)), known] for _, key, known in day]}


def row(k: zs.KnownZone, rejections: tuple = (), setups: tuple = ()) -> dict:
    q = k.zone
    return {"key": q.key, "kind": q.kind, "tf": q.tf, "side": q.side, "top": str(q.top), "bottom": str(q.bottom),
            "formed_ms": ms(q.formed_at), "confirmed_ms": ms(q.confirmed_at), "known_ms": ms(k.known_at),
            "expiry_ms": ms(z.expiry_at(q)), "derived_from": list(q.derived_from), "attributes": dict(q.attributes),
            "events": [[e.event.kind, ms(e.event.at), ms(e.known_at), dict(e.event.attributes)] for e in k.events],
            # rej-0.1: [at_ms (the confirming 3M close), known_ms, open, high, low, close]
            "rejections": [[ms(x.at), ms(x.known_at), str(x.open), str(x.high), str(x.low), str(x.close)]
                           for x in rejections],
            "setups": [a.to_json() for a in setups]}


def holes(stream: zs.Stream, T: datetime, start: datetime = HISTORY_START) -> list[Hole]:
    """Every open-market minute closing by T whose `available_at` is not its close (missing, or arrived later)."""
    data = {t: a.bar for t, a in stream.arrivals.items() if t >= start and a.bar.closes_at <= T}
    with definition.active(z.CALENDAR):
        m1 = build(Timeframe.M1, data, None, T, start=start)
    out = []
    for e in m1.entries:
        a = stream.arrivals.get(e.opened_at) if e.valid else None
        if a is None or a.available_at != e.closes_at:
            out.append(Hole(e.opened_at, None if a is None else a.available_at, z.deadline(e.opened_at)))
    return out


def evaluate(stream: zs.Stream, T: datetime, source: str, start: datetime = HISTORY_START,
             tfs: tuple[Timeframe, ...] = z.ZONE_TFS, reuse: zs.SeriesReuse | None = None) -> Overlay:
    t0 = time.perf_counter()
    view = zs.evaluate(stream, T, start, tfs, reuse)
    hs = holes(stream, T, start)
    t1 = time.perf_counter()
    rej = zr.evaluate(stream, view, start, reuse)
    return Overlay(view, hs, round(t1 - t0, 1), source, rejections=rej,
                   reject_seconds=round(time.perf_counter() - t1, 1))


def g5_rows(view: zs.View) -> dict:
    """The view's rows in the G5 artifact's row form (research/zones01/build.py `rows`)."""
    out = {}
    for tf in z.ZONE_TFS:
        zones = [g5.zone_row(k.zone, z.Lifecycle(tuple(e.event for e in k.events), k.observation_pending))
                 for k in view.zones[tf.label]]
        out[tf.label] = {"zones": zones,
                         "counts": [[c.count.kind, c.count.key, ms(c.count.at)] for c in view.counts[tf.label]]}
    return out


def replay(m1: dict, expected_rows_sha256: str | None, start: datetime = HISTORY_START,
           scope_to: datetime | None = None) -> Overlay:
    """The replay overlay over the gated 1M bars: only minutes opening before `scope_to` are read, and the rows must
    equal the accepted G5 artifact. `expected_rows_sha256` None: a market without an accepted artifact (another
    instrument profile) — the rows are computed and hashed but not checked against anything. `scope_to` None: gold's
    SCOPE_TO, read at call time."""
    scope_to = SCOPE_TO if scope_to is None else scope_to
    ov = evaluate(zs.final({t: b for t, b in m1.items() if t < scope_to}), scope_to, REPLAY_SOURCE, start)
    ov.rows_sha256 = hashlib.sha256(g5.canonical(g5_rows(ov.view))).hexdigest()
    if expected_rows_sha256 is not None and ov.rows_sha256 != expected_rows_sha256:
        raise OverlayRefused(f"zone-0.1 rows {ov.rows_sha256[:12]} differ from the accepted G5 artifact "
                             f"{expected_rows_sha256[:12]}; the overlay is not served")
    return ov


def replay_day(ov: Overlay | None, error: str | None, start: datetime, end: datetime,
               scope_to: datetime | None = None, sealed: str | None = None) -> dict:
    if start >= (SCOPE_TO if scope_to is None else scope_to):
        return {"status": "sealed", "reason": SEALED if sealed is None else sealed}
    if ov is None:
        return {"status": "error" if error else "pending", "error": error}
    return ov.day(start, end)


# ---- live (doc 30 Stage 2) ---------------------------------------------------------------------------------------------
# Live evaluates the recorded stream (LiveCache arrivals, A-1/A-2/A-4) from a fixed start LIVE_LOOKBACK before the gated
# end, not from HISTORY_START: one evaluation then costs seconds, not a minute. Measured on the development data
# (doc 30 Stage 2 record): from a later start, every zone confirmed after its first day has the same key, bounds, times
# and events as the full-history build; only the `atr` attribute's trailing decimals differ (Wilder smoothing memory),
# and a few FVGs within the first hours are missing. The start is fixed for the process and shown on the page.
LIVE_LOOKBACK = timedelta(days=14)


def live_start(gated_end: datetime, history_start: datetime = HISTORY_START) -> datetime:
    day = datetime.combine((gated_end - LIVE_LOOKBACK).date(), datetime.min.time(), UTC)
    return max(history_start, day)


def live_source_label(start: datetime) -> str:
    return (f"live (ungated): LiveCache arrivals, evaluated at the processing instant from {start:%Y-%m-%d %H:%M} UTC; "
            "display only, never stored")


def live_stream(bars: dict, available: dict, archive: dict, start: datetime) -> zs.Stream:
    """`bars`/`available`: the feed's stored minutes and when each was fetched; `archive`: gated and archived minutes
    (`available_at` = close). A LiveCache arrival wins over the archive (A-4); only settled observations count (A-1)."""
    obs = [zs.Observation(b, available[t]) for t, b in bars.items() if t >= start and t in available]
    return zs.recorded(obs, {t: b for t, b in archive.items() if t >= start})


def accepted_rows_sha256() -> str:
    """rows_sha256 of the accepted G5 artifact (storage/bot-sentinel/research/zones01/zones_zone-0.1_*.json)."""
    files = sorted(g5.OUT.glob(f"zones_{z.VERSION}_*.json"))
    if len(files) != 1:
        raise OverlayRefused(f"expected one accepted zone-0.1 artifact in {g5.OUT}, found {len(files)}")
    body = json.loads(files[0].read_bytes())
    if body["params_hash"] != z.params_hash():
        raise OverlayRefused(f"artifact params {body['params_hash']} differ from zone-0.1 {z.params_hash()}")
    return body["rows_sha256"]
