"""doc 115: the leg trader end to end. A builder rule's paper trade (the real paper runner on a pretend chain) → dry run
at pretend broker prices → its exits; and One-click: offer → PIN → real order code against a pretend exchange."""
import json
from datetime import date

import pytest

from bots.tradegenome_sentinel.alerts import irpaper
from bots.tradegenome_sentinel.auto import approve, kill, legs_checks, legs_feed, legs_run
from bots.tradegenome_sentinel.auto import offers as O
from bots.tradegenome_sentinel.auto.legs import held
from bots.tradegenome_sentinel.broker import Refused, Unknown, rules, sidecar
from bots.tradegenome_sentinel.tests import test_sentinel_legs as X
from bots.tradegenome_sentinel.tests.test_sentinel_options_paper import export, minutes, row
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import Fake, ms

EXP = "2026-12-15"


class Broker(X.Exchange):
    """The pretend exchange with Kotak's contract list and the paper chain's own prices."""

    def __init__(self, clock, src):
        super().__init__(clock)
        self.src, self.lot, self.money = src, 65, 500_000.0

    def contract(self, leg, underlying, size=None):
        return {"token": f"{leg['strike']:.0f}{leg['kind']}", "symbol": f"NIFTY{leg['strike']:.0f}{leg['kind']}", "segment": "nse_fo", "lot": self.lot, "tick": 0.05, "expiry": leg["expiry"], "product": "NRML", "counts": "units"}

    def quotes(self, contracts):
        snap = self.src.snapshot(self.clock(), date.fromisoformat(EXP))
        out = {}
        for c in contracts:
            q = snap.chain[float(c["token"][:-2])][c["token"][-2:]]
            self.px[c["token"]] = q["ltp"]
            out[c["token"]] = {k: q[k] for k in ("bid", "ask", "ltp")}
        return out

    name = "kotak"

    def funds(self, venue):
        return self.money

    def orders_on(self):
        return True


class Day:
    def __init__(self, tmp_path, monkeypatch, spot=lambda t: 26000.0, one_click=False, exits=None, limits=True):
        self.t, self.root, self.said, self.state = ms(9, 10), tmp_path / "legs", [], {}
        class Now(Fake):  # the live chain never knows a price of later
            def times(s, expiry, lo, hi):
                return super().times(expiry, lo, min(hi, self.t))
        self.src, self.file = Now(spot), export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}] if exits is None else exits)
        self.row = row(self.file)
        monkeypatch.setattr(legs_feed, "FEED", self.root / "feed")
        monkeypatch.setattr(irpaper.time, "time", lambda: self.t / 1000)
        monkeypatch.setattr(irpaper, "PAPER", tmp_path / "paper")
        cfg = json.loads(json.dumps(rules.load()))
        cfg["entry"]["max_spread_pct"] = 5
        mine = {"fo_nse": "on", **{f"fo_nse_{n}": str(x["proposed"]) for n, x in cfg["limits"].items()}} if limits else {}
        cfg = rules.owned(cfg, {"account": {"master": "dry", "fo_broker": "kotak", **mine}, "builder_rules": {"rule-7": {"modes": {"nifty": {"INR": "one_click" if one_click else "off"}}}}})
        self.cfg, self.b, self.gate, self.stop = cfg, Broker(lambda: self.t, self.src), (True, ""), tmp_path / "STOP"
        self.start()

    def start(self):
        self.r = legs_run.Runner(self.b, self.root, cfg=lambda: self.cfg, tell=self.tell, gate=lambda f: self.gate, kill_path=self.stop, clock=lambda: self.t, sleep=self.sleep)

    def tell(self, text, buttons=None, reply_to=None):
        self.said.append((text, buttons))
        return len(self.said)

    def sleep(self, s):
        self.t += int(s * 1000)

    def to(self, h, m, paper=True):
        self.t = ms(h, m) + 5_000
        if paper:
            irpaper.step(self.state, self.row, minutes(ms(h, m)), None, lambda *a: None, None, chain=self.src)
        return self.r.step()

    def trade(self, real=False):
        return next((t for t in self.r.book.trades.values() if t["real"] is real), None)


