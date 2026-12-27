"""The every-second check of open paper trades (owner 27 Dec 2026 "Yes build it"): the same rule on live prices, steadied
against an odd print, back to the stored prices when the live ones stop, and both results side by side."""
from __future__ import annotations

import json

import pytest

from bots.tradegenome_sentinel.alerts import irpaper, legwatch
from bots.tradegenome_sentinel.auto import legs_feed
from bots.tradegenome_sentinel.options import position, seconds
from bots.tradegenome_sentinel.tests.test_sentinel_live_tick import _fyers_ticks_module
from bots.tradegenome_sentinel.tests.test_sentinel_options_paper import export, minutes, row
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import EXP, Fake, chart_trade, ms, straddle

SEC = 1000
CFG = seconds.settings()


class Bus:
    """The few Redis calls the watcher makes."""

    def __init__(self):
        self.d = {}

    def set(self, k, v, ex=None):
        self.d[k] = str(v)

    def get(self, k):
        return self.d.get(k)

    def mget(self, ks):
        return [self.d.get(k) for k in ks]

    def quotes(self, now, ce, pe):
        self.set(legwatch.ALIVE, now)
        for s, p in (("NFO:CE", ce), ("NFO:PE", pe)):
            self.set(legwatch.QUOTE + s, json.dumps({"at": now, "p": p, "b": p - 0.5, "a": p + 0.5}))


def rows(*xs):
    return [[t, {"2026-12-15|26000|CE": [c - 0.5, c + 0.5, c], "2026-12-15|26000|PE": [p - 0.5, p + 0.5, p]}] for t, c, p in xs]


def test_one_odd_price_is_passed_over_and_a_real_move_counts_from_its_second_second():
    s = seconds.Steady(3)
    assert [s.add(b, b + 1, b) for b in (100, 100)] == [None, None]
    assert s.add(100, 101, 100) == [100, 101, 100]
    assert s.add(180, 181, 180)[0] == 100 and s.add(100, 101, 100)[0] == 100
    s.add(130, 131, 130)
    assert s.add(131, 132, 131)[0] == 130
    s.add(None, 132, 131)
    assert s.add(None, 132, 131)[0] is None, "no bid for most of the seconds is no bid"


def test_the_same_evaluator_closes_at_the_second_and_a_gap_falls_back_to_the_stored_minutes():
    base, pos = Fake(lambda t: 26000.0), straddle(exits=[{"kind": "loss_inr", "value": 2000}])
    plain = position.run(pos, chart_trade(ms(9, 20), ms(15, 15)), base)
    assert plain["exit_kind"] == "time"
    at = ms(9, 31) + 7 * SEC
    ce, pe = (plain["legs"][i]["entry"] for i in (0, 1))
    live = rows((at - SEC, ce, pe), (at, ce + 40, pe))
    r = position.run(pos, chart_trade(ms(9, 20), ms(15, 15)), seconds.SecondsChain(base, live, 10 * SEC))
    assert (r["exit_kind"], r["exit_ms"]) == ("loss_inr", at) and r["legs"][0]["exit"] == pytest.approx(ce + 40.5)
    quiet = position.run(pos, chart_trade(ms(9, 20), ms(15, 15)), seconds.SecondsChain(base, rows((at, ce, pe)), 10 * SEC))
    assert (quiet["exit_kind"], quiet["net_inr"]) == ("time", plain["net_inr"]), "after the last live price the stored ones decide"


def test_a_trade_is_followed_every_second_and_both_results_land_on_the_card(tmp_path):
    """The whole path: the paper runner opens it, the watcher asks for its legs, prices them and closes at the second;
    the minute check never saw the move and closes by the clock."""
    p = export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}])
    folder, base, state, sent, bus = tmp_path / "paper", Fake(lambda t: 26000.0), {}, [], Bus()
    now = {"ms": 0}
    feeds = lambda: legs_feed.read(folder / "legs-feed")  # noqa: E731
    w = legwatch.Watch(bus, lambda lg, und: f"NFO:{lg['kind']}", chain_of=lambda ir: base, export=irpaper.export, feeds=feeds, record_to=folder / "seconds", rows=tmp_path / "rows")

    def runner(h, m):
        irpaper.step(state, row(p), minutes(ms(h, m)), None, lambda s, x, e: sent.append((s, irpaper.text(s, x, e, "NIFTY"))), folder, chain=base)
        for f in (folder / "legs-feed").glob("*.json"):  # written now, in this test's clock
            body = json.loads(f.read_text())
            f.write_text(json.dumps(body | {"at_ms": now["ms"]}))

    def second(t, ce=None, pe=None):
        now["ms"] = t
        if ce:
            bus.quotes(t, ce, pe)
        w.step(t)

    now["ms"] = ms(9, 21)
    runner(9, 21)
    leg = feeds()[0]["trades"]
    (key, t), = leg.items()
    ce, pe = (x["entry"] for x in t["legs"])
    second(ms(9, 21) + SEC)
    assert json.loads(bus.d[legwatch.WANT]) == ["NFO:CE", "NFO:PE"]
    for k in range(2, 20):
        second(ms(9, 21) + k * SEC, ce + (200 if k == 9 else 0), pe)  # one odd price
    assert legwatch.record(7, "nifty", folder / "seconds")["trades"][key]["state"] == "open"
    w = legwatch.Watch(bus, w.symbol_of, chain_of=lambda ir: base, export=irpaper.export, feeds=feeds, record_to=folder / "seconds", rows=tmp_path / "rows")  # restarted: it goes on
    for k in range(20, 60):
        second(ms(9, 21) + k * SEC, ce + (60 if 30 <= k < 36 else 0), pe)
    got = legwatch.record(7, "nifty", folder / "seconds")["trades"][key]
    assert (got["state"], got["exit_kind"], got["exit_ms"]) == ("closed", "loss_inr", ms(9, 21) + 31 * SEC), "two seconds past the limit, not one"
    assert [s for s, _ in sent] == ["ready", "entered"]
    now["ms"] = ms(15, 17)
    runner(15, 17)
    second(ms(15, 17) + SEC)
    got = legwatch.record(7, "nifty", folder / "seconds")
    assert got["trades"][key]["state"] == "final" and got["trades"][key]["minute"]["exit_kind"] == "time" and got["summary"]["trades"] == 1
    assert got["summary"]["net_inr"] < -2000 < got["summary"]["minute_net_inr"]
    runner(15, 18)
    assert [s for s, _ in sent] == ["ready", "entered", "result", "seconds"]
    assert "Checked every second: −₹" in sent[-1][1] and "Checked every minute: +₹" in sent[-1][1]
    second(ms(15, 19))
    assert not w.open and key in w.over
    assert json.loads((folder / "v7__nifty.json").read_text())["summary"]["trades"] == 1, "the record that counts is the runner's"


