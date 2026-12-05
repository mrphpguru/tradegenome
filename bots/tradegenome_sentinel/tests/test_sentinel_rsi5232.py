"""RSI 52/32 NIFTY options (104_RSI_5232_NIFTY.md): the rule (alerts/rsi5232.py) and the live paper step
(alerts/rsi5232_live.py) on fakes."""
from __future__ import annotations

from datetime import UTC, date, datetime, timedelta

import pytest

from bots.tradegenome_sentinel.alerts import rsi5232 as R
from bots.tradegenome_sentinel.alerts import rsi5232_live as L
from bots.tradegenome_sentinel.data.nse_calendar import NseCalendar

CAL = NseCalendar({})  # weekdays 09:15–15:30 (config/sessions.json), no holiday rows
EXPIRIES = [date(2026, 12, 29), date(2027, 1, 5), date(2027, 1, 25), date(2027, 2, 23), date(2027, 3, 30),
            date(2027, 6, 29), date(2027, 9, 28)]


def ist_ms(y, mo, d, h, mi):
    return int((datetime(y, mo, d, h, mi, tzinfo=UTC) - R.IST).timestamp() * 1000)


# ---- the rule -------------------------------------------------------------------------------------------------------

def test_rsi_is_wilder():
    closes = [44.34, 44.09, 44.15, 43.61, 44.33, 44.83, 45.10, 45.42, 45.84, 46.08, 45.89, 46.03, 45.61, 46.28, 46.28]
    r = R.rsi(closes)
    up = dn = None
    for a, b in zip(closes, closes[1:]):
        u, w = max(b - a, 0), max(a - b, 0)
        up = u if up is None else up + (u - up) / 14
        dn = w if dn is None else dn + (w - dn) / 14
    assert r[-1] == pytest.approx(100 - 100 / (1 + up / dn))


def test_hourly_candles_follow_the_nse_buckets_and_take_the_last_minute_present():
    day = (2026, 12, 4)
    m = {ist_ms(*day, 9, 15) + i * 60_000: (100.0 + i,) for i in range(375)}  # 09:15 … 15:29
    del m[ist_ms(*day, 15, 29)]  # the auction minute is missing
    bars = R.hourly(m, CAL)
    assert [R.hm(b["close_ms"]) for b in bars] == ["10:15", "11:15", "12:15", "13:15", "14:15", "15:15", "15:30"]
    assert bars[0]["close"] == 159.0 and bars[-1]["close"] == 100.0 + 373 and not bars[-1]["complete"]
    assert R.final(bars, ist_ms(*day, 15, 32)) == bars[:-1]  # the short last candle waits for its minute …
    assert R.final(bars, ist_ms(*day, 15, 41)) == bars  # … or 10 minutes


def test_stop_and_reverse_signals():
    closes = [100 + i for i in range(120)] + [220 - 3 * i for i in range(60)] + [40 + 2 * i for i in range(60)]
    bars = [{"close_ms": i * R.HOUR_MS, "close": float(c)} for i, c in enumerate(closes)]
    sig = R.signals(bars)
    assert [s["side"] for s in sig] == ["PE", "CE", "PE"]
    assert all((s["rsi"] > 52) == (s["side"] == "PE") for s in sig)


def test_expiries_and_the_roll():
    assert R.quarterly_after(EXPIRIES, date(2026, 12, 7)) == date(2027, 3, 30)  # Dec → Mar
    assert R.quarterly_after(EXPIRIES, date(2027, 3, 5)) == date(2027, 6, 29)  # Mar → Jun (owner: "if march then june")
    assert R.hedge_expiry(EXPIRIES, date(2026, 12, 7), False) == date(2026, 12, 29)
    assert R.hedge_expiry(EXPIRIES, date(2026, 12, 18), True) == date(2027, 1, 25)  # the monthly, not the 5 Jan weekly
    assert R.roll_day(date(2027, 4, 2), CAL) == date(2027, 4, 19)  # 18 Apr 2027 is a Sunday
    assert R.roll_ms(date(2026, 12, 2), CAL) == ist_ms(2026, 12, 18, 15, 15)


def _chain(f, t, vol, strikes):
    out = {}
    for k in strikes:
        out[k] = {typ: {"bid": round(R.b76(f, k, t, vol, typ == "CE") - 1, 2), "ask": round(R.b76(f, k, t, vol, typ == "CE") + 1, 2),
                        "ltp": round(R.b76(f, k, t, vol, typ == "CE"), 2), "token": f"{int(k)}{typ}"} for typ in ("CE", "PE")}
    return out


