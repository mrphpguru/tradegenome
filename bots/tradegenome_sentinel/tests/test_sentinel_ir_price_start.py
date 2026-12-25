"""The Start step's price action starts (owner 25 Dec 2026: "Step 1 needs proper testing, all points"): levels and candle shapes
on daily and 4H candles, orders that never fill, and NSE's closing auction, counted a second way from the 1M minutes."""
from __future__ import annotations

from datetime import date, datetime
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel.marks import candles, indicators, structure
from bots.tradegenome_sentinel.strategies import features, ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_indicator_start import DAY, IST, MIN, OPEN, WINDOW, made

OFF = 3.0  # far enough that some orders lapse
ZONE = {"xau": "Europe/London", "nifty": "Asia/Kolkata", "mcx_crude": "Asia/Kolkata"}


def rule(market: str, block: str, params: dict, entry: dict | None = None, most: int = 20) -> dict:
    a, b = WINDOW[market]
    return {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "t", "market": market, "tf": params["tf"], "tz": ZONE[market],
            "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": most, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": block, "window": {"from": a, "to": b}, "params": params}],
            "entry": {"block": "order", "params": entry or {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "points", "points": 6, "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 1}}, "manage": [], "exit": []}


def days_of(f: dict, market: str) -> list[tuple[int, list]]:
    """[(first minute, minutes)] of each India trading day."""
    out: dict = {}
    for t in sorted(f):
        out.setdefault(datetime.fromtimestamp(t / 1000, IST).date(), []).append(t)
    return [(v[0], v) for v in out.values()]


@pytest.fixture(scope="module")
def long_data():
    return {m: features.Store(made(m, 260)) for m in ("nifty", "mcx_crude")}


@pytest.mark.parametrize("what", ["break", "sweep"])
@pytest.mark.parametrize("market", ["nifty", "mcx_crude"])
def test_a_daily_candle_is_measured_against_the_day_before_it_and_trades_at_the_next_open(long_data, market, what):
    st = long_data[market]
    days, want = days_of(st.f, market), {}
    bars = [(t0, st.f[ts[0]][0], max(st.f[t][1] for t in ts), min(st.f[t][2] for t in ts), st.f[ts[-1]][3]) for t0, ts in days]
    for i in range(indicators.warm("atr", 14) - 1, len(bars) - 1):
        (_, _, ph, pl, _), (_, o, h, lo, c) = bars[i - 1], bars[i]
        for side, y, end in ((1, ph, h), (-1, pl, lo)):
            if (o - y) * side < 0 and (c - y) * side > 0 and what == "break":
                want[bars[i + 1][0]] = "long" if side == 1 else "short"
            if (o - y) * side < 0 and (c - y) * side < 0 < (end - y) * side and what == "sweep":
                want[bars[i + 1][0]] = "short" if side == 1 else "long"
    got = ir_eval.past_ir(rule(market, "level", {"tf": "1d", "what": what, "items": ["lvl:prev_day"], "confirm": "first"}), st.f, store=st)["setups"]
    assert len(got) >= 3 and {x["conf_ms"]: x["side"] for x in got} == want


def test_nses_last_4h_candle_starts_a_level_trade_at_the_next_open(long_data):
    st = long_data["nifty"]
    ir = rule("nifty", "level", {"tf": "4h", "what": "break", "items": ["lvl:prev_day"], "confirm": "first"})
    at = [datetime.fromtimestamp(x["conf_ms"] / 1000, IST).strftime("%H:%M") for x in ir_eval.past_ir(ir, st.f, store=st)["setups"]]
    assert set(at) == {"09:15", "13:15"}
    x = next(x for x, hm in zip(ir_eval.past_ir(ir, st.f, store=st)["setups"], at) if hm == "09:15")
    s = ir_eval.story(ir, st.f, x["conf_ms"])  # the story names the levels of the candle's own day
    used = next(ln for ln in s["lines"] if ln["kind"] == "level" and not ln["dash"])
    D = ir_eval.Day(st.f, datetime.fromtimestamp(s["candles"][0]["ms"] / 1000, IST).date(), ir)
    assert used["points"][0][1] in {D.level("lvl:prev_day")[k] for k in ("high", "low")}


def test_a_levels_first_candle_counts_when_it_opened_on_the_inside():
    rows = [(0, 9, 12, 8, 11), (1, 11, 12, 10, 11)]
    level = [{"side": structure.RESISTANCE, "price": 10, "from": 0}]
    assert [(e["kind"], e["i"]) for e in structure.level_events(rows, level, atr=[1, 1])] == [("break", 0)]
    assert structure.level_events([(0, 10.5, 12, 10.2, 11), rows[1]], level, atr=[1, 1]) == []  # opened past it: a gap is no break


def test_last_week_is_over_on_sunday_evening():
    f = made("xau", 30)
    D = ir_eval.Day(f, date(2026, 6, 22), rule("xau", "level", {"tf": "1d", "what": "break", "items": ["lvl:prev_week"], "confirm": "first"}))  # a Monday
    lv = ir_eval._day_levels(D, D.ir["setup"][0])
    assert {x["from_ms"] for x in lv} == {D.day_start()}
    ny = lambda t: datetime.fromtimestamp(t / 1000, ZoneInfo("America/New_York"))  # noqa: E731
    a, b = (int(datetime(2026, 6, d, 17 if d == 19 else 18, tzinfo=ZoneInfo("America/New_York")).timestamp() * 1000) for d in (14, 19))
    assert ny(D.day_start()).strftime("%a %H:%M") == "Sun 18:00" and lv[0]["price"] == max(f[t][1] for t in range(a, b, MIN) if t in f and ny(t).hour != 17)


def test_a_big_candle_that_holds_the_market_for_a_week_is_still_known():
    f = {t: c for t, c in made("mcx_crude", 24).items()}
    big = sorted(f)[870 * 10]
    f = {t: (c if t < big else (5000, 5001, 4999, 5000)) for t, c in f.items()}
    f[big] = (5000, 5100, 4900, 5000)
    after = [t for t in sorted(f) if t >= big + 6 * DAY]
    f[after[600]] = (5000, 5050, 5000, 5000)  # past the quiet candles, still inside the big one
    ir = rule("mcx_crude", "candle_shape", {"tf": "15m", "what": "inside_break", "where": "anywhere"})
    assert [x for x in ir_eval.past_ir(ir, f)["setups"] if x["conf_ms"] > big + 15 * MIN] == []


@pytest.mark.parametrize("valid,most", [(1, 1), (2, 1), (2, 3)])
def test_an_order_that_never_fills_does_not_use_up_the_day(valid, most):
    f = made("xau", 30)
    ir = rule("xau", "candle_shape", {"tf": "15m", "what": "strong", "where": "anywhere"}, {"type": "stop", "at": "signal_candle", "offset_pts": OFF, "valid_bars": valid}, most)
    got = ir_eval.past_ir(ir, f)["setups"]
    rows = [(t, *c) for t in range(min(f), max(f), 15 * MIN) if (c := ir_eval.candle(f, t, 15, "market")) and ir_eval.candle_kept(f, t, 15, "market")]
    starts: dict = {}
    for e in candles.candle_events(rows, "strong"):
        t = rows[e["i"]][0] + 15 * MIN
        x = datetime.fromtimestamp(t / 1000, ZoneInfo("Europe/London"))
        if x.weekday() < 5:
            starts.setdefault(x.date(), []).append((t, e["side"], rows[e["i"]]))
    ends, want, lapsed = {x["conf_ms"]: x["exit_ms"] for x in got}, [], 0
    for _, day in sorted(starts.items()):
        free, n = 0, 0
        for t, side, c in day:
            if t < free or n >= most:
                continue
            y = c[2] + OFF if side == 1 else c[3] - OFF
            if any(m in f and ((f[m][1] >= y) if side == 1 else (f[m][2] <= y)) for m in range(t, t + valid * 15 * MIN, MIN)):
                want.append(t)
                free, n = ends.get(t, t) + 1, n + 1
            else:
                free, lapsed = t + valid * 15 * MIN, lapsed + 1
    assert lapsed >= 5 and [x["conf_ms"] for x in got if x["conf_ms"] > rows[1][0]] == want
    late = [x for x in got if x["conf_ms"] != starts[datetime.fromtimestamp(x["conf_ms"] / 1000, ZoneInfo("Europe/London")).date()][0][0]]
    assert (late or most == 1) and all(ir_eval.story(ir, f, x["conf_ms"]) is not None for x in late[:3])


@pytest.mark.parametrize("valid", [1, 2, 3])
def test_a_start_is_passed_over_only_while_an_order_still_waits(valid, monkeypatch):
    """One order at a time: every 15M candle here closes across the average, and no order can fill."""
    lo = int(datetime(2026, 6, 1, tzinfo=ZoneInfo("UTC")).timestamp() * 1000)
    f = {t: ((p := 4000 + 5 * (-1) ** (t // (15 * MIN))), p + 1, p - 1, p) for t in range(lo, lo + 4 * DAY, MIN)}
    calls, real = [], ir_eval.trade
    monkeypatch.setattr(ir_eval, "trade", lambda D: (calls.append(D.t), real(D))[1])
    ir = rule("xau", "ema", {"tf": "15m", "period": 3, "condition": "cross_with_direction"}, {"type": "stop", "at": "signal_candle", "offset_pts": 1000, "valid_bars": valid})
    assert ir_eval.past_ir(ir, f)["setups"] == []
    day = [t for t in calls if date(2026, 6, 3) == datetime.fromtimestamp(t / 1000, ZoneInfo("Europe/London")).date()]
    until = day[0] + 22 * 60 * MIN  # 00:00 to the 22:00 London break; nothing ends the day early (it stopped after 49 orders)
    assert len(day) >= 22 * 4 // valid and {b - a for a, b in zip(day, day[1:]) if b <= until} == {valid * 15 * MIN}


def test_the_closing_auction_is_no_part_of_nses_last_candle():
    f = made("nifty", 3)
    end = max(t for t in f if datetime.fromtimestamp(t / 1000, IST).date() == date(2026, 6, 1)) + MIN
    close = f[end - MIN][3]
    f |= {t: (9000, 9001, 8999, 9000) for t in range(end, end + 10 * MIN, MIN)}
    first = end - OPEN["nifty"][1] * MIN
    for tf, t in ((60, end - 15 * MIN), (240, first + 240 * MIN), (1440, first)):
        assert ir_eval.candle(f, t, tf, "nse")[3] == close


def test_india_reads_far_enough_back_over_closed_days():
    f = made("nifty", 40)
    gone = {date(2026, 6, 22), date(2026, 6, 24), date(2026, 6, 25)}
    st = features.Store({t: c for t, c in f.items() if datetime.fromtimestamp(t / 1000, IST).date() not in gone})
    ir_eval.past_ir(rule("nifty", "level", {"tf": "15m", "what": "break", "items": ["lvl:prev_day"], "confirm": "first"}), st.f, store=st)
    assert "2026-06-26" not in st.short_ema[(15, 14, "atr")]


def test_the_2026_auction_break_is_no_part_of_an_nse_candle():
    day = int(datetime(2026, 12, 1, tzinfo=IST).timestamp() * 1000)
    at = day + (15 * 60 + 15) * MIN
    f = {at + k * MIN: (100, 101, 99, 100 + k / 100) for k in range(15)}
    f |= {at + k * MIN: (500, 501, 499, 500) for k in range(5)}
    assert ir_eval.candle(f, at, 60, "nse") == (100, 101, 99, 100.14)
    assert ir_eval.candle(f, at, 5, "nse") is None
    gone = {t: c for t, c in f.items() if t not in (at + 13 * MIN, at + 14 * MIN)}
    assert ir_eval.candle(gone, at, 60, "nse") is None  # 8 of the 9 minutes it needs
    later = {t + 6 * 1440 * MIN: c for t, c in f.items()}
    assert ir_eval.candle(later, at + 6 * 1440 * MIN, 60, "nse")[0] == 500
