"""Paper trading for rules with option legs (owner 21 Dec 2026 "Ok to go save and backtest and paper test"): the sample
NIFTY 09:20 straddle on paper. The chart finds the moment, the legs are priced on the chain (a fake stands in for the
live stored chain) by the backtest's own evaluator; cards go once per step; the record is in rupees after charges."""
from __future__ import annotations

import json
from datetime import date, datetime, timezone
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.alerts import irpaper
from bots.tradegenome_sentinel.options import position
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import IST, Fake, ms

REPO = Path(__file__).resolve().parents[3]
MIN = 60_000
SAMPLE = REPO / "storage" / "bot-sentinel" / "strategy-ir" / "nifty-0920-straddle.v1.json"


def minutes(upto: int, spot=26000.0) -> dict:
    t0 = ms(9, 15)
    return {t: (spot, spot + 1, spot - 1, spot) for t in range(t0, min(upto, ms(15, 30)) + 1, MIN)}


def export(tmp_path, exits=None) -> Path:
    e = json.loads(SAMPLE.read_text(encoding="utf-8"))
    if exits is not None:
        e["ir"]["position"]["exits"] = exits
    p = tmp_path / "nifty-0920-straddle.v7.json"
    p.write_text(json.dumps(e), encoding="utf-8")
    irpaper._exports.clear()
    return p


def row(p: Path) -> dict:
    return {"version_id": 7, "ir_file": str(p), "market": "nifty", "stage": "paper",
            "since": datetime(2026, 12, 14, 0, 0, tzinfo=IST).astimezone(timezone.utc).isoformat()}


def test_the_straddle_on_paper_sends_ready_entered_result_once_and_keeps_a_rupee_record(tmp_path):
    p = export(tmp_path, exits=[])  # no money exits: the 15:15 time exit closes it
    src, state, sent, folder = Fake(lambda t: 26000.0), {}, [], tmp_path / "paper"
    send = lambda step, x, e: sent.append((step, x))
    assert irpaper.step(state, row(p), minutes(ms(9, 10)), None, send, folder, chain=src) == []  # before the start
    irpaper.step(state, row(p), minutes(ms(11, 0)), None, send, folder, chain=src)
    assert [s for s, _ in sent] == ["ready", "entered"]
    x = sent[-1][1]
    assert x["position"]["status"] == "open" and [lg["kind"] for lg in x["position"]["legs"]] == ["CE", "PE"]
    rec = json.loads((folder / "v7__nifty.json").read_text())
    assert rec["unit"] == "inr" and rec["summary"]["trades"] == 0
    words = irpaper.text("entered", x, json.loads(p.read_text()), "NIFTY")
    assert "Sold 26,000 call, 1 lot, 2026-12-15: at" in words and "Price 26000, strike at the price" in words and "Sold 26,000 put" in words
    irpaper.step(state, row(p), minutes(ms(11, 0)), None, send, folder, chain=src)
    assert len(sent) == 2  # same minute: nothing again
    irpaper.step(state, row(p), minutes(ms(15, 20)), None, send, folder, chain=src)
    assert [s for s, _ in sent] == ["ready", "entered", "result"]
    done = sent[-1][1]["position"]
    want = position.run(json.loads(p.read_text())["ir"]["position"], {"side": "long", "entry_ms": ms(9, 20), "exit_ms": ms(15, 16),
                                                                       "exit_kind": "time"}, src)
    assert done["net_inr"] == pytest.approx(want["net_inr"]) and done["status"] == "win"  # same price as the backtest
    rec = json.loads((folder / "v7__nifty.json").read_text())
    assert rec["summary"]["trades"] == 1 and rec["summary"]["net_inr"] == pytest.approx(done["net_inr"])
    assert rec["summary"]["charges_inr"] > 0 and rec["trades"][0]["legs"] and rec["trades"][0]["position_exit"] == "time"
    assert "Result: win +₹" in irpaper.text("result", sent[-1][1], json.loads(p.read_text()), "NIFTY")
    irpaper.step(state, row(p), minutes(ms(15, 30)), None, send, folder, chain=src)
    assert len(sent) == 3


def test_a_money_exit_closes_the_paper_trade_before_the_chart_does(tmp_path):
    p = export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}])
    path = lambda t: 26000.0 if t < ms(10, 30) else 26400.0
    src, state, sent = Fake(path), {}, []
    irpaper.step(state, row(p), minutes(ms(11, 0)), None, lambda s, x, e: sent.append((s, x)), tmp_path, chain=src)
    assert [s for s, _ in sent] == ["ready", "entered", "result"]
    pos = sent[-1][1]["position"]
    assert pos["exit_kind"] == "loss_inr" and pos["exit_ms"] == ms(10, 30) and pos["status"] == "loss"
    assert json.loads((tmp_path / "v7__nifty.json").read_text())["summary"]["trades"] == 1


