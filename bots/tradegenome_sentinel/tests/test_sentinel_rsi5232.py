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
    fired[:] = [f for f in fired if "v0.2" not in f[1].get("card", {}).get("id", "")]  # 0.1's cards (0.2 runs beside it)
    kind, kw = fired[-1]
    assert kind == "rsi5232" and kw["event"] == "ready" and kw["card"]["ready"]
    assert kw["card"]["id"] == f"rsi5232|{state['rsi5232']['pos']['key']}" and kw["where"]["tf"] == "1H"
    io.bars = _bars([(0, "PE"), (270, "CE")], ist_ms(2026, 12, 8, 13, 15))
    io.now_ms = ist_ms(2026, 12, 8, 13, 16)
    loop.pass_rsi5232(m, state, {}, datetime.fromtimestamp(io.now_ms / 1000, UTC), tmp_path, io=io)
    fired[:] = [f for f in fired if "v0.2" not in f[1].get("card", {}).get("id", "")]
    events = [(kw["event"], kw["card"]["step"], kw["card"].get("end")) for _, kw in fired[1:]]
    assert events == [("result", "Result", "done"), ("ready", "Paper position opened", None)]
    assert fired[1][1]["card"]["id"] == fired[0][1]["card"]["id"]  # the result lands on the PE position's card


def test_the_strategies_page_reads_the_paper_record_in_rupees():
    from bots.tradegenome_sentinel.strategies import tracker
    st = tracker.find("rsi-5232-nifty")
    assert st["engine"] == "rsi5232" and st["markets"]["nifty"]["status"] == "live"
    base = tracker.baseline(st, "nifty")
    assert base["stats"]["trades"] == 173 and base["stats"]["net_pts"] == 685.17  # today's Kotak charges (was 575.27)
    assert base["charges"] == "nse-opt-charges-2026-12-06"
    rows = [tracker.rsi5232_row({"side": "PE", "since_ms": 1, "until_ms": 2, "net_pts": 40.5}),
            tracker.rsi5232_row({"side": "CE", "since_ms": 3, "until_ms": 4, "net_pts": -10.0}),
            tracker.rsi5232_row({"side": "PE", "since_ms": 5, "net_pts": None, "joined": True})]
    out = tracker._rsi5232_detail(st, "nifty", {"now_ms": 7 * 86_400_000}, base, rows)
    p = out["paper"]["stats"]
    assert (p["trades"], p["wins"], p["net_pts"], p["net_usd"]) == (2, 1, 30.5, 1982.5)  # ₹ for 65 = 1 lot
    assert out["units"]["cur"] == "₹" and out["paper"]["open"] == 1 and out["paper"]["joined"] == 1


# ---- the trade's story (doc 104 §3, doc 102; mockups/104_rsi5232_trade_story_mockup.html) -----------------------------

def _minutes_with_signals(first: date, last: date, up_bar: tuple, down_bar: tuple) -> dict:
    """NIFTY minutes on CAL's sessions whose hourly closes step ±1 (RSI ~50), +40 on `up_bar` (RSI > 52: sell a PE)
    and −200 on `down_bar` (RSI < 32: sell a CE). Each bar = (date, hour, minute) of its opening."""
    m, px, d, k = {}, 23_000.0, first, 0
    while d <= last:
        if d.weekday() < 5:
            for h, mi in ((9, 15), (10, 15), (11, 15), (12, 15), (13, 15), (14, 15), (15, 15)):
                k += 1
                step = 40.0 if (d, h, mi) == up_bar else -200.0 if (d, h, mi) == down_bar else (1.0 if k % 2 else -1.0)
                o, px = px, px + step
                n = 15 if (h, mi) == (15, 15) else 60
                for i in range(n):
                    t = ist_ms(d.year, d.month, d.day, h, mi + i) if mi + i < 60 else ist_ms(d.year, d.month, d.day, h + 1, mi + i - 60)
                    m[t] = (o, max(o, px) + 2, min(o, px) - 2, px)
        d += timedelta(days=1)
    return m