def test_when_live_prices_stop_the_owner_is_told_once(tmp_path):
    p = export(tmp_path, exits=[])
    folder, base, state, sent, bus = tmp_path / "paper", Fake(lambda t: 26000.0), {}, [], Bus()
    run = lambda h, m: irpaper.step(state, row(p), minutes(ms(h, m)), None, lambda s, x, e: sent.append((s, irpaper.text(s, x, e, "NIFTY"))), folder, chain=base)  # noqa: E731
    run(9, 21)
    feed = legs_feed.read(folder / "legs-feed")[0]
    w = legwatch.Watch(bus, lambda lg, und: f"NFO:{lg['kind']}", chain_of=lambda ir: base, export=irpaper.export, feeds=lambda: [feed | {"at_ms": now}], record_to=folder / "seconds", rows=tmp_path / "rows")
    for k in range(0, 200):
        now = ms(9, 21) + k * SEC
        if k < 30:
            bus.quotes(now, 80, 80)
        w.step(now)
    run(9, 25)
    run(9, 26)
    assert [s for s, _ in sent] == ["ready", "entered", "live_off"] and "Live prices stopped at" in sent[-1][1]


def test_the_fyers_job_keeps_a_wanted_legs_bid_ask_and_last_price():
    m = _fyers_ticks_module()
    leg = "NSE:NIFTY26D1526000CE"
    msg = {"ltp": 81.2, "bid_price": 81.0, "ask_price": 81.4, "exch_feed_time": 1796968323, "type": "sf", "symbol": leg}
    assert m.quote_of(msg, {leg}) == (leg, {"p": 81.2, "b": 81.0, "a": 81.4})
    assert m.quote_of({**msg, "bid_price": 0}, {leg})[1]["b"] is None
    assert m.quote_of(msg, set()) is None and m.quote_of({"s": "ok"}, {leg}) is None
    bus = Bus()
    assert m.wanted(bus) == []
    bus.set(m.WANT, json.dumps([leg, 5, "x"]))
    assert m.wanted(bus) == [leg]
    assert (m.WANT, m.ALIVE, m.QUOTE) == (legwatch.WANT, legwatch.ALIVE, legwatch.QUOTE)
    assert EXP


def test_the_fyers_job_subscribes_a_new_leg_on_its_open_socket(monkeypatch, tmp_path):
    import sys
    import types
    m, bus, asked = _fyers_ticks_module(), Bus(), []
    bus.delete, bus.xadd = lambda *ks: [bus.d.pop(k, None) for k in ks], lambda *a, **k: asked.append("tick")
    leg = "NSE:NIFTY26D1526000CE"
    bus.set(m.WANT, json.dumps([leg]))
    bus.set(m.QUOTE + leg, "an old connection's price")

    class Socket:
        def __init__(self, **kw):
            self.kw = kw

        def connect(self):
            self.kw["on_connect"]()

        def subscribe(self, symbols, data_type):
            asked.append(symbols)
            if leg in symbols:
                assert m.QUOTE + leg not in bus.d
                self.kw["on_message"]({"ltp": 81.2, "bid_price": 81.0, "ask_price": 81.4, "exch_feed_time": 1796968323, "symbol": leg})
                self.kw["on_close"]("done")

        def close_connection(self):
            pass

    (tmp_path / "token").write_text('{"access_token": "x"}')
    ws = types.ModuleType("fyers_apiv3.FyersWebsocket")
    ws.data_ws = types.SimpleNamespace(FyersDataSocket=Socket)
    monkeypatch.setitem(sys.modules, "fyers_apiv3", types.ModuleType("fyers_apiv3"))
    monkeypatch.setitem(sys.modules, "fyers_apiv3.FyersWebsocket", ws)
    monkeypatch.setitem(sys.modules, "config", types.SimpleNamespace(TOKEN_FILE=tmp_path / "token", CLIENT_ID="id", STORAGE=tmp_path))
    m.run_once({"NSE:NIFTY50-INDEX": "NSE:NIFTY:INDEX"}, bus)
    assert asked == [["NSE:NIFTY50-INDEX"], [leg]]
    assert json.loads(bus.d[m.QUOTE + leg])["b"] == 81.0 and int(bus.d[m.ALIVE]) > 0