def test_no_chain_price_means_no_trade_and_one_closing_card(tmp_path):
    p = export(tmp_path, exits=[])
    gap = {t for t in range(ms(9, 15), ms(15, 31), 5 * MIN)}
    sent = []
    irpaper.step({}, row(p), minutes(ms(11, 0)), None, lambda s, x, e: sent.append((s, x)), tmp_path, chain=Fake(lambda t: 26000.0, gap=gap))
    assert [s for s, _ in sent] == ["ready", "result"] and not sent[-1][1]["position"]["opened"]
    assert irpaper.text("result", sent[-1][1], json.loads(p.read_text()), "NIFTY").splitlines()[-1].startswith("No trade:")
    assert json.loads((tmp_path / "v7__nifty.json").read_text())["summary"]["trades"] == 0


def test_the_saved_straddle_starts_at_0920_on_its_15m_chart():
    """The builder saved it with 15M candles and a 09:20 start (off the 15M grid): the 1M candle closing at 09:20 starts it."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ir = json.loads(SAMPLE.read_text(encoding="utf-8"))["ir"]
    rows = ir_eval.run_day(minutes(ms(15, 29)), date(2026, 12, 14), ir)
    assert len(rows) == 1 and rows[0]["conf_ms"] == rows[0]["entry_ms"] == ms(9, 20) and rows[0]["exit_kind"] == "time"


def page(tmp_path, monkeypatch, stages=True, market="nifty") -> dict:
    """The Strategies page's files for the sample straddle: approved rule 7, on paper, backtest 12 with two trades."""
    from bots.tradegenome_sentinel.strategies import ir_eval, tracker
    p = export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}])
    e = json.loads(p.read_text()) | {"version_id": 7, "version_number": 5}
    e["ir"]["market"] = market
    p.write_text(json.dumps(e))
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    monkeypatch.setattr(tracker, "IR_PAPER", tmp_path / "paper")
    monkeypatch.setattr(tracker, "IR_RUNS", tmp_path)
    leg = {"n": 1, "side": "sell", "kind": "CE", "strike": 26000, "expiry": "2026-12-15", "entry": 100, "exit": 90, "qty": 65, "lots": 1, "exit_ms": ms(10, 0)}
    (tmp_path / "run-12.json").write_text(json.dumps({"trade_list": [{"entry_ms": ms(9, 20) - d * 86_400_000, "conf_ms": ms(9, 20) - d * 86_400_000, "exit_ms": ms(15, 15), "net_inr": v,
                                                                      "legs": [leg, {**leg, "n": 2, "kind": "PE"}]} for d, v in ((3, 1500.0), (2, None), (1, -700.0))]}))
    if stages:
        irpaper.keep_stages([{"version_id": 7, "version_number": 5, "run_id": 12, "ir_key": e["ir"]["key"], "ir_file": str(p), "market": market, "stage": "paper", "since": "2026-12-14T03:30:00+00:00"}], tmp_path / "paper")
    return row(p)


def test_the_strategies_page_shows_a_builder_rule_in_today_and_in_rupees(tmp_path, monkeypatch):
    """Owner 28 Dec 2026: "nifty straddel paper test must on. But I am not seeing on sentinal": every period left out the builder's rules."""
    from bots.tradegenome_sentinel.strategies import periods, tracker
    r = page(tmp_path, monkeypatch)
    now = datetime.fromtimestamp(ms(11, 30) / 1000, timezone.utc)
    see = lambda: next(c for c in tracker.overview(now, {}, None, lambda mk: periods.resolve("today", mk, now))["cards"] if c["id"] == "nifty-0920-straddle" and c["market"]["key"] == "nifty")  # noqa: E731
    c = see()  # before its first trade
    assert (c["status"], c["cur"], c["paper"]["trades"], c["period"]["stats"]["trades"]) == ("paper", "₹", 0, 0) and not c["period"].get("error")
    assert c["backtest"]["trades"] == 2 and c["backtest"]["net_usd"] == 800.0  # the day without prices is no trade
    state = {}
    irpaper.step(state, r, minutes(ms(9, 40)), None, lambda *a: None, tmp_path / "paper", chain=Fake(lambda t: 26000.0))
    assert see()["period"]["stats"]["open"] == 1
    irpaper.step(state, r, minutes(ms(11, 0)), None, lambda *a: None, tmp_path / "paper", chain=Fake(lambda t: 26000.0 if t < ms(10, 30) else 26400.0))
    net = json.loads((tmp_path / "paper" / "v7__nifty.json").read_text())["summary"]["net_inr"]
    c = see()
    assert c["period"]["stats"]["trades"] == 1 and c["period"]["stats"]["net_usd"] == pytest.approx(net) and c["paper"]["net_usd"] == pytest.approx(net)
    d = tracker.detail_cached("nifty-0920-straddle", "nifty", None, None)
    assert d["paper"]["setups"][0]["side"] == "sell call + put" and d["strategy"]["rules"] and "_raw" not in d
    irpaper.keep_stages([], tmp_path / "paper")
    assert see()["status"] == "paused"


