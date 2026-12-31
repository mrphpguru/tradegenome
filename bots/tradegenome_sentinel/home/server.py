"""TradeGenome Sentinel home page (53_HOME_PAGE.md): one address for every market, strategy, alert, experiment and
doc, on this machine and on the phone. Read-only: it only reads files and the viewers' status, never places an order
and never changes a live process."""
from __future__ import annotations

import argparse
import gzip
import json
import re
import socket
import subprocess
import threading
import time
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, unquote, urlparse
from urllib.request import urlopen

from bots.tradegenome_sentinel import appmap
from bots.tradegenome_sentinel import markets as registry
from bots.tradegenome_sentinel.alerts import store as alerts_store
from bots.tradegenome_sentinel.decisions import core as decisions
from bots.tradegenome_sentinel.home import catalog, layouts, mdview

STATIC = Path(__file__).parent / "static"
STORAGE = catalog.REPO / "storage" / "bot-sentinel"
PORT = appmap.port_of("sentinel")  # config/app_map.json
LIBRARY_PORT = appmap.port_of("library")  # config/app_map.json
NAMES = {m.key: m.name for m in registry.all()}  # config/markets.json
LAYOUTS_FILE = STORAGE / "home" / "multi_layouts.json"  # in git with the other bot data: home and office see the same
DESIGN_CHECK = Path(__file__).resolve().parents[3] / "storage" / "design-check" / "latest"
TYPES = {".html": "text/html; charset=utf-8", ".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg",
         ".svg": "image/svg+xml", ".css": "text/css; charset=utf-8", ".js": "text/javascript; charset=utf-8",
         ".json": "application/json; charset=utf-8", ".webp": "image/webp",
         ".webm": "video/webm", ".mp4": "video/mp4"}  # test recordings (docs/AiBot/TradeGenomeSentinel/qa)
HOME_BUTTON = (b'<a id="tghome" href="/" title="TradeGenome home" style="position:fixed;left:12px;bottom:12px;z-index:99999;display:flex;'
               b'align-items:center;gap:6px;padding:9px 13px;border-radius:999px;background:#2a3a5e;color:#fff;font:600 13px '
               b'Segoe UI,system-ui,sans-serif;text-decoration:none;box-shadow:0 4px 14px rgba(0,0,0,.5)">&#8962; Home</a>')
SPARK_MINUTES = 180


def live_folder(m) -> Path:
    return m.live_dir if m.live_dir else STORAGE / "instruments" / m.key / "live" / "1m"


def _tail_rows(path: Path, count: int) -> list[dict]:
    try:
        size = path.stat().st_size
        with open(path, "rb") as f:
            f.seek(max(0, size - (count + 2) * 260))
            lines = f.read().decode("utf-8", "replace").splitlines()
    except OSError:
        return []
    rows = []
    for line in lines[-count:]:
        try:
            rows.append(json.loads(line))
        except ValueError:  # a line torn by a power cut, or the seek landing mid-line
            continue
    return rows


def _first_row(path: Path) -> dict | None:
    try:
        with open(path, encoding="utf-8", errors="replace") as f:
            return json.loads(f.readline())
    except (OSError, ValueError):
        return None


def candles(m) -> dict:
    """Newest price, the move since the day's first minute (05:30 IST, where the recorder's UTC day starts), and the
    last three hours of closes for the small line on the card."""
    files = sorted(live_folder(m).glob("*.jsonl"))[-2:]
    if not files:
        return {}
    rows = _tail_rows(files[-1], SPARK_MINUTES)
    if len(rows) < SPARK_MINUTES and len(files) > 1:
        rows = _tail_rows(files[0], SPARK_MINUTES - len(rows)) + rows
    if not rows:
        return {}
    first, last = _first_row(files[-1]), float(rows[-1]["c"])
    base = float(first["o"]) if first else None
    return {"price": rows[-1]["c"], "open": first["o"] if first else None,
            "change": round(last - base, m.dp + 2) if base else None,
            "change_pct": round((last - base) / base * 100, 2) if base else None,
            "spark": [[r["t"], float(r["c"])] for r in rows]}


def _get_json(port: int, path: str, timeout: float):
    with urlopen(appmap.local_url(port, path), timeout=timeout) as r:
        return json.load(r)


def port_open(port: int) -> bool:
    with socket.socket() as s:
        s.settimeout(1)
        return s.connect_ex((appmap.load()["local_host"], port)) == 0


def guard_states() -> dict[int, str]:
    """What the Feed Guard is doing per market (restarting / queued for restart / fixing), from its 30-s health file;
    nothing when that file is older than 2 min (then the guard itself is not running and the card says so plainly)."""
    try:
        d = json.loads((STORAGE / "logs" / "feed_health.json").read_text(encoding="utf-8"))
        if time.time() - datetime.fromisoformat(d["checked_utc"]).timestamp() > 120:
            return {}
        return {int(v["port"]): v["guard"] for v in (d.get("markets") or {}).values() if v.get("guard") and v.get("port")}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def market_row(m, guard: dict[int, str] | None = None) -> dict:
    row = {"key": m.key, "name": NAMES.get(m.key, m.label.title()), "label": m.label, "pair": m.pair, "port": m.port, "dp": m.dp}
    try:
        s = _get_json(m.port, "/api/live/status", 6)
        row.update(state=s.get("state"), fresh=bool(s.get("feed_fresh")), session=bool(s.get("session_open")),
                   last_close=s.get("latest_completed_close"), error=s.get("last_error"), building=not s.get("facts_asof"))
    except Exception:  # noqa: BLE001  - a viewer that is starting or stopped is what this card reports, not an error
        row.update(state="STARTING" if port_open(m.port) else "DOWN", fresh=False, session=None, last_close=None, error=None, building=True)
    row["guard"] = (guard or {}).get(m.port)
    row.update(candles(m))
    return row


