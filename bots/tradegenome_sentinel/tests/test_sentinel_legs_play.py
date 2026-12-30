"""The playable part of an option trade's story (mockup 131): it retells what position.run decided and adds nothing up
differently. The day is the made-up one of the browser test (tests/e2e/story_stand_in.py)."""
from __future__ import annotations

import importlib.util
from pathlib import Path

import pytest

SPEC = importlib.util.spec_from_file_location("story_stand_in", Path(__file__).resolve().parents[3] / "tests/e2e/story_stand_in.py")
S = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(S)


@pytest.fixture()
def play(monkeypatch):
    monkeypatch.setattr(S.position, "chain_for", S.position.chain_for)  # put back after the test
    monkeypatch.setattr(S.bench, "front_future", S.bench.front_future)
    return lambda ir, step=1: S.make(ir, step)["result"]["story"].get("play")


def money(p: dict) -> float:
    return sum((lg["entry"] - x[1]) * x[2] * (1 if lg["side"] == "sell" else -1) for lg in p["legs"] for x in lg["parts"])


@pytest.mark.parametrize("name,step", [("TWO", 1), ("TWO", 5), ("SIX", 1)])
def test_the_legs_add_up_to_the_trades_own_result(play, name, step):
    p = play(S.legs(getattr(S, name)), step)
    assert money(p) == pytest.approx(p["gross"], abs=0.05)
    assert p["net"] == pytest.approx(p["gross"] - p["charges"], abs=0.02)
    assert p["gap_min"] == step
    assert [s["n"] for s in p["steps"]] == list(range(1, len(p["steps"]) + 1))
    assert p["steps"][0]["ms"] == p["from_ms"] and p["steps"][-1]["ms"] == p["to_ms"]


def test_a_stop_moves_the_other_leg_to_its_own_price_and_the_leg_waits_to_be_sold_again(play):
    p = play(S.legs(S.TWO))
    call, put, again = p["legs"]
    hit = put["parts"][0]
    assert (put["name"], hit[3], again["again"]) == (f"{put['strike']:,.0f} put", "leg_stop", 1)
    assert put["base"][0][0] == put["from_ms"] and put["base"][-1][0] <= put["to_ms"] and len(put["base"]) > 2, "how far the strike is, from the start to the close"
    assert put["stop"][0][1] == pytest.approx(put["entry"] * 1.2, abs=0.05)
    assert call["stop"][-1][1] == pytest.approx(call["entry"], abs=0.05) and call["stop"][-1][0] >= hit[0]
    assert put["wait"]["price"] == put["entry"] and put["wait"]["to_ms"] == again["from_ms"]
    assert put["idle"] and put["idle"][-1][1] <= put["entry"] + 0.3
    assert again["entry"] <= put["entry"]
    titles = [s["title"] for s in p["steps"]]
    assert titles[0] == f"You sell the {call['name']} and the {put['name']}" and titles[1] == f"The {put['name']} hits its stop and closes" and f"You sell the {put['name']} again" in titles


def test_two_legs_of_one_kind_are_told_apart_by_their_strike(play):
    names = [lg["name"] for lg in play(S.legs(S.SIX))["legs"]]
    assert len(set(names)) == 6 and all(n[0].isdigit() for n in names)


def test_a_rule_without_option_legs_has_nothing_to_play_leg_by_leg(play):
    assert play(S.plain) is None


def test_an_open_trade_held_toward_the_expiry_names_its_last_day(monkeypatch):
    from bots.tradegenome_sentinel.strategies import legs_play
    leg = {"n": 1, "side": "sell", "kind": "CE", "strike": 310, "entry": 8.0, "qty": 500, "entry_ms": 1_798_518_600_000, "expiry": "2027-01-21"}
    p = {"opened": True, "legs": [leg], "path": [{"ms": 1_798_518_660_000, "px": {1: 7.95}}]}
    ir = {"market": "mcx_natgas", "position": {"legs": [{}], "exits": [{"kind": "before_expiry_days", "value": 3}]}}
    monkeypatch.setattr(legs_play, "_steps", lambda *a: [])
    assert legs_play.build(ir, p, 1_798_518_600_000, [], "Future")["last_day"] == "Mon 18 Jan 2027, 3 trading days before the expiry"