def _story149():
    from bots.tradegenome_sentinel.strategies import tracker
    rows = tracker.rsi5232_backtest_rows("nifty")[149]
    trade = {"source": "backtest", "n": 149, "side": rows[0]["side"], "legs": R.backtest_legs(rows)}
    bars = R.hourly(_minutes_with_signals(date(2026, 2, 16), date(2026, 3, 20), (date(2026, 3, 17), 13, 15),
                                          (date(2026, 3, 19), 14, 15)), CAL)
    daily = {"2026-03-18": {"2026-06-30|23000|PE": 426.40, "2026-03-30|22500|PE": 61.05, "2026-04-28|22500|PE": 216.75}}
    return rows, R.story(trade, bars, daily)


def test_the_story_of_backtest_trade_149_equals_the_backtest_file():
    """Parity (owner 6 Dec 2026): the story's prices and result are the research CSV's, to the paisa."""
    rows, st = _story149()
    # prices and gross points = the CSV to the paisa; costs = today's charges (config/option_charges.json) + slippage
    assert round(sum(float(r["gross"]) for r in rows), 2) == -53.25 and st["legs"]["total"]["pts"] == "−53.25"
    assert st["net_pts"] == -62.68 and st["net_inr"] == -4074.2  # the CSV's old charges gave −63.27
    legs = {(x["name"], x["open"], x["close"], x["pts"], x["cost"]) for x in st["legs"]["rows"]}
    assert legs == {("23,000 put · 30 Jun", "17 Mar 498.30", "19 Mar 724.60", "−226.30", "5.64"),
                    ("22,500 put · 30 Mar", "17 Mar 94.40", "18 Mar 61.05", "−33.35", "1.52"),
                    ("22,500 put · 28 Apr", "18 Mar 216.75", "19 Mar 423.15", "+206.40", "2.27")}
    assert st["legs"]["total"]["inr"] == "−₹4,074.20" and st["legs"]["total"]["cost"] == "9.43"
    assert [r["value"] for r in st["result"]] == ["−₹4,074", "−₹15,076", "+₹11,002"]
    money = st["charts"][0]["series"]
    assert [p[2] for p in money[0]["points"]] == [0, 2506, -4074] and [p[2] for p in money[1]["points"]] == [0, 4674, -15076]


def test_the_story_tells_the_trade_in_order_on_its_candles():
    """Doc 102 §3 contract: numbered steps with a candle and a price each, phases in order, every strike a segment from
    its opening candle to its closing one, an ended story ends; plain words with the day and time."""
    _, st = _story149()
    s = st["steps"]
    assert [x["step"] for x in s] == ["Signal", "Opened", "Rolled", "Exit signal · closed", "What next"]  # owner 6 Dec: ends at the exit signal
    assert [x["phase"] for x in s] == ["setup", "entered", "entered", "ended", "ended"] and st["phases"] == list(R.STORY_PHASES)
    assert [x["n"] for x in s] == [1, 2, 3, 4, 5] and all(x["at"] and x["price"] for x in s[:-1])
    assert s[-1]["price"] is None and s[-1]["at"] == s[-2]["at"]  # "What next": on the exit candle, no second mark
    assert [x["when"] for x in s] == ["Tue 17 Mar · 2:15 PM", "Tue 17 Mar · 3:30 PM", "Wed 18 Mar · 3:30 PM", "Thu 19 Mar · 3:15 PM",
                                      "Thu 19 Mar · 3:15 PM"]
    assert [x["ring"] for x in s] == [False, True, True, True, False]  # the phone rings for actions and the result only
    assert "We SOLD a 23,000 June put for ₹498.30" in s[1]["text"] and "BOUGHT a cheaper 22,500 March put for ₹94.40" in s[1]["text"]
    assert "the insurance rolled: we sold the March one at ₹61.05 and bought the 22,500 April put at ₹216.75" in s[2]["text"]
    assert "Result −62.68 pts × 65 = −₹4,074 after charges; without the insurance −₹15,076." in s[3]["text"]
    assert "Backtest prices: NSE's 3:30 PM close that day" in s[3]["text"] and "Exit signal: the strength meter closed at" in s[3]["text"]
    assert all(ln["points"][0][0] and ln["points"][1][0] and ln["points"][0][0] < ln["points"][1][0] for ln in st["lines"])
    assert {c["kind"] for c in st["candles"]} == {"signal", "confirm"} and all(c["high"] >= c["low"] for c in st["candles"])
    assert st["checks"] and all(c["ok"] for c in st["checks"])
    assert st["now"] is None and s[-1]["now"].startswith("Ended Thu 19 Mar")


