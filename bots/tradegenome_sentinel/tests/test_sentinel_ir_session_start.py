"""A start by session name (owner 25 Dec 2026: "start a trade at Tokyo after IB"): Tokyo, London and New York at the open, when the
first hour (IB) is over and on a close past its high or low, counted a second way from each city's own clock, over both clock changes."""
from __future__ import annotations

import math
from datetime import UTC, date, datetime, time, timedelta
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel import session_catalog
from bots.tradegenome_sentinel.strategies import ir_eval

MIN = 60_000
CITY = {"asia": ("tokyo_ib", "Asia/Tokyo", time(9), 540), "london": ("london_ib", "Europe/London", time(8), 540), "ny_cash": ("ny_ib", "America/New_York", time(9, 30), 390)}
SPRING, AUTUMN = date(2026, 2, 16), date(2026, 10, 5)  # New York changes 8 Mar and 1 Nov, London 29 Mar and 25 Oct


def minutes(first: date, days: int) -> dict:
    out, t0 = {}, int(datetime.combine(first, time(0), UTC).timestamp() * 1000)
    for t in range(t0, t0 + days * 1440 * MIN, MIN):
        k = t // MIN
        p = 4000 + 12 * math.sin(k / 97) + 7 * math.sin(k / 23) + 3 * math.sin(k / 6.1)
        out[t] = (round(p, 2), round(p + 1.1, 2), round(p - 1.1, 2), round(p + 0.4 * math.cos(k), 2))
    return out


DATA = {SPRING: minutes(SPRING, 49), AUTUMN: minutes(AUTUMN, 35)}


def rule(session: str, when: str, tz: str = "Europe/London", tf: str = "15m") -> dict:
    ib = CITY[session][0]
    step = {"id": "s", "block": "level", "window": {"session": session}, "params": {"tf": tf, "what": "break", "items": [f"session:{ib}"], "confirm": "first"}} if when == "break" else \
        {"id": "s", "block": "at_time", "window": {"session": session}, "params": {"after_min": 60 if when == "after" else 0, "tf": tf}}
    return {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "t", "market": "xau", "tf": tf, "tz": tz, "days": ["mon", "tue", "wed", "thu", "fri"],
            "max_trades_per_day": 1, "side": "both" if when == "break" else "long", "direction_from": "s" if when == "break" else None, "setup": [step],
            "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 6, "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 1}}, "manage": [], "exit": []}


def opens(first: date, days: int, session: str) -> list[int]:
    _, tz, at, _ = CITY[session]
    return [int(datetime.combine(d, at, ZoneInfo(tz)).timestamp() * 1000) for k in range(1, days - 2) if (d := first + timedelta(days=k)).weekday() < 5]


def test_the_catalog_names_the_session_each_first_hour_opens():
    for sid, (ib, tz, at, length) in CITY.items():
        assert session_catalog.named_window(ib)["of"] == sid
        lo, hi = session_catalog.resolve(sid, date(2026, 6, 10), tz)
        assert lo == session_catalog.resolve(ib, date(2026, 6, 10), tz)[0] == int(datetime.combine(date(2026, 6, 10), at, ZoneInfo(tz)).timestamp() * 1000)
        assert hi - lo == length * MIN


@pytest.mark.parametrize("first", [SPRING, AUTUMN])
@pytest.mark.parametrize("session", list(CITY))
@pytest.mark.parametrize("when", ["open", "after"])
def test_the_open_and_the_end_of_the_first_hour_follow_the_sessions_own_clock(first, session, when):
    f = DATA[first]
    days = (max(f) - min(f)) // (1440 * MIN) + 1
    want = [t + (60 if when == "after" else 0) * MIN for t in opens(first, days, session)]
    got = [(x["conf_ms"], x["entry_ms"], float(x["entry"])) for x in ir_eval.past_ir(rule(session, when), f)["setups"]]
    got = [g for g in got if want[0] <= g[0] <= want[-1]]
    assert got == [(t, t, pytest.approx(f[t][0], abs=1e-4)) for t in want]