RATE_EVERY_S = 1800
TESTED_EVERY_S = 600  # the versions with a finished test change when a test ends
DESK_EVERY_S = 60  # stored minutes arrive once a minute


def _age_minutes(iso: str | None) -> float | None:
    if not iso:
        return None
    try:
        return round((datetime.now(timezone.utc) - datetime.fromisoformat(iso.replace("Z", "+00:00"))).total_seconds() / 60, 1)
    except ValueError:
        return None


def _read_json(p: Path):
    try:
        return json.loads(p.read_text(encoding="utf-8-sig"))
    except (OSError, ValueError):
        return None


def system_row() -> dict:
    sync = _read_json(STORAGE / "logs" / "account_sync_state.json") or {}
    try:
        alerts_age = (time.time() - max((alerts_store.folder(m) / "state.json").stat().st_mtime for m in alerts_store.MARKETS.values())) / 60
    except (OSError, ValueError):
        alerts_age = None
    return {"mysql": port_open(3306), "library": port_open(LIBRARY_PORT), "sync_age": _age_minutes(sync.get("last_utc")),
            "alerts_age": round(alerts_age, 1) if alerts_age is not None else None}


def phone_host() -> str | None:
    exe = Path(r"C:\Program Files\Tailscale\tailscale.exe")
    try:
        out = subprocess.run([str(exe) if exe.exists() else "tailscale", "status", "--json"], capture_output=True, text=True,
                             timeout=10, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0)).stdout
        return json.loads(out)["Self"]["DNSName"].rstrip(".")
    except (OSError, ValueError, KeyError, subprocess.SubprocessError):
        return None


class TickBook:
    """Latest real trade per market, read from each viewer's trade relay (live/ticks.py). Display only. The viewers are
    only asked while someone has the page open, so an unwatched home page adds no load."""
    ACTIVE_SECONDS = 20
    POLL_SECONDS = 0.5

    def __init__(self):
        self.lock = threading.Lock()
        self.prices: dict[str, dict] = {}
        self.seqs: dict[str, int] = {}
        self.asked = 0.0

    def absorb(self, key: str, d: dict, now_ms: int) -> None:
        """One relay answer. Trades can arrive out of order, so the newest exchange time wins, not the last row."""
        with self.lock:
            self.seqs[key] = int(d.get("seq") or 0)
            row = self.prices.get(key, {"price": None, "t": 0})
            for at, price in d.get("trades") or []:
                if at >= row["t"]:
                    row = {"price": price, "t": at}
            self.prices[key] = {"price": row["price"], "t": row["t"], "connected": bool(d.get("connected")), "heard": now_ms}

    def view(self) -> dict:
        self.asked = time.time()
        with self.lock:
            return {k: dict(v) for k, v in self.prices.items()}

    def _watch(self, m) -> None:
        while True:
            if time.time() - self.asked > self.ACTIVE_SECONDS:
                time.sleep(1)
                continue
            try:
                self.absorb(m.key, _get_json(m.port, f"/api/live/ticks?since={self.seqs.get(m.key, 0)}", 5), int(time.time() * 1000))
            except Exception:  # noqa: BLE001  - a viewer that is starting or busy: the page falls back to the candle price
                with self.lock:
                    if m.key in self.prices:
                        self.prices[m.key]["connected"] = False
                time.sleep(1)
            time.sleep(self.POLL_SECONDS)

    def start(self) -> None:
        for m in alerts_store.VIEWERS.values():
            threading.Thread(target=self._watch, args=(m,), daemon=True).start()


TICKS = TickBook()
PORTFOLIO = None  # account/live.PortfolioCache, made on first use: every open position + CoinDCX's USDT→INR rate (ACC-1 extras)