def test_every_backtest_trade_number_is_its_baseline_trade():
    """The Strategies page opens trade n's story from baseline row n: same order, same result."""
    from bots.tradegenome_sentinel.strategies import tracker
    st = tracker.find("rsi-5232-nifty")
    base = tracker.baseline(st, "nifty")["trades"]
    by = tracker.rsi5232_backtest_rows("nifty")
    assert sorted(by) == list(range(1, len(base) + 1))
    for n, rows in by.items():
        legs = R.backtest_legs(rows)
        assert min(lg["open_ms"] for lg in legs) == base[n - 1]["entry_ms"]
        assert round(sum(lg["net_pts"] for lg in legs), 2) == float(base[n - 1]["net_pts"])


def test_an_open_paper_position_tells_its_story_so_far():
    legs = [R.leg("sold", "PE", date(2027, 3, 30), 25_000.0, "t1", ist_ms(2026, 12, 7, 10, 20), {"bid": 300.0, "ask": 302.0}),
            R.leg("hedge", "PE", date(2026, 12, 29), 24_500.0, "t2", ist_ms(2026, 12, 7, 10, 20), {"bid": 40.0, "ask": 41.0})]
    bars = R.hourly(_minutes_with_signals(date(2026, 10, 26), date(2026, 12, 8), (date(2026, 12, 7), 9, 15), (date(2099, 1, 1), 9, 15)), CAL)
    st = R.story({"source": "paper", "n": None, "side": "PE", "legs": legs, "joined": False, "spot": 25_600.0}, bars,
                 {"2026-12-08": {"2027-03-30|25000|PE": 290.0, "2026-12-29|24500|PE": 38.0}})
    assert [x["step"] for x in st["steps"]] == ["Signal", "Opened", "Held"] and st["result"] == [] and st["net_pts"] is None
    assert "live Kotak prices" in st["steps"][1]["text"] and st["legs"]["rows"][0]["close"] == "open"
    assert st["steps"][2]["facts"][-1] == ["Money now", "+₹455", 1]  # (300 − 290 + 38 − 41) × 65, before charges
    assert st["head"].startswith("SELL PE · from Mon 07 Dec 2026 · open")


def test_nse_closing_prices_are_read_by_contract_and_day():
    from bots.tradegenome_sentinel.options import kotak_chain

    class Cur:
        def __init__(self):
            self.q = []

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def execute(self, sql, args):
            self.q.append((sql, args))

        def fetchall(self):
            return [(date(2026, 3, 18), 426.4), (date(2026, 3, 19), None)] if "pe_ltp" in self.q[-1][0] else []

    cur = Cur()
    conn = type("C", (), {"cursor": lambda self: cur})()
    out = kotak_chain.closes(conn, [("2026-06-30", 23000.0, "PE"), ("2026-06-30", 23000.0, "PE")], date(2026, 3, 17), date(2026, 3, 19))
    assert out == {"2026-03-18": {"2026-06-30|23000|PE": 426.4}} and len(cur.q) == 1  # one query per contract; no price, no entry
    assert "source='bhavcopy'" in cur.q[0][0] and cur.q[0][1] == ("NIFTY", "2026-06-30", 23000.0, "2026-03-17", "2026-03-20")