def test_an_mcx_rule_gets_its_own_market_on_the_strategies_page(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.strategies import periods, tracker
    page(tmp_path, monkeypatch, market="mcx_natgas")
    now = datetime.fromtimestamp(ms(23, 0) / 1000, timezone.utc)
    out = tracker.overview(now, {}, None, lambda mk: periods.resolve("today", mk, now))
    assert out["markets"][-1]["label"] == "Natural gas MCX" and len(out["markets"]) == len(tracker.registry()["markets"]) + 1
    c = next(c for c in out["cards"] if c["market"]["key"] == "mcx_natgas" and c["id"] == "nifty-0920-straddle")
    assert c["status"] == "paper" and c["period"]["first"] == "2026-12-14" and not c.get("error")


def test_telegram_says_when_one_leg_closes_and_enters_again(tmp_path):
    p = export(tmp_path, exits=[])
    e = json.loads(p.read_text())
    for lg in e["ir"]["position"]["legs"]:
        lg["exit"] = {"stop": {"unit": "pct", "value": 25}, "then": "stay", "again": {"how": "first_price", "times": 1, "until": "14:00"}}
    p.write_text(json.dumps(e))
    irpaper._exports.clear()
    src, state, sent = Fake(lambda t: 26000.0 if t < ms(10, 30) or t >= ms(12, 0) else 26150.0), {}, []
    send = lambda s, x, e: sent.append((s, irpaper.text(s, x, e, "NIFTY")))  # noqa: E731
    for h, m in ((10, 0), (10, 31), (10, 32), (12, 6), (12, 7)):
        irpaper.step(state, row(p), minutes(ms(h, m)), None, send, tmp_path, chain=src)
    assert [s for s, _ in sent] == ["ready", "entered", "leg", "leg"]
    out, again = sent[2][1], sent[3][1]
    assert "26,000 call closed by its stop" in out and "Still open: sold 26,000 put, now " in out and "Whole trade now: " in out
    assert "Sold the 26,000 call again at " in again and "sold 26,000 call, now" in again


class StoredConn:
    """The two chain tables as history.Chain reads them: a capture a minute, only those stored by `now` (T40 27 Dec 2026)."""

    def __init__(self, price):
        self.price, self.now, self.reads, self.lists, self.whole = price, 0, 0, 0, 0

    def cursor(self):
        return self

    def __enter__(self):
        return self

    def __exit__(self, *a):
        pass

    def rollback(self):
        self.reads += 1

    def execute(self, sql, a):
        at = list(range(ms(9, 15) + 5000, self.now + 1, MIN))
        if "DISTINCT expiry_date" in sql:
            self.rows = [(date(2026, 12, 15),)] if at else []
        elif "captured_at, source" in sql:
            self.lists += 1
            self.rows = [(t // MIN, datetime.fromtimestamp(t / 1000, timezone.utc).replace(tzinfo=None), "kotak") for t in at]
        elif "MAX(captured_at)" in sql:
            self.rows = [(datetime.fromtimestamp(at[-1] / 1000, timezone.utc).replace(tzinfo=None),)] if at else [(None,)]
        elif "SELECT id, future_ref" in sql:
            self.rows = [(c, 26000.0) for c in a[0]]
        elif "capture_id IN" in sql:
            self.rows = [(c, float(k), p, p - 0.5, p + 0.5, p, p - 0.5, p + 0.5, 1, 1) for c in a[0] for k in a[1] for p in [self.price(c * MIN + 5000)]]
        elif "SELECT future_ref" in sql:
            self.rows = [(26000.0,)]
        else:
            self.whole += 1
            p = self.price(a[0] * MIN + 5000)
            self.rows = [(k, p, p - 0.5, p + 0.5, p, p - 0.5, p + 0.5, 1, 1) for k in (25950, 26000, 26050)]

    def fetchall(self):
        return self.rows

    def fetchone(self):
        return self.rows[0] if self.rows else None


def test_the_live_chain_is_kept_and_an_open_paper_trade_sees_every_new_price(tmp_path, monkeypatch):
    """The runner keeps one chain for the day. It once kept the day's first list of captures too, so an open trade never
    saw a later price: no stop, no loss limit, and the 09:20 price again at the close."""
    from bots.tradegenome_sentinel.options import history
    conn, made = StoredConn(lambda t: 100.0 if t < ms(10, 30) else 160.0), []
    monkeypatch.setattr(position, "chain_for", lambda ir: made.append(1) or history.Chain(conn, "NIFTY"))
    irpaper.drop_chains()
    p, state, sent = export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}]), {}, []
    for h, m in ((9, 21), (9, 22), (10, 29), (10, 31)):
        conn.now = ms(h, m) + 5000
        irpaper.step(state, row(p), minutes(ms(h, m)), None, lambda s, x, e: sent.append((s, x)), tmp_path)
    assert [s for s, _ in sent] == ["ready", "entered", "result"] and len(made) == 1 and conn.reads == 4
    pos = sent[-1][1]["position"]
    assert pos["exit_kind"] == "loss_inr" and pos["exit_ms"] == ms(10, 30) + 5000 and [lg["exit"] for lg in pos["legs"]] == [160.5, 160.5]
    assert conn.whole <= 3, "an open trade reads its own strikes, not every whole chain of the day again each minute"
    irpaper.drop_chains()