class State:
    """Status is collected in the background, so the page opens at once even while a viewer is busy rebuilding."""

    def __init__(self):
        self.lock = threading.Lock()
        self.live: dict = {"markets": [], "system": {}}
        self.fronts: dict[str, dict] = {}  # NIFTY and MCX: the day's price from the stored minutes (home/prices.py)
        self.heads: dict[str, dict] = {}  # paper beside test of each running strategy (strategies/tracker.headline)
        self.tested: list[dict] = []  # builder versions with a finished test (strategy:stages --tested)
        self.exps: dict[str, dict] = {}
        self.doc_rows: list[dict] = []
        self.phone: str | None = None
        self.inr_rate: float | None = None  # CoinDCX's ₹ for 1 USDT: the crypto strategies' rupees on Today
        self._desk_at = self._tested_at = self._catalog_at = self._phone_at = self._rate_at = 0.0

    def refresh_live(self) -> None:
        results: dict[str, dict] = {}
        guard = guard_states()

        def one(m):
            results[m.key] = market_row(m, guard)

        threads = [threading.Thread(target=one, args=(m,), daemon=True) for m in alerts_store.VIEWERS.values()]
        for t in threads:
            t.start()
        for t in threads:
            t.join(10)
        rows = [results[k] for k in alerts_store.MARKETS if k in results]
        data = {"markets": rows, "system": system_row(), "at": datetime.now(timezone.utc).isoformat()}
        with self.lock:
            self.live = data

    def refresh_slow(self) -> None:
        now = time.time()
        if now - self._catalog_at > 60:
            exps, docs = catalog.experiments(), catalog.docs()
            with self.lock:
                self.exps, self.doc_rows = exps, docs
            self._catalog_at = now
        if now - self._desk_at > DESK_EVERY_S:
            self._desk_at = now
            self.refresh_desk(int(now * 1000))
        if now - self._tested_at > TESTED_EVERY_S:
            self._tested_at = now
            rows = tested_versions()
            if rows is None:  # the last list stays, asked again in a minute
                self._tested_at = now - TESTED_EVERY_S + 60
            else:
                self.tested = rows
        if now - self._rate_at > RATE_EVERY_S:
            from bots.tradegenome_sentinel.account import client
            self._rate_at = now
            try:
                self.inr_rate = float(client.inr_rate())
            except (client.AccountError, ValueError) as e:  # the last rate stays, asked again in a minute
                self._rate_at = now - RATE_EVERY_S + 60
                print(f"home refresh: USDT to INR rate: {e}", flush=True)
        if now - self._phone_at > 600:
            self.phone = phone_host() or self.phone
            self._phone_at = now

    def refresh_desk(self, now_ms: int) -> None:
        """Prices and records of the Markets and Strategies pages; one that can't be read keeps its last answer."""
        for name, read in (("fronts", lambda: stored_prices(now_ms)), ("heads", strategy_heads)):
            try:
                setattr(self, name, read())
            except Exception as e:  # noqa: BLE001
                print(f"home refresh: {name}: {type(e).__name__}: {e}", flush=True)

    def loop(self) -> None:
        while True:
            for job in (self.refresh_slow, self.refresh_live):
                try:
                    job()
                except Exception as e:  # noqa: BLE001  - the page must outlive any one bad read
                    print("home refresh:", repr(e), flush=True)
            time.sleep(10)

    def payload(self) -> dict:
        with self.lock:
            exps = sorted(self.exps.values(), key=lambda e: -e["updated"])
            return {**self.live, "docs": self.doc_rows, "phone": self.phone, "app_url": appmap.app_url(PORT),
                    "library_port": LIBRARY_PORT, "experiments": [{k: v for k, v in e.items() if k != "folder"} for e in exps]}


def stored_prices(now_ms: int) -> dict[str, dict]:
    from bots.tradegenome_sentinel.home import prices
    from bots.tradegenome_sentinel.store import db
    conn = db.connect()
    try:
        return prices.read(conn, now_ms, {m.key: m.pair for m in registry.all() if m.venue == "nse"})
    finally:
        conn.close()


def strategy_heads() -> dict[str, dict]:
    """{"engine|market" (RSI 52/32: "rsi5232|version"): {"id", "cur", "nums": tracker.headline()}} of every strategy of the registry
    that has an answer of the strategy-stats job."""
    from bots.tradegenome_sentinel.strategies import tracker
    out = {}
    for st in tracker.registry()["strategies"]:
        for mk, v in st["markets"].items():
            if v.get("status") != "live":
                continue
            rsi = st["engine"] == "rsi5232"
            out[f"rsi5232|{st['version']}" if rsi else f"{st['engine']}|{mk}"] = {"id": st["id"], "cur": "₹" if rsi else "$", "nums": tracker.headline(st["id"], mk)}
    for st in tracker.ir_strategies():  # the builder's rules: their record is in Today's rows, their page is the same one
        if any(ms["status"] not in ("tested", "testing") for ms in st["markets"].values()):
            out["v" + st["engine"].split(":", 1)[1]] = {"id": st["id"], "cur": "₹", "nums": None}
    return out


def tested_versions() -> list[dict] | None:
    """The builder's versions with a finished test, from their record in Laravel; None when it did not answer."""
    from bots.tradegenome_sentinel.publiclab import draft
    from bots.tradegenome_sentinel.strategies import ir_eval
    try:
        rows = draft.artisan("strategy:stages", "--tested", timeout=30)[0]
    except (OSError, subprocess.SubprocessError) as e:
        rows = {"error": f"{type(e).__name__}: {e}"}
    if not isinstance(rows, list):
        print(f"home refresh: tested versions: {rows}", flush=True)
        return None
    return [{**r, "market": ir_eval.MARKET.get(r["market"], r["market"])} for r in rows]


STATE = State()


def inside(folder: Path, rel: str) -> Path | None:
    """The file `rel` under `folder`, or None for anything that would step outside it."""
    p = (folder / unquote(rel)).resolve()
    root = folder.resolve()
    return p if root in p.parents and p.is_file() else None


def md_page(path: Path) -> bytes:
    body = mdview.render(path.read_text(encoding="utf-8", errors="replace"))
    shell = (STATIC / "doc.html").read_text(encoding="utf-8")
    return shell.replace("{{title}}", catalog.md_title(path).replace("<", "&lt;")).replace("{{body}}", body).encode("utf-8")


def THEME_JS() -> bytes:  # noqa: N802 - read each time: a git pull changes it without a restart
    """The one light / dark rule (static/tgtheme.js) inline, before anything paints."""
    return b"<script>" + (STATIC / "tgtheme.js").read_bytes() + b"</script>"


def with_theme(page: bytes) -> bytes:
    at = page.find(b"<head>")
    return page[:at + 6] + THEME_JS() + page[at + 6:] if at >= 0 else THEME_JS() + page


def with_app(page: bytes) -> bytes:
    """Every home page carries the app map and AppLinks inline, first in <head> (one app, owner 19 Nov): it works at
    its app path (/s/…) and on its own port, whatever folder it is in."""
    js = b"<script>" + appmap.js().encode("utf-8") + b"</script>" + THEME_JS()
    at = page.find(b"<head>")
    return page[:at + 6] + js + page[at + 6:] if at >= 0 else js + page


