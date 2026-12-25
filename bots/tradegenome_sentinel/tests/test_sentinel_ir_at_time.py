"""The clock start (block at_time; owner 25 Dec 2026: "proper testing", the Start step's "At a time"): the right minute, price
and stop size on every market, at the open, on a Monday, with minutes missing, over a clock change and into the next day."""
from __future__ import annotations

import math
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel.strategies import ir_eval

IST, LONDON = ZoneInfo("Asia/Kolkata"), ZoneInfo("Europe/London")
MIN = 60_000


def minutes(first: date, days: int, tz: ZoneInfo, open_: str = "00:00", close: str = "24:00", weekend: bool = False) -> dict:
    """1M candles of a slow wave, 4 points high each, only while the market is open."""
    out, h = {}, lambda s: int(s[:2]) * 60 + int(s[3:])
    for n in range(days):
        d = first + timedelta(days=n)
        if d.weekday() > 4 and not weekend:
            continue
        for k in range(h(open_), h(close)):
            t = int(datetime(d.year, d.month, d.day, k // 60, k % 60, tzinfo=tz).timestamp() * 1000)
            p = 25_000 + 40 * math.sin(t / MIN / 90)
            out[t] = (p, p + 2, p - 2, p + 1)
    return out


def rule(at: str, market="nifty", tz="Asia/Kolkata", tf="15m", stop=None, **more) -> dict:
    return {"ir_version": 1, "vocabulary_version": 1, "key": "t", "name": "T", "market": market, "tf": tf, "tz": tz,
            "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "long", "direction_from": None,
            "setup": [{"id": "t", "block": "at_time", "window": {"from": at, "to": "23:59"}, "params": {"after_min": 0, "tf": tf}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": stop or {"at": "atr", "atr_mult": 1.5, "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 2}}, "manage": [], "exit": [], **more}


def ms(d: date, hhmm: str, tz=IST) -> int:
    return int(datetime(d.year, d.month, d.day, int(hhmm[:2]), int(hhmm[3:]), tzinfo=tz).timestamp() * 1000)


NSE = minutes(date(2026, 11, 2), 35, IST, "09:15", "15:30")
MCX = minutes(date(2026, 11, 2), 35, IST, "09:00", "23:30")
MONDAY = date(2026, 11, 30)


@pytest.mark.parametrize("f,market,at", [(NSE, "nifty", "09:15"), (NSE, "nifty", "09:16"), (NSE, "nifty", "09:20"), (NSE, "nifty", "09:25"),
                                         (NSE, "nifty", "10:07"), (NSE, "nifty", "15:29"), (MCX, "mcx_crude", "09:00"), (MCX, "mcx_crude", "09:05"), (MCX, "mcx_crude", "23:29")])
def test_every_open_day_starts_at_that_minute_at_its_opening_price(f, market, at):
    for n in range(5):
        d = MONDAY + timedelta(days=n)
        (x,) = ir_eval.run_day(f, d, rule(at, market))
        assert x["entry_ms"] == x["conf_ms"] == ms(d, at) and float(x["entry"]) == pytest.approx(f[ms(d, at)][0], abs=1e-4)


@pytest.mark.parametrize("at", ["09:15", "09:16", "09:20", "09:25"])
def test_near_the_open_the_atr_stop_is_still_measured_on_the_rules_candles(at):
    last = ir_eval.atr(NSE, ms(MONDAY, "00:00"), 15, IST, 14, "nse")  # Friday's last 15M ATR, also on a Monday
    (x,) = ir_eval.run_day(NSE, MONDAY, rule(at))
    assert last and float(x["entry"]) - float(x["stop"]) == pytest.approx(1.5 * last, abs=0.001)
    assert last > 1.5 * ir_eval.atr(NSE, ms(MONDAY, "09:20"), 1, IST)


def test_a_missing_minute_does_not_lose_the_day_and_a_shut_market_never_trades():
    gone = {t: c for t, c in NSE.items() if t not in (ms(MONDAY, "11:59"), ms(MONDAY, "12:00"))}
    (x,) = ir_eval.run_day(gone, MONDAY, rule("12:00"))
    assert x["conf_ms"] == ms(MONDAY, "12:00") and x["entry_ms"] == ms(MONDAY, "12:01")
    assert not ir_eval.run_day(NSE, MONDAY, rule("15:30")) and not ir_eval.run_day(NSE, MONDAY, rule("08:00"))
    holiday = {t: c for t, c in NSE.items() if not ms(MONDAY, "00:00") <= t < ms(MONDAY, "23:59")}
    assert not ir_eval.run_day(holiday, MONDAY, rule("09:20"))


def test_a_city_time_follows_its_clock_change():
    f = minutes(date(2026, 10, 12), 20, ZoneInfo("UTC"), weekend=True)
    for d, utc in ((date(2026, 10, 23), 7), (date(2026, 10, 26), 8)):  # London leaves summer time on 25 Oct 2026
        (x,) = ir_eval.run_day(f, d, rule("08:00", "xau", "Europe/London"))
        assert datetime.fromtimestamp(x["entry_ms"] / 1000, ZoneInfo("UTC")).hour == utc
    (x,) = ir_eval.run_day(f, date(2026, 10, 26), rule("23:59", "xau", "Europe/London"))
    assert x["entry_ms"] == ms(date(2026, 10, 26), "23:59", LONDON)


@pytest.mark.parametrize("d,out", [(date(2026, 12, 1), date(2026, 12, 2)), (date(2026, 11, 27), date(2026, 11, 30))])
def test_an_exit_time_already_passed_is_the_next_trading_days(d, out):
    r = rule("15:20", stop={"at": "points", "points": 5000}, exit=[{"block": "time_exit", "params": {"at": "15:15"}}])
    (x,) = ir_eval.run_day(NSE, d, r)
    assert x["exit_kind"] == "time" and x["exit_ms"] - MIN == ms(out, "15:15")


def test_the_story_says_the_time_and_marks_no_range():
    (x,) = ir_eval.run_day(NSE, MONDAY, rule("09:20"))
    st = ir_eval.story(rule("09:20"), NSE, x["conf_ms"])
    assert st["tf"] == "15M" and st["steps"][0]["text"] == "09:20 IST"
    assert not st["boxes"] and not [ln for ln in st["lines"] if "time" in str(ln.get("label", "")).lower()]
