"""The level start in builder rules (TODO LV-2, LV-3, LV-4, owner 24 Dec 2026): the "level" step, the stop at the level and
the story's levels, on made-up gold minutes; what price does at a level is the Mark Library's (marks/structure.level_events)."""
from __future__ import annotations

import json
from datetime import UTC, date, datetime

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import structure
from bots.tradegenome_sentinel.strategies import ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_only_if import REPO
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import MIN, gold, trades  # noqa: F401  the same candles
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import rule as line_rule

DAY = "lvl:prev_day"
WAYS = ["break", "retest", "sweep", "bounce"]


def rule(what="break", items=(DAY, "round:10"), tf="15m", **extra):
    step = {"id": "s", "block": "level", "window": {"from": "00:00", "to": "23:59"}, "params": {"tf": tf, "what": what, "items": list(items), "confirm": "first"}}
    return line_rule(**{"setup": [step], "key": "lv", "name": "Level", **extra})


def session_id() -> str:
    from bots.tradegenome_sentinel import session_catalog
    return next(w["id"] for w in session_catalog.named()["windows"] if "tokyo" in w["id"].lower() or "asia" in w["id"].lower())


def test_the_starting_settings_are_the_library_s():
    st = marks.entry("level_events")["settings"]
    b = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]["level"]["params"]
    assert {"first": 1, "second": 2}[b["confirm"]["default"]] == st["confirm"] and b["what"]["values"] == WAYS
    assert ir_eval.coverage(rule()) == [] and (15, 14) in ir_eval.atr_uses(rule())


@pytest.mark.parametrize("what", WAYS)
def test_each_way_trades_what_its_candle_did_at_a_level(gold, what):  # noqa: F811
    got = trades(gold, rule(what))
    assert len(got) >= 5 and {x["side"] for x in got} == {"long", "short"}
    for x in got:
        t = x["conf_ms"] - 15 * MIN
        o, h, lo, c = ir_eval.candle(gold, t, 15)[:4]
        ir = rule(what)
        D, _, _ = ir_eval._story_day(ir, gold, date.fromisoformat(datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date().isoformat()), x["conf_ms"])
        y, buy = D.out["s"]["line"], x["side"] == "long"
        assert (c > y) == buy  # every way closes on the trade's side of the level
        if what == "sweep":
            assert (lo < y) if buy else (h > y)


def test_a_previous_day_gives_its_high_and_its_low(gold):  # noqa: F811
    D = ir_eval.Day(gold, date(2026, 12, 2), rule(items=[DAY]))
    lv = ir_eval._day_levels(D, D.ir["setup"][0])
    v = ir_eval.Day(gold, date(2026, 12, 2), rule()).level(DAY)
    assert [(x["side"], x["price"]) for x in lv] == [(structure.RESISTANCE, v["high"]), (structure.SUPPORT, v["low"])]
    assert lv[0]["name"].endswith("high") and lv[1]["name"].endswith("low")


def test_a_session_counts_only_once_it_has_ended_and_an_open_from_both_sides(gold):  # noqa: F811
    sid = session_id()
    D = ir_eval.Day(gold, date(2026, 12, 2), rule(items=[f"session:{sid}", "open:day"]))
    lv = ir_eval._day_levels(D, D.ir["setup"][0])
    a, b = D.session(sid)
    ses = [x for x in lv if x["item"].startswith("session:")]
    assert {x["from_ms"] for x in ses} == {b}
    assert ses[0]["price"] == max(gold[t][1] for t in range(a, b, MIN) if t in gold)
    opens = [x for x in lv if x["item"] == "open:day"]
    assert len(opens) == 2 and opens[0]["price"] == opens[1]["price"] and {x["side"] for x in opens} == {1, -1}
    assert all(x["conf_ms"] > ir_eval.Day(gold, datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date(), D.ir).session(sid)[1]
               for x in trades(gold, rule(items=[f"session:{sid}"])))


