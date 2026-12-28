"""A market's viewer state (moved out of viewer/server.py, doc 92 step 3a): the gated data, the facts, the past days
(saved replay store or in memory) and the live source. viewer/server.py serves it over HTTP.

The saved replay store's worker builds its days with these classes and records the sha256 of every module it ran
(viewer/replay_store.py), so only this module and what it imports decide whether a saved set is still right; the HTTP
routes in viewer/server.py can change without making every market rebuild.
"""
from __future__ import annotations

import hashlib
import json
import os
import threading
import time
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel import definition, execution_selector, observer, observer_mtf
from bots.tradegenome_sentinel import markets as sentinel_markets
from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.data.gate_lq02 import identity
from bots.tradegenome_sentinel.data.identity import file_identity
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.facts import entry_zones as ez
from bots.tradegenome_sentinel.facts.regime import REGIME_TFS, regime
from bots.tradegenome_sentinel.instrument import pipeline
from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.live import build_watch
from bots.tradegenome_sentinel.live.feed import LiveCache, LiveFeed, http_get
from bots.tradegenome_sentinel.live.source import HOURS_MARKET, LiveSource, archive_m1, extra_rows, fact_dict, regime_dict
from bots.tradegenome_sentinel.live.ticks import TickStream
from bots.tradegenome_sentinel.marks import lines_job
from bots.tradegenome_sentinel.store.db import connect
from bots.tradegenome_sentinel.viewer import db_source
from bots.tradegenome_sentinel.viewer import entry_overlay as eo
from bots.tradegenome_sentinel.viewer import fixed_ema
from bots.tradegenome_sentinel.viewer import replay_store
from bots.tradegenome_sentinel.viewer import zones01_overlay as z01