def test_the_paper_card_opens_its_story():
    from bots.tradegenome_sentinel.alerts import cards
    assert "rsi5232" in cards.STORY_KINDS
    assert cards.story_url("rsi5232|PE|1", "https://x/s/nifty/?mode=live") == "https://x/s/nifty/?mode=live&story=rsi5232%7CPE%7C1"


def test_a_long_trade_reads_by_its_key_days_and_says_why():
    """Owner 6 Dec 2026: the important days by default (KEY_DAYS_VERSION), each with why; quiet days summed up; every
    day and hour by hour still there."""
    legs = [R.leg("sold", "PE", date(2027, 3, 30), 22_000.0, None, ist_ms(2026, 10, 12, 15, 29), {"bid": 300.0}),
            R.leg("hedge", "PE", date(2026, 11, 24), 21_500.0, None, ist_ms(2026, 10, 12, 15, 29), {"ask": 40.0})]
    m = _minutes_with_signals(date(2026, 8, 24), date(2026, 10, 30), (date(2026, 10, 12), 9, 15), (date(2099, 1, 1), 9, 15))
    big = ist_ms(2026, 10, 21, 13, 15)  # one hour on Wed 21 Oct: NIFTY falls 500 (499 with that hour's −1 step, 2.2 %) and stays there
    for t in sorted(m):
        if t >= big:
            o, h, lo, c = m[t]
            m[t] = (o - 500, h - 500, lo - 500, c - 500)
    bars = R.hourly(m, CAL)
    daily = {f"2026-10-{d:02d}": {"2027-03-30|22000|PE": 300.0 + d, "2026-11-24|21500|PE": 40.0} for d in range(13, 31)}
    caps = {"2027-03-30|22000|PE": [(ist_ms(2026, 10, 14, 10, 40), 301.5, "kotak")]}
    st = R.story({"source": "paper", "n": None, "side": "PE", "legs": legs, "spot": 23_000.0}, bars, daily, caps)
    s = st["steps"]
    keys = [x for x in s if x["key"]]
    assert st["key_days"] == R.KEY_DAYS_VERSION and len(s) > len(keys) >= 3
    drop = next(x for x in s if x["when"].startswith("Wed 21 Oct"))
    assert drop["key"] and any(w.startswith("Big move: NIFTY fell 499 points (2.2%)") for w in drop["why"])
    assert any("quiet day" in (x.get("quiet") or "") for x in keys)
    assert all(not x["why"] for x in s if not x["key"])
    # hour by hour: a live capture inside its hour, NSE's close on the day's last hour, "none" otherwise — never filled in
    h14 = [h for h in st["hours"] if h["day"] == "Wed 14 Oct"]
    assert [h["when"] for h in h14][:2] == ["10:15 AM", "11:15 AM"] and len(h14) == 7
    assert h14[1]["opts"][0] == ["Sold put", 301.5, "kotak"] and h14[0]["opts"][0] == ["Sold put", None, None]
    assert h14[-1]["opts"][0] == ["Sold put", 314.0, "NSE close"] and "never" not in st["hours_note"]
    assert all(h["rsi"] is not None and h["k"] == 22_000.0 for h in st["hours"])


def test_intraday_prices_are_read_per_contract_while_held_kotak_first():
    from bots.tradegenome_sentinel.options import kotak_chain

    class Cur:
        q = []

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def execute(self, sql, args):
            Cur.q.append(args)

        def fetchall(self):
            t = ist_ms(2026, 10, 14, 10, 40)
            return [(t, 301.5, "smartapi"), (t + 5_000, 302.0, "kotak"), (t + 60_000, None, "kotak"), (t + 120_000, 0, "smartapi")]

    conn = type("C", (), {"cursor": lambda self: Cur()})()
    out = kotak_chain.captured(conn, [("2027-03-30", 22000.0, "PE", ist_ms(2026, 10, 12, 9, 15), ist_ms(2026, 10, 30, 15, 31))])
    assert out == {"2027-03-30|22000|PE": [(ist_ms(2026, 10, 14, 10, 40) + 5_000, 302.0, "kotak")]}  # Kotak wins its minute; no 0 / empty prices
    assert Cur.q[0][0:3] == ("NIFTY", "2027-03-30", kotak_chain.INTRADAY_SOURCES) and Cur.q[0][3] == "2026-10-12 03:45:00"