def test_the_story_of_a_straddle_trade_tells_the_legs_and_the_rupees():
    """Owner 21 Dec 2026 ("historical story view"): a backtest trade's story ›: the 09:20 start, the legs sold with their
    fills, and the result in rupees after charges (not the chart's BUY order)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ir = json.loads(SAMPLE.read_text(encoding="utf-8"))["ir"]
    src = Fake(lambda t: 26000.0 if t < ms(10, 30) else 26400.0)
    st = ir_eval.story(ir, minutes(ms(15, 29)), ms(9, 20), key="v1|x", price=lambda x: position.run(ir["position"], x, src))
    assert st["head"] == "Short straddle · NIFTY 09:20 straddle"
    steps = {s["step"]: s["text"] for s in st["steps"]}
    assert list(steps) == ["At a time", "In the trade", "Result"] and "Order placed" not in steps
    assert "sold the 26000 call at ₹" in steps["In the trade"] and "26000 put" in steps["In the trade"] and "09:20 IST" in steps["In the trade"]
    assert steps["Result"].startswith("loss reached at 10:30 IST: −₹") and "in all (loss). Why: NIFTY hardly moved in 70 min; the 26000 call went ₹84.7 → ₹" in steps["Result"]
    chart = ir_eval.story(ir, minutes(ms(15, 29)), ms(9, 20), key="v1|x")  # no pricing: the chart story as before
    assert any(s["step"] == "Order placed" for s in chart["steps"])


class Oct12:
    """The owner's 12 Oct 2026 short straddle (T40 smartapi captures every 2 min, 22700, expiry 13 Oct)."""
    EXP = date(2026, 10, 13)
    ROWS = {(9, 19): (22677.0, 57.5, 57.65, 131.1, 131.35), (9, 21): (22660.0, 56.35, 56.55, 137.8, 138.1),
            (9, 23): (22633.0, 50.2, 50.3, 159.85, 160.15), (9, 25): (22605.0, 39.55, 39.65, 197.45, 197.9)}

    @staticmethod
    def at(h, m):
        return int(datetime(2026, 10, 12, h, m, tzinfo=IST).timestamp() * 1000)

    def caps(self):
        return {self.at(h, m): v for (h, m), v in self.ROWS.items()}

    def expiries(self, day):
        return [self.EXP, date(2026, 10, 20)]

    def times(self, expiry, lo, hi):
        return [t for t in self.caps() if lo <= t <= hi] if expiry == self.EXP else []

    def snapshot(self, at, expiry):
        from bots.tradegenome_sentinel.options import history
        got = [t for t in self.caps() if t <= at and at - t <= 10 * MIN]
        if expiry != self.EXP or not got:
            return None
        t = max(got)
        fut, cb, ca, pb, pa = self.caps()[t]
        chain = {float(k): {"CE": {"ltp": None, "bid": None, "ask": None}, "PE": {"ltp": None, "bid": None, "ask": None}} for k in range(22500, 22950, 50)}
        chain[22700.0] = {"CE": {"ltp": (cb + ca) / 2, "bid": cb, "ask": ca}, "PE": {"ltp": (pb + pa) / 2, "bid": pb, "ask": pa}}
        return history.Snap(ms=t, chain=chain, future=fut, source="smartapi")