SW = b"""// TradeGenome app (config/app_map.json): never caches market data. Every request goes to the network; with no
// network the page says so plainly instead of showing an old price as if it were live.
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => e.waitUntil(self.clients.claim()));
self.addEventListener("fetch", (e) => {
  if (e.request.mode !== "navigate") return;
  e.respondWith(fetch(e.request).catch(() => new Response(
    '<meta name="viewport" content="width=device-width"><body style="background:#0b1220;color:#e6edf7;font:16px system-ui;padding:24px">' +
    '<h2>No connection</h2><p>TradeGenome needs the network (and Tailscale on this phone). Nothing shown here is live until it is back.</p>',
    { headers: { "Content-Type": "text/html; charset=utf-8" } })));
});
// pop-ups on this device (push/webpush.py): the alert's title and words; a tap opens its chart in the app
self.addEventListener("push", (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { title: "TradeGenome", body: e.data ? e.data.text() : "" }; }
  e.waitUntil(self.registration.showNotification(d.title || "TradeGenome", {
    body: d.body || "", data: { url: d.url || self.registration.scope }, icon: "app-icon-192.png", badge: "app-icon-192.png",
    tag: d.tag || undefined, renotify: !!d.tag }));
});
self.addEventListener("notificationclick", (e) => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || self.registration.scope;
  e.waitUntil(self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((ws) => {
    const w = ws.find((c) => "focus" in c);
    return w ? w.focus().then((c) => (c.navigate ? c.navigate(url) : c)) : self.clients.openWindow(url);
  }));
});
"""


def with_dates(page: bytes) -> bytes:
    """A page in the app design (doc 83): only the dd-mm-yyyy dates; its own frame has the way home."""
    extra = b"<script>" + (STATIC / "indian_dates.js").read_bytes() + b"</script>"
    at = page.rfind(b"</body>")
    return page[:at] + extra + page[at:] if at >= 0 else page + extra


def with_home_button(page: bytes) -> bytes:
    """Every page served here gets the home button and dates shown as dd-mm-yyyy."""
    extra = HOME_BUTTON + b"<script>" + (STATIC / "indian_dates.js").read_bytes() + b"</script>"
    at = page.rfind(b"</body>")
    return page[:at] + extra + page[at:] if at >= 0 else page + extra


_BOARD = {"at": 0.0, "days": None, "data": None}
_BOARD_LOCK = threading.Lock()
ALERT_ACTIONS = ("add", "edit", "delete", "test", "settings")


_VIEWERS = {"at": 0.0, "data": None}


def viewers_read() -> tuple[dict, dict]:
    """Every market's coach answer and key levels from its viewer, read together and kept 15 s (Today and Alerts share
    them). One market's viewer down never hides the others."""
    from concurrent.futures import ThreadPoolExecutor
    with _BOARD_LOCK:
        if _VIEWERS["data"] is not None and time.time() - _VIEWERS["at"] < 15:
            return _VIEWERS["data"]
    markets = list(alerts_store.VIEWERS.items())

    def get(path):
        def one(item):
            try:
                return item[0], _get_json(item[1].port, path, 6)
            except Exception as e:  # noqa: BLE001
                return item[0], {"error": type(e).__name__}
        return one
    with ThreadPoolExecutor(max_workers=len(markets) * 2) as ex:
        coach, near = ex.map(get("/api/coach"), markets), ex.map(get("/api/alerts/levels"), markets)  # both asked before either is waited for
        answers = dict(coach)
        levels = {k: (v.get("levels") or []) for k, v in near}
    with _BOARD_LOCK:
        _VIEWERS.update(at=time.time(), data=(answers, levels))
    return answers, levels


_DAYS: dict = {}  # exchange → (read at, its calendar)


def _calendar(venue: str):
    """The exchange's own trading calendar, read every 6 hours; None = not readable (weekdays then)."""
    hit = _DAYS.get(venue)
    if hit and time.time() - hit[0] < 21_600:
        return hit[1]
    try:
        from bots.tradegenome_sentinel.data import nse_calendar
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
        try:
            cal = nse_calendar.from_db(conn, {"nse": "NSE_IDX", "mcx": "MCX_FUT"}[venue])
        finally:
            conn.close()
    except Exception:  # noqa: BLE001 - the page says a possible start, never fails for it
        cal = None
    _DAYS[venue] = (time.time(), cal)
    return cal


_TRADES = {"at": 0.0, "data": None}


