"""Market structure in builder rules (TODO ST-2 to ST-4, owner 24 Dec 2026): the structure start's four ways, the
structure_side check, the stop at the broken high or low and the story; the events are the Mark Library's."""
from __future__ import annotations

import inspect
import json
from datetime import UTC, date, datetime

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import indicators, structure
from bots.tradegenome_sentinel.strategies import ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_only_if import REPO
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import MIN, RULE_DAYS, gold, trades  # noqa: F401
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import rule as line_rule

WAYS = ("continue", "continue_back", "turn", "turn_back")


def rule(params: dict | None = None, **extra) -> dict:
    ir = line_rule(**extra)
    if "setup" not in extra:
        ir["setup"][0] |= {"block": "structure", "params": {"tf": "15m", "swing": 2, **(params or {})}}
    return ir


@pytest.fixture(scope="module")
def library(gold):  # noqa: F811
    """One run over every candle: {close time: [events]}, {close time: trend}."""
    rows = [(t, *c) for t in ir_eval.grid(min(gold), max(gold), 15, ir_eval.ZoneInfo("Europe/London"))
            if (c := ir_eval.candle(gold, t, 15)) and indicators.candle_kept(t, 15, "market")]
    got, events = structure.structure_events(rows, 2), {}
    for e in got["events"]:
        events.setdefault(rows[e["i"]][0] + 15 * MIN, []).append(e | {"ref_ms": rows[e["ref"]][0]})
    return events, {r[0] + 15 * MIN: d for r, d in zip(rows, got["direction"])}


def test_the_starting_settings_are_one_set_everywhere():
    st = marks.entry("market_structure")["settings"]
    vocab = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    code = {k: p.default for k, p in inspect.signature(structure.structure_events).parameters.items()}
    assert all(code[k] == st[k] for k in ("swing", "near_atr", "retest_bars"))
    assert {vocab[b]["params"]["swing"]["default"] for b in ("structure", "structure_side")} == {st["swing"]}
    assert tuple(vocab["structure"]["params"]["what"]["values"]) == WAYS
    assert ir_eval.lib_uses(rule()) == [(15, 60, "market_structure")] and ir_eval.coverage(rule()) == []


@pytest.mark.parametrize("what", WAYS)
def test_each_way_trades_the_library_event_its_way(gold, library, what):  # noqa: F811
    got = trades(gold, rule({"what": what}))
    assert len(got) >= 4 and {x["side"] for x in got} == {"long", "short"}
    for x in got:
        assert (what, 1 if x["side"] == "long" else -1) in {(e["kind"], e["side"]) for e in library[0][x["conf_ms"]]}


def test_the_first_way_is_continue(gold):  # noqa: F811
    assert trades(gold, rule()) == trades(gold, rule({"what": "continue"}))


@pytest.mark.parametrize("at", ["line", "swing"])
def test_the_stop_sits_at_the_broken_price_or_the_far_end(gold, library, at):  # noqa: F811
    got = trades(gold, rule(stop={"block": "stop", "params": {"at": at, "offset_pts": 0.5}}))
    assert got
    for x in got:
        sg = 1 if x["side"] == "long" else -1
        e = next(e for e in library[0][x["conf_ms"]] if (e["kind"], e["side"]) == ("continue", sg))
        assert float(x["stop"]) == pytest.approx(e["price" if at == "line" else "swing"] - sg * 0.5, abs=0.001)


def test_the_check_reads_the_trend(gold, library):  # noqa: F811
    start = [{"id": "s", "block": "at_time", "window": {"from": "10:00", "to": "23:59"}, "params": {"after_min": 0, "tf": "15m"}}]
    seen = {}
    for side in ("above", "below", "with_direction"):
        ways = [{"side": "any", "all": [{"block": "structure_side", "params": {"tf": "15m", "swing": 2, "side": side}}]}]
        seen[side] = {x["conf_ms"] for x in trades(gold, rule(setup=start, direction_from=None, side="short", ways=ways))}
    at_ten = {int(datetime(d.year, d.month, d.day, 10, tzinfo=UTC).timestamp() * 1000) for d in RULE_DAYS}
    assert seen["above"] == {t for t in at_ten if library[1][t] == 1} and seen["below"] == {t for t in at_ten if library[1][t] == -1}
    assert seen["with_direction"] == seen["below"] and seen["above"] and seen["below"]


def test_later_candles_never_change_a_start_and_too_little_history_makes_none(gold):  # noqa: F811
    ir = rule({"what": "turn_back"})
    for x in trades(gold, ir)[:4]:
        cut = {t: c for t, c in gold.items() if t < x["conf_ms"] + 5 * MIN}
        d = datetime.fromtimestamp((x["conf_ms"] - 15 * MIN) / 1000, UTC).date()
        assert x["conf_ms"] in {y["conf_ms"] for y in ir_eval.run_day(cut, d, ir, live_last=max(cut))}
    late = {t: c for t, c in gold.items() if t >= int(datetime(2026, 12, 1, tzinfo=UTC).timestamp() * 1000)}
    assert ir_eval.run_day(late, date(2026, 12, 1), rule({"swing": 5})) == []


@pytest.mark.parametrize("what", WAYS)
def test_the_story_tells_the_swings_the_broken_price_and_the_start(gold, library, what):  # noqa: F811
    ir = rule({"what": what})
    got = trades(gold, ir)
    for x in got[:5]:
        sg = 1 if x["side"] == "long" else -1
        e = next(e for e in library[0][x["conf_ms"]] if (e["kind"], e["side"]) == (what, sg))
        st = ir_eval.story(ir, gold, x["conf_ms"])
        line = next(ln for ln in st["lines"] if ln["kind"] == "level")
        assert line["points"][0] == [e["ref_ms"], e["price"]] and line["label"].startswith("Last high" if sg == 1 else "Last low")
        assert e["ref_ms"] < line["show_ms"] <= x["conf_ms"] and st["frame"]["from_ms"] <= e["ref_ms"]
        steps = st["steps"]
        ref = next(s for s in steps if s.get("at") == e["ref_ms"])
        assert ref["price"] == pytest.approx(e["price"], abs=1e-3) and ref["step"].lower().endswith("high" if sg == 1 else "low")
        assert ("Last high broken" in [s["step"] for s in steps] or "Last low broken" in [s["step"] for s in steps]) == what.endswith("_back")
        assert [s["n"] for s in steps] == list(range(1, len(steps) + 1)) and st["candles"][0]["ms"] == x["conf_ms"] - 15 * MIN
        told = next(s for s in steps if s["step"] == "Market structure")["text"]
        assert {"trend": "trend turns" if what.startswith("turn") else "trend goes on", "turn": "trend is confirmed", "failed_turn": "trend goes on"}[e["after"]] in told
        prev = e["prev"]  # the break that set the trend is named with its price: the trend is not the look of the swings
        same = e["after"] == "turn" or e["after"] == "trend" and what.startswith("continue")
        assert prev["side"] == (sg if same else -sg) and f"{prev['price']:.2f}" in told
        if e["after"] == "failed_turn":  # the old trend's own last break, then the one break against it
            own = prev["prev"]
            assert own is None or own["side"] == sg and f"{own['price']:.2f}" in told
            assert "only a first turn" in told
        assert ("no candle has closed" in told) == (e["after"] == "trend" and what.startswith("continue"))
        json.dumps(st)
