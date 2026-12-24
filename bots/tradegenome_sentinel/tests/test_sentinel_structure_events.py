"""Mark Library market structure (marks/structure.structure_events): the same breaks as the charts' BOS / CHoCH / MSS labels,
known only from closed candles, buys and sells alike."""
from __future__ import annotations

import random
from datetime import UTC, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.marks.structure import structure_events, swing_points
from bots.tradegenome_sentinel.state import structure_events as chart
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, Swing

T0 = datetime(2026, 11, 2, tzinfo=UTC)


def walk(seed: int, n: int = 1500) -> list[tuple]:
    rnd, px, out = random.Random(seed), 40000, []
    for i in range(n):  # whole ticks, so equal highs and lows happen too
        o, px = px, px + rnd.randint(-12, 12)
        out.append((i, o / 10, (max(o, px) + rnd.randint(0, 5)) / 10, (min(o, px) - rnd.randint(0, 5)) / 10, px / 10))
    return out


@pytest.mark.parametrize("swing", [2, 5, 10])
def test_the_breaks_are_the_charts_labels(swing):
    """The charts' own code (classify), given this swing size, names the same candles, with the same reason (failed CHoCH too)."""
    reasons = {"failed_choch": "failed_turn", "transition_confirmed": "turn"}
    names = {"CHoCH": "turn", "BOS": "continue", "MSS": "continue"}
    for seed in range(4):
        rows = walk(seed)
        entries = [Entry(Timeframe.M15, (t := T0 + timedelta(minutes=15 * r[0])), Bar(Timeframe.M15, t, *(Decimal(str(x)) for x in r[1:]), Decimal(1))) for r in rows]
        series = SessionSeries(Timeframe.M15, entries)
        own = {kind: swing_points([r[2] for r in rows], [r[3] for r in rows], swing, last=True)[k] for k, kind in enumerate((HIGH, LOW))}
        given = [Swing(kind, entries[p].opened_at, Decimal(str(rows[p][2 if kind == HIGH else 3])), entries[p + swing].closes_at)
                 for kind, at in own.items() for p in at if p + swing < len(rows)]
        labels = [(names[e.label], 1 if e.direction == "up" else -1, (e.formed_at - T0) // timedelta(minutes=15), (e.ref_opened_at - T0) // timedelta(minutes=15),
                   reasons.get(e.qualifier, "trend"))
                  for e in chart.classify(series, None if swing == 2 else given) if e.label in names and e.qualifier != "initial"]
        ours = [(e["kind"], e["side"], e["i"], e["ref"], e["after"]) for e in structure_events(rows, swing)["events"] if not e["kind"].endswith("_back")]
        assert len(ours) > 30 and ours == labels
        assert "failed_turn" in {x[4] for x in ours}


def test_only_closed_candles_are_used_and_buys_mirror_sells():
    rows = walk(9, 700)
    whole = structure_events(rows, 5)
    assert {e["kind"] for e in whole["events"]} == {"turn", "continue", "turn_back", "continue_back"}
    for k in range(300, 700, 57):
        part = structure_events(rows[:k], 5)
        assert part["events"] == [e for e in whole["events"] if e["i"] < k] and part["direction"] == whole["direction"][:k]
    down = structure_events([(t, -o, -l, -h, -c) for t, o, h, l, c in rows], 5)
    assert [(e["kind"], -e["side"], e["i"], -e["price"], -e["swing"]) for e in down["events"]] == [(e["kind"], e["side"], e["i"], e["price"], e["swing"]) for e in whole["events"]]
    assert down["direction"] == [-d for d in whole["direction"]]


def test_a_trend_continues_comes_back_and_turns():
    closes = [10, 12, 14, 12, 11, 13, 16, 18, 16, 14.5, 17, 20, 22, 20, 18.2, 21, 19, 17, 15]
    rows = [(i, (o := closes[i - 1] if i else 10), max(o, c) + 0.1, min(o, c) - 0.1, c) for i, c in enumerate(closes)]
    r = structure_events(rows, 1, atr=[1.0] * len(rows))
    assert [(e["kind"], e["side"], closes[e["i"]], round(e["price"], 6)) for e in r["events"]] == [
        ("continue", 1, 20, 18.1), ("continue_back", 1, 21, 18.1), ("turn", -1, 17, 18.1)]
    assert r["direction"][11] == 1 and r["direction"][-1] == 0  # a turn alone is not yet the other trend
