"""Report periods on the Strategies page (strategies/periods.py, owner 5 Dec 2026): the market's own trading day
(CoinDCX 05:30 IST, NSE 15:30 IST), yesterday / this week / last week / this month / last month / custom, and the period
view cut from the same rows as the full page. No network, no database."""
from datetime import UTC, date, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.strategies import periods, tracker

IST = timedelta(hours=5, minutes=30)


def ms(y, mo, d, h, mi):  # an IST clock time → epoch ms
    return int((datetime(y, mo, d, h, mi) - IST).replace(tzinfo=UTC).timestamp() * 1000)


def test_day_end_comes_from_the_venue_contract():
    assert periods.day_end("xau") == "05:30" and periods.day_end("cl") == "05:30" and periods.day_end("nifty") == "15:30"


def test_coindcx_day_runs_0530_to_0530_so_a_night_trade_belongs_to_the_evening_before():
    assert periods.trading_day(ms(2026, 12, 5, 1, 6), "xau") == date(2026, 12, 4)
    assert periods.trading_day(ms(2026, 12, 5, 5, 29), "xau") == date(2026, 12, 4)
    assert periods.trading_day(ms(2026, 12, 5, 5, 30), "xau") == date(2026, 12, 5)
    assert periods.day_start_ms(date(2026, 12, 4), "xau") == ms(2026, 12, 4, 5, 30)


def test_nse_day_ends_1530():
    assert periods.trading_day(ms(2026, 12, 4, 15, 29), "nifty") == date(2026, 12, 4)
    assert periods.trading_day(ms(2026, 12, 4, 15, 30), "nifty") == date(2026, 12, 5)
    assert periods.trading_day(ms(2026, 12, 4, 9, 15), "nifty") == date(2026, 12, 4)
    assert periods.day_start_ms(date(2026, 12, 4), "nifty") == ms(2026, 12, 3, 15, 30)


def at(y, mo, d, h, mi):
    return datetime.fromtimestamp(ms(y, mo, d, h, mi) / 1000, UTC)


def test_named_periods():
    now = at(2026, 12, 5, 11, 0)  # Saturday 11:00 IST → trading day Sat 5 Dec
    r = lambda k: (lambda p: (p.first, p.last))(periods.resolve(k, "xau", now))  # noqa: E731
    assert r("today") == (date(2026, 12, 5), date(2026, 12, 5))
    assert r("yesterday") == (date(2026, 12, 4), date(2026, 12, 4))
    assert r("this-week") == (date(2026, 11, 30), date(2026, 12, 5))
    assert r("last-week") == (date(2026, 11, 23), date(2026, 11, 29))
    assert r("this-month") == (date(2026, 12, 1), date(2026, 12, 5))
    assert r("last-month") == (date(2026, 11, 1), date(2026, 11, 30))
    y = periods.resolve("yesterday", "xau", now)
    assert (y.from_ms, y.to_ms) == (ms(2026, 12, 4, 5, 30), ms(2026, 12, 5, 5, 30)) and y.holds(ms(2026, 12, 5, 1, 6))
    assert periods.resolve("yesterday", "xau", at(2026, 12, 7, 10, 0)).first == date(2026, 12, 4)  # Monday → Friday
    assert periods.resolve("yesterday", "xau", at(2026, 12, 8, 3, 0)).first == date(2026, 12, 4)  # Tue 03:00 is still Monday's day


def test_custom_period_and_errors():
    p = periods.resolve("custom", "xau", at(2026, 12, 5, 11, 0), "2026-12-03", "2026-12-01")
    assert (p.first, p.last, p.label) == (date(2026, 12, 1), date(2026, 12, 3), "01 Dec – 03 Dec 2026")
    assert periods.resolve("custom", "xau", at(2026, 12, 5, 11, 0), "2026-12-04").label == "04 Dec 2026"
    with pytest.raises(ValueError):
        periods.resolve("custom", "xau", at(2026, 12, 5, 11, 0), "4 Dec")
    with pytest.raises(ValueError):
        periods.resolve("fortnight", "xau", at(2026, 12, 5, 11, 0))


def row(t, status, pts, risk="10", side="short"):
    return {"side": side, "entry_ms": t, "exit_ms": t + 600_000, "status": status, "net_pts": pts, "risk_pts": risk,
            "skipped": False, "entry": "100", "exit": "90" if status == "win" else "110", "stop": "110", "target": "90"}


def test_period_view_cuts_the_same_rows_and_compares_with_the_backtest():
    fri, thu = ms(2026, 12, 4, 12, 0), ms(2026, 12, 3, 12, 0)
    night = ms(2026, 12, 5, 1, 6)  # belongs to Friday
    rows = [row(thu, "win", "9.9"), row(fri, "loss", "-10.1"), row(night, "loss", "-10.1")]
    raw = {"rows": rows, "all_rows": tracker.taken(rows), "bt": [], "since": ms(2026, 11, 1, 0, 0), "after": 0, "lots": Decimal("0.40"),
           "dp": 2, "fee": None, "ctx": {"market": "xau"}, "base_stats": {"avg_pts": 0.84, "sd_pts": 13.0}, "real": None}
    st = {"id": "x", "engine": "ema5", "conditions": []}
    per = periods.resolve("yesterday", "xau", at(2026, 12, 5, 11, 0))
    v = tracker.period_view(st, "xau", {"baseline": None, "real": None}, raw, per)
    s = v["stats"]
    assert s["trades"] == 2 and s["wins"] == 0 and s["total_r"] == -2.02 and s["net_usd"] == -8.08
    assert v["early"] and list(v["by_day"]) == ["2026-12-04"] and v["setup_ms"] == [fri, night]
    e = v["expected"]
    assert e["trades"] == 2 and e["mid_pts"] == 1.68 and e["low_pts"] == -34.35 and e["where"] == "within"
    assert [r["session"] for r in v["sessions"]["rows"]] and sum(r["paper"]["trades"] for r in v["sessions"]["rows"]) == 2
    assert tracker.period_view(st, "xau", {}, None, per)["error"]
