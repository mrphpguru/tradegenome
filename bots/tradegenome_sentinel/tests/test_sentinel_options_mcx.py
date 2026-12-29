"""MCX in the one builder and engine (owner 22 Dec 2026: "implement the full cycle of MCX", "price is same for mini and
main, only lot size differs", "gold has many, consider all", "MCX will follow the MCX time"): contract sizes, the MCX
close as expiry moment, the strike step read from the chain, the future that follows the signal, the front-month roll
and the same answers from Laravel's OptionCatalog."""
from __future__ import annotations

import json
import math
import shutil
import subprocess
from datetime import date, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.options import catalog, history, position, pricing, series
from bots.tradegenome_sentinel.tests.test_sentinel_options_library import BOOT, REPO

MIN = 60_000
IST = history.IST
EXP = [date(2027, 1, 15), date(2027, 2, 16)]  # crude options: one monthly expiry each


def ms(h, m, d=22, mo=12, y=2026):
    return int(datetime(y, mo, d, h, m, tzinfo=IST).timestamp() * 1000)


class Crude:
    """A crude chain on a spot path: strikes every 50, bid / ask 1 either side, captures every minute 09:00–23:55."""

    def __init__(self, spot, iv=0.35):
        self.spot, self.iv = spot, iv

    def latest_ms(self, before):
        return before - before % MIN

    def expiries(self, day):
        return [e for e in EXP if e >= day]

    def times(self, expiry, lo, hi):
        t = lo - lo % MIN + (MIN if lo % MIN else 0)
        out = []
        while t <= hi:
            if ms(9, 0) <= t <= ms(23, 55):
                out.append(t)
            t += MIN
        return out

    def snapshot(self, at, expiry):
        t = at - at % MIN
        s = self.spot(t)
        yrs = max(history.expiry_ms(expiry, "mcx") - t, MIN) / (365 * 86_400_000)
        chain = {}
        for k in range(5000, 7050, 50):
            q = {}
            for kind in ("CE", "PE"):
                px = pricing.b76(s, k, yrs, self.iv, kind == "CE")
                q[kind] = {"ltp": px, "bid": max(0.1, px - 1), "ask": px + 1}
            chain[float(k)] = q
        return history.Snap(ms=t, chain=chain, future=s, source="fake")


def test_every_mcx_underlying_is_built_with_its_sizes_and_quote_units():
    us = {u["id"]: u for u in catalog.underlyings()["underlyings"] if u["exchange"] == "MCX"}
    assert set(us) == {"mcx_crude", "mcx_natgas", "mcx_gold", "mcx_silver"}
    for u in us.values():
        assert u["status"] == "built" and u["venue"] == "mcx" and u["market"] == u["id"] and u["expiry_kinds"] == ["month"]
        assert u["future_prefix"] == f"MCX:{u['chain']}:FUT:" and u["charges_segment"] == "mcx_option"
        assert u["lot_default"] == u["sizes"][0]["per_point"] and u["sizes"][0]["options"]
    gold = us["mcx_gold"]
    assert [(z["id"], z["per_point"], z["options"]) for z in gold["sizes"]] == [
        ("GOLD", 100, True), ("GOLDM", 10, True), ("GOLDTEN", 1, False), ("GOLDGUINEA", 0.8, False), ("GOLDPETAL", 0.1, False)]
    assert catalog.per_point(gold) == 100 and catalog.per_point(gold, "GOLDPETAL") == 0.1
    assert catalog.per_point(us["mcx_natgas"], "NATGASMINI") == 250  # the owner's screenshot: ₹250 a ₹1 move
    assert catalog.size(us["mcx_crude"], None)["id"] == "CRUDEOIL"


def test_the_mcx_close_follows_new_york_and_is_the_expiry_moment():
    assert history.day_close(date(2027, 1, 15), "mcx").strftime("%H:%M") == "23:55"  # New York on standard time
    assert history.day_close(date(2026, 7, 16), "mcx").strftime("%H:%M") == "23:30"  # daylight saving
    assert history.expiry_ms(date(2027, 1, 15), "mcx") == ms(23, 55, 15, 1, 2027)
    assert history.expiry_ms(date(2027, 1, 15)) == ms(15, 30, 15, 1, 2027)  # NSE unchanged


