"""The zone start in builder rules (TODO ZN-2 to ZN-4, owner 24 Dec 2026): the "zone" step, the "zone_side" check, the stop past the
zone's far edge and the story; the zones are marks/zones.py's."""
from __future__ import annotations

import json
from datetime import UTC, date, datetime

import pytest

from bots.tradegenome_sentinel import marks
from bots.tradegenome_sentinel.marks import indicators, zones
from bots.tradegenome_sentinel.strategies import ir_eval
from bots.tradegenome_sentinel.tests.test_sentinel_ir_only_if import REPO
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import MIN, RULE_DAYS, gold, trades  # noqa: F401  the same candles
from bots.tradegenome_sentinel.tests.test_sentinel_ir_trend_line import rule as line_rule

BOTH = [(k, w) for k in zones.KINDS for w in zones.EVENTS]


def rule(zone="sr_zone", what="bounce", **extra):
    p = {"tf": "15m", "what": what, "zone": zone, "touches": 3, "height_atr": 0.5, "swing": 5, **extra.pop("params", {})}
    return line_rule(**{"setup": [{"id": "s", "block": "zone", "window": {"from": "00:00", "to": "23:59"}, "params": p}], "key": "zn", "name": "Zone", **extra})


@pytest.fixture(scope="module")
def library(gold):  # noqa: F811
    rows = [(t, *c[:4]) for t in ir_eval.grid(min(gold), max(gold), 15, ir_eval.ZoneInfo("Europe/London"))
            if (c := ir_eval.candle(gold, t, 15)) and indicators.candle_kept(t, 15, "market")]
    keys = ("swing", "touches", "height_atr", "near_atr", "max_age", "retest_bars", "min_span", "min_width_atr", "move_atr", "part")
    return rows, {k: zones.zone_events(rows, k, **{n: v for n, v in marks.entry(k)["settings"].items() if n in keys}) for k in zones.KINDS}


def side(x):
    return 1 if x["side"] == "long" else -1


def event_of(library, zone, what, x):
    rows, got = library
    return next(e for e in got[zone]["events"] if (rows[e["i"]][0] + 15 * MIN, e["side"], e["kind"]) == (x["conf_ms"], side(x), what))


def day_of(x):
    return date.fromisoformat(datetime.fromtimestamp((x["conf_ms"] - 15 * MIN) / 1000, UTC).date().isoformat())


def test_the_starting_settings_are_the_library_s():
    b = json.loads((REPO / "contracts" / "strategy_vocabulary.json").read_text(encoding="utf-8"))["blocks"]
    p, st = b["zone"]["params"], marks.entry("sr_zone")["settings"]
    assert {k: p[k]["default"] for k in ("touches", "height_atr", "swing")} == {k: st[k] for k in ("touches", "height_atr", "swing")}
    assert p["zone"]["values"] == b["zone_side"]["params"]["zone"]["values"] == list(zones.KINDS) and set(p["what"]["values"]) == set(zones.EVENTS)
    assert p["what"]["default"] == ir_eval.FIRST_WAY["zone"] and all(marks.entry(k)["settings"]["swing"] == p["swing"]["default"] for k in zones.KINDS)
    assert p["move_atr"]["default"] == marks.entry("supply_demand")["settings"]["move_atr"]
    assert p["part"]["default"] == marks.entry("fib")["settings"]["part"] and p["part"]["values"] == list(zones.PULLBACKS)
    assert {k for k in b["target"]["params"]["kind"]["values"] if k.startswith("move_")} == set(zones.MOVE_TARGETS)
    assert ir_eval.coverage(rule()) == []


@pytest.mark.parametrize("zone,what", BOTH)
def test_every_trade_starts_on_the_library_s_event_with_its_stop_past_the_zone(gold, library, zone, what):  # noqa: F811
    for x in trades(gold, rule(zone, what, stop={"block": "stop", "params": {"at": "line", "offset_pts": 0.5}})):
        e = event_of(library, zone, what, x)
        assert float(x["stop"]) == pytest.approx(e["price"] - side(x) * 0.5, abs=0.001)