def coach_trades(live: list[dict], now_ms: int) -> list[dict]:
    """The strategy trades the coach speaks about beside its setups (coach/trades.py), from what the alert loop wrote and the NIFTY
    viewer's RSI 52/32 answer; kept 15 s. One source that can't be read never hides the others."""
    from bots.tradegenome_sentinel.alerts import irpaper
    from bots.tradegenome_sentinel.coach import trades as ct
    if _TRADES["data"] is not None and time.time() - _TRADES["at"] < 15:
        return _TRADES["data"]
    labels = {k: m.label for k, m in {**alerts_store.rule_markets(), **alerts_store.MARKETS}.items()}

    def read(p: Path):
        try:
            return json.loads(p.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return None

    def tested(run_id):  # the version's own backtest, kept by the tracker; read once per file
        from bots.tradegenome_sentinel.strategies import tracker
        return [float(t["net_usd"]) for t in tracker._run_trades(run_id) or []]

    def rules():
        rows = [{**r, "market": ir_eval.MARKET.get(r["market"], r["market"])} for r in read(irpaper.PAPER / "stages.json") or [] if r.get("ir_file")]
        out = []
        for r in rows:
            venue = "nse" if r["market"] == "nifty" else "mcx" if r["market"].startswith("mcx_") else None
            cal = _calendar(venue) if venue else None
            out += ct.builder([r], lambda x: irpaper.export(x["ir_file"]), lambda vid, mk: read(irpaper.PAPER / f"v{vid}__{mk}.json"), now_ms, labels,
                              (lambda d, cal=cal: cal.day(d).trading) if cal else None, tested)
        return out

    def rsi():
        m = alerts_store.MARKETS.get("nifty")
        if m is None:
            return []
        try:
            answer = _get_json(m.port, "/api/rsi5232/now", 6)
        except Exception:  # noqa: BLE001 - then the alert loop's own state says whether it is in a trade
            answer = None
        price = next((x.get("price") for x in live if x["key"] == "nifty"), None)
        return ct.rsi5232(None if (answer or {}).get("error") else answer, alerts_store.load_state(m), None if price is None else float(price), now_ms, m.label)

    from bots.tradegenome_sentinel.strategies import ir_eval
    out = []
    for f in (rsi, rules, lambda: ct.engines({k: alerts_store.load_state(m) for k, m in alerts_store.MARKETS.items()}, labels, now_ms)):
        try:
            out += f()
        except Exception as e:  # noqa: BLE001
            print(f"coach trades: {type(e).__name__}: {e}", flush=True)
    out = ct.order(out)
    _TRADES.update(at=time.time(), data=out)
    return out


def _with_viewers(work):
    """(answers, levels, work()): the viewers are asked while this server reads its own files, never one after the other."""
    from concurrent.futures import ThreadPoolExecutor
    with ThreadPoolExecutor(max_workers=1) as ex:
        asked = ex.submit(viewers_read)
        mine = work()
        return (*asked.result(), mine)


def every_trade(live: list[dict], now_ms: int, also=lambda: None) -> tuple[list[dict], dict, object]:
    """(every strategy's trades, the viewers' coach answers, also()): the one list Today, Markets and Strategies read."""
    from bots.tradegenome_sentinel.coach import rules as cr
    from bots.tradegenome_sentinel.coach import trades as ct
    answers, _, (trades, states, extra) = _with_viewers(lambda: (coach_trades(live, now_ms), {k: alerts_store.load_state(m) for k, m in alerts_store.MARKETS.items()}, also()))
    try:  # the older strategies join the same list (doc 83 §3); their coach setups are in the viewers' answers
        rows = ct.older(states, cr.live_engines(), {k: (a or {}).get("cards") or [] for k, a in answers.items()},
                        {m["key"]: float(m["price"]) for m in live if m.get("price")}, STATE.inr_rate, {k: m.label for k, m in alerts_store.MARKETS.items()}, now_ms)
        trades = [t for t in trades if t["id"].split("|")[0] not in ct.PAPER_ENGINES] + rows
    except Exception as e:  # noqa: BLE001 - then the pages show what they showed before
        print(f"older strategies: {type(e).__name__}: {e}", flush=True)
    return ct.order(ct.with_trouble(trades, states | {k: alerts_store.load_state(m) for k, m in alerts_store.rule_markets().items()})), answers, extra


def today_view() -> dict:
    """Today, the start page (home/today.py, doc 83)."""
    from bots.tradegenome_sentinel.alerts import board
    from bots.tradegenome_sentinel.coach import rules as cr
    from bots.tradegenome_sentinel.home import today
    live, now_ms = STATE.payload().get("markets") or [], int(time.time() * 1000)
    trades, answers, history = every_trade(live, now_ms, lambda: board.history(2))
    return {**today.compose(answers, live, history, cr.live_engines(), trades, now_ms), "now_ms": now_ms,
            "system": STATE.payload().get("system")}


def desk_view() -> dict:
    """Markets and the Strategies page (home/desk.py, mockup 136). Everything heavy was read by the background refresh."""
    from bots.tradegenome_sentinel.coach import trades as ct
    from bots.tradegenome_sentinel.home import desk
    p, now_ms = STATE.payload(), int(time.time() * 1000)
    live = p.get("markets") or []
    trades, _, _ = every_trade(live, now_ms)
    names = {k: m.label if ct.exchange(k) == "NSE" else NAMES[k] for k, m in alerts_store.VIEWERS.items()} | {k: m.label.removeprefix("MCX ") for k, m in alerts_store.rule_markets().items()}
    cal = {x: (lambda d, c=c: c.day(d).trading) for x in ("NSE", "MCX") if (c := _calendar(x.lower()))}
    heads, tested = STATE.heads, STATE.tested
    pages = {f"v{r['version_id']}": r["path"] for r in tested} | {k: h["id"] for k, h in heads.items()}
    return desk.compose(trades, live, STATE.fronts, {k: {**h["nums"], "cur": h["cur"]} for k, h in heads.items() if h["nums"]}, pages, tested, names, now_ms, STATE.inr_rate, cal, p.get("system"))


class LastAnswer:
    """The last answer at once while it is under 15 minutes old, a newer one worked out behind it: the charts can take seconds to answer,
    and a page never waits for them. "fresh": False = ask again in a moment."""
    KEEP_S, OLD_S = 10, 900

    def __init__(self, name: str, work):
        self.name, self.work, self.at, self.data = name, work, 0.0, None
        self.lock = threading.Lock()  # one at a time works it out

    def _new(self) -> None:
        self.data = self.work()
        self.at = time.time()

    def _behind(self) -> None:
        try:
            self._new()
        except Exception as e:  # noqa: BLE001 - the last answer stays
            print(f"{self.name} page: {type(e).__name__}: {e}", flush=True)
        finally:
            self.lock.release()

    def get(self) -> dict:
        age = time.time() - self.at
        if self.data is None or age > self.OLD_S:
            with self.lock:
                if self.data is None or time.time() - self.at > self.OLD_S:
                    self._new()
        elif age > self.KEEP_S and self.lock.acquire(blocking=False):
            threading.Thread(target=self._behind, daemon=True).start()
        return self.data | {"fresh": time.time() - self.at <= self.KEEP_S + 20}


DESK, TODAY = LastAnswer("markets", lambda: desk_view()), LastAnswer("today", lambda: today_view())  # noqa: PLW0108 - looked up when called


def warm_pages() -> None:
    """Right after a start, so the first visitor does not wait for the first reading of every file."""
    for page in (TODAY, DESK):
        try:
            page.get()
        except Exception as e:  # noqa: BLE001 - the visitor's own request says what is wrong
            print(f"{page.name} page: {type(e).__name__}: {e}", flush=True)


def alerts_board(days: int = 7) -> dict:
    """The Alerts page across every market (alerts/board.py): Now, History, results, channels. Each market's coach answer
    and key levels come from its viewer; cached 15 s (the page asks every 20 s)."""
    from bots.tradegenome_sentinel.alerts import board
    with _BOARD_LOCK:
        if _BOARD["data"] is not None and _BOARD["days"] == days and time.time() - _BOARD["at"] < 15:
            return _BOARD["data"]
    from bots.tradegenome_sentinel.push import webpush
    now_ms = int(time.time() * 1000)
    answers, levels, (trades, history) = _with_viewers(lambda: (coach_trades(STATE.payload().get("markets") or [], now_ms), board.history(days)))
    data = {"watching": board.watching(answers, levels, trades=trades), "history": history, "days": days,
            "forms": board.settings_forms(answers), "push_key": webpush.public_key(),
            "categories": board.CATEGORIES, "default_off": list(board.DEFAULT_OFF), "results": board.results(trades=trades),
            "channels": board.channels(), "now_ms": int(time.time() * 1000)}
    with _BOARD_LOCK:
        _BOARD.update(at=time.time(), days=days, data=data)
    return data


def alerts_act(body: dict) -> tuple[int, dict]:
    """An action from the Alerts page, done by that market's viewer (the only writer of its alerts): add / edit /
    delete an alert, or send a test."""
    from bots.tradegenome_sentinel.alerts import board
    action = body.get("action")
    if action == "settings" and body.get("market") == "all":  # delivery: one change, every market
        results = [alerts_act({**body, "market": k}) for k in alerts_store.MARKETS]
        bad = [out.get("error") for code, out in results if code != 200 or out.get("error")]
        return (200, {"ok": True}) if not bad else (400, {"error": bad[0]})
    m = alerts_store.MARKETS.get(str(body.get("market") or ""))
    if not m or action not in ALERT_ACTIONS:
        return 400, {"error": "unknown market or action"}
    payload = body.get("body") or {}
    if action == "settings":
        try:
            payload = board.clean_patch(payload)
        except ValueError as e:
            return 400, {"error": str(e)}
    return _viewer_post(m, action, payload)


def _viewer_post(m, action: str, payload: dict) -> tuple[int, dict]:
    from urllib.request import Request
    data = json.dumps(payload).encode("utf-8")
    req = Request(appmap.local_url(m.port, f"/api/alerts/{action}"), data=data, headers={"Content-Type": "application/json"})
    try:
        with urlopen(req, timeout=10) as r:
            out = json.loads(r.read().decode("utf-8"))
    except Exception as e:  # noqa: BLE001
        err = getattr(e, "read", None)
        try:
            return getattr(e, "code", 502), json.loads(err().decode("utf-8")) if err else {"error": type(e).__name__}
        except Exception:  # noqa: BLE001
            return 502, {"error": type(e).__name__}
    with _BOARD_LOCK:
        _BOARD["data"] = None  # the next read shows the change
    return 200, {"ok": True, "error": out.get("error")}


def push_act(path: str, body: dict) -> tuple[int, dict]:
    """This device's pop-ups (push/webpush.py): switch on (subscribe), off, or send it a test."""
    from bots.tradegenome_sentinel.push import webpush
    try:
        if path.endswith("/subscribe"):
            row = webpush.subscribe(body.get("subscription") or {}, body.get("label") or "device")
            return 200, {"ok": True, "label": row["label"], "devices": len(webpush.devices())}
        if path.endswith("/unsubscribe"):
            return 200, {"ok": webpush.unsubscribe(str(body.get("endpoint") or "")), "devices": len(webpush.devices())}
        if path.endswith("/test"):
            out = webpush.send_all("TradeGenome · test", "Pop-ups reach this device. Tap to open Sentinel.",
                                   appmap.app_url(PORT, "/alerts"), only=str(body.get("endpoint") or "") or None)
            return 200, {"ok": out.startswith("sent") and not out.startswith("sent 0"), "result": out}
    except ValueError as e:
        return 400, {"error": str(e)}
    return 404, {"error": "not found"}


def coach_rules_view() -> dict:
    """Everything the rules page needs: the current rules and version, the instruments, the live strategies, the
    measured exit plans with their replay results, and the wallet balances (for the money each risk % means)."""
    from bots.tradegenome_sentinel.account import balances
    from bots.tradegenome_sentinel.coach import rules as cr
    from bots.tradegenome_sentinel.strategies import tracker
    live, meas = cr.live_engines(), cr.measured()
    reg = tracker.registry()
    names = {st["engine"]: st["name"] for st in reg["strategies"]}
    cur = cr.load(live=live)
    # every market whose trades still sync (registry.all(): live + paused), not only those with a viewer: BTC / ETH
    # are paused 4 Dec 2026 but keep their account sync, so their rules stay editable
    return {**cur, "markets": [{"key": m.key, "label": m.label} for m in registry.all()], "live": live,
            "strategy_names": names, "style_names": cr.STYLE_NAMES,
            "options": {f"{e}|{mk}": cr.options(e, mk, meas) for mk, engs in live.items() for e in engs},
            "limits_meta": {k: {"lo": lo, "hi": hi} for k, (_, lo, hi) in cr.LIMITS.items()},
            "balances": balances.load()}


def coach_rules_save(body: dict) -> tuple[int, dict]:
    from bots.tradegenome_sentinel.coach import rules as cr
    live, meas = cr.live_engines(), cr.measured()
    cur = cr.load(live=live)
    if body.get("base_version") != cur["version"]:
        return 409, {"error": f"the rules changed meanwhile (now version {cur['version']}); reload the page and try again"}
    try:
        return 200, cr.save(body.get("rules") or {}, [m.key for m in registry.all()], live, meas)
    except cr.RulesError as e:
        return 400, {"error": str(e)}


def layout_markets() -> set[str]:
    return {s["id"] for s in appmap.services() if s.get("market")}


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def reply(self, code: int, body: bytes, ctype: str) -> None:
        zipped = len(body) > 2048 and "gzip" in self.headers.get("Accept-Encoding", "") and not ctype.startswith(("image/png", "image/jpeg", "image/webp"))
        if zipped:
            body = gzip.compress(body, 5)
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        if zipped:
            self.send_header("Content-Encoding", "gzip")
        self.end_headers()
        self.wfile.write(body)

    def missing(self) -> None:
        self.reply(404, with_theme((STATIC / "missing.html").read_bytes()), TYPES[".html"])

    def file(self, p: Path | None) -> None:
        if p is None:
            return self.missing()
        if p.suffix == ".md":
            return self.reply(200, with_app(with_home_button(md_page(p))), TYPES[".html"])
        ctype = TYPES.get(p.suffix.lower())
        if not ctype:
            return self.missing()
        body = p.read_bytes()
        self.reply(200, with_app(with_home_button(body)) if p.suffix == ".html" else body, ctype)

    def do_POST(self):
        path = urlparse(self.path).path
        try:
            if path not in ("/api/coach/rules", "/api/alerts/act", "/api/push/subscribe", "/api/push/unsubscribe", "/api/push/test",
                            "/api/layouts"):
                return self.missing()
            n = int(self.headers.get("Content-Length") or 0)
            if not 0 < n <= 65536:
                return self.reply(413, b'{"error": "body too large or empty"}', TYPES[".json"])
            try:
                body = json.loads(self.rfile.read(n).decode("utf-8"))
            except ValueError:
                return self.reply(400, b'{"error": "not JSON"}', TYPES[".json"])
            body = body if isinstance(body, dict) else {}
            code, out = (layouts.act(LAYOUTS_FILE, body, layout_markets()) if path == "/api/layouts" else
                         alerts_act(body) if path == "/api/alerts/act" else push_act(path, body) if path.startswith("/api/push/")
                         else coach_rules_save(body))
            return self.reply(code, json.dumps(out).encode("utf-8"), TYPES[".json"])
        except (BrokenPipeError, ConnectionError):
            return None

    def do_GET(self):
        path = urlparse(self.path).path
        if path in ("/", "/today", "/markets", "/strategies", "/research", "/index.html", "/alerts", "/rules", "/decisions", "/design", "/multi"):  # the old port address: into the app
            to = appmap.into_app(self.headers.get("Host"), self.server.server_port, self.path)
            if to:
                self.send_response(302)
                self.send_header("Location", to)
                self.send_header("Content-Length", "0")
                self.end_headers()
                return
        try:
            if path in ("/", "/today"):  # the start page (doc 83): the coach's answer, the Spine, every market's genome
                return self.reply(200, with_app((STATIC / "today.html").read_bytes()), TYPES[".html"])
            if path in ("/markets", "/index.html", "/strategies"):  # every market, and the strategies of one (mockup 136): one page, two views
                return self.reply(200, with_app((STATIC / "markets.html").read_bytes()), TYPES[".html"])
            if path == "/research":  # experiments and docs
                return self.reply(200, with_app(with_dates((STATIC / "research.html").read_bytes())), TYPES[".html"])
            if path == "/api/desk":
                return self.reply(200, json.dumps(DESK.get(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/api/today":
                return self.reply(200, json.dumps(TODAY.get(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/api/coach/trades":  # the charts' coach card and market list read the same trades as Today
                return self.reply(200, json.dumps({"trades": coach_trades(STATE.payload().get("markets") or [], int(time.time() * 1000))}, default=str).encode("utf-8"), TYPES[".json"])
            if path in ("/tg.css", "/tgshell.js", "/tgloader.js"):
                return self.reply(200, (STATIC / path[1:]).read_bytes(), TYPES[path[path.rindex("."):]])
            if path == "/applinks.js":
                return self.reply(200, appmap.js().encode("utf-8"), TYPES[".js"])
            if path == "/manifest.webmanifest":  # the installable app (config/app_map.json)
                return self.reply(200, json.dumps(appmap.manifest()).encode("utf-8"), "application/manifest+json")
            if path in ("/app-icon-192.png", "/app-icon-512.png"):
                return self.reply(200, (STATIC / path[1:]).read_bytes(), TYPES[".png"])
            if path == "/sw.js":
                return self.reply(200, SW, TYPES[".js"])
            if path == "/sentinel-logo.svg":
                return self.reply(200, (STATIC.parents[1] / "viewer" / "static" / "sentinel-logo.svg").read_bytes(), TYPES[".svg"])
            if path == "/api/home":
                return self.reply(200, json.dumps(STATE.payload(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/decisions":
                return self.reply(200, with_app(with_dates((STATIC / "decisions.html").read_bytes())), TYPES[".html"])
            if path == "/api/layouts":  # the multi-chart page's saved layouts (mockup 95)
                return self.reply(200, json.dumps({"layouts": layouts.load(LAYOUTS_FILE)}).encode("utf-8"), TYPES[".json"])
            if path == "/multi":  # several charts on one screen (doc 90, DS4)
                return self.reply(200, with_app((STATIC / "multi.html").read_bytes()), TYPES[".html"])
            if path == "/design":  # the design system's gallery (docs/DESIGN_SYSTEM.md S4)
                return self.reply(200, with_app((STATIC / "design.html").read_bytes()), TYPES[".html"])
            if path == "/api/design/check":  # the latest visual checks (DS2, design/check.py)
                f = DESIGN_CHECK / "report.json"
                return self.reply(200, f.read_bytes() if f.exists() else b"{}", TYPES[".json"])
            if path.startswith("/design/shot/"):
                name = path.rsplit("/", 1)[1]
                f = DESIGN_CHECK / name
                if re.fullmatch(r"[a-z0-9-]+-[0-9@]+-(dark|light)\.png", name) and f.exists():
                    return self.reply(200, f.read_bytes(), TYPES[".png"])
                return self.reply(404, b"no such screenshot", "text/plain; charset=utf-8")
            if path == "/rules":  # My trading rules, the decision coach (doc 82)
                return self.reply(200, with_app(with_dates((STATIC / "rules.html").read_bytes())), TYPES[".html"])
            if path == "/api/coach/rules":
                return self.reply(200, json.dumps(coach_rules_view(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/alerts":  # every market's alerts: Now · History · Settings (owner 19 Nov)
                return self.reply(200, with_app(with_dates((STATIC / "alerts.html").read_bytes())), TYPES[".html"])
            if path == "/alertsboard.js":
                return self.reply(200, (STATIC / "alertsboard.js").read_bytes(), TYPES[".js"])
            if path == "/api/alerts/board":
                q = parse_qs(urlparse(self.path).query)
                days = max(1, min(30, int((q.get("days") or ["7"])[0]) if (q.get("days") or ["7"])[0].isdigit() else 7))
                return self.reply(200, json.dumps(alerts_board(days), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/api/decisions":
                return self.reply(200, json.dumps(decisions.review(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/api/portfolio":  # for the journal's account page (mockup 94): the same view the viewers serve
                global PORTFOLIO
                if PORTFOLIO is None:
                    from bots.tradegenome_sentinel.account import live as account_live
                    PORTFOLIO = account_live.PortfolioCache()
                return self.reply(200, json.dumps(PORTFOLIO.get(), default=str).encode("utf-8"), TYPES[".json"])
            if path == "/api/ticks":
                return self.reply(200, json.dumps({"now": int(time.time() * 1000), "markets": TICKS.view()}).encode("utf-8"), TYPES[".json"])
            if path.startswith("/x/"):
                exp, _, rel = path[3:].partition("/")
                e = STATE.exps.get(unquote(exp))
                return self.file(inside(e["folder"], rel) if e and rel else None)
            if path.startswith("/doc/"):
                return self.file(inside(catalog.AIBOT_DOCS, path[5:]))
            return self.missing()
        except (BrokenPipeError, ConnectionError):
            return None


WARM_EVERY_S = 120


def warm_journal(stop=None, every=WARM_EVERY_S, get=None):
    """Keep the TradeGenome login app warm (docs/DESIGN_SYSTEM.md F34): on this machine the market viewers fill the memory,
    so while the site is idle PHP's code and the database pages are pushed out and the first page after a quiet spell
    took ~3 s. A light request every two minutes keeps them in memory. Read-only; the address comes from the app map."""
    import urllib.request
    get = get or (lambda url: urllib.request.urlopen(url, timeout=10).read())
    port = appmap.port_of("journal")
    while not (stop and stop.is_set()):
        for rest in ("/up", "/login"):
            try:
                get(appmap.local_url(port, rest))
            except Exception:  # noqa: BLE001 - the app being down is the feed watch's business, not this loop's
                pass
        if stop:
            stop.wait(every)
        else:
            time.sleep(every)


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=PORT)
    a = ap.parse_args(argv)
    try:  # first read before the port opens, so the first visitor sees a full page
        STATE.refresh_slow()
        STATE.refresh_live()
    except Exception as e:  # noqa: BLE001
        print("home first read:", repr(e), flush=True)
    threading.Thread(target=STATE.loop, daemon=True).start()
    threading.Thread(target=warm_pages, daemon=True).start()
    TICKS.start()
    threading.Thread(target=warm_journal, daemon=True).start()
    print(f"TradeGenome home: {appmap.local_url(a.port)}", flush=True)
    ThreadingHTTPServer((appmap.load()["local_host"], a.port), Handler).serve_forever()
