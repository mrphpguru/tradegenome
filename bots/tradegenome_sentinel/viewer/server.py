"""Replay viewer for the visual fact review (Phase 1.8). Python standard library only; binds to 127.0.0.1.

    python -m bots.tradegenome_sentinel.viewer [lq-0.2|…|lq-0.5] [--no-live] [--port N]
        → http://127.0.0.1:8765/   (default: the latest definition, live view on for lq-0.5)

Reads the Observer facts, events and regime labels loaded into MySQL (dataset 1bc363b5ff5c, viewer/db_source.py)
and the lq-0.2 session series of the same CoinDCX XAU-USDT dataset; it refuses to start if the two do not match.
The page shows
only bars closed and facts confirmed at or before the chosen replay time; future events are sent with their
timestamps and hidden by the page until the replay time reaches them (stated on screen). Review notes are saved as
new files under storage/bot-sentinel/reviews/ — never overwritten.

Live view (lq-0.5 only, live/): a read-only CoinDCX 1M poller plus the lq-0.5 builders over gated + archived + live
minutes, served as /api/live/status, /api/live/view (latest) and /api/live/day (replay of days after the gated
dataset). Days inside the gated dataset are always served from the loaded snapshot by /api/day, unchanged.

Candidate overlay (P5, viewer/candidates.py): the P4 opportunity ledger made over the same snapshot, read-only, served
as /api/candidates/meta and /api/candidates/day; candidate verdicts are new files under reviews/candidates/.

zone-0.1 overlay (viewer/zones01_overlay.py): zone-0.1 FVG / OB zones of 5M / 15M / 30M / 1H with their lifecycle and
`known_at`, computed once in memory at viewer start over the development scope and verified against the accepted G5
artifact; served inside /api/day as `zones01` (sealed after the development period). Its own layer, never merged with
the lq-0.5 POI facts.

P6 Trade Review (SIM-OW-1, viewer/p6review.py): the five review trades of the immutable P6 run, hash-verified and
checked against their P4 candidates, served as /api/p6/trades; owner results are append-only files under
storage/bot-sentinel/p6-reviews/ (POST /api/p6/review).
"""
from __future__ import annotations

import gzip
import hashlib
import json
import os
import re
import sys
import threading
import time
import urllib.parse
import urllib.request
from datetime import date, datetime, timedelta, timezone
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import definition, execution_selector, observer, observer_mtf  # noqa: E402
from bots.tradegenome_sentinel.data import gate  # noqa: E402
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.data.sessions import closed  # noqa: E402
from bots.tradegenome_sentinel.live.feed import LiveCache, LiveFeed  # noqa: E402
from bots.tradegenome_sentinel.live.source import HOURS, HOURS_MARKET, LiveSource, archive_m1, extra_rows  # noqa: E402
from bots.tradegenome_sentinel.live.ticks import TickStream  # noqa: E402
from bots.tradegenome_sentinel.data.gate_lq02 import identity  # noqa: E402
from bots.tradegenome_sentinel.data.identity import file_identity  # noqa: E402
from bots.tradegenome_sentinel.data.loader import load_cache  # noqa: E402
from bots.tradegenome_sentinel.store.db import connect  # noqa: E402
from bots.tradegenome_sentinel.viewer import candidates as cand_mod  # noqa: E402
from bots.tradegenome_sentinel.viewer import db_source  # noqa: E402
from bots.tradegenome_sentinel.viewer import live_delta  # noqa: E402
from bots.tradegenome_sentinel.viewer import journal as journal_mod  # noqa: E402
from bots.tradegenome_sentinel.account import live as account_live  # noqa: E402
from bots.tradegenome_sentinel.alerts import engine as alerts_engine  # noqa: E402
from bots.tradegenome_sentinel.alerts import notify as alerts_notify  # noqa: E402
from bots.tradegenome_sentinel.alerts import store as alerts_store  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5, emabuy, ngfvg  # noqa: E402
from bots.tradegenome_sentinel.strategies import tracker  # noqa: E402
from bots.tradegenome_sentinel.viewer import p6review as p6r_mod  # noqa: E402
from bots.tradegenome_sentinel.viewer import zones01_overlay as z01  # noqa: E402
from bots.tradegenome_sentinel.viewer import entry_overlay as eo  # noqa: E402
from bots.tradegenome_sentinel.facts import entry_zones as ez  # noqa: E402
from bots.tradegenome_sentinel.facts.regime import REGIME_TFS, regime  # noqa: E402
from bots.tradegenome_sentinel.instrument import pipeline  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402
from bots.tradegenome_sentinel.live.feed import http_get  # noqa: E402
from bots.tradegenome_sentinel.live.source import fact_dict, regime_dict  # noqa: E402
from bots.tradegenome_sentinel.viewer import fixed_ema  # noqa: E402
from bots.tradegenome_sentinel.viewer import replay_store  # noqa: E402
from bots.tradegenome_sentinel.live import build_watch  # noqa: E402

from bots.tradegenome_sentinel import appmap as _appmap  # noqa: E402

HOST, PORT = _appmap.load()["local_host"], 8765


def appmap_local(port, rest: str) -> str:
    from bots.tradegenome_sentinel import appmap
    return appmap.local_url(port, rest)


def strategies_live() -> dict:
    """market key → (live recorder folder, the market's alert settings), for the strategy tracker."""
    out = {key: (m.live_dir, alerts_store.load(m)["settings"]) for key, m in alerts_store.MARKETS.items() if m.live_dir}
    for key, eng in ngfvg.MARKETS.items():
        out[key] = (eng.live_dir(), {**alerts_store.load(alerts_store.MARKETS[key])["settings"], "ngfvg": ngfvg.settings_of()})
    return out


STORY_TTL = 20  # seconds: the Story view of an open trade refreshes from minutes at most this old
STORY_CACHE: dict = {}
STORY_LOCK = threading.Lock()


class ViewerHTTPServer(ThreadingHTTPServer):
    # the stdlib default backlog is 5: a page opened through `tailscale serve` (a phone) asks for its ~20 scripts at
    # once, the overflow is refused and the proxy answers 502, so the chart never loads
    request_queue_size = 128