def test_the_strike_is_the_delta_nearest_030():
    t = 110 / 365
    ch = _chain(26000.0, t, 0.14, [float(k) for k in range(21000, 31001, 500)])
    for typ in ("PE", "CE"):
        pick = R.choose(ch, 25900.0, typ, t)
        want = min((k for k in ch if (k < 25900 if typ == "PE" else k > 25900)),
                   key=lambda k: abs(abs(R.delta(26000.0, k, t, 0.14, typ == "CE")) - 0.30))
        assert pick["strike"] == want and pick["forward"] == pytest.approx(26000.0, abs=1)
        assert pick["delta"] == pytest.approx(0.30, abs=0.06)


def test_paper_fills_cross_the_spread_and_charge_nse_costs():
    q = {"bid": 300.0, "ask": 304.0, "ltp": 302.0}
    lg = R.leg("sold", "PE", date(2027, 3, 30), 25500.0, "t", ist_ms(2026, 12, 7, 10, 15), q)
    assert lg["open_px"] == 300.0 and lg["open_how"] == "bid"
    c = R.close_leg(lg, ist_ms(2026, 12, 9, 10, 15), {"bid": 250.0, "ask": 252.0, "ltp": 251}, "signal")
    assert c["close_px"] == 252.0 and c["gross_pts"] == 48.0 and 0 < c["cost_pts"] < 3
    assert c["net_pts"] == round(48.0 - c["cost_pts"], 2)
    assert R.fill({"bid": None, "ask": None, "ltp": 99.5}, True) == (99.5, "ltp")


# ---- the live step on fakes -----------------------------------------------------------------------------------------

class FakeIo:
    def __init__(self, bars):
        self.bars, self.cal, self.price = bars, CAL, 1.0
        self.fail = False

    def hourly(self, since_ms):
        return self.bars

    def expiries(self, today):
        return EXPIRIES

    def chain(self, expiry, strikes, typs):
        if self.fail:
            return {}
        t = R.years(self.now_ms, expiry)
        return {k: v for k, v in _chain(26000.0, t, 0.14, strikes).items() if k in strikes}


def _bars(sides_at: list[tuple[int, str]], end_ms: int, n: int = 300) -> list[dict]:
    """Hourly candles ending at end_ms whose closes make the given sides (a long rise = PE, a fall = CE)."""
    closes, c = [], 25700.0
    for i in range(n):
        side = next((s for at, s in reversed(sides_at) if i >= at), "PE")
        c += 1.0 if side == "PE" else -3.0
        closes.append(c)
    return [{"open_ms": end_ms - (n - i) * R.HOUR_MS, "close_ms": end_ms - (n - 1 - i) * R.HOUR_MS, "last_ms": 0,
             "complete": True, "close": v} for i, v in enumerate(closes)]


def test_paper_joins_the_running_side_then_flips_on_the_next_signal():
    now = ist_ms(2026, 12, 7, 10, 16)
    io = FakeIo(_bars([(0, "PE")], ist_ms(2026, 12, 7, 10, 15)))
    io.now_ms = now
    st: dict = {}
    ev = L.step(st, io, now)
    assert [e["event"] for e in ev] == ["join"] and st["pos"]["side"] == "PE" and st["pos"]["joined"]
    sold, hedge = st["pos"]["legs"]
    assert (sold["role"], sold["expiry"], sold["strike"] % 500) == ("sold", "2027-03-30", 0)
    assert (hedge["expiry"], hedge["strike"]) == ("2026-12-29", sold["strike"] - 500)
    assert sold["open_how"] == "bid" and hedge["open_how"] == "ask"
    # a fall later: RSI < 32 → close the PE, sell a CE
    later = ist_ms(2026, 12, 8, 13, 16)
    io.bars = _bars([(0, "PE"), (270, "CE")], ist_ms(2026, 12, 8, 13, 15))
    io.now_ms = later
    ev = L.step(st, io, later)
    assert [e["event"] for e in ev] == ["result", "open"]
    assert st["trades"][-1]["side"] == "PE" and st["pos"]["side"] == "CE" and not st["pos"]["joined"]
    assert len(st["trades"][-1]["legs"]) == 2 and st["trades"][-1]["net_pts"] is not None