def test_a_rule_on_paper_gets_a_dry_run_that_opens_follows_and_closes_with_nothing_sent(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, limits=False)
    assert d.to(9, 15) == []
    got = d.to(9, 21)
    assert [r["outcome"] for r in got] == ["dry"], got
    t = d.trade()
    assert t["state"] == "open" and [held(lg) for lg in t["legs"]] == [65, 65]
    assert {"the owner's switch", "stage", "risk of this trade", "the broker's order door"} & set(got[0]["missing_for_real"])
    assert d.to(11, 0) == [] and d.trade()["state"] == "open"  # seen once, never opened twice
    d.to(15, 17)
    t = d.trade()
    paper = json.loads((tmp_path / "paper" / "v7__nifty.json").read_text())["summary"]
    assert t["state"] == "closed" and paper["trades"] == 1
    assert t["money"]["net_inr"] == pytest.approx(paper["net_inr"], abs=150)  # the same trade; only minutes and ticks apart
    assert d.b.sent == [] and d.said == []


def test_the_rules_own_leg_stop_closes_that_leg_only(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, spot=lambda t: 26000.0 if t < ms(10, 30) else 26120.0, limits=False)
    e = json.loads(d.file.read_text())
    e["ir"]["position"]["leg_stop"] = {"pct": 40}
    e["ir"]["position"]["exits"] = []
    d.file.write_text(json.dumps(e))
    d.to(9, 21)
    d.to(11, 0)
    t = d.trade()
    assert t["state"] == "open" and {lg["kind"]: held(lg) for lg in t["legs"]} == {"CE": 0, "PE": 65}


