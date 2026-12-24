"""The trend line in builder rules (TODO PA-4, owner 24 Dec 2026): the trend_line start, the trend_line_side check and the
stop at the line or the swing, on made-up gold minutes; the lines are the Mark Library's (marks/structure.trend_lines)."""
from __future__ import annotations

import inspect
import json
import random
from datetime import UTC, date, datetime, timedelta

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import indicators, structure
from bots.tradegenome_sentinel.strategies import ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_only_if import REPO

MIN = 60_000
FIRST = date(2026, 11, 16)  # a Monday
RULE_DAYS = [d for d in (date(2026, 11, 30) + timedelta(days=n) for n in range(12)) if d.weekday() < 5]


@pytest.fixture(scope="module")
def gold() -> dict:
    """Four weeks of 1M gold candles (a random walk that swings), market hours or not: the engine keeps the right ones."""
    rnd, f, price, drift = random.Random(11), {}, 4000.0, 0.0
    t = int(datetime(FIRST.year, FIRST.month, FIRST.day, tzinfo=UTC).timestamp() * 1000)
    for k in range(27 * 1440):
        if k % 180 == 0:
            drift = rnd.choice((-1, 1)) * rnd.random() * 0.12
        o, price = price, price + drift + rnd.gauss(0, 0.6)
        f[t + k * MIN] = (o, max(o, price) + 0.2, min(o, price) - 0.2, price)
    return f


def rule(params: dict | None = None, **extra) -> dict:
    return {"ir_version": 1, "vocabulary_version": 1, "key": "tl", "name": "Trend line", "market": "xau", "tf": "15m", "tz": "Europe/London",
            "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "trend_line", "window": {"from": "00:00", "to": "23:59"}, "params": {"tf": "15m", **(params or {})}}],
            "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "atr", "atr_mult": 1.5, "offset_pts": 0}},
            "target": {"block": "target", "params": {"kind": "r", "r": 1}}, "manage": [], "exit": [], **extra}


def trades(f, ir, days=RULE_DAYS):
    return [x for d in days for x in ir_eval.run_day(f, d, ir)]


def library(f, **kw):
    """Every event and direction of one run over all the candles: {close time: ...}."""
    rows = [(t, *c) for t in ir_eval.grid(min(f), max(f), 15, ir_eval.ZoneInfo("Europe/London"))
            if (c := ir_eval.candle(f, t, 15)) and indicators.candle_kept(t, 15, "market")]
    got = structure.trend_lines(rows, **kw)
    events = {}
    for e in got["events"]:
        events.setdefault(rows[e["i"]][0] + 15 * MIN, []).append(e)
    return events, {r[0] + 15 * MIN: d for r, d in zip(rows, got["direction"])}


def test_the_starting_settings_are_one_set_everywhere():
    st = marks.entry("trendline")["settings"]
    vocab = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    code = {k: p.default for k, p in inspect.signature(structure.trend_lines).parameters.items()}
    for k in ("swing", "touches", "confirm", "near_atr", "max_age", "retest_bars"):
        assert code[k] == st[k]
    for b in ("trend_line", "trend_line_side"):
        p = vocab[b]["params"]
        assert (p["swing"]["default"], p["touches"]["default"]) == (st["swing"], st["touches"]) and p["join"]["values"] == st["join"]
        assert p["slope"]["values"] == st["slope"]
    assert st["swing"] == 5  # the owner's pick, 24 Dec 2026


@pytest.mark.parametrize("what", ["break", "retest", "bounce"])
def test_each_start_trades_the_library_event_its_way(gold, what):
    events, _ = library(gold, swing=2)
    got = trades(gold, rule({"what": what, "swing": 2}))
    assert len(got) >= 5 and {x["side"] for x in got} == {"long", "short"}
    for x in got:
        assert (what, 1 if x["side"] == "long" else -1) in {(e["kind"], e["side"]) for e in events[x["conf_ms"]]}


def test_buy_only_never_sells(gold):
    got = trades(gold, rule({"swing": 2}, side="long"))
    assert got and {x["side"] for x in got} == {"long"}


@pytest.mark.parametrize("at", ["line", "swing"])
def test_the_stop_sits_at_the_line_or_the_swing(gold, at):
    events, _ = library(gold, swing=2)
    ir = rule({"swing": 2}, stop={"block": "stop", "params": {"at": at, "offset_pts": 0.5}})
    got = trades(gold, ir)
    assert got
    for x in got:
        sg = 1 if x["side"] == "long" else -1
        e = next(e for e in events[x["conf_ms"]] if (e["kind"], e["side"]) == ("break", sg))
        assert float(x["stop"]) == pytest.approx(e["price" if at == "line" else "swing"] - sg * 0.5, abs=0.001)


