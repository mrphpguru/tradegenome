"""The one session catalog (config/sessions.json, doc 75) for Sentinel's Python side. Read-only.

`session_of(t)` is THE session of an instant for every session table (backtest, paper, live, your trades): the first
of overlap → London → New York → Asia whose window holds t, else after-hours. Windows are local wall times in their
own time zone (daylight saving followed) on their listed weekdays. viewer/static/sessions.js (Sessions.sessionOf) and
app/Domain/MarketData/Sessions/SessionCatalog.php (sessionOf) give the same answer: tests/test_sentinel_session_catalog.py.
"""
from __future__ import annotations

import json
from datetime import UTC, datetime, time, timedelta
from functools import lru_cache
from pathlib import Path
from zoneinfo import ZoneInfo

PATH = Path(__file__).resolve().parents[2] / "config" / "sessions.json"


@lru_cache(maxsize=1)
def catalog() -> dict:
    return json.loads(PATH.read_text(encoding="utf-8"))


def _hm(s: str) -> time:
    h, m = s.split(":")
    return time(int(h), int(m))


def window(wid: str) -> dict:
    return next(w for w in catalog()["world"]["windows"] if w["id"] == wid)


def _active(w: dict, t: datetime) -> bool:
    """Is window w open at instant t? Its instance may have started on the local date of t or the day before."""
    tz = ZoneInfo(w["tz"])
    loc = t.astimezone(tz)
    s, e = _hm(w["start"]), _hm(w["end"])
    for back in (0, 1):
        d = loc.date() - timedelta(days=back)
        if d.isoweekday() not in w["days"]:
            continue
        a = datetime.combine(d, s, tz)
        b = datetime.combine(d if e > s else d + timedelta(days=1), e, tz)
        if a <= loc < b:
            return True
    return False


def active(t: datetime, kinds: tuple[str, ...] = ("session", "killzone")) -> list[str]:
    """Ids of every window open at t (sessions and kill zones), plus the overlap when both of its sessions are."""
    t = t.astimezone(UTC)
    ids = [w["id"] for w in catalog()["world"]["windows"] if w["kind"] in kinds and _active(w, t)]
    ov = catalog()["world"]["overlap"]
    if all(x in ids for x in ov["of"]):
        ids.append(ov["id"])
    return ids


def set_of(market: str | None) -> str:
    """The session set a market's tables use: world (CoinDCX gold, silver, crude, natgas, crypto), nse or mcx."""
    return catalog()["market_sets"].get((market or "").lower(), "world")


def mcx_close(t: datetime) -> str:
    """MCX non-agri close in IST on t's date: 23:30 while New York is on daylight saving time, else 23:55."""
    c = catalog()["indian"]["mcx"]["close"]
    return c["us_dst"] if t.astimezone(ZoneInfo(c["follows"])).dst() else c["us_standard"]


def _indian(name: str, t: datetime) -> str:
    cfg = catalog()["indian"][name]
    loc = t.astimezone(ZoneInfo(cfg["tz"]))
    if loc.isoweekday() in cfg["days"]:
        m = loc.hour * 60 + loc.minute
        for b in cfg["buckets"]:
            s = _hm(b["start"])
            e = _hm(mcx_close(t) if b["end"] == "close" else b["end"])
            if s.hour * 60 + s.minute <= m < e.hour * 60 + e.minute:
                return b["id"]
    return cfg["rest"]["id"]


def session_of(t: datetime | int, market: str | None = None) -> str:
    """The analysis session id at t (datetime, or epoch milliseconds) for a market's session set: world → ldn_ny,
    london, newyork, asia or off; nse → nse_pre, nse_open, nse_mid, nse_close or closed; mcx → mcx_day, mcx_europe,
    mcx_us or closed. No market = world."""
    if isinstance(t, int):
        t = datetime.fromtimestamp(t / 1000, UTC)
    t = t.astimezone(UTC)
    kind = set_of(market)
    if kind != "world":
        return _indian(kind, t)
    on = active(t, ("session",))
    part = catalog()["world"]["partition"]
    return next((x for x in part["order"] if x in on), part["rest"]["id"])