def test_the_position_at_any_time_is_built_from_real_prices_and_closes_at_the_backtest_numbers():
    """Owner 6 Dec 2026: "as the trade progresses I must see the options and the P&L". Each option's price points run from
    its opening fill to its closing fill, in time order, only real prices (fills, NSE closes, captures); at the close the
    gross P&L equals the legs' and the result equals the backtest file."""
    rows, st = _story149()
    P = st["position"]
    assert P["lot"] == 65 and P["net"] == -62.68 and P["start_ms"] < P["end_ms"]
    for lg in P["legs"]:
        px = lg["prices"]
        assert px[0][:3] == [lg["open_ms"], lg["open_px"], "fill"] and px[-1][:3] == [lg["close_ms"], lg["close_px"], "fill"]
        assert px[0][3] == lg["open_ms"] + 60_000 and px[-1][3] == lg["close_ms"] + 60_000  # shown at 15:30, drawn on the 15:15 candle
        assert [p[0] for p in px] == sorted(p[0] for p in px) and {p[2] for p in px} <= {"fill", "NSE close", "kotak", "smartapi"}
        assert round((lg["open_px"] - px[-1][1]) if lg["role"] == "sold" else (px[-1][1] - lg["open_px"]), 2) == lg["gross"]
    assert round(sum(lg["gross"] for lg in P["legs"]), 2) == -53.25  # before charges; −62.68 after (today's charges)
    sold = next(lg for lg in P["legs"] if lg["role"] == "sold")
    assert [p[1] for p in sold["prices"]] == [498.3, 426.4, 724.6]  # 17 Mar fill, 18 Mar NSE close, 19 Mar fill
    assert st["charts"][1]["kind"] == "prices" and len(st["charts"][1]["series"]) == 3


def test_a_day_before_the_charts_history_is_read_on_request_candles_only(monkeypatch):
    """Owner 6 Dec 2026: a 2023 trade's story showed an empty chart (the NIFTY viewer loads from 2025). A day before the
    chart's history is built from instrument_bars for that day + look-back only, through the same session series."""
    from decimal import Decimal
    from bots.tradegenome_sentinel.data import calendars
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.instrument import profile as ip
    from bots.tradegenome_sentinel.live import db_feed
    from bots.tradegenome_sentinel.store import db as store_db
    from bots.tradegenome_sentinel.viewer import state as vs

    m1, reads = {}, []
    for d in (date(2023, 2, 27), date(2023, 2, 28), date(2023, 3, 1)):
        for i in range(375):  # 09:15 … 15:29 IST
            t = datetime.fromtimestamp(ist_ms(d.year, d.month, d.day, 9, 15) / 1000 + 60 * i, UTC)
            px = Decimal(17000 + i)
            m1[t] = Bar(Timeframe.M1, t, px, px + 1, px - 1, px, None)
    monkeypatch.setattr(store_db, "connect", lambda: type("C", (), {"close": lambda self: None})())
    monkeypatch.setattr(db_feed, "load_history", lambda conn, pair, lo, hi: (reads.append((lo, hi)), type("H", (), {"m1": m1})())[1])
    monkeypatch.setattr(vs.State, "day", lambda self, d: {"date": d.isoformat(), "bars": {}, "facts": [], "regime": {}})
    st = object.__new__(vs.MarketState)
    from dataclasses import replace
    st.profile = replace(ip.get("nifty"), history_start=datetime(2025, 1, 1, 3, 45, tzinfo=UTC))  # as MarketState sets it
    with calendars.active(CAL):
        out = st.day(date(2023, 3, 1))
        h1 = out["bars"]["1H"]
        # 7 Dec 2026: the 15:15 candle, still open at the 15:30 close, is left to the page's forming candle as on every
        # other day (Play showed the clock at 15:30 and the last candle at 14:15) — the closed ones end at 14:15
        assert [R.hm(b["t"] * 1000) for b in h1 if b["t"] >= ist_ms(2023, 3, 1, 9, 15) / 1000] == ["09:15", "10:15", "11:15", "12:15", "13:15", "14:15"]
        assert h1[-1]["ct"] - h1[-1]["t"] == 3600 and h1[-1]["c"] == str(Decimal(17000 + 359))  # 14:15 → its 15:14 minute
        assert len(out["bars"]["1M"]) == 375 and "candles_only" in out and out["facts"] == []  # the whole day of 1M (+ 4 h before, like any day)
        assert reads[0][1] - reads[0][0] == timedelta(days=31)  # that day + the 30-day look-back, never the whole history
        assert st.day(date(2023, 3, 1)) is out and len(reads) == 1  # kept: no second read
        for k in range(10):
            st.day(date(2023, 1, 2) + timedelta(days=k))
        assert len(st._old_days) == vs.MarketState.OLD_DAYS_KEPT
        assert "candles_only" not in st.day(date(2025, 6, 2))  # inside the chart's history: the normal day