def test_later_candles_never_change_a_start(gold):  # noqa: F811
    for x in trades(gold, rule("bounce"))[:4]:
        cut = {t: c for t, c in gold.items() if t < x["conf_ms"] + 5 * MIN}
        d = datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date()
        assert x["conf_ms"] in {y["conf_ms"] for y in ir_eval.run_day(cut, d, rule("bounce"), live_last=max(cut))}


@pytest.mark.parametrize("at", ["line", "swing"])
def test_the_stop_sits_just_beyond_the_level_with_a_smallest_distance(gold, at):  # noqa: F811
    ir = rule(stop={"block": "stop", "params": {"at": at, "offset_pts": 0.5, "min_atr": 1}})
    got = trades(gold, ir)
    assert got
    for x in got:
        d = datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date()
        D, _, _ = ir_eval._story_day(ir, gold, d, x["conf_ms"])
        sg, e = 1 if x["side"] == "long" else -1, float(x["entry"])
        far = (e - (D.out["s"][at] - sg * 0.5)) * sg
        a = ir_eval.atr(gold, x["conf_ms"], 15, UTC, 14, "market")
        assert (e - float(x["stop"])) * sg == pytest.approx(max(far, a), abs=1e-3)


@pytest.mark.parametrize("what", WAYS)
def test_the_story_draws_each_level_in_its_own_colour_and_the_start(gold, what):  # noqa: F811
    ir = rule(what, items=(DAY, "lvl:prev_week", "round:10"))
    for x in trades(gold, ir)[:4]:
        st = ir_eval.story(ir, gold, x["conf_ms"])
        lines = [ln for ln in st["lines"] if ln["kind"] == "level" and "color" in ln]
        assert len({ln["color"] for ln in lines}) == len(lines) >= 2
        assert [ln["dash"] for ln in lines] == [False] + [True] * (len(lines) - 1)
        assert all(ln["show_ms"] < x["conf_ms"] for ln in lines)
        names = [s["step"] for s in st["steps"]]
        assert "Level" in names and ("Level broken" in names) == (what == "retest")
        assert next(s for s in st["steps"] if s["step"] == "Level")["text"].count("level") <= 3
        assert st["candles"][0]["ms"] == x["conf_ms"] - 15 * MIN
        json.dumps(st)


def test_a_stop_can_take_the_nearer_level_as_a_big_breakout_candle_does(gold):  # noqa: F811
    """stop-nearer-1 (owner's video 2, 30 Dec 2026): "if the breakout candle is unusually large, the stop goes to the range edge
    instead of the candle's other end": the nearer of the two, the level only when it is on the stop's side of the entry."""
    plain = rule(stop={"block": "stop", "params": {"at": "signal_candle", "offset_pts": 0}})
    near = rule(stop={"block": "stop", "params": {"at": "signal_candle", "offset_pts": 0, "nearer": "s.line"}})
    a, b = {x["conf_ms"]: x for x in trades(gold, plain)}, {x["conf_ms"]: x for x in trades(gold, near)}
    moved = 0
    for t, x in b.items():
        if t not in a or a[t]["entry"] != x["entry"]:
            continue
        sg, e = 1 if x["side"] == "long" else -1, float(x["entry"])
        D, _, _ = ir_eval._story_day(near, gold, datetime.fromtimestamp(t / 1000, UTC).date(), t)
        lv, old = float(D.out["s"]["line"]), float(a[t]["stop"])
        want = lv if 0 < (e - lv) * sg < (e - old) * sg else old
        assert float(x["stop"]) == pytest.approx(want, abs=1e-3)
        moved += want != old
    assert moved, "some signal candles reach past the level"
    assert ir_eval.coverage(near) == []