def test_the_money_line_shows_where_a_loss_crossed_its_limit_between_two_stored_prices():
    """Owner 21 Dec 2026 ("ui ux must be easy to understand so that analysis why fails"): the 12 Oct straddle."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ir = json.loads(SAMPLE.read_text(encoding="utf-8"))["ir"]
    ir["position"]["exits"] = [{"kind": "loss_inr", "value": 700}, {"kind": "profit_inr", "value": 3000}]
    src, at = Oct12(), Oct12.at
    spot = {(9, 19): 22601.3, (9, 21): 22584.3, (9, 23): 22557.5, (9, 25): 22528.7}
    t0 = at(9, 15)
    mins, px = {}, 22610.0
    for k in range(0, 375):
        t = t0 + k * MIN
        hm = (9 + (15 + k) // 60, (15 + k) % 60)
        px = spot.get(hm, px)
        mins[t] = (px, px + 1, px - 1, px)
    st = ir_eval.story(ir, mins, at(9, 20), key="v30|x", price=lambda x: position.run(ir["position"], x, src, path=True))
    steps = {s["step"]: s["text"] for s in st["steps"]}
    assert "sold the 22700 call at ₹57.5 and sold the 22700 put at ₹131.1" in steps["In the trade"]
    assert "expires tomorrow" in steps["In the trade"]
    assert "picked from the NIFTY future (22,677 → 22,700) while the NIFTY index was at 22,601.3" in steps["In the trade"]
    assert steps["Result"].startswith("loss reached at 09:23 IST: −₹")
    assert "Why: NIFTY fell" in steps["Result"] and "the 22700 put went ₹131.1 → ₹160.15" in steps["Result"]
    (c,) = st["charts"]
    assert c["kind"] == "pnl_path" and c["title"] == "Your money, minute by minute" and len(c["points"]) == 3  # the start, 09:21, 09:23
    assert {g["label"] for g in c["guides"]} == {"Loss limit −₹700", "Profit target +₹3,000"}
    assert c["note"].startswith("Crossed −₹700 between 09:21 (−₹") and "09:23 (−₹" in c["note"] and "every 2 min" in c["note"]
    assert c["table"]["cols"] == ["Time", "Money", "NIFTY", "22700 CE", "22700 PE", "To close all"]
    assert c["table"]["rows"][0][0] == "09:20 start" and c["table"]["rows"][2][0] == "09:23" and c["table"]["rows"][2][2:5] == ["22,557.5", "50.3", "160.15"]
    assert c["table"]["rows"][2][5].startswith("pay ₹") and c["table"]["rows"][2][1] == c["note"].split("09:23 (")[1].split(")")[0]
    assert c["points"][2][1] < c["points"][1][1] < c["points"][0][1] < 0 and c["close"]["v"] == pytest.approx(c["points"][2][1], abs=1)
    assert st["result"][0]["value"].startswith("−₹")
    assert st["frame"]["to_ms"] == at(9, 23)  # the story (and the replay clock) ends with the position, not at 15:15


def test_the_result_rings_when_the_legs_close_before_the_chart_does(tmp_path, monkeypatch):
    """28 Dec 2026: the first paper result was written but never sent: its age was counted from the chart's exit, which was still empty."""
    from bots.tradegenome_sentinel.alerts import __main__ as job
    from bots.tradegenome_sentinel.alerts import store
    p = export(tmp_path, exits=[{"kind": "loss_inr", "value": 2000}])
    src, fired = Fake(lambda t: 26000.0 if t < ms(10, 30) else 26400.0), []
    monkeypatch.setattr(irpaper, "PAPER", tmp_path / "paper")
    monkeypatch.setattr(irpaper, "chain_of", lambda ir: src)
    from bots.tradegenome_sentinel.auto import legs_feed
    monkeypatch.setattr(legs_feed, "FEED", tmp_path / "feed")
    monkeypatch.setattr(irpaper.legwatch, "record", lambda *a, **k: {"trades": {}})
    monkeypatch.setattr(job, "fire", lambda *a, push=True, event=None, **k: fired.append((event, push)))
    state = {}
    for h, m in ((9, 21), (10, 31)):
        now = datetime.fromtimestamp(ms(h, m) / 1000 + 70, timezone.utc)
        job.pass_irpaper(store.MARKETS["nifty"], state, {}, now, tmp_path, rows=[row(p)], minutes=minutes(ms(h, m)))
    assert fired == [("ready", True), ("entered", True), ("result", True)]