def test_nse_option_charges_are_the_owners_kotak_rates_in_rupees():
    """Owner 6 Dec 2026 (Kotak Neo 'Estimated charges', NIFTY option, NRML, lot 65): brokerage Rs 10 an order, exchange
    0.03503 %, STT 0.15 % on the sell, SEBI 0.0001 %, stamp 0.003 % on the buy, GST 18 % on brokerage + exchange + SEBI.
    One owner (config/option_charges.json); the paper engine reads it."""
    from bots.tradegenome_sentinel.options import charges as C
    buy, sell = C.order_inr(100.0, 65, sell=False), C.order_inr(100.0, 65, sell=True)  # premium ₹100 × 65 = ₹6,500
    assert buy["version"] == sell["version"] == "nse-opt-charges-2026-12-06"
    assert (buy["brokerage"], round(buy["exchange"], 3), buy["stt"], round(buy["sebi"], 4), round(buy["stamp"], 4)) == (10.0, 2.277, 0.0, 0.0065, 0.195)
    assert round(buy["gst"], 4) == round(0.18 * (10 + 2.27695 + 0.0065), 4) and round(buy["total"], 2) == 14.69
    assert round(sell["stt"], 2) == 9.75 and sell["stamp"] == 0.0 and round(sell["total"], 2) == 24.24
    assert R.charges_pts(date(2026, 12, 7), 100.0, True) == C.order_pts(100.0, 65, True) == sell["total"] / 65
    assert R.BACKTEST_SLIP == {"sold": 2.0, "hedge": 0.5}  # slippage is a backtest assumption, not a charge


# ---- version 0.2 (doc 104 §7): after a quick flip, sit out one signal --------------------------------------------------

def test_v02_starts_flat_after_a_quick_flip_while_01_joins():
    now = ist_ms(2026, 12, 7, 10, 16)
    io = FakeIo(_bars([(0, "PE"), (250, "CE"), (280, "PE")], ist_ms(2026, 12, 7, 10, 15)))  # CE then PE 30 hours later
    io.now_ms = now
    s1, s2 = {}, {}
    assert [e["event"] for e in L.step(s1, io, now)] == ["join"] and s1["pos"]["side"] == "PE"
    assert L.step(s2, io, now, skip_short_days=5, tag="v0.2") == [] and not s2.get("pos")
    assert s2["sat_out"]["sig"]["side"] == "PE" and s2["sat_out"]["gap_days"] <= 5 and not s2.get("pending")


