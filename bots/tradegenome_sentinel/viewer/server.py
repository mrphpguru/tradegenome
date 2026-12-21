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

zone-0.1 overlay (viewer/zones01_overlay.py): zone-0.1 FVG / OB zones of 5M / 15M / 30M / 1H with their lifecycle and
`known_at`, computed once in memory at viewer start over the development scope and verified against the accepted G5
artifact; served inside /api/day as `zones01` (sealed after the development period). Its own layer, never merged with
the lq-0.5 POI facts.
"""
from __future__ import annotations

import gzip
import json
import os
import re
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import date, datetime, timedelta, timezone
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import definition  # noqa: E402
from bots.tradegenome_sentinel.data.bars import UTC  # noqa: E402
from bots.tradegenome_sentinel.live.source import HOURS, HOURS_MARKET  # noqa: E402
from bots.tradegenome_sentinel.viewer import live_delta  # noqa: E402
from bots.tradegenome_sentinel.viewer import journal as journal_mod  # noqa: E402
from bots.tradegenome_sentinel.strategies import stats_job  # noqa: E402
from bots.tradegenome_sentinel.account import client as account_client  # noqa: E402
from bots.tradegenome_sentinel.account import live as account_live  # noqa: E402
from bots.tradegenome_sentinel.alerts import engine as alerts_engine  # noqa: E402
from bots.tradegenome_sentinel.alerts import notify as alerts_notify  # noqa: E402
from bots.tradegenome_sentinel.alerts import store as alerts_store  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5, emabuy, ngfvg  # noqa: E402
from bots.tradegenome_sentinel.strategies import tracker  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402
from bots.tradegenome_sentinel.viewer import fixed_ema  # noqa: E402
from bots.tradegenome_sentinel.viewer import gc_watch  # noqa: E402
from bots.tradegenome_sentinel.viewer.state import (  # noqa: E402,F401 - the state lives in viewer/state.py (doc 92 step 3a)
    IST, PREPARING, REPO, REVIEW_DAYS, REVIEW_DIR, SAVED_MARKETS, TICKS_LOCK, WINDOWS, MarketState, State, gated_last_day,
    replay_data_identity, reviews_saved)

from bots.tradegenome_sentinel import appmap as _appmap  # noqa: E402

HOST, PORT = _appmap.load()["local_host"], 8765


def appmap_local(port, rest: str) -> str:
    from bots.tradegenome_sentinel import appmap
    return appmap.local_url(port, rest)


strategies_live = stats_job.strategies_live  # one owner: strategies/stats_job.py


STORY_TTL = 20  # seconds: the Story view of an open trade refreshes from minutes at most this old
STORY_CACHE: dict = {}
STORY_LOCK = threading.Lock()


class ViewerHTTPServer(ThreadingHTTPServer):
    # the stdlib default backlog is 5: a page opened through `tailscale serve` (a phone) asks for its ~20 scripts at
    # once, the overflow is refused and the proxy answers 502, so the chart never loads
    request_queue_size = 128


STATIC = Path(__file__).resolve().parent / "static"
TF_BY_LABEL = {tf.label: tf for tf in WINDOWS}


def _with_theme(page: bytes) -> bytes:
    """The one light / dark rule (home/static/tgtheme.js, shared with the home pages) inline at the top of <head>."""
    js = b"<script>" + (STATIC.parent.parent / "home" / "static" / "tgtheme.js").read_bytes() + b"</script>"
    at = page.find(b"<head>")
    return page[:at + 6] + js + page[at + 6:] if at >= 0 else js + page


def hours_arg(q: dict) -> str | None:
    """The chart candle mode (live/source.py HOURS): market hours by default (OANDA style); `weekend` adds the CoinDCX
    Saturday / Sunday candles; `all` is every CoinDCX candle (holidays and the daily break too)."""
    h = (q.get("hours") or [HOURS_MARKET])[0]
    return h if h in HOURS else None


def instrument_rules(pair: str, wallet: str) -> dict:
    """CoinDCX's lot rules (account/client.py owns the call and its cache)."""
    return account_client.instrument_rules(pair, wallet)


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
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")
MAX_BODY = 64_000
ACCOUNTS: dict = {}  # pair → account_live.AccountCache (the CoinDCX account view, P1)
ACCOUNT_LOCK = threading.Lock()
MARKET_VIEWS = None  # status.bias.ViewsCache for /api/markets, made on first use
PORTFOLIO = account_live.PortfolioCache()  # all open positions, every instrument (doc 36 · positions everywhere)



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


GZIP_MIN_BYTES, GZIP_LEVEL = 1024, 3

# doc 96 §7 step 2: on a thin page (--role page) these requests need the market's history or its build, so they are
# answered by the market's compute worker (live/compute_worker.py) on its worker_port; everything else is served here.
FORWARD_GET = frozenset({"/api/meta", "/api/day", "/api/fema", "/api/entryzones", "/api/coach", "/api/alerts/levels"})
FORWARD_GET_PREFIX = "/api/live/"
FORWARD_POST = frozenset({"/api/alerts/add", "/api/alerts/edit", "/api/alerts/delete", "/api/alerts/settings",
                          "/api/alerts/test"})  # the worker stays the only writer of alerts.json (it knows the last price)
FORWARD_TIMEOUT_S = 60