def label(sid: str, short: bool = True) -> str:
    for cfg in catalog()["indian"].values():
        if not isinstance(cfg, dict):
            continue
        for b in [*cfg["buckets"], cfg["rest"]]:
            if b["id"] == sid:
                return b["short" if short else "name"]
    w = catalog()["world"]
    if sid == w["overlap"]["id"]:
        return w["overlap"]["short" if short else "name"]
    if sid == w["partition"]["rest"]["id"]:
        return w["partition"]["rest"]["short" if short else "name"]
    return window(sid)["short" if short else "name"]


def order(market: str | None = None) -> list[str]:
    """Bucket ids of a market's set in table order (by time of day); world: Asia, London, overlap, New York, after-hours."""
    kind = set_of(market)
    if kind != "world":
        cfg = catalog()["indian"][kind]
        return [b["id"] for b in cfg["buckets"]] + [cfg["rest"]["id"]]
    return ["asia", "london", "ldn_ny", "newyork", catalog()["world"]["partition"]["rest"]["id"]]


def market(key: str) -> dict:
    return catalog()["markets"][key]


def strategy_window(key: str) -> dict:
    return catalog()["strategy_windows"][key]


def in_strategy_window(key: str, t: datetime | int) -> bool:
    if isinstance(t, int):
        t = datetime.fromtimestamp(t / 1000, UTC)
    w = strategy_window(key)
    loc = t.astimezone(ZoneInfo(w["tz"])).time()
    return _hm(w["start"]) <= loc < _hm(w["end"])


# ---- named windows (SB-3 §4h; THUMB RULE owner 17 Dec 2026: every session or window comes from this catalog) ----------

def named() -> dict:
    return catalog()["named"]


def named_window(wid: str) -> dict:
    """A named window with its world window filled in: {id, name, sets, from?, to?, minutes?, world?}."""
    w = next(x for x in named()["windows"] if x["id"] == wid)
    if "world" in w:
        ww = window(w["world"])
        return {**w, "name": ww["name"], "tz": ww["tz"], "start": ww["start"], "end": ww["end"], "days": ww["days"]}
    return w


def named_windows(market: str | None = None) -> list[dict]:
    """The named windows a market can use (its session set), in catalog order."""
    kind = set_of(market)
    return [named_window(w["id"]) for w in named()["windows"] if market is None or kind in w["sets"]]


def _anchor_at(a: dict, d) -> datetime | None:
    """The anchor's instant on its own local date d, or None when d is not one of its days."""
    if d.isoweekday() not in a["days"]:
        return None
    tz = ZoneInfo(a["tz"])
    at = a["at"]
    if at == "mcx_close":
        at = mcx_close(datetime.combine(d, time(12, 0), tz))
    return datetime.combine(d, _hm(at), tz)


def resolve(wid: str, day, tz: str, minutes: int | None = None) -> tuple[int, int] | None:
    """(start ms, end ms) of window wid on rule day `day` (a date in zone `tz`): the instance that starts on that date
    there. minutes: the rule's own length for a window that has one (initial balances), or the first `minutes` of any other
    session (never past its end; owner 28 Dec 2026, "only the first 3 hours of London"). None = no window that day."""
    w = named_window(wid)
    rz = ZoneInfo(tz)
    a = {"tz": w["tz"], "at": w["start"], "days": w["days"]} if "world" in w else named()["anchors"][w["from"]]
    start = None
    for k in (-1, 0, 1):
        s = _anchor_at(a, day + timedelta(days=k))
        if s is not None and s.astimezone(rz).date() == day:
            start = s
            break
    if start is None:
        return None
    if "world" in w:
        wz = ZoneInfo(w["tz"])
        loc = start.astimezone(wz)
        e = _hm(w["end"])
        end = datetime.combine(loc.date() if e > loc.time() else loc.date() + timedelta(days=1), e, wz)
    elif "minutes" in w:
        end = start + timedelta(minutes=int(minutes or w["minutes"]))
    else:
        b = named()["anchors"][w["to"]]
        d0 = start.astimezone(ZoneInfo(b["tz"])).date()
        end = next((e for k in range(0, 5) if (e := _anchor_at(b, d0 + timedelta(days=k))) is not None and e > start), None)
        if end is None:
            return None
    if minutes and "minutes" not in w:  # the first N minutes of any session (owner 28 Dec 2026: "first 3 hours of London")
        end = min(end, start + timedelta(minutes=int(minutes)))
    return int(start.timestamp() * 1000), int(end.timestamp() * 1000)
