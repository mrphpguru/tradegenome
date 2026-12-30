"""The candle shape start in builder rules (TODO CD-2 to CD-4, owner 24 Dec 2026): the "candle_shape" step anywhere, at a level or at the
last high / low, the "candle_side" check, the stop beyond the shape and the story; the shapes are marks/candles.py's."""
from __future__ import annotations

import json
from datetime import UTC, date, datetime

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import candles, indicators, structure
from bots.tradegenome_sentinel.strategies import ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_only_if import REPO
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import MIN, RULE_DAYS, gold, trades  # noqa: F401  the same candles
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import rule as line_rule

SHAPES = ["engulfing", "rejection", "strong", "inside_break", "bald"]
WHERE = ["anywhere", "level", "swing"]


def rule(what="engulfing", where="anywhere", **extra):
    p = {"tf": "15m", "what": what, "where": where, "swing": 5, "min_atr": 0, **({"items": ["lvl:prev_day", "round:10"]} if where == "level" else {}), **extra.pop("params", {})}
    step = {"id": "s", "block": "candle_shape", "window": {"from": "00:00", "to": "23:59"}, "params": p}
    return line_rule(**{"setup": [step], "key": "cs", "name": "Candle", **extra})


@pytest.fixture(scope="module")
def library(gold):  # noqa: F811
    rows = [(t, *c[:4]) for t in ir_eval.grid(min(gold), max(gold), 15, ir_eval.ZoneInfo("Europe/London"))
            if (c := ir_eval.candle(gold, t, 15)) and indicators.candle_kept(t, 15, "market")]
    return rows, {w: {(rows[e["i"]][0] + 15 * MIN, e["side"]): e for e in candles.candle_events(rows, w)} for w in SHAPES}


def side(x):
    return 1 if x["side"] == "long" else -1


def day_of(x):
    return date.fromisoformat(datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date().isoformat())


def test_the_starting_settings_are_the_library_s():
    st = marks.entry("candle_shape")["settings"]
    b = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    p = b["candle_shape"]["params"]
    assert p["swing"]["default"] == st["swing"] and p["what"]["values"] == SHAPES and b["candle_side"]["params"]["what"]["values"] == [*SHAPES, "turn"] and p["where"]["values"] == WHERE
    assert set(SHAPES) == {*candles.EVENTS, "inside_break"}
    assert ir_eval.coverage(rule()) == [] and (15, 14) in ir_eval.atr_uses(rule(where="level"))


@pytest.mark.parametrize("what", SHAPES)
@pytest.mark.parametrize("where", WHERE)
def test_every_trade_starts_on_the_library_s_shape_and_only_at_its_place(gold, library, what, where):  # noqa: F811
    rows, events = library
    ir = rule(what, where, stop={"block": "stop", "params": {"at": "swing", "offset_pts": 0.5}})
    got = trades(gold, ir)
    assert len(got) >= 3
    swings = structure.swing_points([r[2] for r in rows], [r[3] for r in rows], 5)
    for x in got:
        sg, e = side(x), events[what][(x["conf_ms"], side(x))]
        far = e["low"] if sg == 1 else e["high"]
        assert float(x["stop"]) == pytest.approx(far - sg * 0.5, abs=0.001)
        if where == "anywhere":
            continue
        D, _, _ = ir_eval._story_day(ir, gold, day_of(x), x["conf_ms"])
        at, atr = D.out["s"]["shape_event"]["at"], ir_eval.atr(gold, x["conf_ms"], 15, D.tz, 14, "market")
        assert at["side"] == -sg and (rows[e["i"]][4] - at["price"]) * sg > 0 and (far - at["price"]) * sg <= 0.25 * atr + 1e-9
        assert at["from_ms"] <= rows[e["i"]][0]
        if where == "swing":  # the newest swing confirmed by the close, older than the shape
            q = max(k for k in swings[0 if sg == -1 else 1] if k + 5 <= e["i"] and k < e["first"])
            assert at["price"] == rows[q][3 if sg == 1 else 2] and at["known"] <= x["conf_ms"]