REPO = Path(__file__).resolve().parents[3]
IST = timezone(timedelta(hours=5, minutes=30))
STATIC = Path(__file__).resolve().parent / "static"
REVIEW_DIR = observer.OBSERVER_DIR.parent / "reviews"
WINDOWS = {Timeframe.M1: timedelta(hours=4), Timeframe.M3: timedelta(hours=8), Timeframe.M5: timedelta(hours=12), Timeframe.M15: timedelta(days=2),
           Timeframe.H1: timedelta(days=7), Timeframe.H4: timedelta(days=30)}
_RULES: dict = {}
TF_BY_LABEL = {tf.label: tf for tf in WINDOWS}


def hours_arg(q: dict) -> str | None:
    """The chart candle mode (live/source.py HOURS): market hours by default (OANDA style); `weekend` adds the CoinDCX
    Saturday / Sunday candles; `all` is every CoinDCX candle (holidays and the daily break too)."""
    h = (q.get("hours") or [HOURS_MARKET])[0]
    return h if h in HOURS else None


def instrument_rules(pair: str, wallet: str) -> dict:
    """CoinDCX's public futures instrument data (quantity_increment, min_quantity, min_notional, price_increment)."""
    key = (pair, wallet)
    hit = _RULES.get(key)
    if hit and time.time() - hit[0] < 6 * 3600:
        return hit[1]
    url = ("https://api.coindcx.com/exchange/v1/derivatives/futures/data/instrument?"
           + urllib.parse.urlencode({"pair": pair, "margin_currency_short_name": wallet}))
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0", "Accept": "application/json"})
        with urllib.request.urlopen(req, timeout=8) as r:
            i = (json.loads(r.read().decode("utf-8")) or {}).get("instrument") or {}
        out = {k: i.get(k) for k in ("quantity_increment", "min_quantity", "max_quantity", "min_notional", "price_increment")}
    except Exception as e:  # noqa: BLE001 - the calculator then says the rules are unknown
        return {"error": type(e).__name__}
    _RULES[key] = (time.time(), out)
    return out


_BOT = {"name": None, "at": 0.0}


def bot_username() -> str | None:
    """The Telegram bot's @username (getMe, cached an hour) for t.me links; None off the primary machine or on error."""
    if _BOT["name"] is None and time.time() - _BOT["at"] > 3600:
        _BOT["at"] = time.time()
        try:
            from bots.tradegenome_sentinel.alerts import notify
            token, _ = notify.telegram_config()
            if token:
                _BOT["name"] = (notify._api(token, "getMe", {}).get("result") or {}).get("username")
        except Exception:  # noqa: BLE001 - the card then says to send /trades
            pass
    return _BOT["name"]


