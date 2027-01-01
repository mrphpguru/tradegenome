"""THE cost model of chart-rule trades (cost-1, owner 1 Jan 2027: "Account for real transaction costs on every signal,
specifically modeling dynamic spreads, exchange fees, and realistic slippage so net returns reflect true execution profit").
config/costs.json says which model runs; bench.priced asks this module what a trade cost.

    model()                                  -> "simple" | "real"
    spread_bps(market, ms)                   -> the bid-ask spread at that moment, in basis points of the price
    fill_pts(market, kind, price, ms, minutes) -> what one fill costs in price points beyond the fee (half spread + slippage)
    trade_pts(market, entry, exit_, side, entry_kind, exit_kind, entry_ms, exit_ms, minutes, fee_pts) -> the whole trade's costs
    build_profile(conn=None)                 -> writes storage/bot-sentinel/costs/spread_profile.json from stored quotes

Fees are not worked out here: the caller passes them (bench.cost_pts: CoinDCX per fill, India charges per lot).
"""
from __future__ import annotations

import json
import statistics
import time
from datetime import UTC
from functools import lru_cache
from pathlib import Path

from bots.tradegenome_sentinel.strategies import tracker

CONFIG = tracker.REPO / "config" / "costs.json"
PROFILE = tracker.REPO / "storage" / "bot-sentinel" / "costs" / "spread_profile.json"
IST_S = 19_800


@lru_cache(maxsize=1)
def config() -> dict:
    return json.loads(CONFIG.read_text(encoding="utf-8"))


def model() -> str:
    return str(config().get("model", "simple"))


def words(market: str) -> str:
    """How this market's backtest costs are worked out, in one line for the result's data note."""
    if model() != "real":
        return f"plus {100 * float(config()['slip_simple']):g} % slippage"
    sl = config()["slippage"]
    return (f"plus half the bid-ask spread of the fill's hour on every market or stop fill ({spread_bps(market, 0):g} bps at midnight IST here) "
            f"and slippage of {100 * float(sl['stop']):g} % (stop) / {100 * float(sl['market']):g} % (market) of the fill minute's range; a target fills as a limit order")


@lru_cache(maxsize=1)
def profile() -> dict:
    """{market: {"hours": {"0".."23": bps}, "median": bps, "n": quotes}} as build_profile wrote it, or {}."""
    try:
        return json.loads(PROFILE.read_text(encoding="utf-8")).get("markets", {})
    except (OSError, ValueError):
        return {}