def test_v02_sits_out_every_signal_that_comes_5_days_or_less_after_the_previous_one(monkeypatch):
    """An exact signal sequence: 0.2 judges every signal by its gap to the previous signal (traded or sat out)."""
    sigs: list[dict] = []
    monkeypatch.setattr(L.R, "signals", lambda bars: list(sigs))
    sig = lambda side, y, mo, d: {"ms": ist_ms(y, mo, d, 11, 15), "side": side, "rsi": 55.0 if side == "PE" else 30.0, "price": 25700.0}  # noqa: E731
    io = FakeIo([])
    st: dict = {}

    def run(y, mo, d):
        t = ist_ms(y, mo, d, 11, 16)
        io.bars, io.now_ms = _bars([(0, "PE")], ist_ms(y, mo, d, 11, 15)), t
        return [e["event"] for e in L.step(st, io, t, 5, "v0.2")]

    sigs[:] = [sig("CE", 2026, 11, 20), sig("PE", 2026, 11, 30)]
    assert run(2026, 12, 7) == ["join"] and st["pos"]["side"] == "PE"  # 10 days apart: join
    sigs.append(sig("CE", 2026, 12, 8))
    assert run(2026, 12, 8) == ["result", "open"] and st["pos"]["side"] == "CE"  # 8 days after: flip
    sigs.append(sig("PE", 2026, 12, 10))
    assert run(2026, 12, 10) == ["result", "sit_out"] and st.get("pos") is None  # 2 days: close the CE, open nothing
    assert st["sat_out"]["gap_days"] == 2 and st["trades"][-1]["side"] == "CE"
    sigs.append(sig("CE", 2026, 12, 12))
    assert run(2026, 12, 14) == ["sit_out"] and st.get("pos") is None  # 2 days after the sat-out one: sit out again
    sigs.append(sig("PE", 2026, 12, 22))
    assert run(2026, 12, 22) == ["open"] and st["pos"]["side"] == "PE" and st["sat_out"] is None  # 10 days: open
    assert st["pos"]["key"].startswith("v0.2:PE|")


def test_v02_cards_carry_its_tag_and_both_versions_run(monkeypatch, tmp_path):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    from bots.tradegenome_sentinel.alerts import store
    fired = []
    monkeypatch.setattr(loop, "fire", lambda m, kind, title, text, url, root, **kw: fired.append((title, kw)) or {})
    io = FakeIo(_bars([(0, "PE"), (250, "CE"), (280, "PE")], ist_ms(2026, 12, 7, 10, 15)))
    io.now_ms = ist_ms(2026, 12, 7, 10, 16)
    state: dict = {}
    loop.pass_rsi5232(store.MARKETS["nifty"], state, {}, datetime.fromtimestamp(io.now_ms / 1000, UTC), tmp_path, io=io)
    assert set(state) >= {"rsi5232", "rsi5232_v02"} and state["rsi5232"]["pos"] and not state["rsi5232_v02"].get("pos")
    assert [kw["card"]["id"].split("|")[1] for _, kw in fired] == ["PE"]  # only 0.1 joined; 0.2 sat out silently at start
    assert R.card_head("NIFTY", "PE", io.now_ms, "v0.2").startswith("🟢 NIFTY · RSI 52/32 NIFTY options v0.2 · SELL PE")


def test_v02_baseline_is_the_tested_rule_with_real_charges():
    from bots.tradegenome_sentinel.strategies import tracker
    st = tracker.find("rsi-5232-nifty-02")
    assert st["version"] == "0.2" and st["engine"] == "rsi5232" and st["settings"]["skip_short_days"] == "5"
    assert tracker.rsi5232_state_key(st) == "rsi5232_v02" and tracker.rsi5232_state_key(tracker.find("rsi-5232-nifty")) == "rsi5232"
    base = tracker.baseline(st, "nifty")
    assert base["stats"]["trades"] == 97 and base["stats"]["net_pts"] == 1534.55 and base["charges"] == "nse-opt-charges-2026-12-06"
    rows = tracker.rsi5232_backtest_rows("nifty", "0.2")
    assert sorted(rows) == list(range(1, 98))
    for n, r in rows.items():
        legs = R.backtest_legs(r)
        assert min(lg["open_ms"] for lg in legs) == base["trades"][n - 1]["entry_ms"]
        assert round(sum(lg["net_pts"] for lg in legs), 2) == float(base["trades"][n - 1]["net_pts"])