def test_the_check_reads_the_lines_direction(gold):
    _, direction = library(gold, swing=2)
    start = [{"id": "s", "block": "at_time", "window": {"from": "10:00", "to": "23:59"}, "params": {"after_min": 0, "tf": "15m"}}]
    seen = {}
    for side in ("above", "below", "with_direction"):
        ir = rule(setup=start, direction_from=None, side="long", ways=[{"side": "any", "all": [{"block": "trend_line_side", "params": {"tf": "15m", "swing": 2, "side": side}}]}])
        seen[side] = {x["conf_ms"] for x in trades(gold, ir)}
    at_ten = {t for d in RULE_DAYS for t in [int(datetime(d.year, d.month, d.day, 10, tzinfo=UTC).timestamp() * 1000)]}
    assert seen["above"] == {t for t in at_ten if direction[t] == 1} and seen["below"] == {t for t in at_ten if direction[t] == -1}
    assert seen["with_direction"] == seen["above"] and seen["above"] and seen["below"]


def test_too_little_history_makes_no_line_and_loads_enough(gold):
    late = {t: c for t, c in gold.items() if t >= int(datetime(2026, 11, 30, tzinfo=UTC).timestamp() * 1000)}
    assert ir_eval.run_day(late, date(2026, 12, 1), rule({"swing": 2})) == []
    assert ir_eval.warm_days(rule()) >= 5 and ir_eval.lib_uses(rule()) == [(15, 192, "trendline")]
    assert ir_eval.coverage(rule()) == []


@pytest.mark.parametrize("what", ["break", "retest", "bounce"])
def test_the_story_draws_the_line_its_touches_and_the_start(gold, what):
    events, _ = library(gold, swing=2)
    ir = rule({"what": what, "swing": 2})
    for x in trades(gold, ir)[:4]:
        sg = 1 if x["side"] == "long" else -1
        e = next(e for e in events[x["conf_ms"]] if (e["kind"], e["side"]) == (what, sg))
        st = ir_eval.story(ir, gold, x["conf_ms"])
        line = next(ln for ln in st["lines"] if ln["kind"] == "trend")
        assert line["points"][-1] == [x["conf_ms"] - 15 * MIN, pytest.approx(e["price"], abs=0.001)]
        assert len(line["points"]) == 2 and [line["path"][0], line["path"][-1]] == line["points"]
        assert line["points"][0][0] < line["show_ms"] <= x["conf_ms"] and st["frame"]["from_ms"] <= line["points"][0][0]
        names = [s["step"] for s in st["steps"]]
        assert [n for n in names if n.startswith("Touch")] == [f"Touch {k}" for k in range(1, e["touches"] + 1)]
        assert ("Line broken" in names) == (what == "retest")
        assert names.index("Touch 1") < names.index("Trend line") < names.index("Order placed")
        assert [s["n"] for s in st["steps"]] == list(range(1, len(names) + 1))
        assert st["candles"][0]["ms"] == x["conf_ms"] - 15 * MIN
        json.dumps(st)


def test_a_story_hides_the_closed_hours_before_the_start_but_never_after_it(gold):
    from bots.tradegenome_sentinel.publiclab import builder
    sat, mon = (int(datetime(2026, 12, d, 12, tzinfo=UTC).timestamp() * 1000) for d in (5, 7))
    keys = sorted(gold)
    before = [b[0] for b in builder.story_bars(rule(), gold, keys, sat - 60 * MIN, mon + 60 * MIN, mon)]
    held = [b[0] for b in builder.story_bars(rule(), gold, keys, sat - 60 * MIN, mon + 60 * MIN, sat)]
    assert sat not in before and sat in held and {mon - MIN, mon, mon + MIN} <= set(before)
    weekend = rule(days=["mon", "tue", "wed", "thu", "fri", "sat", "sun"])
    assert sat in [b[0] for b in builder.story_bars(weekend, gold, keys, sat - 60 * MIN, mon + 60 * MIN, mon)]


def test_the_smallest_stop_moves_only_stops_that_are_closer(gold):
    def stops(**p):
        ir = rule({"swing": 2})
        ir["stop"]["params"] = {"at": "line", **p}
        return {x["conf_ms"]: (x["side"], float(x["entry"]), float(x["stop"])) for x in trades(gold, ir)}
    plain, zero, wide = stops(), stops(min_atr=0), stops(min_atr=1)
    assert plain == zero and plain
    moved = 0
    for t, (side, e, s) in wide.items():
        a = ir_eval.atr(gold, t, 15, UTC, 14, "market")
        assert abs(e - s) >= a - 1e-3 and (s < e) == (side == "long")
        if t in plain and plain[t][1] == e:
            moved += abs(plain[t][2] - s) > 1e-3
            assert abs(e - s) == pytest.approx(max(abs(plain[t][1] - plain[t][2]), a), abs=1e-3)
    assert moved


def test_a_kept_story_is_made_again_when_stories_are_drawn_differently():
    from bots.tradegenome_sentinel.publiclab import builder
    st = json.loads((REPO / "config" / "strategy_stages.json").read_text(encoding="utf-8"))
    end = f"{st['rule_engine']['version']}.{st['trade_story']['version']}"
    assert builder.story_key(55, 1797426900000, "xau") == f"builder:story:55:1797426900000:xau:{end}"