def test_the_strike_step_comes_from_the_chain_when_the_library_has_none():
    chain = {float(k): {"CE": {"ltp": 1}} for k in range(5000, 7050, 50)}
    assert catalog.step(catalog.underlying("mcx_crude"), chain, 6012) == 50
    assert catalog.step(catalog.underlying("nifty"), chain, 6012) == 50
    gas = {float(k): {"CE": {"ltp": 1}} for k in range(250, 360, 5)}
    assert catalog.step(catalog.underlying("mcx_natgas"), gas, 301.4) == 5


def test_a_mini_straddle_is_priced_on_the_main_chain_with_its_own_lot_and_mcx_charges():
    pos = {"instrument": "options", "underlying": "mcx_crude", "size": "CRUDEOILM",
           "legs": [{**lg, "expiry": {"rule": "month", "n": 0}} for lg in catalog.template("short_straddle")["legs"]]}
    assert catalog.errors(pos, "mcx_crude") == []
    trade = {"side": "long", "entry_ms": ms(19, 0), "exit_ms": ms(23, 0), "exit_kind": "time", "status": "win"}
    mini = position.run(pos, trade, Crude(lambda t: 6020.0))
    main = position.run({**pos, "size": "CRUDEOIL"}, trade, Crude(lambda t: 6020.0))
    assert mini["opened"] and main["opened"]
    assert [lg["strike"] for lg in mini["legs"]] == [6000.0, 6000.0] and mini["legs"][0]["expiry"] == "2027-01-15"
    assert mini["legs"][0]["qty"] == 10 and main["legs"][0]["qty"] == 100
    assert main["gross_inr"] == pytest.approx(mini["gross_inr"] * 10, abs=0.05)  # same prices, ten times the lot
    assert 0 < mini["charges_inr"] < main["charges_inr"]