def test_position_now_is_the_latest_real_price_of_each_option_and_its_pnl():
    """Owner 6 Dec 2026 (compact Strategies page): "Position now" shows each option's price now, its P&L and the total —
    from the story's own price points (one owner, rsi5232.position_now); an open paper option takes a live quote."""
    _, st = _story149()
    n = st["position"]["now"]
    assert n["pnl_pts"] == -53.25 and n["pnl_inr"] == -3461.25 and all(l["closed"] for l in n["legs"])  # = the legs' gross
    assert [l["price"] for l in n["legs"]] == [724.6, 61.05, 423.15]
    legs = [R.leg("sold", "PE", date(2027, 3, 30), 25_000.0, "t1", ist_ms(2026, 12, 7, 10, 20), {"bid": 300.0, "ask": 302.0}),
            R.leg("hedge", "PE", date(2026, 12, 29), 24_500.0, "t2", ist_ms(2026, 12, 7, 10, 20), {"bid": 40.0, "ask": 41.0})]
    bars = R.hourly(_minutes_with_signals(date(2026, 10, 26), date(2026, 12, 8), (date(2026, 12, 7), 9, 15), (date(2099, 1, 1), 9, 15)), CAL)
    now = ist_ms(2026, 12, 8, 11, 42)
    st2 = R.story({"source": "paper", "n": None, "side": "PE", "legs": legs, "spot": 25_600.0}, bars, {},
                  live={"2027-03-30|25000|PE": (now, 280.0, "kotak live"), "2026-12-29|24500|PE": (now, 36.5, "kotak live")})
    n2 = st2["position"]["now"]
    assert [(l["price"], l["src"], l["at_ms"], l["closed"]) for l in n2["legs"]] == [(280.0, "kotak live", now, False), (36.5, "kotak live", now, False)]
    assert n2["pnl_pts"] == round((300.0 - 280.0) + (36.5 - 41.0), 2) == 15.5 and n2["pnl_inr"] == 1007.5


def test_what_next_is_the_next_trade_or_the_v02_sit_out():
    """Owner 6 Dec 2026: "the story ends at the exit signal; the new entry we have to plan"."""
    from bots.tradegenome_sentinel.strategies import tracker
    rows = tracker.rsi5232_backtest_rows("nifty")[149]
    trade = {"source": "backtest", "n": 149, "side": rows[0]["side"], "legs": R.backtest_legs(rows)}
    bars = R.hourly(_minutes_with_signals(date(2026, 2, 16), date(2026, 3, 20), (date(2026, 3, 17), 13, 15),
                                          (date(2026, 3, 19), 14, 15)), CAL)
    nl = [{"role": "sold", "typ": "CE", "expiry": "2026-06-30", "strike": 24000.0, "open_px": 300.0},
          {"role": "hedge", "typ": "CE", "expiry": "2026-04-28", "strike": 24500.0, "open_px": 80.0}]
    nxt = {"n": 150, "story": "rsi5232|bt|150", "legs": nl, "same": True, "when": "Thu 19 Mar 2026", "date": "2026-04-01"}
    st = R.story(trade, bars, {}, nxt=nxt)
    w = st["steps"][-1]
    assert w["step"] == "What next" and "opens the next trade (no. 150)" in w["text"] and "₹300.00" in w["text"]
    assert w["link"] == {"story": "rsi5232|bt|150", "date": "2026-04-01"}
    st = R.story(trade, bars, {}, nxt={**nxt, "same": False, "when": "Mon 23 Mar 2026"}, skip_days=5)  # signals 2 days apart
    w = st["steps"][-1]
    assert "Version 0.2 sits this signal out" in w["text"] and "only 2 days earlier" in w["text"] and "Mon 23 Mar 2026" in w["text"]
    assert st["net_pts"] == -62.68  # the trade's own result never changes