def test_a_trade_the_rule_has_half_left_is_not_entered(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.to(9, 21)
    f = legs_feed.read(d.root / "feed")[0]
    sig = next(iter(f["trades"].values()))
    sig["legs"][0]["want"] = 0
    with pytest.raises(Refused, match="already closed a leg"):
        legs_run.plan(f, sig, d.b)


def pin(d, oid):
    O.approve(oid, d.t, d.r.approvals)


def test_one_click_is_offered_waits_for_the_pin_then_opens_and_closes_with_the_rule(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, one_click=True)
    assert sorted(r["outcome"] for r in d.to(9, 21)) == ["dry", "offered"]
    assert d.b.sent == [] and d.trade(True) is None  # an offer is not an order
    text, kb = d.said[-1]
    oid = kb["inline_keyboard"][0][0]["callback_data"].split("|")[1]
    assert oid.startswith("L") and "at most ₹" in text
    d.t += 30_000
    pin(d, oid)
    d.r.step()
    t = d.trade(True)
    assert t["state"] == "open" and sum(1 for s in d.b.sent if s[2] == "SL") == 2 and d.b.net() == {"26000CE": -65, "26000PE": -65}
    n = len(d.b.sent)
    pin(d, oid)
    d.r.step()
    assert len(d.b.sent) == n  # the same PIN twice is one trade
    d.start()  # a restart goes on from the files
    d.to(15, 17)
    assert d.trade(True)["state"] == "closed" and d.b.net() == {} and any("Result ₹" in s[0] for s in d.said)


def test_every_missing_yes_keeps_real_orders_out(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, one_click=True, limits=False)
    got = next(r for r in d.to(9, 21) if r["real"])
    assert got["outcome"] == "skip" and "limit is not set" in got["why"] and "real orders are off for NSE" in got["why"]
    for change in ("gate", "money", "hand", "stop", "late", "lease"):
        w = Day(tmp_path / change, monkeypatch, one_click=True) if (tmp_path / change).mkdir() is None else None
        w.to(9, 21)
        oid = next(k for k in O.load(w.r.offers_path))
        w.t += 30_000
        if change == "gate":
            w.gate = (False, "12 of 30 paper trades")
        elif change == "money":
            w.b.money = 1000.0
        elif change == "hand":
            w.b.positions = lambda: {"26000CE": -65}
        elif change == "stop":
            kill.stop("test", path=w.stop)
        elif change == "late":
            w.t += 10 * 60_000
        else:
            w.r.lease = lambda: (False, "another machine")
        pin(w, oid)
        w.r.step()
        assert w.b.sent == [] and w.trade(True) is None, change


def test_while_stopped_a_real_trade_is_told_and_left_with_its_stops(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, one_click=True)
    d.to(9, 21)
    pin(d, next(iter(O.load(d.r.offers_path))))
    d.r.step()
    kill.stop("test", path=d.stop)
    n = len(d.b.sent)
    d.to(15, 17)
    assert len(d.b.sent) == n and d.trade(True)["state"] == "open" and "stopped" in d.said[-1][0]
    kill.start(d.stop)
    d.t += 20_000
    d.r.step()
    assert d.trade(True)["state"] == "closed"


def test_a_silent_rule_opens_nothing_and_its_open_trade_says_so(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, one_click=True)
    d.to(9, 21)
    pin(d, next(iter(O.load(d.r.offers_path))))
    d.r.step()
    d.to(9, 40, paper=False)
    assert d.trade(True)["state"] == "open" and "silent" in d.said[-1][0]


def test_the_brokers_lot_must_be_ours_and_the_unit_known(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.b.lot = 75
    assert "the broker's lot is 75, ours 65" in d.to(9, 21)[0]["why"]
    assert rules.load()["brokers"]["kotak"]["quantity"] == {"nse": "units", "mcx": "units"}  # Kotak's own margin check, 27 Dec 2026


def test_real_orders_on_with_only_the_day_limit_set_sends_nothing(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch, one_click=True)  # exactly what the owner saved on 27 Dec 2026
    d.cfg = rules.owned(rules.load(), {"account": {"master": "dry", "fo_broker": "kotak", "fo_nse": "on", "fo_nse_day_loss_inr": "2500"}, "builder_rules": d.cfg["builder_rules"]})
    d.cfg["entry"] = {**d.cfg["entry"], "max_spread_pct": 5}
    got = next(r for r in d.to(9, 21) if r["real"])
    assert got["outcome"] == "skip" and "your ₹ limit is not set" in got["why"] and d.b.sent == []


def test_the_auto_trade_page_is_the_only_control(tmp_path, monkeypatch):
    off = rules.owned(rules.load(), None)  # the page cannot be read
    assert off["master"] == "off" and not any(off["real_orders"].values()) and not rules.one_click(off, 7, "nifty")
    assert all(rules.limit(off, n, True, v) is None for n in off["limits"] for v in ("nse", "mcx"))
    own = rules.owned(rules.load(), {"account": {"fo_nse_max_lots": "2", "fo_nse_day_loss_inr": "0"}})
    assert rules.limit(own, "max_lots", True, "nse") == 2 and rules.limit(own, "max_lots", True, "mcx") is None and rules.limit(own, "day_loss_inr", True, "nse") is None
    d = Day(tmp_path, monkeypatch, one_click=True)
    d.to(9, 21)
    d.cfg = {**d.cfg, "master": "off"}
    pin(d, next(iter(O.load(d.r.offers_path))))
    d.r.step()
    assert d.b.sent == [] and "OFF" in d.said[-1][0]
    (tmp_path / "b").mkdir()
    d = Day(tmp_path / "b", monkeypatch, one_click=True)
    d.cfg = {**d.cfg, "master": "off"}
    assert d.to(9, 21) == [] and d.r.book.trades == {}


def test_the_days_loss_and_the_new_trade_stay_under_the_day_limit(tmp_path, monkeypatch):
    for lost, taken in ((-1000, True), (-4500, False)):
        (tmp_path / str(lost)).mkdir()
        d = Day(tmp_path / str(lost), monkeypatch, one_click=True)
        d.r.book.save({"id": "Ldone", "real": True, "state": "closed", "underlying": "nifty", "done_ms": ms(9, 16), "money": {"net_inr": lost}, "legs": []})
        got = next(r for r in d.to(9, 21) if r["real"])
        assert (got["outcome"] == "offered") is taken, got["why"]


def test_an_mcx_trade_does_not_use_up_the_nse_limits(tmp_path, monkeypatch):
    for underlying, taken in (("mcx_crude", True), ("nifty", False)):
        (tmp_path / underlying).mkdir()
        d = Day(tmp_path / underlying, monkeypatch, one_click=True)
        d.r.book.save({"id": "Lother", "real": True, "state": "open", "underlying": underlying, "risk_inr": 3000, "legs": []})
        d.r.follow = lambda *a: None
        got = next(r for r in d.to(9, 21) if r["real"])
        assert (got["outcome"] == "offered") is taken, got["why"]


def test_a_new_broker_on_the_page_takes_new_trades_only(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.to(9, 21)
    other = Broker(lambda: d.t, d.src)
    other.name = "fyers"
    d.r.named = lambda n: {"kotak": d.b, "fyers": other}[n]
    d.cfg = {**d.cfg, "broker": {**d.cfg["broker"], "use": "fyers"}}
    d.to(15, 17)
    assert d.r.broker is other and d.trade()["broker"] == "kotak" and d.trade()["state"] == "closed"


def test_the_planned_loss_takes_the_tightest_limit():
    legs = [{"n": 1, "side": "sell", "kind": "CE", "entry": 100.0, "qty": 65}, {"n": 2, "side": "buy", "kind": "CE", "entry": 20.0, "qty": 65}]
    f = legs_checks.planned_loss
    assert f(legs, {}, {"max_loss_inr": -4000}, 100)[0] == 4000
    assert f(legs, {"exits": [{"kind": "loss_inr", "value": 1500}]}, {"max_loss_inr": -4000}, 100) == (1500, "the rule's own loss exit")
    assert f(legs, {"leg_rules": {"1": {"stop": {"unit": "pct", "value": 10}}, "2": {"stop": {"unit": "pts", "value": 5}}}}, {}, None)[0] == 650 + 325
    assert f([{**legs[0], "kind": "FUT"}], {}, {}, 100)[0] is None  # a bare future with no stop: refused


def test_a_brokers_answers_are_yes_no_or_not_known():
    answers = iter([(200, {"order_id": 7}), (409, {"detail": "margin"}), (504, {"detail": "no clear answer"}), (500, {})])
    k = sidecar.Kotak(http=lambda *a: next(answers))
    assert k.place({}) == "7"
    with pytest.raises(Refused, match="margin"):
        k.place({})
    for _ in range(2):
        with pytest.raises(Unknown):
            k.place({})
    net = sidecar.Kotak(http=lambda *a: (200, {"positions": [{"token": "1", "net": -65}, {"token": "1", "net": 65}]}))
    assert net.positions() == {"1": 0}
    with pytest.raises(RuntimeError, match="could not be read"):
        sidecar.Kotak(http=lambda *a: (502, {"detail": "x"})).orders()


def test_the_pin_goes_to_the_trader_whose_card_it_is(tmp_path):
    seen = []
    mk = lambda name: approve.Approver(lambda *a: {}, "t", "1", offers_path=tmp_path / f"{name}.json", approvals=tmp_path / name, protect_path=tmp_path / "p")  # noqa: E731
    a = approve.Approvers(mk("crypto"), mk("legs"))
    a.crypto.press, a.legs.press = lambda cb: seen.append("crypto"), lambda cb: seen.append("legs")
    for data in ("ap|abc", "ap|Labc", "apk|Labc|1", "lt|Lxyz"):
        a.press({"data": data})
    assert seen == ["crypto", "legs", "legs", "crypto"]
    a.unlocked_until = 5
    a.unlocked_until = 0
    assert a.crypto.unlocked_until == a.legs.unlocked_until == 0


def at(*a):
    from datetime import datetime
    from bots.tradegenome_sentinel.options import history
    return int(datetime(*a, tzinfo=history.IST).timestamp() * 1000)


def test_the_exchange_is_open_only_when_it_takes_orders(monkeypatch):
    from datetime import time
    from bots.tradegenome_sentinel.data.nse_calendar import Day as Row
    rows = {}
    monkeypatch.setattr(legs_checks, "_calendar_row", lambda venue, day: rows.get((venue, day.isoformat())))
    is_open = legs_checks.session_open
    assert [is_open("nse", at(2026, 12, 28, h, m)) for h, m in ((9, 5), (9, 15), (15, 29), (15, 30))] == [False, True, True, False]  # the pre-open takes none
    assert is_open("mcx", at(2026, 12, 28, 23, 50)) and not is_open("nse", at(2026, 12, 27, 11, 0)) and not is_open("", at(2026, 12, 28, 11, 0))
    rows["nse", "2027-01-26"] = Row(False, time(9, 15), time(15, 30))
    rows["mcx", "2027-01-26"] = Row(True, time(17, 0), time(23, 55))  # evening only
    assert not is_open("nse", at(2027, 1, 26, 11, 0)) and not is_open("mcx", at(2027, 1, 26, 11, 0)) and is_open("mcx", at(2027, 1, 26, 18, 0))


def test_a_leg_is_out_before_its_expiry(monkeypatch):
    monkeypatch.setattr(legs_checks, "_calendar_row", lambda venue, day: None)
    late = lambda exp, venue, *a: legs_checks.last_call(exp, venue, at(*a), rules.load())  # noqa: E731
    assert not late("2026-12-29", "nse", 2026, 12, 29, 15, 19) and late("2026-12-29", "nse", 2026, 12, 29, 15, 20)
    assert not late("2027-01-18", "mcx", 2027, 1, 15, 23, 44) and late("2027-01-18", "mcx", 2027, 1, 15, 23, 45)  # a Monday expiry is left on Friday
    assert late("2027-01-18", "mcx", 2027, 1, 18, 9, 1)


def test_a_trade_the_rule_forgot_is_closed_on_its_last_day(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.to(9, 21)
    monkeypatch.setattr(legs_checks, "last_call", lambda *a: True)
    d.to(10, 0)
    assert d.trade()["state"] == "closed" and "expiry" in d.trade()["why"]


def test_a_rule_that_changes_all_its_legs_at_once_keeps_its_trade(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.to(9, 21)
    d.t = ms(10, 0)
    f = legs_feed.read(d.root / "feed")[0]
    x = next(iter(f["trades"].values()))
    f["at_ms"] = d.t
    x["legs"] = [{**lg, "want": 0} for lg in x["legs"]] + [{**lg, "slot": f"{lg['n'] + 10}.0", "strike": lg["strike"] + 100, "at_ms": d.t, "want": lg["lots"],
                                                              "entry": d.src.snapshot(d.t, date.fromisoformat(EXP)).chain[lg["strike"] + 100][lg["kind"]]["ltp"]} for lg in x["legs"]]
    d.r.follow(d.trade(), [f])
    t = d.trade()
    assert t["state"] == "open" and [held(lg) for lg in t["legs"]] == [0, 0, 65, 65], (t.get("stuck"), [lg.get("ended") for lg in t["legs"]])


def test_the_first_minutes_of_a_day_are_not_called_silent(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)
    d.to(9, 21)
    f = legs_feed.read(d.root / "feed")
    monkeypatch.setattr(legs_checks, "hours", lambda venue, now: (ms(10, 0), ms(15, 30)))
    for h, m, silent in ((10, 2, False), (10, 6, True)):
        d.t = ms(h, m)
        d.r.follow(d.trade(), f)
        assert ("silent" in (d.trade()["stuck"] or "")) is silent, (h, m)


def test_one_leg_that_ran_away_stops_the_trade_before_the_first_order(tmp_path, monkeypatch):
    d = Day(tmp_path, monkeypatch)  # 28 Dec 2026: the call was sold, then bought back because the put had moved 20.6%
    real = d.b.quotes
    d.b.quotes = lambda cs: {k: {n: v * (0.8 if k.endswith("PE") else 1.2) for n, v in q.items()} for k, q in real(cs).items()}
    got = d.to(9, 21)
    assert got[0]["outcome"] == "skip" and "price moved" in got[0]["why"] and "leg 2" in got[0]["why"] and "leg 1" not in got[0]["why"]
    assert d.trade() is None and d.b.sent == []


def test_two_lots_a_leg_run_dry_but_are_never_offered(tmp_path, monkeypatch):
    """29 Dec 2026: natural gas mini sells 2 lots a leg, and its dry run was skipped for limits that only guard real money."""
    real = legs_run.plan
    monkeypatch.setattr(legs_run, "plan", lambda *a, **k: [{**lg, "lots": lg["lots"] * 2, "qty": lg["qty"] * 2, "quantity": lg["quantity"] * 2} for lg in real(*a, **k)])
    (tmp_path / "a").mkdir(), (tmp_path / "b").mkdir()
    dry = Day(tmp_path / "a", monkeypatch)
    got = dry.to(9, 21)
    assert got[0]["outcome"] == "dry" and {"lots", "order size"} <= set(got[0]["missing_for_real"]) and dry.trade()["state"] == "open"
    one = Day(tmp_path / "b", monkeypatch, one_click=True)
    one.to(9, 21)
    assert any("not offered" in text and "lots" in text for text, _ in one.said) and one.b.sent == []