RECORD_CACHE_S = 300  # /api/live/record: the journal is read at most every 5 minutes per window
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
ACCOUNTS: dict = {}  # pair → account_live.AccountCache (the CoinDCX account view, P1)
ACCOUNT_LOCK = threading.Lock()
PORTFOLIO = account_live.PortfolioCache()  # all open positions, every instrument (doc 36 · positions everywhere)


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
        self._ledgers, self._ledger_errors, self._ledger_lock = {}, {}, threading.Lock()
        self._p6, self._p6_error = None, None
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
            gated_m1 = dict(raw.bars)
            start = max([self.gated_end, *[t + timedelta(minutes=1) for t in archived]])
            feed = LiveFeed(int(start.timestamp() * 1000), cache=LiveCache())
            self.live = LiveSource(gated_m1, self.gated_end, archived, feed, self.source, WINDOWS)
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
        """Fill the recording's holes, build, then poll CoinDCX and rebuild on each new completed minute."""
        feed.refill_holes()
        self.live.request_rebuild()
        threading.Thread(target=feed.run, args=(self.live.request_rebuild, self.stop), daemon=True).start()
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
                self._ticks = TickStream(pair)
                self._ticks.start()
            return self._ticks

    def _meta_source(self) -> dict:
        return self.source

    def meta(self) -> dict:
        s = self._meta_source()
        out = {"instrument": {**self.profile.to_json(), "label": f"CoinDCX · {self.profile.feed_pair.removeprefix('B-').replace('_', '-')}"},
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

    def _fixed_ema_weekend(self, step: int, n: int, src: str, frm: int, to: int, hours: str) -> dict:
        """fema-0.1 over the candles of `hours` (live/source.py extra_rows), the native timeframe's candles kept and
        extended as minutes close; one store per mode."""
        live = self.live
        native = fixed_ema.NATIVE[fixed_ema.source_step(step)]
        with self.__dict__.setdefault("_fema_wk_lock", threading.Lock()):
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

    def ledger(self, name: str | None = None) -> cand_mod.CandidateLedger:
        """A P4 ledger over this snapshot (the named run, else the newest), loaded once per run on first use; a
        refusal is remembered and re-raised."""
        with self._ledger_lock:
            key = name or ""
            if key not in self._ledgers and key not in self._ledger_errors:
                try:
                    run = cand_mod.choose_run(self.source["facts_sha256"], name=name)
                    self._ledgers[key] = cand_mod.CandidateLedger.load(run, self.source["facts_sha256"])
                except cand_mod.CandidateLedgerError as e:
                    self._ledger_errors[key] = str(e)
            if key not in self._ledgers:
                raise cand_mod.CandidateLedgerError(self._ledger_errors[key])
            return self._ledgers[key]


    def p6(self) -> p6r_mod.P6Review:
        """The P6 review run, verified once on first use (hashes, the five trades, their P4 mapping); a refusal is
        remembered and re-raised."""
        with self._ledger_lock:
            if self._p6 is None and self._p6_error is None:
                try:
                    self._p6 = p6r_mod.P6Review.load()
                except (p6r_mod.P6ReviewError, OSError, KeyError, ValueError) as e:
                    self._p6_error = str(e)
            if self._p6 is None:
                raise p6r_mod.P6ReviewError(self._p6_error)
            return self._p6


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


def save_review(body: dict) -> str:
    d = body.get("date", "")
    if not DATE_RE.match(d):
        raise ValueError("bad date")
    if body.get("mode") == "live" or body.get("source") == "live":
        raise ValueError("reviews are saved only for gated replay days, never from Live mode or live data")
    REVIEW_DIR.mkdir(parents=True, exist_ok=True)
    stamp = datetime.now(UTC).strftime("%Y%m%dT%H%M%S%f")
    path = REVIEW_DIR / f"{d}_{stamp}.json"
    record = {"saved_at": datetime.now(UTC).isoformat(), **{k: body.get(k) for k in
              ("date", "verdict", "families", "notes", "as_of_utc", "snapshot", "facts_sha256", "snapshot_key")}}
    with open(path, "x", encoding="utf-8") as f:
        json.dump(record, f, indent=1)
    return path.name


class MarketState(State):
    """A market other than gold (instrument/profile.py; 31_MULTI_INSTRUMENT_ARCHITECTURE.md §6). The same viewer, with
    its facts computed in memory from the profile's gated cache through instrument/pipeline.py (no MySQL snapshot is
    written or read), zone-0.1 and ez-0.1 over its own development period (no accepted artifact to check against),
    its own live recording folder and no MySQL archive. Gold's research panels (P4 candidates, P6, reviews) are not
    served: they are gold artifacts."""

    store = "computed in memory at viewer start from the profile's gated cache (not written anywhere)"

    def __init__(self, live: bool, p: ip.Profile, poll: bool = True) -> None:
        self.profile = p
        self.scope_to = p.periods["development"][1].astimezone(UTC)  # zone-0.1 works in UTC
        self.sealed = (f"{p.name}: replay covers its development period only (data before "
                       f"{self.scope_to.astimezone(IST):%Y-%m-%d %H:%M} IST); later data is sealed (owner decision).")
        self.review_days = []
        cache = REPO / p.storage.cache_1m
        self.raw = load_cache(cache, Timeframe.M1)
        end = self.raw.last + timedelta(minutes=1)
        # no-trade minutes filled once, before anything is computed (profile rule D-NG6); every layer reads self.m1
        self.m1, syn = pipeline.fill_no_trade(p, self.raw.bars)
        self.synthetic = frozenset(syn)
        self.saved_mode = live and not REPLAY_IN_MEMORY and definition.current() == definition.LQ05 \
            and p.key in SAVED_MARKETS
        file_id = file_identity(cache).__dict__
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
        self._ledgers, self._ledger_errors, self._ledger_lock = {}, {}, threading.Lock()
        self._p6, self._p6_error = None, "P6 is gold research"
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


GZIP_MIN_BYTES, GZIP_LEVEL = 1024, 3


class Handler(BaseHTTPRequestHandler):
    state: State

    def _send(self, status: int, body: bytes, ctype: str) -> None:
        zipped = len(body) >= GZIP_MIN_BYTES and not ctype.startswith("image/png") and "gzip" in self.headers.get("Accept-Encoding", "")
        if zipped:  # a phone downloads /api/live/view every 5 s: 2.4 MB plain is 0.35 MB this way
            body = gzip.compress(body, GZIP_LEVEL)
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Vary", "Accept-Encoding")
        if zipped:
            self.send_header("Content-Encoding", "gzip")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def _gold(self) -> bool:
        """The served market is gold (a state without a profile — older code, test doubles — is gold)."""
        p = getattr(self.state, "profile", None)
        return p is None or p.key == ip.DEFAULT

    def _json(self, obj, status: int = 200) -> None:
        self._send(status, json.dumps(obj, default=str).encode(), "application/json")

    def do_GET(self) -> None:
        url = urlparse(self.path)
        if url.path in ("/", "/index.html", "/strategies", "/strategies.html"):  # opened on the old port address: into the app
            from bots.tradegenome_sentinel import appmap
            to = appmap.into_app(self.headers.get("Host"), self.server.server_port, self.path)
            if to:
                self.send_response(302)
                self.send_header("Location", to)
                self.send_header("Content-Length", "0")
                self.end_headers()
                return
        if url.path in ("/", "/index.html"):
            return self._send(200, (STATIC / "index.html").read_bytes(), "text/html; charset=utf-8")
        if url.path in ("/strategies", "/strategies.html"):
            return self._send(200, (STATIC / "strategies.html").read_bytes(), "text/html; charset=utf-8")
        if url.path == "/session-catalog.js":  # the one session catalog (config/sessions.json, doc 75) for sessions.js
            from bots.tradegenome_sentinel import session_catalog
            body = ("const SESSION_CATALOG = " + json.dumps(session_catalog.catalog(), ensure_ascii=False) + ";\n"
                    "if (typeof module !== \"undefined\") module.exports = SESSION_CATALOG;\n").encode("utf-8")
            self.send_response(200)
            self.send_header("Content-Type", "application/javascript; charset=utf-8")
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-cache")
            self.end_headers()
            self.wfile.write(body)
            return
        if url.path == "/tgshell.js":  # the app's frame (doc 83): the chart page uses its rail and theme switch
            return self._send(200, (REPO / "bots" / "tradegenome_sentinel" / "home" / "static" / "tgshell.js").read_bytes(), "text/javascript; charset=utf-8")
        if url.path == "/applinks.js":  # the app map for the pages (config/app_map.json, owner 19 Nov)
            from bots.tradegenome_sentinel import appmap
            return self._send(200, appmap.js().encode("utf-8"), "text/javascript; charset=utf-8")
        if url.path == "/strategies.js":
            return self._send(200, (STATIC / "strategies.js").read_bytes(), "text/javascript; charset=utf-8")
        if url.path in ("/api/strategies", "/api/strategies/detail"):
            return self._strategies(url)
        if url.path == "/sentinel-logo.svg":
            return self._send(200, (STATIC / "sentinel-logo.svg").read_bytes(), "image/svg+xml")
        if url.path in ("/app.js", "/replay.js", "/sessions.js", "/candidates.js", "/nearby.js", "/p6review.js", "/mtf.js", "/execsel.js",
                        "/zones01.js", "/entryzones.js", "/chartnav.js", "/sheet.js", "/palette.js", "/bias.js", "/liquidity.js", "/drawings.js", "/indicators.js",
                        "/tradeview.js", "/journal.js", "/livetick.js", "/livedelta.js", "/coach.js", "/story.js"):
            return self._send(200, (STATIC / url.path[1:]).read_bytes(), "text/javascript; charset=utf-8")
        if url.path == "/api/meta":
            return self._json(self.state.meta())
        if url.path == "/api/day":
            d = (parse_qs(url.query).get("date") or [""])[0]
            if not DATE_RE.match(d):
                return self._json({"error": "date must be YYYY-MM-DD"}, 400)
            return self._json(self.state.day(date.fromisoformat(d)))
        if url.path == "/api/fema":
            qs = parse_qs(url.query)
            q, hours = fixed_ema.parse(qs), hours_arg(qs)
            if isinstance(q, str) or hours is None:
                return self._json({"error": q if isinstance(q, str) else f"hours must be one of {', '.join(HOURS)}"}, 400)
            r = self.state.fixed_ema(*q, hours=hours)
            return self._json(r, 503 if "error" in r else 200)
        if url.path == "/api/entryzones":
            d = (parse_qs(url.query).get("date") or [""])[0]
            if not DATE_RE.match(d):
                return self._json({"error": "date must be YYYY-MM-DD"}, 400)
            return self._json(self.state.entryzones(date.fromisoformat(d)))
        if url.path.startswith("/api/live/"):
            return self._live(url)
        if url.path.startswith("/api/journal"):
            return self._journal(url)
        if url.path == "/api/alerts":
            return self._json(self._alerts_view(self._alert_market()))
        if url.path == "/api/alerts/ema5/past":
            return self._ema5_past(url)
        if url.path == "/api/alerts/emabuy/past":
            return self._emabuy_past(url)
        if url.path == "/api/story":  # a strategy trade's story for the Story view (89_TRADE_STORY.md): the engine's own numbers
            return self._story(url)
        if url.path == "/api/account":
            # the CoinDCX account of this market (36_COINDCX_ACCOUNT_SYNC.md P1): read-only, cached, display only
            m = self._alert_market()
            with ACCOUNT_LOCK:
                cache = ACCOUNTS.get(m.pair) or ACCOUNTS.setdefault(m.pair, account_live.AccountCache(m.pair))
            return self._json(cache.get())
        if url.path == "/api/instrument":
            # the position-size calculator's order rules (doc 73 step 4): CoinDCX's public instrument data per wallet
            # (quantity step, minimums), cached 6 h, plus the 612 INR minimum CoinDCX enforced on 07-11-2026
            m = self._alert_market()
            return self._json({"pair": m.pair, "min_order_inr": 612,
                               "wallets": {w: instrument_rules(m.pair, w) for w in ("INR", "USDT")}})
        if url.path == "/api/news/next":  # the sessions sheet's news row (doc 73 §4): next tier-1 event for this market
            try:
                from bots.tradegenome_sentinel.data import native
                from bots.tradegenome_sentinel.news import calendar as ncal, catalog
                st = json.loads((native.STORAGE / "news" / "calendar.json").read_text(encoding="utf-8"))
                now_ms, key = int(time.time() * 1000), self.state.profile.key
                ev = next((e for _, e in ncal.upcoming(st, now_ms, 8 * 86_400_000) if catalog.tier(e["type"], key) == 1), None)
                return self._json({"event": None if ev is None else {"name": ev["name"], "scheduled_ms": ev["scheduled_ms"]}})
            except Exception as e:  # noqa: BLE001 - no news row, never a broken sheet
                return self._json({"event": None, "error": type(e).__name__})
        if url.path == "/api/markets":  # the command bar's market sheet (doc 73): every market's price and meter
            from bots.tradegenome_sentinel.alerts import store as alert_store
            from bots.tradegenome_sentinel.status import bias as tg_bias
            own = self.state.profile.key
            keys = list(alert_store.MARKETS)
            views = tg_bias.fetch_all([k for k in keys if k != own], lambda port: tg_bias.fetch(port, timeout=3))
            live = self.state.live
            views[own] = live.bias_view() if live is not None else {"status": "error", "error": "live off"}
            pos = {p["pair"]: p for p in (PORTFOLIO.get().get("positions") or [])}
            out = []
            for k in keys:
                m, v = alert_store.MARKETS[k], views.get(k) or {}
                ok = v.get("status") == "ready"
                loc, pp = (v.get("location") or {}) if ok else {}, pos.get(m.pair)
                chg = (v["price"] - loc["todayOpen"]) if ok and v.get("price") is not None and loc.get("todayOpen") else None
                out.append({"key": k, "label": m.label, "port": m.port, "dp": m.dp, "price": v.get("price") if ok else None,
                            "chg": chg, "chg_pct": None if chg is None else 100 * chg / loc["todayOpen"],
                            "position": None if not pp else {"side": pp.get("side"), "qty": pp.get("qty"), "pnl_usdt": pp.get("pnl_usdt"),
                                                            "pnl_inr": pp.get("pnl_inr")},
                            "score": v["meter"]["score"] if ok else None, "word": v["meter"]["word"] if ok else None,
                            "error": None if ok else (v.get("error") or v.get("status"))})
            return self._json({"markets": out})
        if url.path == "/api/deck":
            # the trade deck's position card (doc 73 step 2): this market's active trail and the Telegram bot's username
            # for the one-tap links into the PIN flows (never the token). Read-only.
            from bots.tradegenome_sentinel.trail import live as trail_live, styles as trail_styles
            m = self._alert_market()
            try:
                trails = [{"name": trail_styles.NAMES.get(t.get("style"), t.get("style")), "style": t.get("style"),
                           "wallet": t.get("wallet"), "sl": t.get("sl_real"), "best": t.get("best"), "mode": t.get("mode"),
                           "moves": len(t.get("moves") or [])} for t in trail_live.active().values() if t.get("pair") == m.pair]
            except Exception:  # noqa: BLE001 - no trail line, never a broken card
                trails = []
            return self._json({"bot": bot_username(), "trails": trails})
        if url.path == "/api/coach/others":
            # the other markets' setups for the opportunity strip (owner 18 Nov): read-only, from their own viewers
            from bots.tradegenome_sentinel.viewer import coach_api
            return self._json(coach_api.others(self._alert_market().key))
        if url.path == "/api/coach":
            # the decision coach's answer for this market (82_DECISION_COACH_C1_PLAN.md §7): read-only, once a minute
            from bots.tradegenome_sentinel.viewer import coach_api
            try:
                return self._json(coach_api.get(self._alert_market(), self.state.live, PORTFOLIO.get, instrument_rules))
            except Exception as e:  # noqa: BLE001 - the card says the coach is not available, never a broken page
                return self._json({"error": f"{type(e).__name__}: {e}"}, 503)
        if url.path == "/api/portfolio":
            # every open CoinDCX position (all instruments) with open P&L in USDT and INR: read-only, cached
            pf = PORTFOLIO.get()
            by_pair = {m.pair: m for m in alerts_store.MARKETS.values()}
            for p in pf.get("positions") or []:  # a market with a viewer gets its name, decimals and link
                m = by_pair.get(p["pair"])
                p.update({"label": m.label, "dp": m.dp, "url": appmap_local(m.port, "/?mode=live")} if m else
                         {"label": p["market"], "dp": None, "url": None})
            return self._json(pf)
        if url.path == "/api/alerts/levels":
            # for the alert loop: the live chart's untouched key levels at its newest facts build (34_ALERTS.md)
            live = self.state.live
            snap = live.snap if live is not None else None
            if snap is None:
                return self._json({"error": "live facts are not built yet"}, 503)
            asof_ms = int(snap["asof"].timestamp() * 1000)
            return self._json({"asof_ms": asof_ms, "levels": alerts_engine.key_levels(snap["source"]["facts"], asof_ms)})
        if url.path.startswith(("/api/candidates/", "/api/p6/")) and not self._gold():
            return self._json({"error": f"P4 candidates and P6 reviews are gold research; not available for {self.state.profile.name}"}, 503)
        if url.path.startswith("/api/candidates/"):
            return self._candidates(url)
        if url.path == "/api/p6/trades":
            try:
                return self._json(self.state.p6().payload())
            except p6r_mod.P6ReviewError as e:
                return self._json({"error": str(e)}, 503)
        self._json({"error": "not found"}, 404)

    def _candidates(self, url) -> None:
        q = parse_qs(url.query)
        try:
            ledger = self.state.ledger((q.get("run") or [None])[0])
        except cand_mod.CandidateLedgerError as e:
            return self._json({"error": str(e)}, 503)
        if url.path == "/api/candidates/meta":
            runs = [r for r in cand_mod.run_info() if r["facts_sha256"] == ledger.summary["versions"]["context"]["facts_sha256"]]
            return self._json({**ledger.info(), "reviews": cand_mod.reviews(run=ledger.run.name), "runs": runs})
        if url.path == "/api/candidates/register":
            return self._json(cand_mod.register(ledger))
        if url.path == "/api/candidates/day":
            d = (q.get("date") or [""])[0]
            if not DATE_RE.match(d):
                return self._json({"error": "date must be YYYY-MM-DD"}, 400)
            return self._json({**ledger.day(date.fromisoformat(d)), "reviews": cand_mod.reviews(run=ledger.run.name)["latest"]})
        self._json({"error": "not found"}, 404)

    def _journal(self, url) -> None:
        """The trader's journal trades of this market (viewer/journal.py; read-only)."""
        p = getattr(self.state, "profile", None)
        market = p.key if p is not None else ip.DEFAULT
        q = parse_qs(url.query)
        try:
            if url.path == "/api/journal/meta":
                return self._json(journal_mod.meta(market))
            if url.path == "/api/journal/strategies":
                code, out = journal_mod.ticket("GET", "strategies")
                return self._json(out, code)
            if url.path == "/api/journal/open":
                code, out = journal_mod.ticket("GET", "trades/open?symbol=" + (journal_mod.SYMBOLS.get(market, ("",))[0]))
                return self._json(out, code)
            if url.path == "/api/journal":
                d = (q.get("date") or [""])[0]
                if not DATE_RE.match(d):
                    return self._json({"error": "date must be YYYY-MM-DD"}, 400)
                start = datetime.combine(date.fromisoformat(d), datetime.min.time(), UTC)
                return self._json({"trades": journal_mod.trades_between(market, start, start + timedelta(days=1))})
            if url.path == "/api/journal/trade":
                tid = (q.get("id") or [""])[0]
                if not tid.isdigit():
                    return self._json({"error": "id must be a number"}, 400)
                t = journal_mod.trade(market, int(tid))
                return self._json({"trade": t} if t else {"error": f"trade {tid} is not a {market} journal trade with verified UTC times"}, 200 if t else 404)
        except Exception as e:  # the journal is optional for the viewer: report, never fail the page
            return self._json({"error": f"journal unavailable: {type(e).__name__}: {e}"[:300]}, 503)
        self._json({"error": "not found"}, 404)

    def _ticket(self, path: str) -> None:
        """The trade ticket: the page posts a fill here; it is forwarded to the journal (viewer/journal.py ticket) for
        this market's symbol only. The journal validates and stores it; nothing is stored here."""
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0 or length > MAX_BODY:
            return self._json({"message": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
        try:
            body = json.loads(self.rfile.read(length))
            if not isinstance(body, dict):
                raise ValueError("the body must be a JSON object")
        except (ValueError, json.JSONDecodeError) as e:
            return self._json({"message": str(e)}, 400)
        p = getattr(self.state, "profile", None)
        symbol = journal_mod.SYMBOLS.get(p.key if p is not None else ip.DEFAULT, (None,))[0]
        if path.endswith("/open"):
            body = {**body, "symbol": symbol}
            code, out = journal_mod.ticket("POST", "trades", body)
        else:
            tid = str(body.pop("trade_id", ""))
            if not tid.isdigit():
                return self._json({"message": "trade_id must be a number"}, 400)
            code, out = journal_mod.ticket("POST", f"trades/{tid}/fills", body)
        return self._json(out, code)

    def _live(self, url) -> None:
        live = self.state.live
        if live is None:
            return self._json({"error": self.state.live_reason, "state": "DISABLED"}, 503)
        if url.path == "/api/live/status":
            return self._json(live.status())
        if url.path == "/api/live/build":  # the last rebuilds' timings and how long the current one has run (doc 92)
            run = (datetime.now(UTC) - live.building_since).total_seconds() if live.building_since else None
            return self._json({"building": bool(live.building), "running_s": round(run, 1) if run is not None else None,
                               "timings": live.timings[-10:], "error": live.build_error})
        if url.path == "/api/live/ticks":
            q = (parse_qs(url.query).get("since") or ["0"])[0]
            return self._json(self.state.ticks(live.feed.pair).since(int(q) if q.isdigit() else 0))
        if url.path == "/api/live/view":
            q = parse_qs(url.query, keep_blank_values=True)  # "have=" (empty): the page asks for a first full view
            hours = hours_arg(q)
            if hours is None:
                return self._json({"error": f"hours must be one of {', '.join(HOURS)}"}, 400)
            view = live.live_view(hours)
            if "have" not in q:  # a page from before ld-0.1: the plain view, as before
                return self._json(view)
            views = self.state.__dict__.setdefault("live_views", live_delta.Views())
            return self._json(views.answer(view, q["have"][0] or None))
        if url.path == "/api/live/older":
            q = parse_qs(url.query)
            hours, tf = hours_arg(q), TF_BY_LABEL.get((q.get("tf") or [""])[0])
            before = (q.get("before") or [""])[0]
            n = (q.get("n") or ["300"])[0]
            if hours is None or tf is None or not before.isdigit() or not n.isdigit():
                return self._json({"error": "tf (1M to 4H), before (epoch seconds), n and hours are required"}, 400)
            return self._json(live.older_bars(tf, datetime.fromtimestamp(int(before), UTC), int(n), hours))
        if url.path == "/api/live/bias":
            return self._json(live.bias_view())
        if url.path == "/api/live/record":
            q = (parse_qs(url.query).get("days") or ["90"])[0]
            days = min(max(int(q), 1), 365) if q.isdigit() else 90
            cache = self.state.__dict__.setdefault("record_cache", {})
            hit = cache.get(days)
            if hit and time.time() - hit[0] < RECORD_CACHE_S:
                return self._json(hit[1])
            now = datetime.now(UTC)
            try:
                trades = journal_mod.trades_between(self.state.profile.key, now - timedelta(days=days), now)
            except Exception as e:  # noqa: BLE001 - the journal (MySQL) may be away; said, never hidden
                return self._json({"status": "error", "error": f"journal: {type(e).__name__}"}, 503)
            out = live.record_view(trades, days)
            if out.get("status") == "ready":
                cache[days] = (time.time(), out)
            return self._json(out)
        if url.path == "/api/live/day":
            d = (parse_qs(url.query).get("date") or [""])[0]
            if not DATE_RE.match(d):
                return self._json({"error": "date must be YYYY-MM-DD"}, 400)
            start = datetime.combine(date.fromisoformat(d), datetime.min.time(), UTC)
            view = live.day(start, start + timedelta(days=1))
            if view is None:
                return self._json({"error": "live facts are still being built; try again shortly"}, 503)
            return self._json(view)
        self._json({"error": "not found"}, 404)

    def _strategies(self, url) -> None:
        """The strategies page (strategies/tracker.py, 49_STRATEGY_TRACKING.md): backtest vs paper vs real per strategy
        and market. Read-only: the registry, the baselines, the live recorder's minutes and the journal; answered from
        the tracker's cache (refreshed in the background, at most a minute old)."""
        live = strategies_live()
        now = datetime.now(UTC)
        try:
            if url.path == "/api/strategies":
                return self._json(tracker.overview(now, live, journal_mod.trades_between))
            q = parse_qs(url.query)
            sid, market = (q.get("id") or [""])[0], (q.get("market") or ["xau"])[0]
            ld, ls = live.get(market, (None, None))
            return self._json(tracker.detail_cached(sid, market, ld, ls, journal_mod.trades_between))
        except KeyError as e:
            return self._json({"error": f"unknown strategy or market: {e}"}, 404)

    def _alert_market(self) -> alerts_store.Market:
        p = getattr(self.state, "profile", None)
        return alerts_store.MARKETS.get(p.key if p else ip.DEFAULT, alerts_store.MARKETS[ip.DEFAULT])

    def _alerts_view(self, m: alerts_store.Market) -> dict:
        return {**alerts_store.view(m), "telegram": all(alerts_notify.telegram_config())}

    def _story(self, url):
        """GET /api/story?id=<card id>: one trade's story from its strategy's engine. EMA200 trendline F1 so far (gold);
        the minutes are the alert loop's own (database + recorder), read at most once every STORY_TTL seconds."""
        sid = (parse_qs(url.query).get("id") or [""])[0]
        kind, _, key = sid.partition("|")
        if kind in ("ema5", "ema5_near") and key:
            return self._story_ema5(sid)
        if kind == "emabuy" and key:
            return self._story_emabuy(sid)
        if kind == "ngfvg" and key:
            return self._story_ngfvg(sid)
        if kind != "trend200" or not key:
            return self._json({"error": "no story for this kind of alert yet"}, 404)
        if self.state.profile.key != "xau":
            return self._json({"error": "EMA200 trendline F1 runs on gold only"}, 404)
        from bots.tradegenome_sentinel.alerts import trend200
        now = time.time()
        with STORY_LOCK:
            if STORY_CACHE.get("trend200", {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE["trend200"] = {"at": now, "P": trend200.prep(trend200.minutes(datetime.now(timezone.utc)))}
            P = STORY_CACHE["trend200"]["P"]
        x = next((r for r in trend200.book(P) if r["key"] == key), None)
        if x is None:
            return self._json({"error": "that trade is not in the last 21 days"}, 404)
        return self._json({"id": sid, "story": trend200.story(P, x), "notes": self._story_notes(sid)})

    def _story_ngfvg(self, sid: str):
        """An FVG after CHoCH signal's story (natural gas, crude): the loop's own book over its minutes."""
        from bots.tradegenome_sentinel.alerts import store as alert_store
        key = self.state.profile.key
        if key not in ngfvg.MARKETS:
            return self._json({"error": "FVG after CHoCH does not run on this market"}, 404)
        eng = ngfvg.for_market(key)
        now = time.time()
        with STORY_LOCK:
            k = ("ngfvg", key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": eng.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE[k]["minutes"]
        state = alert_store.load_state(alert_store.MARKETS[key]) or {}
        st = eng.story_of(minutes, sid, (state.get("ngfvg") or {}).get("all_from_ms"))
        if st is None:
            return self._json({"error": "that signal is not in the minutes read"}, 404)
        return self._json({"id": sid, "story": st, "notes": self._story_notes(sid)})

    def _story_emabuy(self, sid: str):
        """An EMA buy 15M setup's story (gold): the loop's own 15M scan over the recorder's last 7 days."""
        from bots.tradegenome_sentinel.alerts import ema5, emabuy, store as alert_store
        m = alert_store.MARKETS.get(self.state.profile.key)
        if m is None or "emabuy" not in alert_store.on_market(m):
            return self._json({"error": "EMA buy 15M does not run on this market"}, 404)
        now = time.time()
        with STORY_LOCK:
            k = ("emabuy", m.key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": ema5.recent_minutes(datetime.now(timezone.utc), days=7, root=m.live_dir)}
            minutes = STORY_CACHE[k]["minutes"]
        st = emabuy.story_of(minutes, emabuy.settings_of(alert_store.load(m)["settings"].get("emabuy")), sid)
        if st is None:
            return self._json({"error": "that setup is not in the last 7 days of recorded minutes"}, 404)
        return self._json({"id": sid, "story": st, "notes": self._story_notes(sid)})

    def _story_note(self):
        """POST {id, text}: saved in the decisions record on the card's trade, as a Telegram reply is (source "story"), so
        it shows in Your decisions and the reviews."""
        from bots.tradegenome_sentinel.decisions import core as dec
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0 or length > 8192:
            return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
        try:
            body = json.loads(self.rfile.read(length))
            sid, text = str(body.get("id") or ""), str(body.get("text") or "").strip()
        except (ValueError, json.JSONDecodeError, AttributeError) as e:
            return self._json({"error": str(e)}, 400)
        if not text:
            return self._json({"error": "write something first"}, 400)
        market = self.state.profile.key
        row = dec.story_row(market, sid)
        if row is None:
            return self._json({"error": "this trade has no alert on this market to save the note on"}, 404)
        dec.record(market, row, "note", text, source="story")
        return self._json({"saved": True, "notes": dec.notes_of(market, row)})

    def _story_notes(self, sid: str) -> list[dict]:
        from bots.tradegenome_sentinel.decisions import core as dec
        row = dec.story_row(self.state.profile.key, sid)
        return dec.notes_of(self.state.profile.key, row) if row else []

    def _story_ema5(self, sid: str):
        """An EMA5 setup's or near miss's story on this market: the loop's own scan over the recorder's last 3 days."""
        from bots.tradegenome_sentinel.alerts import ema5, store as alert_store
        m = alert_store.MARKETS.get(self.state.profile.key)
        if m is None or "ema5" not in alert_store.on_market(m):
            return self._json({"error": "EMA5 does not run on this market"}, 404)
        now = time.time()
        with STORY_LOCK:
            k = ("ema5", m.key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": ema5.recent_minutes(datetime.now(timezone.utc), days=3, root=m.live_dir)}
            minutes = STORY_CACHE[k]["minutes"]
        s = ema5.settings_of(alert_store.load(m)["settings"].get("ema5"), m.key)
        st = ema5.story_of(minutes, s, sid, m.key)
        if st is None:
            return self._json({"error": "that setup is not in the last 3 days of recorded minutes"}, 404)
        return self._json({"id": sid, "story": st, "notes": self._story_notes(sid)})

    def _ema5_past(self, url) -> None:
        """EMA5 setups of the last `days` trading days (1–30) with the saved settings, each followed to its result on
        the live recorder's minutes (alerts/ema5.py past): read-only, for the chart overlay."""
        m = self._alert_market()
        if "ema5" not in alerts_store.on_market(m):
            return self._json({"error": "EMA5 signals do not run on this market"}, 404)
        try:
            days = int((parse_qs(url.query).get("days") or ["2"])[0])
        except ValueError:
            return self._json({"error": "days must be a whole number"}, 400)
        if not 1 <= days <= 30:
            return self._json({"error": "days must be 1 to 30"}, 400)
        s = alerts_store.load(m)["settings"]["ema5"]
        now = datetime.now(UTC)
        minutes = ema5.recent_minutes(now, days=days * 2 + 3, root=m.live_dir)
        return self._json({**ema5.past(minutes, s, days, m.key), "settings": s})

    def _emabuy_past(self, url) -> None:
        """EMA buy 15M setups of the last `days` trading days (1–30) with the saved settings, each followed to its
        result on the live recorder's minutes (alerts/emabuy.py past): read-only, for the chart overlay."""
        m = self._alert_market()
        if "emabuy" not in alerts_store.on_market(m):
            return self._json({"error": "EMA buy signals do not run on this market"}, 404)
        try:
            days = int((parse_qs(url.query).get("days") or ["5"])[0])
        except ValueError:
            return self._json({"error": "days must be a whole number"}, 400)
        if not 1 <= days <= 30:
            return self._json({"error": "days must be 1 to 30"}, 400)
        s = alerts_store.load(m)["settings"]["emabuy"]
        now = datetime.now(UTC)
        minutes = ema5.recent_minutes(now, days=days * 2 + 7, root=m.live_dir)
        return self._json({**emabuy.past(minutes, s, days), "settings": s})

    def _alerts_post(self, path: str) -> None:
        """The page's alert actions (34_ALERTS.md): add / edit / delete a price or zone alert, change the settings, send
        a test. The viewer is the only writer of alerts.json; the alert loop only reads it. The test runs the alerts
        `test` command in its own process, which records it in fired.jsonl like the loop does."""
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0 or length > MAX_BODY:
            return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
        try:
            body = json.loads(self.rfile.read(length))
            if not isinstance(body, dict):
                raise ValueError("the body must be a JSON object")
            m = self._alert_market()
            live = self.state.live
            last = live.latest_close[1] if live is not None and live.latest_close else body.get("last")
            if path.endswith("/add"):
                alerts_store.add(m, body, last)
            elif path.endswith("/edit"):
                alerts_store.edit(m, body, last)
            elif path.endswith("/delete"):
                if not alerts_store.delete(m, str(body.get("id") or "")):
                    return self._json({"error": "no such alert"}, 404)
            elif path.endswith("/test"):
                import subprocess
                subprocess.Popen([sys.executable, "-m", "bots.tradegenome_sentinel.alerts", "test", m.key],
                                 cwd=str(Path(__file__).resolve().parents[3]), stdout=subprocess.DEVNULL,
                                 stderr=subprocess.DEVNULL, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
            else:
                alerts_store.set_settings(m, body)
            return self._json(self._alerts_view(m))
        except LookupError as e:
            return self._json({"error": str(e)}, 404)
        except (ValueError, json.JSONDecodeError) as e:
            return self._json({"error": str(e)}, 400)

    def do_POST(self) -> None:
        path = urlparse(self.path).path
        if path in ("/api/journal/ticket/open", "/api/journal/ticket/fill"):
            return self._ticket(path)
        if path in ("/api/alerts/add", "/api/alerts/edit", "/api/alerts/delete", "/api/alerts/settings", "/api/alerts/test"):
            return self._alerts_post(path)
        if path == "/api/story/note":  # a note on a strategy trade from its Story view (89_TRADE_STORY.md)
            return self._story_note()
        if path == "/api/lots/levels":  # a lot's SL / TP typed on the page (38_COINDCX_LOTS.md): recorded, never ordered
            from bots.tradegenome_sentinel.account import lots as lots_mod
            length = int(self.headers.get("Content-Length", "0"))
            if length <= 0 or length > 4096:
                return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
            try:
                body = json.loads(self.rfile.read(length))
                if not isinstance(body, dict):
                    raise ValueError("the body must be a JSON object")
                lots_mod.save_levels(body.get("key"), body.get("stop"), body.get("target"))
            except (ValueError, json.JSONDecodeError) as e:
                return self._json({"error": str(e)}, 400)
            return self._json({"saved": True, "note": "shown at once; the journal and alerts pick it up on the next sync (≤15 s)"})
        if path not in ("/api/review", "/api/candidate-review", "/api/candidate-review/supersede", "/api/p6/review"):
            return self._json({"error": "not found"}, 404)
        if not self._gold():
            return self._json({"error": f"reviews are saved for gold only; not for {self.state.profile.name}"}, 503)
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0 or length > MAX_BODY:
            return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
        if path == "/api/p6/review":
            try:
                body = json.loads(self.rfile.read(length))
                if not isinstance(body, dict):
                    raise ValueError("the body must be a JSON object")
                return self._json(self.state.p6().save(body))
            except p6r_mod.P6ReviewError as e:
                return self._json({"error": str(e)}, 503)
            except (ValueError, json.JSONDecodeError) as e:
                return self._json({"error": str(e)}, 400)
        if path.startswith("/api/candidate-review"):
            write = cand_mod.supersede_review if path.endswith("/supersede") else cand_mod.save_review
            try:
                body = json.loads(self.rfile.read(length))
                if not isinstance(body, dict):
                    raise ValueError("the body must be a JSON object")
                return self._json(write(body, self.state.ledger(body.get("ledger_run") or None)))
            except cand_mod.CandidateLedgerError as e:
                return self._json({"error": str(e)}, 503)
            except cand_mod.VerdictExists as e:
                return self._json({"error": str(e), "exists": True}, 409)
            except cand_mod.VerdictSupersede as e:
                return self._json({"error": str(e), "supersede_refused": True}, 409)
            except (ValueError, json.JSONDecodeError) as e:
                return self._json({"error": str(e)}, 400)
        try:
            name = save_review(json.loads(self.rfile.read(length)))
        except (ValueError, json.JSONDecodeError) as e:
            return self._json({"error": str(e)}, 400)
        self._json({"saved": name})

    def log_message(self, fmt, *args) -> None:  # quiet
        pass


def main(argv: list[str] | None = None) -> None:
    # the live rebuild runs in a thread of this process; switching between threads every 1 ms (not Python's 5 ms)
    # keeps page requests answered while a build computes (doc 92, step 0, F53)
    sys.setswitchinterval(0.001)
    args = list(sys.argv[1:] if argv is None else argv)
    port = PORT
    if "--port" in args:
        i = args.index("--port")
        port = int(args[i + 1])
        del args[i:i + 2]
    market = ip.DEFAULT
    if "--instrument" in args:
        i = args.index("--instrument")
        market = args[i + 1]
        del args[i:i + 2]
    live = "--no-live" not in args
    args = [a for a in args if a != "--no-live"]
    definition.use(args[0] if args else definition.LATEST)
    print(f"Definition {definition.current()}", flush=True)
    p = ip.get(market)
    if p.key == ip.DEFAULT:
        print("Loading Observer facts from MySQL and the session series (about 30 s)…", flush=True)
        Handler.state = State(live)
    else:
        print(f"{p.name}: computing facts from {p.storage.cache_1m} (in memory; nothing is written to MySQL)…", flush=True)
        Handler.state = MarketState(live, p)
    if Handler.state.live is None:
        print(f"Live view off: {Handler.state.live_reason}", flush=True)
    else:
        print(f"Live view on: polling CoinDCX {p.feed_pair} 1M (public, read-only); live facts build in the background",
              flush=True)
    server = ViewerHTTPServer((HOST, port), Handler)
    if getattr(alerts_store.MARKETS.get(p.key), "live_dir", None):  # this market's strategies answer from a warm cache
        threading.Thread(target=lambda: tracker.warm(strategies_live(), journal_mod.trades_between), daemon=True).start()
    if Handler.state.live is not None:  # the coach's shadow record (doc 82 step 6), this market only
        from bots.tradegenome_sentinel.viewer import coach_api
        m = alerts_store.MARKETS.get(p.key)
        if m is not None:
            coach_api.start_shadow(m, Handler.state.live, PORTFOLIO.get, instrument_rules, Handler.state.stop)
    print(f"TradeGenome Sentinel replay viewer: http://{HOST}:{port}/  (Ctrl+C to stop)", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