def test_untouched_zones_start_a_level_trade_once_and_only_if_made_before_the_window(gold):  # noqa: F811
    """poi-1 (owner 31 Dec 2026: "take any not tap poi or high low of previous new york", "OB FVG"): order blocks and fair value
    gaps join the level start's items; a zone counts on price's first comeback only, and only when it was made before the
    step's window opened."""
    win = {"from": "08:00", "to": "20:00"}
    ir = rule("bounce", items=("poi:order_block", "poi:fvg"))
    ir["setup"][0]["window"] = win
    assert ir_eval.coverage(ir) == []
    got = trades(gold, ir)
    assert got
    seen = set()
    for x in got:
        d = datetime.fromtimestamp(x["conf_ms"] / 1000, UTC).date()
        D, _, _ = ir_eval._story_day(ir, gold, d, x["conf_ms"])
        e = D.out["s"]["level_event"]
        assert e["poi"]["item"] in ("poi:order_block", "poi:fvg") and e["poi"]["name"].split(" ")[0] in ("order", "fair")
        begin = D.window(ir["setup"][0], 15)[0]
        assert e["poi"]["from_ms"] + 15 * MIN <= begin, "made before the window opened"
        key = (e["poi"]["name"], e["poi"]["from_ms"])
        assert key not in seen, "a zone is used once"
        seen.add(key)
    both = rule("bounce", items=(DAY, "poi:order_block"))
    both["setup"][0]["window"] = win
    assert len(trades(gold, both)) >= len(trades(gold, rule("bounce", items=(DAY,)) | {"setup": [{**rule("bounce", items=(DAY,))["setup"][0], "window": win}]}))


def test_the_last_sessions_move_and_the_candle_size_checks():
    """session-move-1 / candle-size-1 (owner 1 Jan 2027, the deep analysis of his Asian-session gold rule): the latest ended
    instance of a session, its close against its open; the start's candle against the library ATR."""
    from bots.tradegenome_sentinel.strategies import levels
    from zoneinfo import ZoneInfo
    ny = ZoneInfo("America/New_York")
    a = int(datetime(2026, 12, 29, 8, 30, tzinfo=ny).timestamp() * 1000)
    f = {a + k * MIN: (100.0 + k * 0.01, 100.2 + k * 0.01, 99.8 + k * 0.01, 100.0 + k * 0.01 + 0.005) for k in range(420)}
    m = levels.move("ny_0830_1530", f, "Europe/London", a + 480 * MIN)
    assert m["move"] == 1 and m["open"] == 100.0 and m["to_ms"] == a + 420 * MIN
    assert levels.move("ny_0830_1530", f, "Europe/London", a + 60 * MIN) is None, "not ended yet: the one before, which has no prices"
    assert levels.move("no_such_session", f, "Europe/London", a + 480 * MIN) is None
    down = {a + k * MIN: (100.0 - k * 0.01, 100.2 - k * 0.01, 99.8 - k * 0.01, 100.0 - k * 0.01 - 0.005) for k in range(420)}
    assert levels.move("ny_0830_1530", down, "Europe/London", a + 480 * MIN)["move"] == -1
    for blk in ("session_move", "candle_size"):
        assert blk in ir_eval.ONLY_IF
    b = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    assert b["session_move"]["params"]["side"]["values"] == ["with_direction", "up", "down"] and b["candle_size"]["params"]["min_atr"]["default"] == 0.8


def test_a_rule_with_the_new_checks_only_takes_trades_that_pass_them(gold):  # noqa: F811
    base = rule("bounce", items=(DAY,))
    ny = {"block": "session_move", "params": {"session": ["session:ny_0830_1530"], "side": "with_direction"}}
    big = {"block": "candle_size", "params": {"tf": "15m", "min_atr": 0.8}}
    a, b, c = trades(gold, base), trades(gold, {**base, "ways": [{"side": "any", "all": [ny]}]}), trades(gold, {**base, "ways": [{"side": "any", "all": [big]}]})
    assert len(b) <= len(a) and len(c) <= len(a)
    assert ir_eval.coverage({**base, "ways": [{"side": "any", "all": [ny, big]}]}) == []