def memory_report(top: int = 25) -> dict:
    """The biggest Python allocations by source line, when the process started with TG_TRACEMALLOC=1."""
    import resource
    import tracemalloc
    out = {"max_rss_mb": resource.getrusage(resource.RUSAGE_SELF).ru_maxrss // 1024, "tracing": tracemalloc.is_tracing()}
    if out["tracing"]:
        snap = tracemalloc.take_snapshot()
        out["traced_mb"] = round(sum(s.size for s in snap.statistics("filename")) / 2**20, 1)
        out["top"] = [{"mb": round(s.size / 2**20, 2), "count": s.count, "where": str(s.traceback[0])}
                      for s in snap.statistics("lineno")[:top]]
    return out


class ThinState:
    """A thin page's state (doc 96 §7 step 2): the market only. No gated minutes, no facts, no build, no replay days."""

    def __init__(self, p: ip.Profile, worker_port: int) -> None:
        self.profile, self.worker_port = p, worker_port
        self.live, self.stop = None, threading.Event()
        self.live_reason = f"served by the {p.name} compute worker (port {worker_port})"


class Handler(BaseHTTPRequestHandler):
    state: State
    forward_port: int | None = None  # set on a thin page: the market's compute worker

    def _forwarded(self, method: str, path: str) -> bool:
        if self.forward_port is None:
            return False
        if method == "POST":
            return path in FORWARD_POST
        return path in FORWARD_GET or path.startswith(FORWARD_GET_PREFIX)

    def _forward(self, method: str) -> None:
        """The request as it came, to the worker, and its answer back as it came (status, type, gzip)."""
        body = None
        if method == "POST":
            length = int(self.headers.get("Content-Length", "0"))
            if length <= 0 or length > MAX_BODY:
                return self._json({"error": "bad length"}, HTTPStatus.REQUEST_ENTITY_TOO_LARGE)
            body = self.rfile.read(length)
        req = urllib.request.Request(f"http://127.0.0.1:{self.forward_port}{self.path}", data=body, method=method)
        for h in ("Accept-Encoding", "Content-Type"):
            if self.headers.get(h):
                req.add_header(h, self.headers[h])
        try:
            with urllib.request.urlopen(req, timeout=FORWARD_TIMEOUT_S) as r:
                status, headers, data = r.status, r.headers, r.read()
        except urllib.error.HTTPError as e:
            status, headers, data = e.code, e.headers, e.read()
        except (urllib.error.URLError, OSError) as e:  # the worker is (re)starting: said, like a viewer restarting
            return self._json({"error": f"the {self.state.profile.name} compute worker is not answering yet "
                                        f"({type(getattr(e, 'reason', e)).__name__}); try again shortly",
                               "state": "STARTING"}, 503)
        self.send_response(status)
        for h in ("Content-Type", "Content-Encoding", "Vary"):
            if headers.get(h):
                self.send_header(h, headers[h])
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(data)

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
            return self._send(200, _with_theme((STATIC / "index.html").read_bytes()), "text/html; charset=utf-8")
        if url.path in ("/strategies", "/strategies.html"):
            return self._send(200, _with_theme((STATIC / "strategies.html").read_bytes()), "text/html; charset=utf-8")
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
        if url.path == "/api/strategies/journal":  # owner 9 Dec 2026: how a strategy evolves (strategies/journal.py)
            from bots.tradegenome_sentinel.strategies import journal
            q = parse_qs(url.query)
            st = tracker.find((q.get("id") or [""])[0])
            if st is None:
                return self._json({"error": "unknown strategy"}, 404)
            return self._json(journal.view(st, (q.get("market") or ["xau"])[0]))
        if url.path == "/story.css":  # the Story view's styles, shared with the public Truth Lab trade page (doc 111)
            return self._send(200, (STATIC / "story.css").read_bytes(), "text/css; charset=utf-8")
        if url.path == "/sentinel-logo.svg":
            return self._send(200, (STATIC / "sentinel-logo.svg").read_bytes(), "image/svg+xml")
        if url.path in ("/app.js", "/replay.js", "/sessions.js", "/nearby.js", "/mtf.js", "/execsel.js",
                        "/zones01.js", "/entryzones.js", "/chartnav.js", "/sheet.js", "/palette.js", "/bias.js", "/liquidity.js", "/drawings.js", "/indicators.js",
                        "/tradeview.js", "/journal.js", "/livetick.js", "/livedelta.js", "/coach.js", "/story.js"):
            return self._send(200, (STATIC / url.path[1:]).read_bytes(), "text/javascript; charset=utf-8")
        if self._forwarded("GET", url.path):
            return self._forward("GET")
        if url.path == "/api/debug/memory":  # TG_TRACEMALLOC=1 only: where this process's memory is (doc 96 §7)
            return self._json(memory_report())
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
        if url.path == "/api/stories/steps":  # owner 1 Dec: tap a candle → the stories with a step on it
            return self._story_steps()
        if url.path == "/api/stories":  # doc 102 stage 2: the Analysis funnel and the stories to learn from (FVG first)
            return self._stories()
        if url.path == "/api/story":  # a strategy trade's story for the Story view (89_TRADE_STORY.md): the engine's own numbers
            return self._story(url)
        if url.path == "/api/rsi5232/now":  # owner 7 Dec 2026: the paper trade as it runs, on the NIFTY chart (doc 104 §3)
            return self._json(self._cached(("rsi5232-now", self.state.profile.key), self._rsi5232_now))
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
            global MARKET_VIEWS
            if MARKET_VIEWS is None:  # the other markets' last readings, refreshed in the background (status/bias.py)
                MARKET_VIEWS = tg_bias.ViewsCache(lambda port: tg_bias.fetch(port, timeout=3))
            views = MARKET_VIEWS.get([k for k in keys if k != own])
            live = self.state.live
            if self.forward_port is not None:  # a thin page: its own market's reading comes from its worker
                views[own] = tg_bias.fetch(self.forward_port, timeout=3)
            else:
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
                               "timings": live.timings[-10:], "error": live.build_error, "gc": gc_watch.stats()})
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
        if url.path == "/api/live/liquidity_at":  # owner 9 Dec 2026: the liquidity picture at instants, "ms:price,…" (≤ 500)
            from bots.tradegenome_sentinel.context import liquidity_context as lq
            snap = live.snap if live is not None else None
            if snap is None:
                return self._json({"status": "pending"}, 503)
            pts = []
            for x in (parse_qs(url.query).get("at") or [""])[0].split(",")[:500]:
                a, _, b = x.partition(":")
                try:
                    pts.append((int(a), float(b)))
                except ValueError:
                    continue
            facts = snap["source"]["facts"]
            return self._json({"status": "ready", "at": {str(t): lq.at(facts, t, p) for t, p in pts}})
        if url.path == "/api/live/bias_at":  # doc 106: the labels known at given instants (≤ 500 a call)
            raw = (parse_qs(url.query).get("ms") or [""])[0]
            ms = [int(x) for x in raw.split(",") if x.isdigit()][:500]
            return self._json(live.bias_at(ms))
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
        q = parse_qs(url.query)
        pkey = (q.get("period") or [""])[0]
        if pkey in ("", "since-live"):
            period = None
        else:  # report periods (strategies/periods.py): each market's own trading day (CoinDCX 05:30, NSE 15:30 IST)
            from bots.tradegenome_sentinel.strategies import periods
            first, last = (q.get("from") or [None])[0], (q.get("to") or [None])[0]
            period = lambda mk: periods.resolve(pkey, mk, now, first, last)  # noqa: E731
            try:
                period("xau")
            except ValueError as e:
                return self._json({"error": str(e)}, 400)
        try:
            if url.path == "/api/strategies":
                return self._json(tracker.overview(now, live, journal_mod.trades_between, period))
            sid, market = (q.get("id") or [""])[0], (q.get("market") or ["xau"])[0]
            ld, ls = live.get(market, (None, None))
            return self._json(tracker.detail_cached(sid, market, ld, ls, journal_mod.trades_between, period(market) if period else None))
        except KeyError as e:
            return self._json({"error": f"unknown strategy or market: {e}"}, 404)
        except tracker.NotReady as e:
            return self._json({"pending": str(e)}, 503)

    def _alert_market(self) -> alerts_store.Market:
        p = getattr(self.state, "profile", None)
        return alerts_store.MARKETS.get(p.key if p else ip.DEFAULT, alerts_store.MARKETS[ip.DEFAULT])

    def _alerts_view(self, m: alerts_store.Market) -> dict:
        return {**alerts_store.view(m), "telegram": all(alerts_notify.telegram_config())}

    def _story(self, url):
        """GET /api/story?id=<card id>: one trade's story from its strategy's engine (89_TRADE_STORY.md, doc 102)."""
        sid = (parse_qs(url.query).get("id") or [""])[0]
        st, err, code = self._story_data(sid)
        if st is None:
            return self._json({"error": err}, code)
        why = self._story_why(st)
        return self._json({"id": sid, "story": {**st, "why_end": why} if why else st, "notes": self._story_notes(sid)})

    def _story_why(self, st: dict):
        """Why an ended story hit its TP or SL, for its last step (viewer/story_why.py, doc 102 §7): the trade's own
        minutes, scheduled news, the setup's stored conditions and the strategy's record. Never fails the story."""
        try:
            from bots.tradegenome_sentinel.alerts import newsbr
            from bots.tradegenome_sentinel.viewer import story_why
            p = story_why.parts(st)
            if p is None:
                return None
            live = getattr(self.state, "live", None)
            m1 = live.merged_m1_cached() if live is not None else {}
            market = self.state.profile.key if getattr(self.state, "profile", None) else ip.DEFAULT
            setup, by_cond = None, None
            sid = next((x["id"] for x in tracker.registry()["strategies"] if x.get("engine") == st.get("strategy")), None)
            if sid:
                ld, ls = strategies_live().get(market, (None, None))
                d = tracker.detail_cached(sid, market, ld, ls, journal_mod.trades_between)
                setup = next((x for x in (d.get("paper") or {}).get("setups", []) if abs(int(x.get("entry_ms") or 0) - p["t0"]) < 60_000), None)
                by_cond = d.get("by_condition")
            return story_why.why_end(st, m1, newsbr.events(), newsbr.TYPES, setup, by_cond)
        except Exception as e:  # a story is told without its "why" rather than not at all
            print(f"story why: {type(e).__name__}: {e}", flush=True)
            return None

    def _story_data(self, sid: str):
        """(story, error, status) for a card id: the engine's own story over the alert loop's minutes (database +
        recorder), read at most once every STORY_TTL seconds. Shared by /api/story and the candle lookup."""
        kind, _, key = sid.partition("|")
        if key.startswith("entry|") and key[6:].isdigit():
            return self._story_entry(kind, int(key[6:]))
        if kind in ("ema5", "ema5_near") and key:
            return self._story_ema5(sid)
        if kind == "emabuy" and key:
            return self._story_emabuy(sid)
        if kind == "ngfvg" and key:
            return self._story_ngfvg(sid)
        if kind == "rsi5232" and key:
            return self._story_rsi5232(sid)
        if kind == "asiabo" and key:
            return self._story_asiabo(sid)
        if kind == "newsbr" and key:
            return self._story_newsbr(sid)
        if kind == "asiafvg" and key:
            return self._story_asiafvg(sid)
        if kind == "irpaper" and key:
            return self._story_irpaper(key)
        if kind != "trend200" or not key:
            return None, "no story for this kind of alert yet", 404
        if self.state.profile.key != "xau":
            return None, "EMA200 trendline F1 runs on gold only", 404
        from bots.tradegenome_sentinel.alerts import trend200
        now = time.time()
        with STORY_LOCK:
            if STORY_CACHE.get("trend200", {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE["trend200"] = {"at": now, "P": trend200.prep(trend200.minutes(datetime.now(timezone.utc)))}
            P = STORY_CACHE["trend200"]["P"]
        x = next((r for r in trend200.book(P) if r["key"] == key), None)
        if x is None:
            return None, "that trade is not in the last 21 days", 404
        return trend200.story(P, x), None, 200

    def _story_irpaper(self, key: str):
        """A block rule's paper trade (alerts/irpaper.py card id irpaper|v<version>|<signal ms>): the rule's own steps."""
        from bots.tradegenome_sentinel.strategies import ir_eval
        vid, _, conf = key.partition("|")
        if not vid.startswith("v") or not conf.isdigit():
            return None, "unknown block-rule trade", 404
        try:
            ir = ir_eval.load(vid[1:])["ir"]
        except SystemExit:
            return None, "that rule version is not on this machine", 404
        from bots.tradegenome_sentinel.alerts import irpaper
        market = ir_eval.market_of(ir)
        if self.state.profile.key != market:
            return None, f"this rule runs on {market}", 404
        price = None
        if irpaper.has_legs(ir):  # option legs: the story tells the legs and the rupees, priced on the stored chain
            from bots.tradegenome_sentinel.options import position

            def price(x, ir=ir):
                ch = position.chain_for(ir)
                try:
                    return position.run(ir.get("position") or {}, x, ch, path=True)
                finally:
                    ch.conn.close()
        m1 = irpaper.market_minutes(market, datetime.now(timezone.utc))  # the paper runner's own minutes (last 3 days)
        c = int(conf)
        if not m1 or c < min(m1) + 86_400_000:  # an older trade (a backtest / test run): the stored minutes of its days
            rk = ("ir-story", market, key)
            with STORY_LOCK:
                hit = STORY_CACHE.get(rk)
            if hit:
                return hit["v"]
            from decimal import Decimal
            from bots.tradegenome_sentinel.store import db as store_db, instrument_bars
            day = 86_400_000
            conn = store_db.connect()
            try:
                rows = instrument_bars.minutes(conn, alerts_store.MARKETS[market].pair, c - 2 * day, min(c + 4 * day, int(time.time() * 1000)))
            finally:
                conn.close()
            m1 = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}
            st = ir_eval.story(ir, m1, c, key=key, price=price)
            v = (st, None, 200) if st else (None, "no trade of this rule has its signal candle there", 404)
            with STORY_LOCK:
                for k in [k for k in STORY_CACHE if isinstance(k, tuple) and k and k[0] == "ir-story"][:-20]:
                    del STORY_CACHE[k]
                STORY_CACHE[rk] = {"at": time.time(), "v": v}
            return v
        st = ir_eval.story(ir, m1, c, key=key, price=price)
        return (st, None, 200) if st else (None, "no trade of this rule has its signal candle there", 404)

    def _story_asiabo(self, sid: str):
        """An Asia box breakout day's story (gold): the engine's own day over the alert loop's minutes."""
        if self.state.profile.key != "xau":
            return None, "Asia box breakout runs on gold only", 404
        from bots.tradegenome_sentinel.alerts import asiabo
        now = time.time()
        with STORY_LOCK:
            if STORY_CACHE.get("asiabo", {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE["asiabo"] = {"at": now, "minutes": asiabo.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE["asiabo"]["minutes"]
        st = asiabo.story_of(minutes, sid)
        return (st, None, 200) if st else (None, "that day is not in the last 21 days", 404)

    def _story_asiafvg(self, sid: str):
        """An Asia sweep FVG session's story (gold): the engine's own session over the alert loop's minutes."""
        if self.state.profile.key != "xau":
            return None, "Asia sweep FVG runs on gold only", 404
        from bots.tradegenome_sentinel.alerts import asiafvg
        now = time.time()
        with STORY_LOCK:
            if STORY_CACHE.get("asiabo", {}).get("at", 0) < now - STORY_TTL:  # the same 21 days of gold minutes as Asia box: one copy
                STORY_CACHE["asiabo"] = {"at": now, "minutes": asiafvg.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE["asiabo"]["minutes"]
        st = asiafvg.story_of(minutes, sid)
        return (st, None, 200) if st else (None, "that session is not in the last 21 days", 404)

    def _story_newsbr(self, sid: str):
        """A news bracket release's story (gold, silver): the engine's own release over the alert loop's minutes."""
        from bots.tradegenome_sentinel.alerts import newsbr
        key = self.state.profile.key
        if key not in newsbr.MARKETS:
            return None, "News bracket runs on gold and silver only", 404
        now = time.time()
        with STORY_LOCK:
            ck = ("newsbr", key)
            if STORY_CACHE.get(ck, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[ck] = {"at": now, "minutes": newsbr.minutes(key, datetime.now(timezone.utc))}
            minutes = STORY_CACHE[ck]["minutes"]
        st = newsbr.story_of(minutes, sid, key)
        return (st, None, 200) if st else (None, "that release is not in the last 3 days", 404)

    # owner 6 Dec 2026 ("every trade must open in story"): a trade older than its engine's live window (EMA5 3 days, EMA
    # buy 7, trendline and FVG 21), or a backtest trade, is told from the database minutes around it: id
    # <engine>|entry|<entry ms>. The strategy's own version settings find the setup entering at that minute with the
    # same past() the backtest and paper use, then the engine's own story tells it — the same story as a live one.
    ENTRY_DAYS = {"ema5": 3, "emabuy": 7, "trend200": 21, "ngfvg": 21, "asiabo": 21, "newsbr": 3, "asiafvg": 21}
    ENTRY_AFTER_DAYS = 4  # minutes read after the entry: the longest hold (trendline: 3 days) and its exit

    def _story_entry(self, kind: str, entry_ms: int):
        key = self.state.profile.key
        if kind not in self.ENTRY_DAYS:
            return None, f"no story by entry time for {kind}", 404
        st = next((x for x in tracker.registry()["strategies"] if x["engine"] == kind and (x["markets"].get(key) or {}).get("baseline")), None)
        if st is None:
            return None, f"{kind} is not tracked on this market", 404
        rk = ("entry-story", key, kind, entry_ms)
        with STORY_LOCK:
            hit = STORY_CACHE.get(rk)
        if hit:
            return hit["v"]
        from bots.tradegenome_sentinel.store import db as store_db, instrument_bars
        day = 86_400_000
        since = (entry_ms - self.ENTRY_DAYS[kind] * day) // day * day
        before = min(entry_ms + self.ENTRY_AFTER_DAYS * day, int(time.time() * 1000))
        conn = store_db.connect()
        try:
            rows = instrument_bars.minutes(conn, alerts_store.MARKETS[key].pair, since, before)
        finally:
            conn.close()
        from decimal import Decimal
        minutes = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(c))) for t, o, h, lo, c in rows}
        eng = tracker.engine_for(st, key)
        s = eng.settings_of(tracker.settings_for(st, key))
        x = next((r for r in eng.past(minutes, s, 10_000)["setups"] if r.get("entry_ms") == entry_ms), None) if minutes else None
        if x is None:
            v = (None, f"no {st['name']} setup enters at that minute in the database minutes ({len(minutes)} read)", 404)
        else:
            if kind == "ema5":
                story = ema5.story_of(minutes, s, f"ema5|{x['side']}|{x['ret_ms']}", key)
            elif kind == "emabuy":
                story = emabuy.story_of(minutes, s, f"emabuy|long|{x['ret_ms']}")
            elif kind == "trend200":
                from bots.tradegenome_sentinel.alerts import trend200
                story = trend200.story_of(minutes, x["key"])
            elif kind == "asiabo":
                from bots.tradegenome_sentinel.alerts import asiabo
                story = asiabo.story_of(minutes, x["key"])
            elif kind == "asiafvg":
                from bots.tradegenome_sentinel.alerts import asiafvg
                story = asiafvg.story_of(minutes, x["key"])
            elif kind == "newsbr":
                story = eng.story_of(minutes, x["key"])
            else:
                story = eng.story_of(minutes, f"ngfvg|{x['conf_ms']}", None)
            v = (story, None, 200) if story else (None, "the engine found the setup but told no story", 404)
        with STORY_LOCK:
            old = [k for k in STORY_CACHE if isinstance(k, tuple) and k and k[0] == "entry-story"]
            for k in old[:-20]:
                del STORY_CACHE[k]
            STORY_CACHE[rk] = {"at": time.time(), "v": v}
        return v

    def _ngfvg_stories(self, sids: list[str]) -> dict:
        from bots.tradegenome_sentinel.alerts import store as alert_store
        key = self.state.profile.key
        if not sids or key not in ngfvg.MARKETS:
            return {}
        eng = ngfvg.for_market(key)
        now = time.time()
        with STORY_LOCK:
            k = ("ngfvg", key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": eng.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE[k]["minutes"]
        all_from = ((alert_store.load_state(alert_store.MARKETS[key]) or {}).get("ngfvg") or {}).get("all_from_ms")
        return eng.stories_of(minutes, sids, all_from)

    def _story_ngfvg(self, sid: str):
        """An FVG after CHoCH signal's story (natural gas, crude): the loop's own book over its minutes."""
        from bots.tradegenome_sentinel.alerts import store as alert_store
        key = self.state.profile.key
        if key not in ngfvg.MARKETS:
            return None, "FVG after CHoCH does not run on this market", 404
        eng = ngfvg.for_market(key)
        now = time.time()
        with STORY_LOCK:
            k = ("ngfvg", key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": eng.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE[k]["minutes"]
        state = alert_store.load_state(alert_store.MARKETS[key]) or {}
        all_from = (state.get("ngfvg") or {}).get("all_from_ms")
        rk = ("ngfvg-story", key, sid, max(minutes) if minutes else 0, all_from)  # the same minutes give the same story: reuse it
        with STORY_LOCK:
            st = STORY_CACHE.get(rk, {}).get("story")
        if st is None:
            st = eng.story_of(minutes, sid, all_from)
            with STORY_LOCK:
                for k in [k for k in STORY_CACHE if k[0] == "ngfvg-story" and k[1] == key and k[3] != rk[3]]:
                    del STORY_CACHE[k]  # an older minute's stories: drop them
                STORY_CACHE[rk] = {"at": now, "story": st}
        if st is None:
            return None, "that signal is not in the minutes read", 404
        return st, None, 200

    def _stories(self):
        return self._json({"market": self.state.profile.key, "sections": self._stories_data()})

    def _story_steps(self):
        """GET /api/stories/steps (owner 1 Dec 2026): every story on this market as its numbered step candles, so a tapped
        candle can say which stories have a step on it. Story ids = the Stories tab's lists + this market's Telegram
        cards (EMA5 near misses too); each story is the same one /api/story opens. Cached for STORY_TTL seconds."""
        from bots.tradegenome_sentinel.alerts import cards as alert_cards, story_phases, store as alert_store
        mk = self.state.profile.key

        def build():
            ids = [x["id"] for sec in self._stories_data() for x in sec.get("stories") or []]
            ids += [k for k in alert_cards.load(mk, alert_store.ROOT) if k.split("|", 1)[0] in alert_cards.STORY_KINDS]
            ids = list(dict.fromkeys(ids))
            fvg = self._ngfvg_stories([i for i in ids if i.startswith("ngfvg|")])  # one structure for every FVG story
            out = []
            for sid in ids:
                try:
                    st = fvg.get(sid) if sid.startswith("ngfvg|") else self._story_data(sid)[0]
                except Exception:  # noqa: BLE001 - one story's trouble never hides the others
                    st = None
                row = story_phases.candle_steps(sid, st)
                if row:
                    out.append(row)
            return out
        return self._json({"market": mk, "stories": self._cached(("story-steps", mk, int(time.time() // 60)), build)})

    def _stories_data(self):
        """GET /api/stories (doc 102 stage 2–3): this market's strategies, one section each — a funnel and the list of its
        setups over the minutes its story reads (EMA5 3 days, EMA buy 7, F1 and FVG 21), newest first, each opening its
        Story view. Read-only; cached until a new minute."""
        from bots.tradegenome_sentinel.alerts import store as alert_store
        m = alert_store.MARKETS.get(self.state.profile.key)
        on = alert_store.on_market(m) if m else []
        sections = []
        for eng, fn in (("ngfvg", self._stories_ngfvg), ("ema5", self._stories_ema5), ("emabuy", self._stories_emabuy), ("trend200", self._stories_f1),
                        ("asiabo", self._stories_asiabo), ("newsbr", self._stories_newsbr), ("asiafvg", self._stories_asiafvg)):
            if eng == "ngfvg" and self.state.profile.key not in ngfvg.MARKETS:
                continue
            if eng != "ngfvg" and (m is None or eng not in on):
                continue
            try:
                sec = fn(m)
            except Exception as e:  # noqa: BLE001 - one engine's trouble never hides the others' stories
                sec = {"engine": eng, "error": f"{type(e).__name__}: {e}"}
            if sec:
                sections.append(sec)
        return sections

    def _rsi5232_now(self) -> dict:
        """Owner 7 Dec 2026 ("I can't see what the paper trade is doing, how the option premium behaves, how RSI is
        doing"): each RSI 52/32 version's paper position now — the same position the story tells (its legs at the
        latest real price: live Kotak quote, capture or NSE close; rsi5232.position_now), the charges to open and to
        close it now (options/charges.py, the owner's Kotak rates), days held, the next roll — and RSI(14) on 1H closes.
        Read-only; display only."""
        from bots.tradegenome_sentinel.alerts import rsi5232, store as alert_store
        from bots.tradegenome_sentinel.data import calendars
        from bots.tradegenome_sentinel.store import db as store_db, instrument_bars
        m = alert_store.MARKETS.get(self.state.profile.key)
        if m is None or self.state.profile.spec.venue != "nse":
            return {"error": "RSI 52/32 runs on NIFTY only"}
        state = alert_store.load_state(m) or {}
        now_ms = int(time.time() * 1000)
        cal = calendars.current()
        from bots.tradegenome_sentinel.data import nse_calendar
        conn = store_db.connect()
        try:
            nse = nse_calendar.from_db(conn)  # the roll day is an NSE trading day (as rsi5232_live)
        finally:
            conn.close()
        out = {"versions": [], "rsi": [], "upper": rsi5232.UPPER, "lower": rsi5232.LOWER, "lot": rsi5232.LOT}
        for v in rsi5232.VERSIONS:
            r = state.get(v["state"]) or {}
            pos = r.get("pos") or {}
            item = {"version": v["version"], "status": "flat"}
            if pos.get("legs"):
                sid = f"rsi5232|{(v['tag'] + ':') if v['tag'] else ''}{pos['key']}"
                st, err, _ = self._story_data(sid)
                now = ((st or {}).get("position") or {}).get("now") or {}
                legs = []  # the story's own position_now (one owner of the numbers): the card, the story and the chart agree
                for lg, nl in zip(pos["legs"], now.get("legs") or [{}] * len(pos["legs"])):
                    legs.append({"role": lg["role"], "typ": lg["typ"], "strike": lg["strike"], "expiry": lg["expiry"], "name": nl.get("name"),
                                 "open_ms": lg["open_ms"], "open_px": lg["open_px"], "price": nl.get("price"), "src": nl.get("src"),
                                 "at_ms": nl.get("at_ms"), "pnl_pts": nl.get("pnl_pts"), "cost_pts": nl.get("cost_pts")})
                gross = now.get("pnl_pts")
                costs = now.get("costs_pts") or 0.0
                today = rsi5232.ist_date(now_ms)
                nxt = rsi5232.roll_day(today, nse)
                if rsi5232.roll_ms(today, nse) <= now_ms:
                    nm = (today.replace(day=1) + timedelta(days=32)).replace(day=1)
                    nxt = rsi5232.roll_day(nm, nse)
                item.update(status="open", side=pos.get("side"), story=sid, since_ms=pos.get("since_ms"), joined=bool(pos.get("joined")),
                            signal=pos.get("signal"), legs=legs, gross_pts=gross, costs_pts=costs,
                            net_pts=now.get("net_pts"), net_inr=now.get("net_inr"),
                            days_held=(today - rsi5232.ist_date(pos.get("since_ms") or now_ms)).days, roll_day=nxt.isoformat(),
                            error=err)
            elif r.get("sat_out"):
                so = r["sat_out"]
                item.update(status="sat_out", gap_days=so.get("gap_days"), signal=so.get("sig"))
            out["versions"].append(item)
        try:  # RSI(14) on the engine's own 1H closes (rsi5232.hourly), the last 120 bars
            conn = store_db.connect()
            try:
                rows = instrument_bars.minutes(conn, m.pair, now_ms - 60 * 86_400_000, now_ms + 60_000)
            finally:
                conn.close()
            bars = rsi5232.hourly({int(r[0]): tuple(float(x) for x in r[1:5]) for r in rows}, cal)
            rs = rsi5232.rsi([b["close"] for b in bars])
            out["rsi"] = [[b["open_ms"], b["close_ms"], round(x, 2)] for b, x in zip(bars, rs)
                          if x is not None and b["close_ms"] <= now_ms][-120:]  # closed 1H candles only, as the engine
        except Exception as e:  # noqa: BLE001 - the position still shows
            out["rsi_error"] = f"{type(e).__name__}: {e}"[:160]
        return out

    def _cached(self, key, build):
        now = time.time()
        with STORY_LOCK:
            hit = STORY_CACHE.get(key)
            if hit and hit["at"] >= now - STORY_TTL:
                return hit["v"]
        v = build()
        with STORY_LOCK:
            STORY_CACHE[key] = {"at": now, "v": v}
        return v

    @staticmethod
    def _taken_section(eng: str, name: str, days: int, rows: list[dict], sid, unit: str) -> dict:
        """A market-entry strategy's section from its engine's past(): ready setups → taken → won, and each story."""
        taken = [x for x in rows if not x.get("skipped") and x.get("status") in ("win", "loss")]
        net = round(sum(float(x.get("net_pts") or 0) for x in taken), 2)
        pos = lambda x: float(x.get("net_pts") or 0) > 0  # noqa: E731 - won = finished in profit (a trailed stop above entry is a win)
        word = {"win": "target / exit +", "loss": "SL", "void": "not filled", "waiting": "pending", "open": "in the trade", "skip": "skipped"}
        stories = []
        for x in sorted(rows, key=lambda r: r.get("ret_ms") or r.get("entry_ms") or 0, reverse=True):
            pts = x.get("net_pts")
            out = word.get(x.get("status"), x.get("status") or "")
            if x.get("skipped"):
                out = "skipped (a trade was open)"
            elif pts is not None and x.get("status") in ("win", "loss"):
                kind = "target" if x.get("exit_kind") == "target" else "trail / exit" if float(pts) > 0 else "break-even" if float(pts) == 0 else "SL"
                out = f"{kind} · {float(pts):+.2f} {unit}"
            stories.append({"id": sid(x), "at_ms": x.get("ret_ms") or x.get("entry_ms"), "side": "buy" if x.get("side") == "long" else "sell",
                            "stage": x.get("status"), "outcome": out, "r": float(pts) if pts is not None and x.get("status") in ("win", "loss") else None})
        funnel = {"setups": sum(1 for x in rows if x.get("status") != "not confirmed"), "not_confirmed": sum(1 for x in rows if x.get("status") == "not confirmed"),
                  "taken": len(taken), "won": sum(1 for x in taken if pos(x)),
                  "lost": sum(1 for x in taken if not pos(x)), "net": net, "unit": unit, "days": days}
        return {"engine": eng, "name": name, "kind": "entry", "funnel": funnel, "stories": stories[:30]}

    def _stories_ema5(self, m) -> dict:
        from bots.tradegenome_sentinel.alerts import ema5, store as alert_store
        minutes = self._cached(("ema5", m.key, "stories-min"), lambda: ema5.recent_minutes(datetime.now(timezone.utc), days=3, root=m.live_dir))
        s = ema5.settings_of(alert_store.load(m)["settings"].get("ema5"), m.key)
        def build():
            rows = ema5.past(minutes, s, 3, m.key)["setups"]
            m3 = ema5.m3_candles(minutes)
            failed: list[dict] = []
            ema5.scan(m3, ema5.ema(m3), s, failed=failed)  # owner 1 Dec: formed, then not confirmed — a story too
            since = max(minutes) - 3 * 86_400_000 if minutes else 0
            return rows + [{"side": f["side"], "ret_ms": f["ret_ms"], "status": "not confirmed", "skipped": False}
                           for f in failed if f["ret_ms"] >= since and ema5.side_on(s, f["side"])]
        rows = self._cached(("ema5-stories", m.key, max(minutes) if minutes else 0), build)
        return self._taken_section("ema5", "EMA5", 3, rows, lambda x: f"ema5|{x['side']}|{x['ret_ms']}", "pts")

    def _stories_emabuy(self, m) -> dict:
        from bots.tradegenome_sentinel.alerts import ema5, emabuy, store as alert_store
        minutes = self._cached(("emabuy", m.key, "stories-min"), lambda: ema5.recent_minutes(datetime.now(timezone.utc), days=7, root=m.live_dir))
        s = emabuy.settings_of(alert_store.load(m)["settings"].get("emabuy"))
        rows = self._cached(("emabuy-stories", m.key, max(minutes) if minutes else 0), lambda: emabuy.past(minutes, s, 7)["setups"])
        return self._taken_section("emabuy", emabuy.NAME, 7, rows, lambda x: f"emabuy|long|{x['ret_ms']}", "pts")

    def _stories_f1(self, m) -> dict | None:
        from bots.tradegenome_sentinel.alerts import trend200
        if self.state.profile.key != "xau":
            return None
        minutes = self._cached(("trend200", "stories-min"), lambda: trend200.minutes(datetime.now(timezone.utc)))
        rows = self._cached(("trend200-stories", max(minutes) if minutes else 0), lambda: trend200.past(minutes, None, 21)["setups"])
        return self._taken_section("trend200", trend200.NAME, 21, rows, lambda x: f"trend200|{x['key']}", "pts")

    def _stories_asiabo(self, m) -> dict | None:
        from bots.tradegenome_sentinel.alerts import asiabo
        if self.state.profile.key != "xau":
            return None
        minutes = self._cached(("asiabo", "stories-min"), lambda: asiabo.minutes(datetime.now(timezone.utc)))
        rows = self._cached(("asiabo-stories", max(minutes) if minutes else 0), lambda: asiabo.past(minutes, None, 21)["setups"])
        return self._taken_section("asiabo", asiabo.NAME, 21, rows, lambda x: x["key"], "pts")

    def _stories_asiafvg(self, m) -> dict | None:
        from bots.tradegenome_sentinel.alerts import asiafvg
        if self.state.profile.key != "xau":
            return None
        minutes = self._cached(("asiabo", "stories-min"), lambda: asiafvg.minutes(datetime.now(timezone.utc)))  # shared with Asia box: no second copy
        rows = self._cached(("asiafvg-stories", max(minutes) if minutes else 0), lambda: asiafvg.past(minutes, None, 21)["setups"])
        return self._taken_section("asiafvg", asiafvg.NAME, 21, rows, lambda x: x["key"], "pts")

    def _stories_newsbr(self, m) -> dict | None:
        from bots.tradegenome_sentinel.alerts import newsbr
        key = self.state.profile.key
        if key not in newsbr.MARKETS:
            return None
        minutes = self._cached(("newsbr", key, "stories-min"), lambda: newsbr.minutes(key, datetime.now(timezone.utc)))
        rows = self._cached(("newsbr-stories", key, max(minutes) if minutes else 0), lambda: newsbr.past(minutes, None, 3, market=key)["setups"])
        return self._taken_section("newsbr", newsbr.NAME, 3, rows, lambda x: x["key"], "pts")

    def _stories_ngfvg(self, m) -> dict:
        """FVG after CHoCH: every signal its own trade over the engine's 21 days (signals → order → filled → won)."""
        key = self.state.profile.key
        eng = ngfvg.for_market(key)
        now = time.time()
        with STORY_LOCK:
            k = ("ngfvg", key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": eng.minutes(datetime.now(timezone.utc))}
            minutes = STORY_CACHE[k]["minutes"]

        def build():
            rows, marks, b3, b15 = eng.structure(minutes)
            sigs, times = eng.signals(rows, marks, b3, b15, 0)
            book = eng.book(rows, times, sigs, session=ngfvg.ALL_DAY, exclusive=False)  # every signal its own trade, as the alerts
            done = [x for x in book if x["stage"] == "closed"]
            funnel = {"signals": len(book), "order": sum(1 for x in book if "entry" in x), "filled": sum(1 for x in book if x.get("fill_ms")),
                      "won": sum(1 for x in done if x["r"] > 0), "lost": sum(1 for x in done if x["r"] <= 0),
                      "void": sum(1 for x in book if x["stage"] == "void"), "cancelled": sum(1 for x in book if x["stage"] == "cancelled"),
                      "no_gap": sum(1 for x in book if x["stage"] == "none"), "net_r": round(sum(x["r"] for x in done), 2),
                      "from_ms": min(minutes) if minutes else None, "to_ms": max(minutes) if minutes else None}
            word = {"void": "VOID · target first", "cancelled": "cancelled", "none": "no gap", "dead": "no trade",
                    "skipped": "skipped", "open": "in the trade", "setup": "pending", "waiting": "setup"}
            stories = []
            for x in reversed(book):
                out = (f"{'target' if x['exit_kind'] == 'target' else 'SL' if x['exit_kind'] == 'stop' else 'time'} · {x['r']:+.2f}R"
                       if x["stage"] == "closed" else word.get(x["stage"], x["stage"]))
                stories.append({"id": f"ngfvg|{x['key']}", "at_ms": x["at"], "side": x["side"], "stage": x["stage"], "outcome": out,
                                "r": x.get("r") if x["stage"] == "closed" else None})
            return {"engine": "ngfvg", "name": ngfvg.NAME, "kind": "limit", "funnel": funnel, "stories": stories[:30]}
        return self._cached(("ngfvg-stories", key, max(minutes) if minutes else 0), build)

    def _story_rsi5232(self, sid: str):
        """An RSI 52/32 NIFTY options position's story (doc 104 §3, doc 102): `rsi5232|bt|<trade n>` = a backtest trade
        (the research CSV's legs at NSE closing prices), `rsi5232|<PE|CE>|<signal ms>` = a paper position (its card id).
        NIFTY hourly candles from instrument_bars (90 days before the entry settle the RSI); each day's option prices
        from NSE bhavcopy. Read-only. A backtest story never changes: kept for the viewer's life."""
        from bots.tradegenome_sentinel.alerts import rsi5232, store as alert_store
        from bots.tradegenome_sentinel.data import calendars
        from bots.tradegenome_sentinel.options import kotak_chain
        from bots.tradegenome_sentinel.store import db as store_db, instrument_bars
        p, m = self.state.profile, alert_store.MARKETS.get(self.state.profile.key)
        if m is None or p.spec.venue != "nse":
            return None, "RSI 52/32 runs on NIFTY only", 404
        parts = sid.split("|")
        now = time.time()
        with STORY_LOCK:
            hit = STORY_CACHE.get(("rsi5232", sid))
        if hit and (hit["bt"] or hit["at"] >= now - STORY_TTL):
            return hit["story"], None, 200
        ver = {v["tag"]: v for v in rsi5232.VERSIONS}
        if len(parts) == 3 and parts[1].startswith("bt") and parts[2].isdigit():  # bt = 0.1, bt0.2 = version 0.2
            version = parts[1][2:] or "0.1"
            try:
                rows = tracker.rsi5232_backtest_rows(p.key, version).get(int(parts[2]))
            except StopIteration:
                return None, f"no RSI 52/32 version {version}", 404
            if not rows:
                return None, f"no backtest trade {parts[2]}", 404
            trade = {"source": "backtest", "n": int(parts[2]), "side": rows[0]["side"], "legs": rsi5232.backtest_legs(rows),
                     "version": version}
            nrows = tracker.rsi5232_backtest_rows(p.key, version).get(int(parts[2]) + 1)
            nxt = None
            if nrows:  # the next backtest trade: what the rule does at this trade's exit signal (owner 6 Dec 2026)
                nl = rsi5232.backtest_legs(nrows)
                o0 = min(lg["open_ms"] for lg in nl)
                c1 = max(lg["close_ms"] for lg in nl)
                end = max(lg["close_ms"] for lg in trade["legs"])
                nxt = {"n": int(parts[2]) + 1, "story": f"rsi5232|{parts[1]}|{int(parts[2]) + 1}", "legs": [lg for lg in nl if lg["open_ms"] == o0],
                       "same": rsi5232.ist_date(o0) == rsi5232.ist_date(end), "when": f"{rsi5232.ist_date(o0):%a %d %b %Y}",
                       "date": rsi5232.ist_date(c1).isoformat()}
        elif len(parts) == 3 and parts[1].split(":")[-1] in ("PE", "CE") and parts[2].isdigit():
            tag = parts[1].split(":")[0] if ":" in parts[1] else None  # rsi5232|v0.2:PE|ms = a version 0.2 position
            if tag not in ver:
                return None, f"unknown RSI 52/32 version {tag}", 404
            key = f"{parts[1]}|{parts[2]}"
            r = (alert_store.load_state(m) or {}).get(ver[tag]["state"]) or {}
            t = next((x for x in r.get("trades") or [] if x.get("key") == key), None)
            pos = r.get("pos") or {}
            if t is None and pos.get("key") == key:
                t = {"side": pos["side"], "legs": pos.get("closed", []) + pos.get("legs", []), "joined": pos.get("joined"), "spot": pos.get("spot")}
            if t is None or not t.get("legs"):
                return None, "that paper position is not in the record", 404
            trade = {"source": "paper", "n": None, "side": t["side"], "legs": sorted(t["legs"], key=lambda x: x["open_ms"]),
                     "joined": bool(t.get("joined")), "spot": t.get("spot"), "version": ver[tag]["version"]}
            nxt = None
        else:
            return None, "unknown RSI 52/32 story id", 404
        t0 = min(lg["open_ms"] for lg in trade["legs"])
        t1 = max((lg.get("close_ms") or int(now * 1000)) for lg in trade["legs"])
        conn = store_db.connect()
        try:
            rows = instrument_bars.minutes(conn, m.pair, t0 - 90 * 86_400_000, t1 + 2 * 86_400_000)
            bars = rsi5232.hourly({int(r[0]): tuple(float(x) for x in r[1:5]) for r in rows}, calendars.current())
            del rows
            contracts = [(lg["expiry"], lg["strike"], lg["typ"]) for lg in trade["legs"]]
            daily = kotak_chain.closes(conn, contracts, rsi5232.ist_date(t0), rsi5232.ist_date(t1))
            # hour by hour, where captured: each contract only while it was held (from its opening day's 09:15)
            day0 = lambda ms: ms - (ms + 19_800_000) % 86_400_000 + 33_300_000  # noqa: E731 - 09:15 IST of ms's IST day
            intraday = kotak_chain.captured(conn, [(lg["expiry"], lg["strike"], lg["typ"], day0(lg["open_ms"]),
                                                    (lg.get("close_ms") or int(now * 1000)) + 60_000) for lg in trade["legs"]])
            live = {}
            if trade["source"] == "paper":  # an open paper option: its Kotak quote now (sidecar; 5 s at most, else none)
                from functools import partial
                for lg in (x for x in trade["legs"] if not x.get("close_ms")):
                    try:
                        q = kotak_chain.one(conn, date.fromisoformat(lg["expiry"]), lg["strike"], lg["typ"], get=partial(kotak_chain.quotes, timeout=5))
                    except Exception:  # noqa: BLE001 - no quote: the latest close / capture stands, labelled as such
                        q = None
                    if q and q.get("ltp"):
                        live[rsi5232.leg_key(lg)] = (int(time.time() * 1000), float(q["ltp"]), "kotak live")
        finally:
            conn.close()
        skip = next((v["skip_short_days"] for v in rsi5232.VERSIONS if v["version"] == trade["version"]), None)
        st = rsi5232.story(trade, bars, daily, intraday, live, nxt, skip)
        first = p.viewer_from or p.history_start
        if t0 < int(first.timestamp() * 1000):
            st["note"] = (f"This trade is older than the chart's history (from {first:%d %b %Y}): each day's candles are read from the "
                          "database when you open it (candles only, no facts or zones on those days).")
        with STORY_LOCK:
            STORY_CACHE[("rsi5232", sid)] = {"at": now, "bt": trade["source"] == "backtest", "story": st}
        return st, None, 200

    def _story_emabuy(self, sid: str):
        """An EMA buy 15M setup's story (gold): the loop's own 15M scan over the recorder's last 7 days."""
        from bots.tradegenome_sentinel.alerts import ema5, emabuy, store as alert_store
        m = alert_store.MARKETS.get(self.state.profile.key)
        if m is None or "emabuy" not in alert_store.on_market(m):
            return None, "EMA buy 15M does not run on this market", 404
        now = time.time()
        with STORY_LOCK:
            k = ("emabuy", m.key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": ema5.recent_minutes(datetime.now(timezone.utc), days=7, root=m.live_dir)}
            minutes = STORY_CACHE[k]["minutes"]
        st = emabuy.story_of(minutes, emabuy.settings_of(alert_store.load(m)["settings"].get("emabuy")), sid)
        if st is None:
            return None, "that setup is not in the last 7 days of recorded minutes", 404
        return st, None, 200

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
            return None, "EMA5 does not run on this market", 404
        now = time.time()
        with STORY_LOCK:
            k = ("ema5", m.key)
            if STORY_CACHE.get(k, {}).get("at", 0) < now - STORY_TTL:
                STORY_CACHE[k] = {"at": now, "minutes": ema5.recent_minutes(datetime.now(timezone.utc), days=3, root=m.live_dir)}
            minutes = STORY_CACHE[k]["minutes"]
        s = ema5.settings_of(alert_store.load(m)["settings"].get("ema5"), m.key)
        st = ema5.story_of(minutes, s, sid, m.key)
        if st is None:
            return None, "that setup is not in the last 3 days of recorded minutes", 404
        return st, None, 200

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
        if self._forwarded("POST", path):
            return self._forward("POST")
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
        if path != "/api/review":
            return self._json({"error": "not found"}, 404)
        if not self._gold():
            return self._json({"error": f"reviews are saved for gold only; not for {self.state.profile.name}"}, 503)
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


def main(argv: list[str] | None = None) -> None:
    # the live rebuild runs in a thread of this process; switching between threads every 1 ms (not Python's 5 ms)
    # keeps page requests answered while a build computes (doc 92, step 0, F53)
    sys.setswitchinterval(0.001)
    gc_watch.install()  # every collection timed (/api/live/build gc); the long-lived data frozen below (doc 92 step 3a)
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
    role = "viewer"  # viewer = history + build + page (today) · worker / page = doc 96 §7 step 2 split
    if "--role" in args:
        i = args.index("--role")
        role = args[i + 1]
        del args[i:i + 2]
        if role not in ("viewer", "worker", "page"):
            raise SystemExit(f"--role must be viewer, worker or page, not {role!r}")
    live = "--no-live" not in args
    args = [a for a in args if a != "--no-live"]
    definition.use(args[0] if args else definition.LATEST)
    print(f"Definition {definition.current()}", flush=True)
    p = ip.get(market)
    if p.spec.venue == "nse":  # doc 103 N1-N3: this process runs on the NSE calendar (Laravel's trading_calendar)
        from bots.tradegenome_sentinel.data import calendars, nse_calendar
        from bots.tradegenome_sentinel.store import db as store_db
        conn = store_db.connect()
        try:
            cal = nse_calendar.from_db(conn)
        finally:
            conn.close()
        calendars.use(cal)
        print(f"Calendar: NSE (trading_calendar, {len(cal.rows)} days to {cal.known_to})", flush=True)
    if os.environ.get("TG_TRACEMALLOC") == "1":  # /api/debug/memory names the lines holding memory (costs speed)
        import tracemalloc
        tracemalloc.start(1)
    if role == "page":  # no history, no build: the worker answers what needs them (doc 96 §7 step 2)
        from bots.tradegenome_sentinel.live import compute_worker
        wp = compute_worker.worker_port(p.key)
        Handler.state, Handler.forward_port = ThinState(p, wp), wp
        print(f"{p.name}: thin page on {port}; history, build and live answers from the compute worker on {wp}", flush=True)
        ViewerHTTPServer((HOST, port), Handler).serve_forever()
        return
    if p.key == ip.DEFAULT:
        print("Loading Observer facts from MySQL and the session series (about 30 s)…", flush=True)
        Handler.state = State(live)
    else:
        where = "instrument_bars" if p.spec.venue == "nse" else p.storage.cache_1m
        print(f"{p.name}: computing facts from {where} (in memory; nothing is written to MySQL)…", flush=True)
        Handler.state = MarketState(live, p)
    gc_watch.freeze("start-up: gated minutes, facts, saved past days")
    if Handler.state.live is not None:  # every build leaves as the live result (doc 110 §2): from the worker, or from
        from bots.tradegenome_sentinel.live import compute_worker  # a single viewer listed under "publish" (doc 96 §7.3)
        if role == "worker" or (role == "viewer" and p.key in compute_worker.listed("publish")):
            Handler.state.live.on_built = compute_worker.chain(Handler.state.live.on_built, compute_worker.LivePublisher(
                p.key, Handler.state.live, definition_name=definition.current()))
    if Handler.state.live is not None:
        gc_watch.freeze_after(lambda: Handler.state.live.snap is not None, "first live build", Handler.state.stop)
    if Handler.state.live is None:
        print(f"Live view off: {Handler.state.live_reason}", flush=True)
    else:
        src = "the platform's instrument_bars" if p.spec.venue == "nse" else "CoinDCX"
        print(f"Live view on: polling {src} {p.feed_pair} 1M (read-only); live facts build in the background", flush=True)
    server = ViewerHTTPServer((HOST, port), Handler)
    if Handler.state.live is not None:  # the coach's shadow record (doc 82 step 6), this market only
        from bots.tradegenome_sentinel.viewer import coach_api
        m = alerts_store.MARKETS.get(p.key)
        if m is not None:
            coach_api.start_shadow(m, Handler.state.live, PORTFOLIO.get, instrument_rules, Handler.state.stop)
    print(f"TradeGenome Sentinel replay viewer: http://{HOST}:{port}/  (Ctrl+C to stop)", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