REPO = Path(__file__).resolve().parents[3]
IST = timezone(timedelta(hours=5, minutes=30))
REVIEW_DIR = observer.OBSERVER_DIR.parent / "reviews"
WINDOWS = {Timeframe.M1: timedelta(hours=4), Timeframe.M3: timedelta(hours=8), Timeframe.M5: timedelta(hours=12), Timeframe.M15: timedelta(days=2),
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
TICKS_LOCK = threading.Lock()

# Past days come from the saved replay store (viewer/replay_store.py, doc 92 step 2): a short-lived worker works them out
# once, the viewer reads a day at a time. TG_REPLAY_MEMORY=1 switches back to building them in this process's memory.
REPLAY_IN_MEMORY = os.environ.get("TG_REPLAY_MEMORY") == "1"
# markets whose saved past days were proven identical to the in-memory answers (every day compared), kept in a data
# file so that turning a market on never changes this module (whose sha256 every saved set records)
SAVED_MARKETS = frozenset(json.loads((Path(__file__).with_name("saved_markets.json")).read_text(encoding="utf-8"))["markets"])
PREPARING = "past days are being prepared after an update (a few minutes); the live chart is not affected"


def replay_data_identity(p: ip.Profile, source: dict | None) -> str:
    """What a market's saved replay days are computed from (viewer/replay_store.py): its gated cache, the definition
    and, for gold, the MySQL snapshot the facts come from."""
    if p.key == ip.DEFAULT:
        return replay_store.data_identity([gate.CACHE_1M, gate.CACHE_15M], definition.current(), source["facts_sha256"])
    return replay_store.data_identity([REPO / p.storage.cache_1m], definition.current())


class State:
    profile = ip.get()  # gold (31_MULTI_INSTRUMENT_ARCHITECTURE.md); MarketState serves the other profiles
    scope_to, sealed, review_days, store = z01.SCOPE_TO, z01.SEALED, REVIEW_DAYS, "MySQL tradegenome · sentinel_*"
    synthetic: frozenset = frozenset()  # filled no-trade minutes (profile rule; gold: none)
    saved_mode = False  # past days read from the saved replay store (doc 92 step 2), not held in memory
    saved: replay_store.Saved | None = None
    replay_error: str | None = None
    _data_days: list[str] = []

    @property
    def data_days(self) -> list[str]:
        return self.saved.data_days if self.saved is not None else self._data_days

    @data_days.setter
    def data_days(self, days: list[str]) -> None:
        self._data_days = days

    def __init__(self, live: bool = True, poll: bool = True) -> None:
        candle_identity = identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                                             "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})
        conn = connect()
        try:
            self.source = db_source.read(conn, candle_identity, candle_identity["lq02_dataset_id"])
        finally:
            conn.close()
        # the gated 1M cache, loaded once and shared by the session bars, the live base and the replay layers, so
        # each minute is held in memory once
        self.raw = load_cache(gate.CACHE_1M, Timeframe.M1)
        self.saved_mode = live and not REPLAY_IN_MEMORY and definition.current() == definition.LQ05 \
            and self.profile.key in SAVED_MARKETS
        if not self.saved_mode:
            series = observer.session_series(self.raw)
            self.bars = {tf: [(e.opened_at, e.closes_at, e.bar) for e in series[tf].entries if e.valid]
                         for tf in WINDOWS}
            self.data_days = sorted({o.date().isoformat() for o, _, _ in self.bars[Timeframe.M15]})
        self.live, self.live_reason, self.stop = None, None, threading.Event()
        # regime-0.3 + struct-0.1 for replay days: computed once, in memory, from the gated cache (not a loaded artifact)
        self.mtf, self.mtf_error, self.mtf_seconds = None, None, None
        # zone-0.1 for replay days: computed once, in memory, over the development scope, verified against G5
        self.z01, self.z01_error, self.z01_setup_error = None, None, None
        self.ez, self.ez_error = None, None  # ez-0.1 entry / exit zones, per replay day on request
        if self.saved_mode:  # ez-0.1 days stay on request (three days of minutes each); the rest is saved
            self.ez = eo.ReplayDays(self.raw.bars, z01.SCOPE_TO, forward_from=ip.get().forward_from)
            self._replay_open()
        elif definition.current() == definition.LQ05:
            # one after the other: the builds are CPU-bound (no gain from running both at once) and zsu-0.1 waits
            # for regime-0.3 anyway; one at a time keeps the startup memory peak lower
            threading.Thread(target=lambda: (self._build_mtf(), self._build_z01()), daemon=True).start()
        else:
            self.mtf_error = f"regime-0.3 / struct-0.1 use the lq-0.5 rules; this viewer shows {definition.current()}"
            self.z01_error = f"zone-0.1 uses the lq-0.5 calendar; this viewer shows {definition.current()}"
        # The live builder must see exactly the gated build's input: the raw cache minutes, closure-window minutes
        # included (mixed 4H buckets aggregate them), up to the raw end of the data.
        raw = self.raw if live and definition.current() == definition.LQ05 else None
        self.gated_end = raw.last + timedelta(minutes=1) if raw else series[Timeframe.M1].entries[-1].closes_at
        if not live:
            self.live_reason = "live view disabled (--no-live)"
        elif definition.current() != definition.LQ05:
            self.live_reason = f"live view uses the lq-0.5 rules; this viewer shows {definition.current()}"
        else:
            conn = connect()
            try:
                archived = archive_m1(conn, self.gated_end)
            finally:
                conn.close()
            start = max([self.gated_end, *[t + timedelta(minutes=1) for t in archived]])
            feed = LiveFeed(int(start.timestamp() * 1000), cache=LiveCache())
            self.live = LiveSource(raw.bars, self.gated_end, archived, feed, self.source, WINDOWS)  # it keeps its own copy
            if poll:  # poll=False: the recording as it stands, nothing fetched or written (viewer/answers.py)
                self._start_live(feed)

    # ---- saved past days (doc 92 step 2) ---------------------------------------------------------------------------
    def _replay_open(self) -> None:
        """Use the saved set that is still right for this data and code, or start the worker that makes one."""
        try:
            found = replay_store.find(self.profile.key, replay_data_identity(self.profile, self.source))
        except Exception as e:  # surfaced on every replay day, never hidden
            self.replay_error = f"{type(e).__name__}: {e}"[:300]
            return
        if found is not None:
            self._replay_load(found)
        else:
            self.replay_builder = replay_store.Builder(self.profile.key, self._replay_built)

    def _replay_built(self, builder: replay_store.Builder) -> None:
        if builder.error:
            self.replay_error = builder.error
            return
        found = replay_store.find(self.profile.key, replay_data_identity(self.profile, self.source))
        if found is None:
            self.replay_error = "the past-days worker finished but its saved set does not match this data or code"
        else:
            self._replay_load(found)

    def _replay_load(self, folder: Path) -> None:
        saved = replay_store.Saved(folder)
        src = saved.source()
        if src is not None:  # markets other than gold: their facts come with the saved set
            self.source = src
            if self.live is not None:
                self.live.gated_source = src  # its one-time consistency check runs at the next live build
        self.saved = saved

    def _start_live(self, feed: LiveFeed) -> None:
        """Fill the recording's holes, build, then poll CoinDCX and rebuild on each new completed minute. A market the
        feed worker serves (live/feed_worker_markets.json, api-work 14 P2) is not polled here: the worker fills the holes
        and writes the recording; this viewer applies its polls from the bus."""
        from bots.tradegenome_sentinel.live import bus
        follow = self.profile.key in bus.worker_markets()
        if not follow:
            feed.refill_holes()
        from bots.tradegenome_sentinel.live import compute_worker
        if self.profile.key in compute_worker.listed("shadow"):  # doc 96 W1: this viewer's builds compared with the worker's
            self.live.on_built = compute_worker.Publisher(self.profile.key, "viewer", self.live)
        self.live.after_build.append(self._drop_idle_fema)
        self.live.request_rebuild()
        threading.Thread(target=feed.follow if follow else feed.run, args=(self.live.request_rebuild, self.stop),
                         daemon=True).start()
        self.live.watch = build_watch.start(self.live, self.profile.key, self.stop)  # every market (bw-0.1)

    def _build_mtf(self) -> None:
        try:
            t0 = time.perf_counter()
            raw = self.raw
            with definition.active(definition.LQ05):
                series = observer_mtf.all_series(raw.bars, raw.last + timedelta(minutes=1))
                mtf = {**observer_mtf.compute(series), **observer_mtf.compute_x(series)}
            self.mtf_seconds = round(time.perf_counter() - t0, 1)
            self.mtf = mtf
        except Exception as e:  # surfaced in /api/meta and every day, never hidden
            self.mtf_error = f"{type(e).__name__}: {e}"[:300]

    def _build_z01(self) -> None:
        try:
            expected = z01.accepted_rows_sha256()
            raw = self.raw
            self.ez = eo.ReplayDays(raw.bars, z01.SCOPE_TO, forward_from=ip.get().forward_from)
            ov = z01.replay(raw.bars, expected)
            # zsu-0.1 setups need the regime-0.3 rows (bias, ATR): wait for that build, never guess without it
            while self.mtf is None and self.mtf_error is None:
                time.sleep(1)
            if self.mtf is not None:
                ov.add_setups(self.source["facts"], self.mtf["regime"], z01.SCOPE_TO)
            else:
                self.z01_setup_error = f"zsu-0.1 setups need regime-0.3: {self.mtf_error}"
            self.z01 = ov
        except Exception as e:  # surfaced in /api/meta and every day, never hidden
            self.z01_error = f"{type(e).__name__}: {e}"[:300]

    def _saved_part(self, part: str) -> dict:
        """The saved set's build result for `mtf` / `zones01`; while it is being prepared, pending (or the error)."""
        if self.saved is not None:
            return self.saved.manifest[part]
        return {"status": "error" if self.replay_error else "pending", "error": self.replay_error}

    def z01_status(self) -> str:
        if self.saved_mode:
            return self._saved_part("zones01")["status"]
        return "ready" if self.z01 is not None else "error" if self.z01_error else "pending"

    def mtf_status(self) -> str:
        if self.saved_mode:
            return self._saved_part("mtf")["status"]
        return "ready" if self.mtf is not None else "error" if self.mtf_error else "pending"

    def mtf_day(self, start: datetime, end: datetime) -> dict:
        if self.mtf is None:
            return {"status": self.mtf_status(), "error": self.mtf_error}
        look = {tf.label: int(w.total_seconds() * 1000) for tf, w in WINDOWS.items()}
        look["30M"] = look["1H"]
        return {"status": "ready", "source": "computed at viewer start from the gated cache (not a loaded artifact)",
                **observer_mtf.view(self.mtf, int(start.timestamp() * 1000), int(end.timestamp() * 1000), look)}

    def ticks(self, pair: str) -> TickStream:
        """The live price stream of this viewer's market: connected at the first page that asks for it."""
        with TICKS_LOCK:
            if getattr(self, "_ticks", None) is None:
                lt = sentinel_markets.get(self.profile.key).live_ticks
                if lt:  # a venue without its own trade stream (NIFTY): the broker tick job's bus (live/ticks.py BusTicks)
                    from bots.tradegenome_sentinel.live.ticks import BusTicks
                    self._ticks = BusTicks(pair, source=lt[0])
                else:
                    self._ticks = TickStream(pair)
                self._ticks.start()
            return self._ticks

    def _meta_source(self) -> dict:
        return self.source

    def meta(self) -> dict:
        s = self._meta_source()
        p = self.profile
        label = (f"{p.spec.venue.upper()} · {sentinel_markets.get(p.key).name}" if p.spec.venue != "coindcx"
                 else f"CoinDCX · {p.feed_pair.removeprefix('B-').replace('_', '-')}")
        out = {"instrument": {**p.to_json(), "label": label, "venue": p.spec.venue}, "trendline_tfs": lines_job.tfs(p.key),
                "identity": s["identity"], "definition": s["definition"], "regime_version": s["regime_version"],
                "facts_sha256": s["facts_sha256"], "snapshot": Path(s["snapshot_file"]).name if s["snapshot_file"] else None,
                "periods": s["periods"],
                "source": {"store": self.store, "dataset_key": s["dataset_key"],
                           "snapshot_key": s["snapshot_key"], "counts": s["counts"]},
                "review_days": [{"date": d, "why": w} for d, w in self.review_days],
                "reviews": reviews_saved() if self.profile.key == ip.DEFAULT else [],
                "data_days": self.data_days,
                "live": {"enabled": self.live is not None, "reason": self.live_reason,
                         "gated_end": self.gated_end.isoformat(),
                         "gated_last_day": gated_last_day(self.gated_end).isoformat()},
                "mtf": {"status": self.mtf_status(), "error": self.mtf_error, "build_seconds": self.mtf_seconds,
                        "regime_version": observer_mtf.REGIME_03,
                        "regime_tfs": [t.label for t in observer_mtf.REGIME_03_TFS],
                        "struct_version": observer_mtf.se.VERSION, "struct_tfs": [t.label for t in observer_mtf.se.TFS],
                        **observer_mtf.v2_header(), **observer_mtf.x_header(),
                        "selector": execution_selector.meta()},
                "zones01": {"status": self.z01_status(), "error": self.z01_error, "layer": z01.z.VERSION,
                            "params_hash": z01.z.params_hash(), "tfs": [t.label for t in z01.z.ZONE_TFS],
                            "scope_end": self.scope_to.isoformat(), "sealed": self.sealed,
                            "build_seconds": None if self.z01 is None else self.z01.seconds,
                            "reject_seconds": None if self.z01 is None else self.z01.reject_seconds,
                            "setup_seconds": None if self.z01 is None else self.z01.setup_seconds,
                            "setup_error": self.z01_setup_error,
                            "rows_sha256": None if self.z01 is None else self.z01.rows_sha256},
                "entryzones": {"layer": ez.VERSION, "tfs": [t.label for t in ez.TFS], "rule": ez.RULE,
                               "stop_buffer": str(self.profile.units.ez_stop_buffer), "warmup_days": ez.WARMUP_DAYS,
                               "status": "ready" if self.ez is not None else "error" if self.z01_error else "pending"}}
        if self.saved_mode:  # the replay build's results, as the worker's state reported them
            m, z = self._saved_part("mtf"), self._saved_part("zones01")
            out["mtf"].update({"status": m.get("status"), "error": m.get("error"), "build_seconds": m.get("build_seconds")})
            out["zones01"].update({k: z.get(k) for k in replay_store.META_Z01})
        return out

    def fixed_ema(self, step: int, n: int, src: str, frm: int, to: int, hours: str = HOURS_MARKET) -> dict:
        """fema-0.1 (viewer/fixed_ema.py): the EMA of one fixed timeframe over this viewer's full history (live: the
        newest facts build plus the fresher completed bars), points closing in [frm, to]. `hours` = weekend / all: over the
        market-hours candles plus the CoinDCX weekend candles / every CoinDCX candle (the chart's candle mode)."""
        live = self.live
        if hours != HOURS_MARKET and live is not None:
            return self._fixed_ema_weekend(step, n, src, frm, to, hours)
        snap = live.snap if live is not None else None
        if live is not None and snap is None:  # the gated bars end weeks ago: no line rather than an old flat one
            return {"error": "live history is still loading; the line appears in a minute or two"}
        fresh: dict = {}
        if snap is not None:
            try:
                fresh = live.latest_bars()[1]
            except Exception:  # the build's bars still serve
                fresh = {}

        def rows_for(tf):
            rows = [(int(o.timestamp()), int(c.timestamp()), float(b.open), float(b.high), float(b.low), float(b.close))
                    for o, c, b in (snap["bars"][tf] if snap is not None else self.bars[tf])]
            last = rows[-1][0] if rows else 0
            rows += [(r["t"], r["ct"], float(r["o"]), float(r["h"]), float(r["l"]), float(r["c"]))
                     for r in fresh.get(tf.label, []) if r["t"] > last]
            return rows

        native = fixed_ema.NATIVE[fixed_ema.source_step(step)]
        tail = fresh.get(native.label) or [{}]
        version = ("gated",) if snap is None else (snap["asof_ms"], tail[-1].get("ct"))
        if not hasattr(self, "_fema"):
            self._fema = fixed_ema.FixedEma()
        pts = self._fema.get(rows_for, version, step, n, src)
        return {"version": fixed_ema.VERSION, "tf_seconds": step, "n": n, "src": src, "hours": HOURS_MARKET,
                "last_ct": pts[-1][0] if pts else None,
                "points": [[ct, round(v, 6)] for ct, v in fixed_ema.window(pts, frm, to)]}

    FEMA_IDLE_S = 1800

    def _drop_idle_fema(self) -> None:
        """After each build: forget the fixed EMA lines and weekend / all candles no page asked for in half an hour (a 1M
        line kept 80-290 MB until the next restart, doc 96 §7.5). Asked again, they are worked out again."""
        before = time.monotonic() - self.FEMA_IDLE_S
        if hasattr(self, "_fema"):
            self._fema.drop_idle(before)
        with self.__dict__.setdefault("_fema_wk_lock", threading.Lock()):
            for hours, at in list(self.__dict__.get("_fema_wk_used", {}).items()):
                if at < before:
                    del self._fema_wk_used[hours]
                    for key in [k for k in self.__dict__.get("_fema_wk", {}) if k[0] == hours]:
                        del self._fema_wk[key]
                    self.__dict__.get("_fema_wk_ema", {}).pop(hours, None)

    def _fixed_ema_weekend(self, step: int, n: int, src: str, frm: int, to: int, hours: str) -> dict:
        """fema-0.1 over the candles of `hours` (live/source.py extra_rows), the native timeframe's candles kept and
        extended as minutes close; one store per mode."""
        live = self.live
        native = fixed_ema.NATIVE[fixed_ema.source_step(step)]
        with self.__dict__.setdefault("_fema_wk_lock", threading.Lock()):
            self.__dict__.setdefault("_fema_wk_used", {})[hours] = time.monotonic()
            m1 = live.merged_m1_cached()
            end = max(m1) + timedelta(minutes=1)
            cache = self.__dict__.setdefault("_fema_wk", {})
            rows = cache.get((hours, native))
            # keep the candles opening over a day before the newest one held; rebuild the rest (late minutes, revisions)
            cut = live.history_start if not rows else datetime.fromtimestamp(rows[-1][0], UTC) - timedelta(days=1)
            cut -= timedelta(seconds=int(cut.timestamp()) % int(native.delta.total_seconds()))
            kept = [r for r in rows or [] if r[0] < int(cut.timestamp())]
            new = [(r["t"], r["ct"], float(r["o"]), float(r["h"]), float(r["l"]), float(r["c"]))
                   for r in extra_rows(m1, native, max(cut, live.history_start), end, hours)]
            rows = cache[(hours, native)] = kept + new
            ema = self.__dict__.setdefault("_fema_wk_ema", {}).setdefault(hours, fixed_ema.FixedEma())
            pts = ema.get(lambda _tf: rows, (len(rows), hash(tuple(rows[-200:]))), step, n, src)
        return {"version": fixed_ema.VERSION, "tf_seconds": step, "n": n, "src": src, "hours": hours,
                "last_ct": pts[-1][0] if pts else None,
                "points": [[ct, round(v, 6)] for ct, v in fixed_ema.window(pts, frm, to)]}

    def day(self, d: date) -> dict:
        if self.saved_mode:
            if self.saved is None:
                return {"error": f"past days could not be prepared: {self.replay_error}" if self.replay_error else PREPARING}
            return self.saved.day(d) or {"error": f"no saved replay for {d.isoformat()}"}
        start = datetime.combine(d, datetime.min.time(), UTC)
        end = start + timedelta(days=1)
        bars = {}
        for tf, window in WINDOWS.items():
            bars[tf.label] = [{"t": int(o.timestamp()), "ct": int(c.timestamp()), "o": str(b.open), "h": str(b.high),
                               "l": str(b.low), "c": str(b.close), "v": None if b.volume is None else str(b.volume),
                               **({"syn": 1} if tf is Timeframe.M1 and o in self.synthetic else {})}
                              for o, c, b in self.bars[tf] if start - window <= o and c <= end]
        view = db_source.day_view(self.source, int(start.timestamp() * 1000), int(end.timestamp() * 1000),
                                  int(WINDOWS[Timeframe.H4].total_seconds() * 1000))
        return {"date": d.isoformat(), "start": int(start.timestamp()), "end": int(end.timestamp()), "bars": bars,
                **view, "mtf": self.mtf_day(start, end),
                "zones01": z01.replay_day(self.z01, self.z01_error, start, end, self.scope_to, self.sealed)}


    def entryzones(self, d: date) -> dict:
        """ez-0.1 for one UTC day: replay days from the gated cache (development scope), live-period days from the
        recorded live stream."""
        start = datetime.combine(d, datetime.min.time(), UTC)
        end = start + timedelta(days=1)
        try:
            if self.live is not None and end > self.gated_end:
                return self.live.entryzones_day(start, end)
            if self.ez is None:
                return {"status": "error" if self.z01_error else "pending", "error": self.z01_error}
            return self.ez.day(start, end)
        except Exception as e:  # surfaced in the panel, never fatal
            return {"status": "error", "error": f"{type(e).__name__}: {e}"[:300]}


def gated_last_day(gated_end: datetime) -> date:
    """Last UTC day wholly covered by the gated dataset: the day of its last minute when every minute after the end
    of the data, to that day's end, is a closed window (e.g. a Friday ending at the weekend close); else the day before."""
    last = (gated_end - timedelta(minutes=1)).date()
    t, day_end = gated_end, datetime.combine(last + timedelta(days=1), datetime.min.time(), UTC)
    while t < day_end:
        if closed(t) is None:
            return last - timedelta(days=1)
        t += timedelta(minutes=1)
    return last


def reviews_saved() -> dict:
    out = {}
    for p in sorted(REVIEW_DIR.glob("*.json")) if REVIEW_DIR.exists() else []:
        out[p.name[:10]] = p.name
    return out


def _db_minutes(pair: str, since_ms: int) -> list[tuple]:
    """One read of the platform's store for a DbFeed poll (a fresh connection each time: a poll every 15 s)."""
    from bots.tradegenome_sentinel.store import db as store_db, instrument_bars
    conn = store_db.connect()
    try:
        return instrument_bars.minutes_sourced(conn, pair, since_ms)
    finally:
        conn.close()


class MarketState(State):
    """A market other than gold (instrument/profile.py; 31_MULTI_INSTRUMENT_ARCHITECTURE.md §6). The same viewer, with
    its facts computed in memory from the profile's gated cache through instrument/pipeline.py (no MySQL snapshot is
    written or read), zone-0.1 and ez-0.1 over its own development period (no accepted artifact to check against),
    its own live recording folder and no MySQL archive. Gold's research panels (P4 candidates, P6, reviews) are not
    served: they are gold artifacts."""

    store = "computed in memory at viewer start from the profile's gated cache (not written anywhere)"

    def __init__(self, live: bool, p: ip.Profile, poll: bool = True) -> None:
        if p.spec.venue == "nse":  # doc 103: minutes from the platform's store, the chart from viewer_from
            from dataclasses import replace
            p = replace(p, history_start=p.viewer_from or p.history_start)
        self.profile = p
        self.scope_to = p.periods["development"][1].astimezone(UTC)  # zone-0.1 works in UTC
        self.sealed = (f"{p.name}: replay covers its development period only (data before "
                       f"{self.scope_to.astimezone(IST):%Y-%m-%d %H:%M} IST); later data is sealed (owner decision).")
        self.review_days = []
        db_market = p.spec.venue == "nse"
        if db_market:  # doc 103 step 5: history from instrument_bars up to today's midnight IST, live = DbFeed
            from types import SimpleNamespace
            from bots.tradegenome_sentinel.live import db_feed
            from bots.tradegenome_sentinel.store import db as store_db
            end = db_feed.today_midnight_ist(datetime.now(UTC))
            conn = store_db.connect()
            try:
                hist = db_feed.load_history(conn, p.feed_pair, p.history_start, end)
            finally:
                conn.close()
            self.raw = SimpleNamespace(bars=hist.m1, last=hist.last)
            self.db_history = hist.identity
        else:
            cache = REPO / p.storage.cache_1m
            self.raw = load_cache(cache, Timeframe.M1)
            end = self.raw.last + timedelta(minutes=1)
        # no-trade minutes filled once, before anything is computed (profile rule D-NG6); every layer reads self.m1
        self.m1, syn = pipeline.fill_no_trade(p, self.raw.bars)
        self.synthetic = frozenset(syn)
        self.saved_mode = live and not REPLAY_IN_MEMORY and definition.current() == definition.LQ05 \
            and p.key in SAVED_MARKETS
        file_id = ({"name": "instrument_bars", "size": self.db_history["rows"], "sha256": self.db_history["sha256"]}
                   if db_market else file_identity(cache).__dict__)
        if self.saved_mode:  # facts, bars and replay layers come from the saved set (its worker computes them)
            self.source = None
            self._light_source = {
                "dataset_key": f"{p.key}:{file_id['sha256'][:12]}", "dataset_id": file_id["sha256"],
                "definition": definition.current(), "regime_version": definition.regime_version(), "snapshot_key": None,
                "snapshot_file": None, "facts_sha256": "preparing",
                "identity": {"lq02_dataset_id": f"{p.key}:{file_id['sha256'][:12]}", "history_start_utc": p.history_start.isoformat(),
                             "instrument": p.to_json(), "cache": file_id,
                             "no_trade_fill": {"max_run": p.no_trade_fill, "closed_fill": p.closed_fill, **pipeline.fill_counts(syn)}},
                "periods": {k: [a.isoformat(), b.isoformat() if b else None] for k, (a, b) in p.periods.items()},
                "counts": {"facts": 0, "events": 0, "regime": {}}}
        else:
            self._init_memory(p, end, file_id, syn)
        self.live, self.live_reason, self.stop = None, None, threading.Event()
        self.mtf, self.mtf_error, self.mtf_seconds = None, None, None
        self.z01, self.z01_error, self.z01_setup_error = None, None, f"zsu-0.1 setups are gold research; not run for {p.name}"
        self.ez, self.ez_error = None, None
        self.gated_end = end
        if self.saved_mode:
            self.ez = self._ez_days()
        elif definition.current() != definition.LQ05:
            self.mtf_error = self.z01_error = f"this viewer shows {definition.current()}; other markets use lq-0.5"
        else:
            threading.Thread(target=self._build_mtf, daemon=True).start()
            threading.Thread(target=self._build_z01, daemon=True).start()
        if not live:
            self.live_reason = "live view disabled (--no-live)"
        elif definition.current() != definition.LQ05:
            self.live_reason = f"live view uses the lq-0.5 rules; this viewer shows {definition.current()}"
        else:
            pair = p.feed_pair
            if db_market:
                feed = db_feed.DbFeed(int(end.timestamp() * 1000), read=lambda s: _db_minutes(pair, s), pair=pair)
            else:
                feed = LiveFeed(int(end.timestamp() * 1000), get=lambda a, b: http_get(a, b, pair),
                                cache=LiveCache(REPO / p.storage.live_1m, pair), pair=pair, always_open=p.always_open)
            self.live = LiveSource(self.m1, end, {}, feed, self.source, WINDOWS, history_start=p.history_start, profile=p)
        if self.saved_mode:
            self._replay_open()
        if self.live is not None and poll:
            self._start_live(feed)

    def _meta_source(self) -> dict:
        """Until the saved set is ready: the dataset line without the fact counts."""
        return self._light_source if self.source is None else self.source

    def _ez_days(self) -> eo.ReplayDays:
        p = self.profile
        return eo.ReplayDays(self.m1, self.scope_to, forward_from=p.forward_from, buffer=p.units.ez_stop_buffer,
                             sealed=self.sealed.replace("replay", f"{ez.VERSION} replay"))

    def _init_memory(self, p: ip.Profile, end: datetime, file_id: dict, syn) -> None:
        """Facts, bars and source computed in this process (memory mode: --no-live, TG_REPLAY_MEMORY=1, the worker)."""
        series = observer_mtf.all_series(self.m1, end, p.history_start)
        facts = pipeline.facts(p, series)
        regimes = {tf.label: [regime_dict(r) for r in regime(series[tf], definition.regime_version())] for tf in REGIME_TFS}
        self.source = {
            "dataset_key": f"{p.key}:{file_id['sha256'][:12]}", "dataset_id": file_id["sha256"], "definition": definition.current(),
            "regime_version": definition.regime_version(), "snapshot_key": None, "snapshot_file": None,
            "facts_sha256": hashlib.sha256(json.dumps([f.to_json() for f in facts], sort_keys=True).encode()).hexdigest(),
            # the fields the page's dataset line reads (gold's come from the loaded snapshot)
            "identity": {"lq02_dataset_id": f"{p.key}:{file_id['sha256'][:12]}", "history_start_utc": p.history_start.isoformat(),
                         "instrument": p.to_json(), "cache": file_id,
                         "no_trade_fill": {"max_run": p.no_trade_fill, "closed_fill": p.closed_fill, **pipeline.fill_counts(syn)}},
            "periods": {k: [a.isoformat(), b.isoformat() if b else None] for k, (a, b) in p.periods.items()},
            "facts": [fact_dict(f) for f in facts], "regime": regimes,
            "counts": {"facts": len(facts), "events": sum(len(f.events) for f in facts), "regime": {tf: len(v) for tf, v in regimes.items()}},
        }
        self.bars = {tf: [(e.opened_at, e.closes_at, e.bar) for e in series[tf].entries if e.valid] for tf in WINDOWS}
        self.data_days = sorted({o.date().isoformat() for o, _, _ in self.bars[Timeframe.M15]})

    OLD_DAYS_KEPT = 6  # days before the chart's history kept in memory (each ≤ 30 days of minutes, ~11k rows)

    def day(self, d: date) -> dict:
        """A day before the chart's history (NSE: the viewer loads from viewer_from, doc 103 step 6) is built on request
        from instrument_bars — that day plus each timeframe's look-back (4H: 30 days), the same canonical minutes and the
        same session series as every other day (owner 6 Dec 2026: a story of a 2021–2024 trade showed an empty chart).
        Candles only: the facts, zones and regime layers are not computed for those days (the payload says so)."""
        start = datetime.combine(d, datetime.min.time(), UTC)
        if self.profile.spec.venue != "nse" or start + timedelta(days=1) > self.profile.history_start:
            return super().day(d)
        kept = self.__dict__.setdefault("_old_days", {})
        if d in kept:
            return kept[d]
        from bots.tradegenome_sentinel.data.aggregate import aggregate
        from bots.tradegenome_sentinel.data.session_series import build
        from bots.tradegenome_sentinel.live import db_feed
        from bots.tradegenome_sentinel.store import db as store_db
        end, lo = start + timedelta(days=1), start - max(WINDOWS.values())
        conn = store_db.connect()
        try:
            m1 = db_feed.load_history(conn, self.profile.feed_pair, lo, end).m1
        finally:
            conn.close()
        out = super().day(d)  # the payload's shape (empty layers); its candles are filled in below
        # a candle still open at the session's close (NSE 1H 15:15, 4H 13:15) is left to the page's forming candle, as
        # on every other day (owner 7 Dec 2026: Play showed the clock at 15:30 and the last candle at 14:15)
        day_mins = [t for t in m1 if start <= t < end]
        close = max(day_mins) + timedelta(minutes=1) if day_mins else end
        bars = {}
        for tf, window in WINDOWS.items():
            series = build(tf, m1, None if tf is Timeframe.M1 else {tf: aggregate(m1, tf)}, end, start=lo)
            bars[tf.label] = [{"t": int(e.opened_at.timestamp()), "ct": int(e.closes_at.timestamp()), "o": str(e.bar.open),
                               "h": str(e.bar.high), "l": str(e.bar.low), "c": str(e.bar.close),
                               "v": None if e.bar.volume is None else str(e.bar.volume)}
                              for e in series.entries if e.valid and start - window <= e.opened_at and e.closes_at <= close]
        out["bars"] = bars
        out["candles_only"] = (f"{d:%d %b %Y} is before the chart's history ({self.profile.history_start:%d %b %Y}): its candles "
                               "are read from the database for this day only; facts, zones and regime are not computed for it.")
        kept[d] = out
        while len(kept) > self.OLD_DAYS_KEPT:
            del kept[next(iter(kept))]
        return out

    def _build_mtf(self) -> None:
        try:
            t0 = time.perf_counter()
            with definition.active(definition.LQ05):
                series = observer_mtf.all_series(self.m1, self.gated_end, self.profile.history_start)
                mtf = {**observer_mtf.compute(series), **observer_mtf.compute_x(series)}
            self.mtf_seconds = round(time.perf_counter() - t0, 1)
            self.mtf = mtf
        except Exception as e:
            self.mtf_error = f"{type(e).__name__}: {e}"[:300]

    def _build_z01(self) -> None:
        try:
            p = self.profile
            self.ez = self._ez_days()
            self.z01 = z01.replay(self.m1, None, p.history_start, scope_to=self.scope_to)
        except Exception as e:
            self.z01_error = f"{type(e).__name__}: {e}"[:300]