@pytest.mark.parametrize("session,tf", [(s, tf) for s in CITY for tf in (5, 15, 30, 60) if (s, tf) != ("ny_cash", 60)])  # the card offers no 1H there
@pytest.mark.parametrize("first", [SPRING, AUTUMN])
def test_a_break_waits_for_a_close_outside_the_first_hour(session, first, tf):
    f, length = DATA[first], CITY[session][3]
    days = (max(f) - min(f)) // (1440 * MIN) + 1
    want = []
    span = opens(first, days, session)[10:]  # the levels' ATR has its 140 candles by then, on 1H candles too
    for t0 in span:
        hour = [f[t] for t in range(t0, t0 + 60 * MIN, MIN)]
        hi, lo = max(r[1] for r in hour), min(r[2] for r in hour)
        begin = t0 + 60 * MIN
        for t in range(begin, t0 + length * MIN - tf * MIN + 1, tf * MIN):
            c = f[t + (tf - 1) * MIN][3]
            if c > hi or c < lo:
                want.append((t + tf * MIN, "long" if c > hi else "short"))
                break
    ir = rule(session, "break", tf={5: "5m", 15: "15m", 30: "30m", 60: "1h"}[tf])
    got = [(x["conf_ms"], x["side"]) for x in ir_eval.past_ir(ir, f)["setups"]]
    assert len(want) > 5 and [g for g in got if span[0] <= g[0] <= span[-1] + length * MIN] == want
    s = ir_eval.story(ir, f, got[-1][0])
    assert s is not None and any("initial balance" in str(m).lower() for m in s["steps"] + s["levels"])


@pytest.mark.parametrize("market,ib,day,opens_at,length", [("nifty", "nse_ib", "nse_day", 555, 375), ("mcx_crude", "mcx_ib", "mcx_session", 540, 870)])
def test_india_starts_after_its_opening_hour_or_on_its_break(market, ib, day, opens_at, length):
    from bots.tradegenome_sentinel.tests.test_sentinel_ir_indicator_start import made
    f, IST = made(market, 40), ZoneInfo("Asia/Kolkata")
    days: dict = {}
    for t in sorted(f):
        days.setdefault(datetime.fromtimestamp(t / 1000, IST).date(), []).append(t)
    first = [v[0] for v in days.values()]
    assert session_catalog.named_window(ib)["of"] == day and first[0] % (1440 * MIN) == (opens_at - 330) * MIN

    def of(when: str, tf: str = "15m") -> dict:
        ir = rule("asia", when, "Asia/Kolkata", tf) | {"market": market}
        ir["setup"][0]["window"] = {"session": day}
        if when == "break":
            ir["setup"][0]["params"]["items"] = [f"session:{ib}"]
        return ir
    for when, add in (("open", 0), ("after", 60)):
        assert [x["conf_ms"] for x in ir_eval.past_ir(of(when), f)["setups"]] == [t + add * MIN for t in first]
    for name, tf in (("5m", 5), ("15m", 15), ("30m", 30), ("1h", 60)):
        got = [(x["conf_ms"], x["side"]) for x in ir_eval.past_ir(of("break", name), f)["setups"]]
        want = []
        for t0 in first:
            hour = [f[t] for t in range(t0, t0 + 60 * MIN, MIN)]
            hi, lo = max(r[1] for r in hour), min(r[2] for r in hour)
            for t in range(t0 + 60 * MIN, t0 + length * MIN - tf * MIN + 1, tf * MIN):
                c = f[t + (tf - 1) * MIN][3]
                if c > hi or c < lo:
                    want.append((t + tf * MIN, "long" if c > hi else "short"))
                    break
        since = got[1][0]  # the levels' ATR needs its candles first: it can get them in the middle of the first day
        assert len(got) >= 4 and got[1:] == [w for w in want if w[0] >= since], name
