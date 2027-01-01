"""cost-1 (owner 1 Jan 2027: "dynamic spreads, exchange fees, and realistic slippage so net returns reflect true execution
profit"): the spread by the hour, half of it on every market or stop fill, movement slippage from the fill minute, nothing
on a resting limit target; the simple model stays as it was."""
import json

import pytest

from bots.tradegenome_sentinel.strategies import bench, costs

MIN = 60_000


@pytest.fixture
def prof(tmp_path, monkeypatch):
    p = tmp_path / "spread_profile.json"
    p.write_text(json.dumps({"markets": {"xau": {"hours": {"10": 4.0}, "median": 2.0, "n": 500}}}))
    monkeypatch.setattr(costs, "PROFILE", p)
    costs.profile.cache_clear()
    yield
    costs.profile.cache_clear()


def test_the_spread_is_the_hours_median_then_the_markets_then_the_default(prof):
    ten = ((10 * 3600 - 19_800) % 86_400) * 1000  # 10:xx IST
    assert costs.spread_bps("xau", ten) == 4.0
    assert costs.spread_bps("xau", ten + 3 * 3_600_000) == 2.0
    assert costs.spread_bps("xag", ten) == costs.config()["spread"]["default_bps"]["xag"]
    assert costs.spread_bps("nowhere", ten) == costs.config()["spread"]["fallback_bps"]


def test_each_fill_pays_by_its_order_type(prof):
    ms = 0
    minutes = {0: (100.0, 101.0, 99.0, 100.5)}  # a 2-point minute
    half = 100.0 * costs.spread_bps("xau", ms) / 20_000
    assert costs.fill_pts("xau", "limit", 100.0, ms, minutes) == 0.0
    assert costs.fill_pts("xau", "market", 100.0, ms, minutes) == pytest.approx(half + 0.05 * 2)
    assert costs.fill_pts("xau", "stop", 100.0, ms, minutes) == pytest.approx(half + 0.15 * 2)
    assert costs.kinds("stop", "target") == ("stop", "limit") and costs.kinds(None, "time") == ("market", "market")


def test_real_costs_charge_a_stop_more_than_a_target_and_simple_stays_as_it_was(prof):
    win = {"entry": "100", "stop": "99", "exit": "102", "exit_kind": "target", "side": "long", "status": "win", "entry_ms": 0, "exit_ms": 5 * MIN}
    loss = {**win, "exit": "99", "exit_kind": "stop", "status": "loss"}
    m = {0: (100.0, 100.4, 99.8, 100.0), 5 * MIN: (99.2, 99.3, 98.7, 98.9)}
    s = bench.priced([win, loss], "xau", model="simple")
    r = bench.priced([win, loss], "xau", minutes=m, entry_kind="stop", model="real")
    assert s[0]["r"] == pytest.approx((2 - bench.cost_pts("xau", 100.0, 102.0)) / 1, abs=1e-4)
    assert r[0]["r"] > r[1]["r"] + 2.5  # the target rests; the stop crosses the spread and slips into the move
    assert r[1]["r"] < s[1]["r"]
    assert costs.model() in ("simple", "real")


def test_the_minute_recorder_keeps_the_top_of_each_book(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel import markets as registry
    from bots.tradegenome_sentinel.data import spread_book
    monkeypatch.setattr(spread_book, "OUT", tmp_path)
    book = {"asks": {"100.2": "5", "100.4": "9"}, "bids": {"100.0": "3", "99.8": "1"}}
    assert spread_book.top(book) == {"bid": 100.0, "ask": 100.2, "bid_qty": 3.0, "ask_qty": 5.0}
    assert spread_book.top({"asks": {}, "bids": {"1": "1"}}) is None
    live = [m for m in registry.every() if m.venue == "coindcx" and m.live]
    n = spread_book.once(1_798_700_000_000, snap=lambda pair: book)
    assert n == len(live) and all((tmp_path / f"{m.key}_2026-12.jsonl").exists() or (tmp_path / f"{m.key}_2027-01.jsonl").exists() for m in live)


def test_a_paper_trade_keeps_its_fill_minutes_and_the_profile_rebuilds_daily():
    """Real costs the default (owner 1 Jan 2027): a closed paper trade costs the same after the recorder's window moves on
    (its stamped fill_ranges), and the spread recorder rebuilds the profile once each IST day."""
    from bots.tradegenome_sentinel.data import spread_book
    MIN = 60_000
    t = {"side": "long", "entry_ms": 0, "exit_ms": 5 * MIN, "entry": "100", "stop": "99", "target": "102", "exit": "99",
         "status": "loss", "exit_kind": "stop"}
    m = {0: (100.0, 100.4, 99.8, 100.0), 5 * MIN: (99.2, 99.3, 98.7, 98.9)}
    now = bench.priced([t], "xau", minutes=m, entry_kind="close", model="real")[0]["r"]
    kept = {**t, "fill_ranges": costs.fill_ranges(m, 0, 5 * MIN)}
    assert kept["fill_ranges"] == [pytest.approx(0.6), pytest.approx(0.6)]
    assert bench.priced([kept], "xau", entry_kind="close", model="real")[0]["r"] == pytest.approx(now)
    assert bench.priced([t], "xau", entry_kind="close", model="real")[0]["r"] > now  # without them the slippage is lost
    day = 1_798_675_200  # 2027-01-01 00:00 IST-ish anchor in seconds
    assert spread_book.due(day, None)
    assert not spread_book.due(day + 3600, day + 3000)
    assert spread_book.due(day + 86_400 + 3600, day + 3600)