def test_a_future_follows_the_signal_and_a_futures_only_size_takes_no_option_leg():
    fut = {"instrument": "options", "underlying": "mcx_gold", "size": "GOLDPETAL",
           "legs": [{"side": "buy", "kind": "signal_future", "lots": 3, "expiry": {"rule": "month", "n": 0}}]}
    assert catalog.errors(fut, "mcx_gold") == []
    assert "Gold petal" in catalog.words(fut) and "bought on an up signal and sold on a down signal" in catalog.words(fut)
    src = Crude(lambda t: 6000.0 - (t - ms(19, 0)) / MIN)  # falling 1 a minute
    down = position.run({**fut, "underlying": "mcx_crude", "size": "CRUDEOILM"},
                        {"side": "short", "entry_ms": ms(19, 0), "exit_ms": ms(19, 30), "exit_kind": "time", "status": "win"}, src)
    leg = down["legs"][0]
    assert leg["kind"] == "FUT" and leg["side"] == "sell" and leg["qty"] == 30
    assert down["gross_inr"] == pytest.approx(30 * 30, abs=0.01)  # 30 points down × 3 lots × 10 barrels
    bad = {**fut, "legs": [{"side": "sell", "kind": "CE", "lots": 1, "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "month", "n": 0}}]}
    assert catalog.errors(bad, "mcx_gold") == ["Gold petal has no options on the exchange: futures legs only"]
    assert catalog.errors({**fut, "size": "GOLDX"}, "mcx_gold") == ["size 'GOLDX' is not a contract size of Gold"]


def test_the_front_month_rolls_before_expiry_without_mixing_contracts():
    cons = [(11, date(2027, 1, 19)), (12, date(2027, 2, 17)), (13, date(2027, 3, 19))]
    w = series.windows(cons, 3)
    assert [(i, e) for i, _, _, e in w] == [(11, date(2027, 1, 19)), (12, date(2027, 2, 17)), (13, date(2027, 3, 19))]
    assert w[0][2] == w[1][1] == ms(0, 0, 16, 1, 2027)  # Jan rolls to Feb at 00:00 IST on 16 Jan

    class Conn:
        def __init__(self):
            self.asked = []

        def cursor(self):
            conn = self

            class C:
                def __enter__(self):
                    return self

                def __exit__(self, *a):
                    return False

                def execute(self, sql, args):
                    conn.asked.append(args)
                    self.sql, self.args = sql, args

                def fetchall(self):
                    if "FROM instruments" in self.sql:
                        return [(12, "MCX:CRUDEOIL:FUT:20270217"), (11, "MCX:CRUDEOIL:FUT:20270119"), (99, "MCX:CRUDEOIL:FUT:CONT")]
                    iid = self.args[0]
                    t = ms(10, 0, 15, 1, 2027) if iid == 11 else ms(10, 0, 18, 1, 2027)
                    return [(t, 6000 + iid, 6005 + iid, 5995 + iid, 6001 + iid, 40 + iid)]
            return C()

    vols = {}
    got = series.front_minutes(Conn(), catalog.underlying("mcx_crude"), ms(0, 0, 14, 1, 2027), ms(0, 0, 20, 1, 2027), volumes=vols)
    assert vols == {ms(10, 0, 15, 1, 2027): 51, ms(10, 0, 18, 1, 2027): 52}  # the same minutes' volume, for marks/volume.py
    assert got == {ms(10, 0, 15, 1, 2027): tuple(Decimal(v) for v in (6011, 6016, 6006, 6012)),
                   ms(10, 0, 18, 1, 2027): tuple(Decimal(v) for v in (6012, 6017, 6007, 6013))}


def test_bench_reads_an_mcx_market_from_its_front_future():
    from bots.tradegenome_sentinel.strategies import bench
    assert bench.front_future("mcx_crude")["chain"] == "CRUDEOIL" and bench.front_future("nifty") is None
    assert "mcx_gold" in bench.PRIVATE
    pts = bench.cost_pts("mcx_crude", 6000.0, 6010.0)
    assert 0 < pts < 2  # one lot of crude futures (100 barrels) through Zerodha's rates + slippage, in points


MCX_POSITIONS = [
    {"instrument": "options", "underlying": "mcx_crude", "size": "CRUDEOILM",
     "legs": [{**lg, "expiry": {"rule": "month", "n": 0}} for lg in catalog.template("iron_condor")["legs"]]},
    {"instrument": "options", "underlying": "mcx_gold", "size": "GOLDPETAL",
     "legs": [{"side": "buy", "kind": "signal_future", "lots": 2, "expiry": {"rule": "month", "n": 0}}]},
    {"instrument": "options", "underlying": "mcx_gold", "size": "GOLDGUINEA",
     "legs": [{"side": "buy", "kind": "CE", "lots": 1, "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "month", "n": 0}}]},
    {"instrument": "options", "underlying": "mcx_silver", "size": "SILVERX", "legs": catalog.template("buy_one")["legs"]},
    {"instrument": "options", "underlying": "mcx_natgas", "legs": [{"side": "sell", "kind": "signal_future", "lots": 1,
                                                                     "expiry": {"rule": "month", "n": 0}}], "leg_stop": {"pct": 20}},
]


@pytest.mark.skipif(shutil.which("php") is None or not (REPO / "vendor" / "autoload.php").exists(), reason="php / vendor missing")
def test_php_option_catalog_matches_python_on_mcx():
    code = (BOOT + "$xs = json_decode(stream_get_contents(STDIN), true); use App\\Domain\\StrategyCompiler\\Blocks\\OptionCatalog as O;"
            "echo json_encode(array_map(fn($p) => [O::errors($p, null), O::words($p), O::fixedLegs($p)], $xs), JSON_UNESCAPED_UNICODE);")
    got = json.loads(subprocess.run(["php", "-r", code], input=json.dumps(MCX_POSITIONS), capture_output=True, text=True,
                                    check=True, cwd=REPO).stdout)
    assert got == [[catalog.errors(p, None), catalog.words(p), catalog.fixed_legs(p)] for p in MCX_POSITIONS]


def test_paper_reads_stored_bars_where_there_is_no_recorder(monkeypatch):
    """NIFTY and MCX have no CoinDCX recorder: paper rules read the platform's 1-minute bars (the minute still forming
    is left out), the same series the backtest reads."""
    from bots.tradegenome_sentinel.alerts import irpaper
    from bots.tradegenome_sentinel.strategies import bench
    now = datetime(2026, 12, 22, 19, 30, 30, tzinfo=IST)
    asked = []
    monkeypatch.setattr(bench, "load_minutes", lambda k, lo, hi: asked.append((k, lo, hi)) or
                        {ms(19, 28): (1, 2, 0, 1), ms(19, 29): (1, 2, 0, 1), ms(19, 30): (1, 2, 0, 1)})
    irpaper._minutes.clear()
    got = irpaper.market_minutes("mcx_crude", now)
    assert sorted(got) == [ms(19, 28), ms(19, 29)] and asked[0][0] == "mcx_crude"
    assert asked[0][2] - asked[0][1] == irpaper.WINDOW_DAYS * 86_400_000


def test_the_alerts_loop_knows_the_mcx_rule_markets():
    from bots.tradegenome_sentinel.alerts import __main__ as alerts
    ms_ = alerts.rule_markets()
    assert set(ms_) == {"mcx_crude", "mcx_natgas", "mcx_gold", "mcx_silver"}
    assert ms_["mcx_gold"].label == "MCX Gold" and ms_["mcx_gold"].port == 0


class _BigDb:
    """A chain at T40 size, made up on the fly: a capture every minute 09:00–23:30 IST of every day, 150 strikes each
    (22 Dec 2026: an MCX crude test that kept all of these in memory reached 6.6 GB on the T40)."""
    EXP = date(2027, 1, 15)

    def __init__(self):
        self.queries = 0

    def cursor(self):
        db = self

        class Cur:
            rows: list = []

            def __enter__(self):
                return self

            def __exit__(self, *a):
                return False

            def execute(self, sql, args):
                db.queries += 1
                if sql.startswith("SELECT DISTINCT expiry_date"):
                    self.rows = [(db.EXP,)]
                elif sql.startswith("SELECT id, captured_at, source"):
                    lo = datetime.strptime(args[3], "%Y-%m-%d %H:%M:%S").replace(tzinfo=history.UTC)
                    day = (lo + (history.IST.utcoffset(None))).date()
                    start = datetime(day.year, day.month, day.day, 3, 30)  # 09:00 IST in UTC
                    base = day.toordinal() * 10_000
                    self.rows = [(base + i, start + timedelta(minutes=i), "smartapi")
                                 for i in range(14 * 60 + 30)]
                elif sql.startswith("SELECT future_ref"):
                    self.rows = [(6020.0,)]
                elif sql.startswith("SELECT id, future_ref"):  # Chain.focus: a trade's captures at once
                    self.rows = [(c, 6020.0) for c in args[0]]
                elif sql.startswith("SELECT capture_id, strike"):
                    self.rows = [(c, 5300.0 + 10 * k, 50.0, 49.5, 50.5, 48.0, 47.5, 48.5, 1000, 900) for c in args[0] for k in range(150)
                                 if 5300.0 + 10 * k in args[1]]
                else:
                    self.rows = [(5300.0 + 10 * k, 50.0, 49.5, 50.5, 48.0, 47.5, 48.5, 1000, 900) for k in range(150)]

            def fetchall(self):
                return self.rows

            def fetchone(self):
                return self.rows[0] if self.rows else None

        return Cur()


def test_a_month_long_mcx_trade_stays_small_in_memory():
    import tracemalloc
    pos = {"instrument": "options", "underlying": "mcx_crude", "size": "CRUDEOILM",
           "legs": [{**lg, "expiry": {"rule": "month", "n": 0}} for lg in catalog.template("short_straddle")["legs"]]}
    ist = lambda d, h, m: int(datetime(2026, 12, d, h, m, tzinfo=history.IST).timestamp() * 1000)  # noqa: E731
    src = history.Chain(_BigDb(), "CRUDEOIL")
    tracemalloc.start()
    held = position.run(pos, {"side": "long", "entry_ms": ist(1, 9, 5), "exit_ms": ist(9, 23, 0), "exit_kind": "time"}, src)
    for d in range(1, 5):  # and a day trade every day after it, on the same chain reader (a backtest)
        position.run(pos, {"side": "long", "entry_ms": ist(d, 9, 5), "exit_ms": ist(d, 23, 15), "exit_kind": "time"}, src)
    peak = tracemalloc.get_traced_memory()[1]
    tracemalloc.stop()
    assert held["opened"] and held["exit_kind"] == "time"
    assert len(src._days) <= history.KEEP_DAYS and len(src._snap) <= history.KEEP_SNAPS
    assert peak < 60 * 2**20, f"peak {peak / 2**20:.0f} MB"  # before the cap: every one of ~35,000 chains stayed (GBs)


def test_an_mcx_trade_story_tells_the_contract_the_lot_every_leg_and_the_money_line():
    """Mockup 121 (owner 24 Dec 2026 "Do the mcx work my ans is yes"): a Crude oil mini straddle's story names the size and
    the day, the lot in barrels, the premium taken in and the main chain it is priced on; the result splits legs and
    charges; every leg is one row with its own rupees; the money line says its lowest point; the chart names its
    contract and a roll inside the trade is said in words."""
    from bots.tradegenome_sentinel.publiclab import builder
    from bots.tradegenome_sentinel.strategies import ir_eval
    pos = {"instrument": "options", "underlying": "mcx_crude", "size": "CRUDEOILM", "template": "short_straddle",
           "legs": [{**lg, "expiry": {"rule": "month", "n": 0}} for lg in catalog.template("short_straddle")["legs"]],
           "exits": [{"kind": "loss_inr", "value": 2000}]}
    ir = {"ir_version": 2, "vocabulary_version": 1, "key": "crude-0905", "name": "Crude 09:05 straddle", "market": "mcx_crude", "tf": "15m",
          "tz": "Asia/Kolkata", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 1, "side": "both", "direction_from": None,
          "setup": [{"id": "t", "block": "at_time", "window": {"from": "09:05", "to": "23:59"}, "params": {"after_min": 0, "tf": "15m"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "none", "offset_pts": 0}},
          "target": {"block": "target", "params": {"kind": "none"}}, "manage": [], "exit": [{"block": "time_exit", "params": {"at": "23:15"}}],
          "position": pos}
    spot = lambda t: 6020.0 + (30.0 if t >= ms(18, 30) else 0.0)  # noqa: E731
    m = {t: (spot(t), spot(t) + 1, spot(t) - 1, spot(t)) for t in range(ms(9, 0), ms(23, 30), MIN)}
    st = ir_eval.story(ir, m, ms(9, 5), key="v1|x", price=lambda x: position.run(pos, x, Crude(spot), path=True))
    assert st["head"].startswith("Crude oil mini · Short straddle · Tue 22 Dec 2026 · 09:05 to 23:1") and st["head"].endswith(" after charges")
    steps = {s["step"]: s["text"] for s in st["steps"]}
    assert "One lot of Crude oil mini = 10 barrels, so you took in ₹" in steps["In the trade"]
    assert steps["At a time"] == "09:05 IST"  # an Indian market: IST once
    assert not any(".." in (x.get("now") or "") for x in st["steps"])  # one full stop on the NOW line
    assert "Priced on the main CRUDEOIL chain." in steps["In the trade"]
    assert " on the legs, ₹" in steps["Result"] and " in charges, −₹" in steps["Result"] and " in all (loss)" in steps["Result"]
    L = st["legs"]
    assert L["title"] == "Every leg, every price" and [r["name"] for r in L["rows"]] == ["6000 call ×10", "6000 put ×10"]
    assert [r["tag"] for r in L["rows"]] == ["Sell", "Sell"] and L["total"]["inr"] == st["result"][0]["value"]
    money = next(c for c in st["charts"] if c["kind"] == "pnl_path")
    assert money["note"].startswith("Lowest −₹") and "The loss limit −₹2,000 was never reached" in money["note"]
    und = catalog.underlying("mcx_crude")
    fronts = {True: (11, date(2027, 1, 19)), False: (12, date(2027, 2, 17))}
    assert builder.contract_of(und, ms(9, 5), ms(23, 15), lambda t: fronts[True]) == {"contract": "CRUDEOIL Jan future", "roll": None}
    assert builder.contract_of(und, ms(9, 5), ms(9, 5, 17, 1, 2027), lambda t: fronts[t < ms(0, 0, 16, 1, 2027)]) == {
        "contract": "CRUDEOIL Jan future", "roll": "Chart moves to the Feb future on 16 Jan"}


class ChainDb:
    """A stand-in MySQL for history.Chain: crude captures every 2 min 09:00–23:30 (one with no future_ref), strikes
    every 50, prices moving with the spot; answers the queries Chain sends and counts them."""

    def __init__(self, spot):
        self.n, self.caps, self.rows = 0, [], {}
        t, cid = ms(9, 0), 1
        while t <= ms(23, 30):
            s = spot(t)
            yrs = max(history.expiry_ms(EXP[0], "mcx") - t, MIN) / (365 * 86_400_000)
            self.caps.append((cid, EXP[0], t, "kotak", None if cid == 40 else s))
            self.rows[cid] = [(float(k), *[round(v, 2) for v in (pricing.b76(s, k, yrs, 0.35, True), pricing.b76(s, k, yrs, 0.35, True) - 1,
                                                                    pricing.b76(s, k, yrs, 0.35, True) + 1, pricing.b76(s, k, yrs, 0.35, False),
                                                                    pricing.b76(s, k, yrs, 0.35, False) - 1, pricing.b76(s, k, yrs, 0.35, False) + 1)], 10, 20)
                              for k in range(5000, 7050, 50)]
            t, cid = t + 2 * MIN, cid + 1

    def cursor(self):
        db = self

        class C:
            def __enter__(self):
                return self

            def __exit__(self, *a):
                return False

            def execute(self, sql, args):
                db.n += 1
                utc = lambda v: int(datetime.strptime(v, "%Y-%m-%d %H:%M:%S").replace(tzinfo=history.UTC).timestamp() * 1000)  # noqa: E731
                dt = lambda t: datetime.fromtimestamp(t / 1000, history.UTC).replace(tzinfo=None)  # noqa: E731
                if sql.startswith("SELECT DISTINCT expiry_date"):
                    self.out = [(EXP[0],)]
                elif sql.startswith("SELECT id, captured_at, source"):
                    lo, hi = utc(args[3]), utc(args[4])
                    self.out = [(c, dt(t), s) for c, e, t, s, _ in db.caps if e == args[1] and lo <= t < hi]
                elif sql.startswith("SELECT future_ref FROM option_chain_captures WHERE id="):
                    self.out = [(f,) for c, _, _, _, f in db.caps if c == args[0]]
                elif sql.startswith("SELECT future_ref FROM option_chain_captures WHERE underlying"):
                    lo, hi = utc(args[1]), utc(args[2])
                    self.out = [(f,) for c, _, t, _, f in sorted(db.caps, key=lambda x: -x[2]) if f is not None and lo <= t <= hi][:1]
                elif sql.startswith("SELECT strike") and "capture_id=%s" in sql:
                    self.out = db.rows[args[0]]
                elif sql.startswith("SELECT id, future_ref"):
                    self.out = [(c, f) for c, _, _, _, f in db.caps if c in args[0]]
                elif sql.startswith("SELECT capture_id, strike"):
                    self.out = [(c, *r) for c in args[0] for r in db.rows[c] if r[0] in args[1]]
                else:
                    raise AssertionError(sql)

            def fetchall(self):
                return self.out

            def fetchone(self):
                return self.out[0] if self.out else None
        return C()


def test_a_trade_followed_on_its_legs_strikes_alone_gives_the_same_prices_legs_and_result_in_far_fewer_reads():
    """T40 24 Dec 2026: an MCX story read the whole chain of every stored minute one query at a time (3–11 s). The
    chain now reads only the legs' strikes of the trade's captures, a few queries at once; the money line, the legs and
    the result must stay exactly as before."""
    spot = lambda t: 6020.0 + 40 * math.sin((t - ms(9, 0)) / 3.6e6)  # noqa: E731
    pos = {"instrument": "options", "underlying": "mcx_crude", "size": "CRUDEOILM",
           "legs": [{**lg, "expiry": {"rule": "month", "n": 0}} for lg in catalog.template("short_straddle")["legs"]],
           "exits": [{"kind": "loss_inr", "value": 2000}]}
    trade = {"side": "long", "entry_ms": ms(9, 5), "exit_ms": ms(23, 15), "exit_kind": "time", "status": "loss"}

    class Whole(history.Chain):
        def focus(self, *a, **k):  # as before this change: every capture read whole, one by one
            return None
    old_db, new_db = ChainDb(spot), ChainDb(spot)
    old = position.run(pos, trade, Whole(old_db, "CRUDEOIL"), path=True)
    ch = history.Chain(new_db, "CRUDEOIL")
    new = position.run(pos, trade, ch, path=True)
    assert old["opened"] and new == old and len(new["path"]) > 400
    assert new_db.n < old_db.n / 20, (new_db.n, old_db.n)
    print("reads", old_db.n, "→", new_db.n)
    assert ch._focus == {}  # the focus lives for the one trade: the next trade picks its strikes on the whole chain
    again = position.run(pos, {**trade, "entry_ms": ms(12, 5)}, ch, path=True)
    assert again == position.run(pos, {**trade, "entry_ms": ms(12, 5)}, Whole(ChainDb(spot), "CRUDEOIL"), path=True)


class _Contracts:
    """A stand-in MySQL for options/series: the December and January natural gas futures, and (when given) the January
    future's 1-minute close."""

    def __init__(self, jan_close=None):
        self.jan_close, self.sql = jan_close, []

    def cursor(self):
        db = self

        class C:
            def __enter__(self):
                return self

            def __exit__(self, *a):
                return False

            def execute(self, sql, args=()):
                db.sql.append(sql)
                db.args = args
                self.rows = ([(71, "MCX:NATURALGAS:FUT:20261228"), (72, "MCX:NATURALGAS:FUT:20270127")] if "FROM instruments" in sql
                             else [(db.jan_close,)] if "FROM instrument_bars" in sql and args[0] == 72 and db.jan_close else [])

            def fetchall(self):
                return self.rows

            def fetchone(self):
                return self.rows[0] if self.rows else None
        return C()


class Gas(Crude):
    """The T40 natural gas picture of 25 Dec 2026: the stored future is the DECEMBER future (319.7), the January options
    on the chain are priced on the January future (291.6, put-call parity), strikes every 5 with a smile."""

    def __init__(self, front=319.7, jan=291.6, jan_close=None):
        super().__init__(lambda t: jan)
        self.front, self.conn = front, _Contracts(jan_close)

    def snapshot(self, at, expiry):
        t = at - at % MIN
        s = self.spot(t)
        yrs = max(history.expiry_ms(expiry, "mcx") - t, MIN) / (365 * 86_400_000)
        chain = {}
        for k in range(200, 445, 5):
            q = {}
            for kind in ("CE", "PE"):
                v = 0.55 + 1.2 * abs(math.log(k / s))
                px = max(pricing.b76(s, k, yrs, v, kind == "CE"), 0.1)
                q[kind] = {"ltp": px, "bid": max(0.05, px - 0.15), "ask": px + 0.15}
            chain[float(k)] = q
        return history.Snap(ms=t, chain=chain, future=self.front, source="fake")


def test_the_natgas_page_is_drawn_on_the_future_its_options_settle_on():
    """Owner 25 Dec 2026 ("How the payoff graph is coming totally wrong", MCX natural gas): buy the ATM option, sell the
    call 12 strikes up and the put 12 strikes down. The January options settle on the January future (291.6), not on
    the December future the capture stores (319.7): ATM, the strikes, each leg's volatility and the picture's centre use
    291.6 (the parity forward when no January bar is stored; the January bar when there is one), the picture reaches
    both sold strikes, and the Today line at that price is about ₹0 (only the bid / ask spread)."""
    from bots.tradegenome_sentinel.publiclab import builder
    legs = [{"side": "buy", "kind": "signal", "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "month", "n": 0}, "lots": 1},
            {"side": "sell", "kind": "CE", "strike": {"rule": "atm", "n": 12}, "expiry": {"rule": "month", "n": 0}, "lots": 1},
            {"side": "sell", "kind": "PE", "strike": {"rule": "atm", "n": -12}, "expiry": {"rule": "month", "n": 0}, "lots": 1}]
    ir = {"market": "mcx_natgas", "position": {"instrument": "options", "underlying": "mcx_natgas", "legs": legs}}
    for src, want, words in ((Gas(), 291.6, "forward"), (Gas(jan_close=291.4), 291.4, "Jan future")):
        out = builder.legs(ir, now_ms=ms(18, 0), chain=src)
        assert out["ok"] and abs(out["spot"] - want) < 0.05 and out["spot_from"] == words and out["step"] == 5, out.get("spot")
        assert out["atm"] == 290.0 and out["future"] == 319.7
        for side in ("up", "down"):
            L = out[side]
            assert [lg["strike"] for lg in L] == [290.0, 350.0, 230.0]
            assert all(lg["atm_from"] == words and lg["iv"] and 0.3 < lg["iv"] < 1.5 for lg in L)
            days = max(lg["days"] for lg in L)
            p = pricing.payoff(L, out["spot"], days)
            assert p["xs"][0] <= 230 * 0.98 and p["xs"][-1] >= 350 * 1.02
            spread = sum(0.15 * lg["qty"] for lg in L)
            assert abs(pricing.position_pnl(L, out["spot"], days)) <= spread * 1.1, (side, pricing.position_pnl(L, out["spot"], days))
        assert all(abs(c["atm"] - 290.0) < 1 for c in out["chains"])


def test_mcx_backtests_and_paper_pick_atm_on_the_future_the_options_settle_on():
    """options/position (backtests, paper) with config/option_underlyings.json › atm_from "expiry_future" on MCX (25 Dec
    2026): ATM is 290 on the January future, not 320 on the stored December one; ref="future" still gives the old pick
    (the read-only comparison, strategies/atm_ref_diff). A January bar that is still forming is never read."""
    from bots.tradegenome_sentinel.options import catalog, position, series
    assert catalog.underlying("mcx_natgas")["atm_from"] == "expiry_future" and catalog.underlying("nifty")["atm_from"] == "future"
    pos = {"instrument": "options", "underlying": "mcx_natgas",
           "legs": [{"side": "buy", "kind": "CE", "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "month", "n": 0}, "lots": 1}]}
    got, _ = position.open_legs(pos, ms(18, 0), 1, Gas())
    assert got[0]["strike"] == 290.0 and got[0]["atm_from"] == "forward"
    got, _ = position.open_legs(pos, ms(18, 0), 1, Gas(jan_close=292.4))
    assert got[0]["strike"] == 290.0 and got[0]["atm_from"] == "Jan future" and got[0]["atm_ref"] == 292.4
    got, _ = position.open_legs(pos, ms(18, 0), 1, Gas(), ref="future")
    assert got[0]["strike"] == 320.0 and got[0]["atm_from"] == "future"
    from bots.tradegenome_sentinel.store import instrument_bars
    db = _Contracts(292.4)
    series.price_at(db, 72, ms(18, 0))
    assert "ts_utc <= %s" in db.sql[-1] and db.args[1] == instrument_bars._dt(ms(17, 59))  # the 18:00 bar is still forming


def test_atm_ref_diff_lists_the_rules_and_paper_trades_that_would_open_other_strikes(tmp_path, monkeypatch):
    """strategies/atm_ref_diff (read-only, for the owner's decision): a saved natgas rule whose trade opened on the
    front future's ATM (320) would open 290 on the January future; its paper trade is listed the same way."""
    import json as _json
    from bots.tradegenome_sentinel.strategies import atm_ref_diff, ir_eval
    pos = {"instrument": "options", "underlying": "mcx_natgas",
           "legs": [{"side": "buy", "kind": "CE", "strike": {"rule": "atm", "n": 0}, "expiry": {"rule": "month", "n": 0}, "lots": 1}]}
    ir = {"market": "mcx_natgas", "name": "Gas test", "position": pos}
    (tmp_path / "gas.v9.json").write_text(_json.dumps({"version_id": 9, "ir": ir}), encoding="utf-8")
    trade = {"entry_ms": ms(18, 0), "exit_ms": ms(18, 30), "side": "long", "status": "win", "entry": 320, "exit": 321}
    monkeypatch.setattr(ir_eval, "past_ir", lambda *a, **k: {"setups": [trade]})
    rows = atm_ref_diff.rules(minutes_of=lambda *a: {}, folder=tmp_path, chain_of=lambda ir: Gas(), now_ms=ms(23, 0), days=5)
    assert rows[0]["trades"] == 1 and rows[0]["moved"] == 1 and rows[0]["examples"][0]["now"] == [320.0] and rows[0]["examples"][0]["expiry"] == [290.0]
    paper = tmp_path / "paper"
    paper.mkdir()
    (paper / "v9__mcx_natgas.json").write_text(_json.dumps({"unit": "inr", "trades": [trade]}), encoding="utf-8")
    got = atm_ref_diff.paper(folder=paper, exports_folder=tmp_path, chain_of=lambda ir: Gas())
    assert got == [{"file": "v9__mcx_natgas.json", "entry_ms": trade["entry_ms"], "side": "long", "net_inr": None,
                    "now": [320.0], "expiry": [290.0], "moved": True}]