def test_a_place_and_a_smallest_size_only_take_starts_away(gold):  # noqa: F811
    free = {"max_trades_per_day": 20}
    n = {w: len(trades(gold, rule("rejection", w, **free))) for w in WHERE}
    assert n["anywhere"] > n["level"] > 0 and n["anywhere"] > n["swing"] > 0
    assert len(trades(gold, rule("rejection", **free, params={"min_atr": 1.5}))) < n["anywhere"]


def test_later_candles_never_change_a_start(gold):  # noqa: F811
    for where in WHERE:
        ir = rule("engulfing", where)
        for x in trades(gold, ir)[:4]:
            cut = {t: c for t, c in gold.items() if t < x["conf_ms"] + 5 * MIN}
            assert x["conf_ms"] in {y["conf_ms"] for y in ir_eval.run_day(cut, day_of(x), ir, live_last=max(cut))}


def test_the_check_reads_the_last_closed_candle(gold, library):  # noqa: F811
    start = [{"id": "s", "block": "at_time", "window": {"from": "10:00", "to": "23:59"}, "params": {"after_min": 0, "tf": "15m"}}]
    at_ten = {int(datetime(d.year, d.month, d.day, 10, tzinfo=UTC).timestamp() * 1000) for d in RULE_DAYS}
    some = 0
    for what in SHAPES:
        seen = {}
        for sd in ("above", "below", "with_direction"):
            ways = [{"side": "any", "all": [{"block": "candle_side", "params": {"tf": "15m", "what": what, "side": sd}}]}]
            seen[sd] = {x["conf_ms"] for x in trades(gold, rule(setup=start, direction_from=None, side="short", ways=ways))}
        for sd, sg in (("above", 1), ("below", -1), ("with_direction", -1)):
            assert seen[sd] == {t for t in at_ten if (t, sg) in library[1][what]}
        some += len(seen["above"] | seen["below"])
    assert some
    # "turn" (29 Dec 2026, video 84 "a rejection candle or engulfing"): either shape on the trade's side
    ways = [{"side": "any", "all": [{"block": "candle_side", "params": {"tf": "15m", "what": "turn", "side": "below"}}]}]
    got = {x["conf_ms"] for x in trades(gold, rule(setup=start, direction_from=None, side="short", ways=ways))}
    assert got == {t for t in at_ten if (t, -1) in library[1]["rejection"] or (t, -1) in library[1]["engulfing"]} and got


@pytest.mark.parametrize("what", SHAPES)
@pytest.mark.parametrize("where", WHERE)
def test_the_story_names_the_shape_and_its_place(gold, library, what, where):  # noqa: F811
    ir = rule(what, where)
    for x in trades(gold, ir)[:3]:
        e, st = library[1][what][(x["conf_ms"], side(x))], ir_eval.story(ir, gold, x["conf_ms"])
        told = next(s for s in st["steps"] if s["step"] == "Candle shape")
        assert {"engulfing": "covers the body before it", "rejection": "times its body", "strong": "% of the candle", "inside_break": "of the big candle", "bald": "no wick past the close"}[what] in told["text"]
        assert told["at"] == st["candles"][0]["ms"] == x["conf_ms"] - 15 * MIN and st["candles"][0]["label"].startswith("Buy: " if side(x) == 1 else "Sell: ")
        assert [s["step"] for s in st["steps"]].count("Big candle") == (what == "inside_break")
        solid = [ln for ln in st["lines"] if not ln["dash"] and not ln["label"].startswith("Big candle")]
        assert len(solid) == (where != "anywhere")
        if where == "swing":
            assert solid[0]["label"].startswith("Last low" if side(x) == 1 else "Last high") and "at the last " in told["text"]
        assert st["frame"]["from_ms"] <= library[0][e["first"]][0]
        assert [s["n"] for s in st["steps"]] == list(range(1, len(st["steps"]) + 1))
        json.dumps(st)
