"""Owner 10 Dec 2026: the grade table is dynamic (tracker condition "grade", the card's own function) and a grade off its
benchmark is checked (tracker.grade_checks) and pushed once a day by Lens (lens/grade_watch.py)."""
from __future__ import annotations

import sys
from datetime import UTC, datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.lens import grade_watch as gw  # noqa: E402
from bots.tradegenome_sentinel.strategies import tracker  # noqa: E402


def g(n, w, usd, pts=0.0):
    return {"trades": n, "win_pct": w, "net_usd": usd, "avg_pts": pts}


def test_grade_checks_against_its_own_benchmark():
    cond = {"backtest": {"A": g(53, 66, 94), "B": g(311, 50, -50), "C": g(172, 49, -30)},
            "paper": {"A": g(12, 25, -20, -1.0), "B": g(30, 53, 9), "C": g(15, 60, 10, 0.5)}}
    by = {c["key"]: c for c in tracker.grade_checks(cond)}
    assert by["grade_A"]["level"] == "alert", "wins below range AND losing where the backtest made money"
    assert by["grade_B"]["level"] == "ok" and by["grade_C"]["level"] == "ok"
    assert by["grade_order"]["level"] == "watch"
    few = tracker.grade_checks({"backtest": {"A": g(53, 66, 94)}, "paper": {"A": g(7, 71, 8.5)}})
    assert few[0]["level"] == "early"
    assert tracker.grade_checks(None) == [] and tracker.grade_checks({"error": "x"}) == []


def test_health_level_carries_the_grade_checks():
    base = {"trades": 100, "win_pct": 50, "avg_pts": 0.1, "sd_pts": 1, "worst_dd_usd": 10, "worst_streak": 5}
    live = {"trades": 5, "win_pct": 60, "avg_pts": 0.2, "worst_dd_usd": 1, "worst_streak": 1}
    cond = {"backtest": {"A": g(53, 66, 94)}, "paper": {"A": g(12, 25, -20)}}
    h = tracker.health(base, live, [], True, None, cond)
    assert h["level"] == "alert" and any(c["key"] == "grade_A" for c in h["checks"])


def test_grade_values_use_the_cards_function(monkeypatch):
    from bots.tradegenome_sentinel.context import bias_record as br
    snap = br.snapshot([{"tf": tf, "status": "closed", "label": "trending_down", "dir": "down", "volatility": "expansion"} for tf in ("4H", "1H", "30M", "15M")])
    monkeypatch.setattr("bots.tradegenome_sentinel.marks.bias.snaps_at", lambda pair, ms, conn=None: {m: snap for m in ms})
    st = {"engine": "ema5"}
    trades = [{"entry_ms": 1, "side": "short", "risk_pts": "0.3"}, {"entry_ms": 2, "side": "short", "risk_pts": "0.3"}]
    vals = tracker.grade_values(trades, {"market": "xag", "strategy": st, "ema200_values": {"1": "below", "2": "above"}})
    assert vals == ["A", "B"]
    assert tracker.grade_values(trades, {"market": "cl", "strategy": st}) == ["not set", "not set"]


class Src:
    def __init__(self, level):
        self.level = level

    def strategies(self):
        ch = {"key": "grade_C", "level": self.level, "text": "Grade C: paper …"}
        return {"cards": [{"id": "ema5-snapback", "name": "EMA5", "status": "live", "market": {"key": "xag", "label": "SILVER"},
                           "health": {"checks": [ch, {"key": "win_pct", "level": "alert", "text": "x"}]}}]}, None


def test_grade_watch_pushes_once_a_day_and_only_new():
    said, st = [], {}
    at = datetime(2026, 12, 10, 3, 0, tzinfo=UTC)  # 08:30 IST
    assert gw.run(said.append, Src("watch"), st, datetime(2026, 12, 10, 2, 0, tzinfo=UTC)) == [], "before 08:00 IST"
    assert gw.run(said.append, Src("watch"), st, at) == ["ema5-snapback|xag|grade_C|watch"] and "GRADE OFF" in said[0]
    assert gw.run(said.append, Src("watch"), st, at) == [], "once a day"
    assert gw.run(said.append, Src("watch"), st, datetime(2026, 12, 11, 3, 0, tzinfo=UTC)) == [] and len(said) == 1, "still bad: not again"
    gw.run(said.append, Src("ok"), st, datetime(2026, 12, 12, 3, 0, tzinfo=UTC))
    assert gw.run(said.append, Src("watch"), st, datetime(2026, 12, 13, 3, 0, tzinfo=UTC)) and len(said) == 2, "slips again: alerts again"
    assert "win_pct" not in said[0], "only grade checks"