def test_nothing_is_done_outside_trading_hours_and_missing_prices_wait():
    sat = ist_ms(2026, 12, 5, 11, 0)
    io = FakeIo(_bars([(0, "PE")], ist_ms(2026, 12, 4, 15, 30)))
    io.now_ms = sat
    st: dict = {}
    assert L.step(st, io, sat) == [] and st["pending"]["what"] == "join"
    mon = ist_ms(2026, 12, 7, 9, 20)
    io.now_ms, io.fail = mon, True
    ev = L.step(st, io, mon)
    assert [e["event"] for e in ev] == ["no_price"] and st["pending"]["what"] == "join"
    assert L.step(st, io, mon + 60_000) == []  # told once
    io.fail = False
    assert [e["event"] for e in L.step(st, io, mon + 120_000)] == ["join"]


def test_the_hedge_rolls_on_the_18th_at_1515():
    io = FakeIo(_bars([(0, "PE")], ist_ms(2026, 12, 7, 10, 15)))
    io.now_ms = ist_ms(2026, 12, 7, 10, 16)
    st: dict = {}
    L.step(st, io, io.now_ms)
    before = ist_ms(2026, 12, 18, 15, 10)
    io.now_ms = before
    assert L.step(st, io, before) == []
    at = ist_ms(2026, 12, 18, 15, 16)
    io.now_ms = at
    ev = L.step(st, io, at)
    assert [e["event"] for e in ev] == ["hedge_roll"]
    assert st["pos"]["legs"][1]["expiry"] == "2027-01-25" and st["pos"]["legs"][0]["expiry"] == "2027-03-30"
    assert st["pos"]["closed"][0]["why"] == "hedge_roll" and st["rolled"] == ["2026-12"]
    assert L.step(st, io, at + 60_000) == []  # once a month


def test_the_alert_loop_fires_one_card_per_position(monkeypatch, tmp_path):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    from bots.tradegenome_sentinel.alerts import store
    fired = []
    monkeypatch.setattr(loop, "fire", lambda m, kind, title, text, url, root, **kw: fired.append((kind, kw)) or {})
    m = store.MARKETS["nifty"]
    io = FakeIo(_bars([(0, "PE")], ist_ms(2026, 12, 7, 10, 15)))
    io.now_ms = ist_ms(2026, 12, 7, 10, 16)
    state: dict = {}
    loop.pass_rsi5232(m, state, {}, datetime.fromtimestamp(io.now_ms / 1000, UTC), tmp_path, io=io)
    kind, kw = fired[-1]
    assert kind == "rsi5232" and kw["event"] == "ready" and kw["card"]["ready"]
    assert kw["card"]["id"] == f"rsi5232|{state['rsi5232']['pos']['key']}" and kw["where"]["tf"] == "1H"
    io.bars = _bars([(0, "PE"), (270, "CE")], ist_ms(2026, 12, 8, 13, 15))
    io.now_ms = ist_ms(2026, 12, 8, 13, 16)
    loop.pass_rsi5232(m, state, {}, datetime.fromtimestamp(io.now_ms / 1000, UTC), tmp_path, io=io)
    events = [(kw["event"], kw["card"]["step"], kw["card"].get("end")) for _, kw in fired[1:]]
    assert events == [("result", "Result", "done"), ("ready", "Paper position opened", None)]
    assert fired[1][1]["card"]["id"] == fired[0][1]["card"]["id"]  # the result lands on the PE position's card


def test_the_strategies_page_reads_the_paper_record_in_rupees():
    from bots.tradegenome_sentinel.strategies import tracker
    st = tracker.find("rsi-5232-nifty")
    assert st["engine"] == "rsi5232" and st["markets"]["nifty"]["status"] == "live"
    base = tracker.baseline(st, "nifty")
    assert base["stats"]["trades"] == 173 and base["stats"]["net_pts"] == 575.27
    rows = [tracker.rsi5232_row({"side": "PE", "since_ms": 1, "until_ms": 2, "net_pts": 40.5}),
            tracker.rsi5232_row({"side": "CE", "since_ms": 3, "until_ms": 4, "net_pts": -10.0}),
            tracker.rsi5232_row({"side": "PE", "since_ms": 5, "net_pts": None, "joined": True})]
    out = tracker._rsi5232_detail(st, "nifty", {"now_ms": 7 * 86_400_000}, base, rows)
    p = out["paper"]["stats"]
    assert (p["trades"], p["wins"], p["net_pts"], p["net_usd"]) == (2, 1, 30.5, 1982.5)  # ₹ for 65 = 1 lot
    assert out["units"]["cur"] == "₹" and out["paper"]["open"] == 1 and out["paper"]["joined"] == 1