def spread_bps(market: str, ms: int) -> float:
    """The spread in basis points at ms: the market's measured median for that IST hour, else its median, else the
    configured default for the market, else the fallback."""
    p = profile().get(market) or {}
    hour = str(int((ms // 1000 + IST_S) % 86_400 // 3600))
    if hour in (p.get("hours") or {}):
        return float(p["hours"][hour])
    if p.get("median") is not None:
        return float(p["median"])
    sp = config()["spread"]
    return float(sp["default_bps"].get(market, sp["fallback_bps"]))


def _range(minutes: dict | None, ms: int, kept: float | None = None) -> float:
    """The high-low range of the 1-minute candle ms falls in; `kept` (the range stamped on a paper trade when it closed,
    fill_ranges) when the minutes no longer hold it."""
    c = minutes.get(int(ms) - int(ms) % 60_000) if minutes else None
    if c is None:
        return float(kept or 0.0)
    return max(0.0, float(c[1]) - float(c[2]))


def fill_ranges(minutes: dict | None, entry_ms: int, exit_ms: int) -> list[float]:
    """[entry minute range, exit minute range]: stamped on a paper trade when it closes, so its cost stays the same once the
    recorder's window has moved past it."""
    return [round(_range(minutes, entry_ms), 6), round(_range(minutes, exit_ms), 6)]


def entry_kind(ir: dict | None) -> str | None:
    """A rule's entry order type (close | stop | limit) from its IR."""
    return (((ir or {}).get("entry") or {}).get("params") or {}).get("type")


def fill_pts(market: str, kind: str, price: float, ms: int, minutes: dict | None = None, kept: float | None = None) -> float:
    """One fill beyond its fee: a market or stop fill crosses half the spread and slips by a share of its minute's range; a
    limit fill rests at its price and pays neither."""
    if kind == "limit":
        return 0.0
    half = price * spread_bps(market, ms) / 20_000
    return half + float(config()["slippage"].get(kind, 0.0)) * _range(minutes, ms, kept)


def kinds(entry_kind: str | None, exit_kind: str | None) -> tuple[str, str]:
    f = config()["fills"]
    return f["entry"].get(entry_kind or "close", "market"), f["exit"].get(exit_kind or "", f["other_exit"])


def trade_pts(market: str, entry: float, exit_: float, entry_kind: str | None, exit_kind: str | None, entry_ms: int, exit_ms: int,
              minutes: dict | None, fee_pts: float, kept: list | None = None) -> float:
    """The whole trade's costs in price points: the fees the caller worked out plus both fills. kept: the trade's stamped
    fill_ranges (paper trades), used when `minutes` no longer holds its minutes."""
    a, b = kinds(entry_kind, exit_kind)
    ke, kx = (kept or [None, None])[:2] if kept else (None, None)
    return fee_pts + fill_pts(market, a, entry, entry_ms, minutes, ke) + fill_pts(market, b, exit_, exit_ms, minutes, kx)


def build_profile(conn=None, now_ms: int | None = None, out: Path | None = None) -> dict:
    """The spread profile from stored quotes: for each market with a front-month future (MCX, NSE), the median spread in bps
    of FRESH quotes (bid or ask moved since the minute before; a repeated quote is a stale copy) by IST hour, over the last
    lookback_days; CoinDCX perpetuals from the news order books (quiet minutes before a release)."""
    from bots.tradegenome_sentinel.options import catalog
    from bots.tradegenome_sentinel.store import db
    days = int(config()["spread"]["lookback_days"])
    now_ms = now_ms or int(time.time() * 1000)
    own = conn is None
    conn = conn or db.connect()
    markets: dict = {}
    try:
        cur = conn.cursor()
        for u in catalog.underlyings()["underlyings"]:
            mk, chain = u.get("market"), u.get("chain")
            if not mk or not chain or u.get("status") != "built":
                continue
            since = time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(now_ms / 1000 - days * 86_400))
            cur.execute("SELECT i.symbol, q.ts_utc, q.bid, q.ask FROM instrument_quotes q JOIN instruments i ON i.id = q.instrument_id "
                        "WHERE i.symbol REGEXP %s AND q.ts_utc >= %s AND q.bid > 0 AND q.ask >= q.bid ORDER BY i.symbol, q.ts_utc",
                        (f"^{chain}[0-9]{{2}}[A-Z]{{3}}[0-9]{{2}}FUT$", since))
            best: dict = {}  # ts -> the tightest fresh spread of any contract at that minute: the front month, the one traded
            last: dict = {}
            for sym, ts, bid, ask in cur.fetchall():
                bid, ask = float(bid), float(ask)
                if last.get(sym) == (bid, ask):
                    continue  # the same quote again: the feed repeated it
                last[sym] = (bid, ask)
                bps = (ask - bid) / ((ask + bid) / 2) * 10_000
                best[ts] = min(bps, best.get(ts, bps))
            hours: dict[str, list[float]] = {}
            for ts, bps in best.items():
                h = str(int((ts.replace(tzinfo=UTC).timestamp() + IST_S) % 86_400 // 3600))  # ts_utc is UTC, stored naive
                hours.setdefault(h, []).append(bps)
            if hours:
                allv = [v for vs in hours.values() for v in vs]
                markets[mk] = {"hours": {h: round(statistics.median(v), 3) for h, v in hours.items() if len(v) >= 50},
                               "median": round(statistics.median(allv), 3), "n": len(allv), "source": "instrument_quotes"}
    finally:
        if own:
            conn.close()
    markets.update({k: v for k, v in _minute_books().items() if k not in markets})
    markets.update({k: v for k, v in _books().items() if k not in markets})
    body = {"built_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"), "lookback_days": days, "markets": markets}
    p = out or PROFILE
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(json.dumps(body, indent=1), encoding="utf-8")
    profile.cache_clear()
    return body


def _minute_books() -> dict:
    """CoinDCX spreads by IST hour from the minute recorder (data/spread_book.py files)."""
    from bots.tradegenome_sentinel.data import spread_book
    got: dict[str, dict[str, list[float]]] = {}
    since = (time.time() - int(config()["spread"]["lookback_days"]) * 86_400) * 1000
    for f in spread_book.OUT.glob("*.jsonl") if spread_book.OUT.exists() else ():
        mk = f.stem.rsplit("_", 1)[0]
        for line in f.read_text(encoding="utf-8").splitlines():
            try:
                r = json.loads(line)
                bid, ask = float(r["bid"]), float(r["ask"])
            except (ValueError, KeyError, TypeError):
                continue
            if ask >= bid > 0 and r.get("at_ms", 0) >= since:
                h = str(int((r["at_ms"] // 1000 + IST_S) % 86_400 // 3600))
                got.setdefault(mk, {}).setdefault(h, []).append((ask - bid) / ((ask + bid) / 2) * 10_000)
    out = {}
    for mk, hours in got.items():
        allv = [v for vs in hours.values() for v in vs]
        if len(allv) >= 100:
            out[mk] = {"hours": {h: round(statistics.median(v), 3) for h, v in hours.items() if len(v) >= 50},
                       "median": round(statistics.median(allv), 3), "n": len(allv), "source": "minute order books"}
    return out


def _books() -> dict:
    """CoinDCX spreads from the news order books (news/book.py): quiet minutes, more than a minute before the release."""
    from bots.tradegenome_sentinel.data import native
    out: dict[str, list[float]] = {}
    for f in (native.STORAGE / "news" / "book").glob("*.jsonl"):
        mk = f.stem.rsplit("_", 1)[-1]
        for line in f.read_text(encoding="utf-8").splitlines():
            try:
                r = json.loads(line)
                b = r["book"]
                ask, bid = min(map(float, b["asks"])), max(map(float, b["bids"]))
            except (ValueError, KeyError, TypeError):
                continue
            if ask >= bid > 0 and r["at_ms"] < r["t0"] - 60_000:
                out.setdefault(mk, []).append((ask - bid) / ((ask + bid) / 2) * 10_000)
    return {mk: {"hours": {}, "median": round(statistics.median(v), 3), "n": len(v), "source": "news order books"} for mk, v in out.items() if len(v) >= 100}
