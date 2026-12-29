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