def test_an_open_trade_keeps_its_open_leg_open_and_says_where_every_leg_stands(monkeypatch):
    """Owner 30 Dec 2026 ("not clear where legs close, still open"): position.run prices an open trade's open leg at the last
    look as an "exit"; the Story must keep that leg open, and say which leg closed, which waits to come back, which is open."""
    from bots.tradegenome_sentinel.strategies import legs_play
    t0, m = 1_798_603_800_000, 60_000
    rule = {"stop": {"unit": "pct", "value": 20}, "then": "to_cost", "again": {"how": "first_price", "times": 1, "until": "14:00"}}
    monkeypatch.setattr(legs_play.catalog, "leg_rule", lambda pos, spec: rule)
    monkeypatch.setattr(legs_play.catalog, "_amount", lambda stop: "20%")
    monkeypatch.setattr(legs_play.position, "_stop_now", lambda lg: round(lg["entry"] * 1.2, 2))
    call = {"n": 1, "side": "sell", "kind": "CE", "strike": 25650.0, "entry": 98.6, "qty": 65, "entry_ms": t0, "exit": 23.0, "exit_ms": t0 + 270 * m}
    put = {"n": 2, "side": "sell", "kind": "PE", "strike": 25650.0, "entry": 203.2, "qty": 65, "entry_ms": t0, "exit": 245.9, "exit_ms": t0 + 46 * m,
           "stopped": "leg_stop", "parts": [{"ms": t0 + 46 * m, "px": 245.9, "qty": 65, "why": "leg_stop"}]}
    path = [{"ms": t0 + k * m, "px": {1: 98.6 - k * 0.28, **({2: 203.2 + k} if k <= 46 else {})}, "stop": {1: 118.32 if k < 46 else 98.6}} for k in range(1, 271)]
    p = {"opened": True, "legs": [call, put], "path": path, "exit_ms": None, "gross_inr": 1.0}
    out = legs_play.build({"market": "nifty", "position": {"legs": [{}, {}]}}, p, t0, [], "NIFTY")
    c, q = out["legs"]
    assert (c["to_ms"], c["parts"], c["exit"]) == (None, [], None), "the call is still open"
    assert q["to_ms"] == t0 + 46 * m and q["parts"][0][3] == "leg_stop"
    steps = {s["title"]: s["text"] for s in out["steps"]}
    assert "It is sold again if its price comes back to ₹203.20, until 14:00." in steps["The 25,650 put hits its stop and closes"]
    assert "The 25,650 put is not sold again" in steps
    now = steps["Now: the trade is still open"]
    assert now.startswith("Open: the 25,650 call, sold at ₹98.60, now ₹23.00, stop ₹98.60") and "Closed: the 25,650 put at ₹245.90, −₹2,776." in now
    assert out["steps"][-1]["ms"] == path[-1]["ms"] and out["to_ms"] is None


def test_a_closed_paper_trade_is_told_with_the_records_own_fills():
    """Owner 30 Dec 2026: the Story said +₹1,918, Sentinel's record +₹1,908 (the call's close read seconds apart)."""
    from bots.tradegenome_sentinel.strategies import legs_play
    p = {"opened": True, "exit_ms": 2_000, "gross_inr": 4_000.0, "charges_inr": 100.0, "net_inr": 3_900.0, "exit_kind": "time",
         "legs": [{"n": 1, "entry": 98.6, "exit": 24.25, "exit_ms": 2_000}, {"n": 2, "entry": 203.2, "exit": 245.9, "exit_ms": 1_000, "stopped": "leg_stop",
                                                                              "parts": [{"ms": 1_000, "px": 245.9, "qty": 65, "why": "leg_stop", "fill": "ask"}]}]}
    rec = {"conf_ms": 5, "exit_ms": 2_060, "net_inr": 1_908.02, "charges_inr": 139.48, "position_exit": "time",
           "legs": [{"n": 1, "entry": 98.6, "exit": 24.4, "exit_ms": 1_990}, {"n": 2, "entry": 203.2, "exit": 245.9, "exit_ms": 1_000, "stopped": "leg_stop",
                                                                             "parts": [{"ms": 1_000, "px": 245.9, "qty": 65, "why": "leg_stop", "fill": "ask"}]}]}
    got = legs_play.adopt(p, rec)
    assert (got["net_inr"], got["charges_inr"], got["gross_inr"], got["exit_ms"]) == (1_908.02, 139.48, 2_047.5, 2_060)
    assert (got["legs"][0]["exit"], got["legs"][0]["exit_ms"]) == (24.4, 1_990) and got["legs"][1]["parts"][0]["px"] == 245.9
    assert legs_play.adopt(p, {**rec, "net_inr": None}) is p, "an open record changes nothing"
    other = {**rec, "legs": [{**rec["legs"][0], "entry": 99.0}, rec["legs"][1]]}
    assert legs_play.adopt(p, other) is p, "another trade's record changes nothing"
