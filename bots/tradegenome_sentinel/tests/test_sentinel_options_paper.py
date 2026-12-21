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
    assert "SELL 1 lot 2026-12-15 26000 CE at" in words and "PE" in words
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


def test_the_strategies_page_shows_a_rupee_paper_record_without_r(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.strategies import ir_eval, tracker
    monkeypatch.setattr(ir_eval, "FOLDER", tmp_path)
    export(tmp_path)
    monkeypatch.setattr(tracker, "IR_PAPER", tmp_path / "paper")
    (tmp_path / "paper").mkdir()
    (tmp_path / "paper" / "v1__nifty.json").write_text(json.dumps({"unit": "inr", "since": "2026-12-21T03:00:00+00:00",
                                                                   "summary": {"trades": 2, "net_inr": 950.0}, "trades": []}))
    st = tracker.find("nifty-0920-straddle")
    assert st and st["markets"]["nifty"]["status"] == "paper"
    d = tracker.detail("nifty-0920-straddle", "nifty", datetime(2026, 12, 21, 9, 0, tzinfo=timezone.utc), None, None)
    assert d["paper"]["money"]["net_inr"] == 950.0 and d["paper"]["stats"] is None and d["health"] is None


def test_the_live_chain_is_kept_but_reads_new_captures_each_minute(monkeypatch):
    class Conn:
        n = 0

        def rollback(self):
            Conn.n += 1

    class Ch:
        def __init__(self):
            self.conn, self._times, self._exp, self._snap = Conn(), {"x": 1}, {"y": 2}, {i: i for i in range(irpaper.SNAP_CAP + 1)}

    made = []
    monkeypatch.setattr(position, "chain_for", lambda ir: made.append(1) or Ch())
    irpaper.drop_chains()
    ir = json.loads(SAMPLE.read_text(encoding="utf-8"))["ir"]
    a = irpaper.chain_of(ir)
    a._snap = {1: 1}
    b = irpaper.chain_of(ir)
    assert a is b and len(made) == 1 and Conn.n == 2 and b._times == {} and b._exp == {} and b._snap == {1: 1}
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
    assert "sold 1 lot 2026-12-15 26000 CE at" in steps["In the trade"] and "26000 PE" in steps["In the trade"] and "09:20 IST" in steps["In the trade"]
    assert steps["Result"].startswith("loss reached at 10:30 IST: −₹") and "after ₹" in steps["Result"] and "5 min apart" in steps["Result"]
    chart = ir_eval.story(ir, minutes(ms(15, 29)), ms(9, 20), key="v1|x")  # no pricing: the chart story as before
    assert any(s["step"] == "Order placed" for s in chart["steps"])
