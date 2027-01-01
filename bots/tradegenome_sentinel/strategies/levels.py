"""The global level registry's prices (config/levels.json, SB-4 P1; owner 18 Dec 2026 "build now").

A level ref is lvl:<kind>[:<session id>] (+ .<output> where the rule names one): the previous trading day, the previous
week, or the previous instance of any named session window of config/sessions.json (THUMB RULE: windows come only from
the session catalog). "Previous" is the latest instance that had ENDED by `at` (the moment the step that uses it
starts looking). A window with under min_share of its 1-minute candles (a holiday, a gap) is skipped for the one before.
Returns {high, low, mid, range} or None. Laravel's LevelRegistry.php lists and checks the same refs.
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta
from functools import lru_cache
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import session_catalog

PATH = Path(__file__).resolve().parents[3] / "config" / "levels.json"
MIN = 60_000


@lru_cache(maxsize=1)
def registry() -> dict:
    return json.loads(PATH.read_text(encoding="utf-8"))


def parse(ref: str) -> tuple[str, str | None] | None:
    """lvl:prev_day -> ("prev_day", None); lvl:prev:ny_cash -> ("prev", "ny_cash"). None when not a level ref."""
    if not ref.startswith("lvl:"):
        return None
    parts = ref[4:].split(":")
    kind = parts[0]
    if kind not in registry()["kinds"]:
        return None
    sess = parts[1] if len(parts) > 1 else None
    if registry()["kinds"][kind].get("session") and not sess:
        return None
    return kind, sess


def _extremes(f: dict, a: int, b: int) -> tuple[float, float, int] | None:
    hi = lo = None
    n = 0
    for t in range(a - a % MIN, b, MIN):
        c = f.get(t)
        if c is None:
            continue
        n += 1
        hi = c[1] if hi is None or c[1] > hi else hi
        lo = c[2] if lo is None or c[2] < lo else lo
    return (hi, lo, n) if n else None


def _instances(wid: str, tz: str, at: int, back_days: int = 14):
    """Instances (start, end) of a named window that ended by `at`, newest first."""
    z = ZoneInfo(tz)
    d0 = datetime.fromtimestamp(at / 1000, z).date()
    seen = set()
    for k in range(0, back_days + 1):
        r = session_catalog.resolve(wid, d0 - timedelta(days=k), tz)
        if r and r[1] <= at and r not in seen:
            seen.add(r)
            yield r


def move(wid: str, f: dict, tz: str, at: int) -> dict | None:
    """session-move-1 (owner 1 Jan 2027, the deep analysis of his Asian-session gold rule: trades with the New York move before
    them won, against it lost): the latest instance of a named window that had ENDED by `at`, as {open, close, move: 1 up |
    -1 down | 0, from_ms, to_ms}; a window with under min_share of its minutes is skipped for the one before."""
    share = registry()["min_share"]
    if not any(w["id"] == wid for w in session_catalog.named()["windows"]):
        return None
    for a, b in _instances(wid, tz, at):
        got = [f[t] for t in range(a - a % MIN, b, MIN) if t in f]
        if got and len(got) >= share * (b - a) / MIN:
            o, c = float(got[0][0]), float(got[-1][3])
            return {"open": o, "close": c, "move": (c > o) - (c < o), "from_ms": a, "to_ms": b}
    return None


def value(ref: str, f: dict, market: str, tz: str, at: int) -> dict | None:
    """{high, low, mid, range} of a level ref at instant `at` (ms) on 1-minute candles f {ms: (o, h, l, c)}."""
    p = parse(ref)
    if p is None:
        return None
    kind, sess = p
    k = registry()["kinds"][kind]
    share = registry()["min_share"]
    wid = sess if sess else k["day_window"].get(session_catalog.set_of(market), k["day_window"]["world"])
    if sess and not any(w["id"] == sess for w in session_catalog.named()["windows"]):
        return None
    if k.get("week"):  # every trading day of the ISO week before the one `at` falls in (rule zone)
        z = ZoneInfo(tz)
        week_of = lambda r: datetime.fromtimestamp((r[1] - 1) / 1000, z).isocalendar()[:2]  # noqa: E731  a trading day belongs to the date it ends (the CME day opens the evening before)
        wk = datetime.fromtimestamp(at / 1000, z).isocalendar()[:2]
        days = [r for r in _instances(wid, tz, at, 16) if week_of(r) < wk]
        last = max((week_of(r) for r in days), default=None)
        spans = [r for r in days if week_of(r) == last]
        got = [x for r in spans if (x := _extremes(f, *r))]
        if not got:
            return None
        hi, lo = max(x[0] for x in got), min(x[1] for x in got)
    else:
        hi = lo = None
        for a, b in _instances(wid, tz, at):
            x = _extremes(f, a, b)
            if x and x[2] >= share * (b - a) / MIN:
                hi, lo = x[0], x[1]
                break
        if hi is None:
            return None
    return {"high": hi, "low": lo, "mid": (hi + lo) / 2, "range": hi - lo}


def words(ref: str) -> str:
    """Plain words of a level ref, e.g. "the previous New York cash session (stocks)'s high"."""
    base, _, out = ref.partition(".")
    p = parse(base)
    if p is None:
        return ref
    kind, sess = p
    name = registry()["kinds"][kind]["name"]
    if sess:
        name = name.replace("{session}", session_catalog.named_window(sess)["name"])
    return f"the {name}" + (f"'s {registry()['outputs'].get(out, out)}" if out else "")