@pytest.mark.parametrize("kind,past", [("move_end", 0), ("move_127", 0.272), ("move_162", 0.618)])
def test_a_pullback_s_target_is_measured_from_its_move(gold, library, kind, past):  # noqa: F811
    some = 0
    for what in ("bounce", "sweep"):
        for x in trades(gold, rule("fib", what, target={"block": "target", "params": {"kind": kind}})):
            a, b = library[1]["fib"]["zones"][event_of(library, "fib", what, x)["zone"]]["move"]
            assert float(x["target"]) == pytest.approx(b + past * (b - a), abs=0.001) and (float(x["target"]) - float(x["entry"])) * side(x) > 0
            some += 1
    assert some
    assert not trades(gold, rule("order_block", "bounce", target={"block": "target", "params": {"kind": kind}}))  # no move, no price, no trade


def test_the_candles_hold_trades_of_every_kind_of_zone(gold):  # noqa: F811
    assert all(any(trades(gold, rule(z, w)) for w in zones.EVENTS) for z in zones.KINDS)
    assert all(any(trades(gold, rule(z, w)) for z in zones.KINDS) for w in zones.EVENTS)


def test_later_candles_never_change_a_start(gold):  # noqa: F811
    for zone, what in BOTH:
        ir = rule(zone, what)
        for x in trades(gold, ir)[:2]:
            cut = {t: c for t, c in gold.items() if t < x["conf_ms"] + 5 * MIN}
            assert x["conf_ms"] in {y["conf_ms"] for y in ir_eval.run_day(cut, day_of(x), ir, live_last=max(cut))}


def test_the_check_reads_the_last_closed_candle(gold, library):  # noqa: F811
    rows, got = library
    some = 0
    for hour in (15, 19):
        start = [{"id": "s", "block": "at_time", "window": {"from": f"{hour:02d}:00", "to": "23:59"}, "params": {"after_min": 0, "tf": "15m"}}]
        at_hour = {int(datetime(d.year, d.month, d.day, hour, tzinfo=UTC).timestamp() * 1000) for d in RULE_DAYS}
        for zone in zones.KINDS:
            where = {rows[i][0] + 15 * MIN: a for i, a in enumerate(got[zone]["at"])}
            for sd, want in (("above", 1), ("below", -1), ("with_direction", -1)):
                ways = [{"side": "any", "all": [{"block": "zone_side", "params": {"tf": "15m", "zone": zone, "side": sd, "swing": 5}}]}]
                seen = {x["conf_ms"] for x in trades(gold, rule(setup=start, direction_from=None, side="short", ways=ways))}
                assert seen == {t for t in at_hour if where.get(t) == want}
                some += len(seen)
    assert some


@pytest.mark.parametrize("zone,what", BOTH)
def test_the_story_draws_the_zone_and_counts_its_touches(gold, library, zone, what):  # noqa: F811
    ir = rule(zone, what)
    for x in trades(gold, ir)[:3]:
        e, st, rows = event_of(library, zone, what, x), ir_eval.story(ir, gold, x["conf_ms"]), library[0]
        z = library[1][zone]["zones"][e["zone"]]
        moved = zone in zones.MOVE_KINDS
        known = rows[z["known"]][0] + 15 * MIN
        names = [s["step"] for s in st["steps"]]
        assert sum(n.startswith("Touch ") for n in names) == min(6, e["touches"]) and moved == (not e["touches"])
        assert ("Strong move" in names) == (moved and zone != "fib") and ("Move ends" in names) == (zone == "fib") == any(ln["label"].startswith("Last move") for ln in st["lines"])
        drawn = [ln for ln in st["lines"] if ln["label"].startswith("Channel")] if zone == "channel" else [b for b in st["boxes"] if b["label"].split()[0] in ("Support", "Resistance", "Equal", "Order", "Demand", "Supply", "50", "Fair")]
        assert len(drawn) == (2 if zone == "channel" else 1) and all(d["show_ms"] == known <= x["conf_ms"] for d in drawn)
        assert ("broken" in " ".join(names).lower()) == (what == "retest")
        assert st["candles"][0]["ms"] == x["conf_ms"] - 15 * MIN and st["candles"][0]["label"].startswith("Buy: " if side(x) == 1 else "Sell: ")
        said = next(s["text"] for s in st["steps"] if s["step"] == "Zone")
        assert {"bounce": "turned away", "retest": "and held", "sweep": "closed back", "break": "closed "}[what] in said
        assert [s["n"] for s in st["steps"]] == list(range(1, len(st["steps"]) + 1))
        json.dumps(st)
