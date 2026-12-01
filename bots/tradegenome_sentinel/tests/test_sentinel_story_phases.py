"""Doc 102 (owner 1 Dec 2026): every strategy's story in five phases — numbered steps on candles, one NOW sentence,
the phone ringing only for an action or the result (alerts/story_phases.py; FVG's own phases in test_sentinel_ngfvg.py)."""
from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import story_phases  # noqa: E402

M3, M15 = 180_000, 900_000
T0 = 1_796_097_600_000


def _ema5(near=False):
    return {"strategy": "ema5", "side": "short", "tf": "3M", "not_a_setup": near, "series": [{"name": "EMA5"}],
            "levels": [{"kind": "entry", "price": 3638.73, "from_ms": T0 + 5 * M3}, {"kind": "sl", "price": 3651.08, "from_ms": T0},
                       {"kind": "target", "price": 3626.38, "from_ms": T0 + 5 * M3}, {"kind": "exit", "price": 3651.08, "from_ms": T0 + 40 * M3}],
            "touches": [{"label": "G 3.44", "ms": T0, "price": 3646.1}, {"label": "G 2.10", "ms": T0 + M3, "price": 3645.0}],
            "lines": [],
            "steps": [{"step": "Return candle", "tf": "3M", "ms": T0 + 4 * M3, "at": T0 + 3 * M3, "text": "closed 3642.56, 60% below EMA5 · ready if the next close is ≤ 3642.21"},
                      {"step": "Would be ready (near miss)" if near else "Setup ready", "tf": "3M", "ms": T0 + 5 * M3, "at": T0 + 4 * M3, "text": "confirm closed 3638.73 · entry at the 09:45 open"},
                      {"step": "Would be in the trade" if near else "In the trade", "tf": "1M", "ms": T0 + 5 * M3, "text": "sell at the open 3638.73 · SL 3651.08 · target 3626.38"},
                      {"step": "SL reached", "tf": "1M", "ms": T0 + 40 * M3, "text": "3651.08 · -1.06R, -13.08 pts after fees"}]}


def _numbered(st):
    return [s for s in st["steps"] if s.get("n")]


def test_ema5_story_has_five_phases_in_order():
    st = story_phases.apply(_ema5())
    steps = _numbered(st)
    assert st["numbered"] and st["phases"] == ["forming", "setup", "pending", "entered", "ended"]
    assert [s["phase"] for s in steps] == ["forming", "forming", "setup", "pending", "entered", "ended"]
    assert [s["n"] for s in steps] == list(range(1, 7))
    assert all(s.get("price") is not None and s.get("now") for s in steps)
    assert steps[3]["now"] == "ACTION: SELL at the 09:45 open · SL 3651.08 · target 3626.38."
    assert st["phase"] == "ended" and st["now_text"].startswith("Story over: sl reached")


def test_only_actions_ring_and_a_near_miss_never_rings():
    steps = _numbered(story_phases.apply(_ema5()))
    assert {s["phase"] for s in steps if s["ring"]} == {"pending", "ended"}
    near = _numbered(story_phases.apply(_ema5(near=True)))
    assert not any(s["ring"] for s in near) and near[3]["now"].startswith("Not a setup (near miss)")


def test_f1_swings_are_forming_then_setup():
    st = {"strategy": "trend200", "side": "short", "tf": "15M", "series": [{"name": "EMA200"}],
          "levels": [{"kind": "entry", "price": 3626.35, "from_ms": T0 + M15}, {"kind": "sl", "price": 3643.11, "from_ms": T0 - M15}],
          "touches": [{"label": "●1", "ms": T0 - 20 * M15, "price": 3631.26}, {"label": "●2", "ms": T0 - 8 * M15, "price": 3630.37}],
          "lines": [{"kind": "trend", "points": [[T0 - 20 * M15, 3630.37], [T0, 3630.37]]}],
          "steps": [{"step": "Setup ready", "tf": "15M", "ms": T0 + M15, "at": T0, "text": "the 15M close 3626.34 broke the flat line 3630.37"},
                    {"step": "In the trade", "tf": "1M", "ms": T0 + M15, "text": "entry 3626.35, SL 3643.11 (16.8 pts), no target"},
                    {"step": "Now", "tf": "1M", "ms": T0 + 30 * M15, "text": "open"}]}
    out = story_phases.apply(st)
    steps = _numbered(out)
    assert [s["phase"] for s in steps] == ["forming", "setup", "pending", "entered"]
    assert "flat line 3630.37 is drawn" in steps[1]["now"] and steps[2]["now"].endswith("no fixed target.")
    assert out["steps"][-1]["step"] == "Now" and "n" not in out["steps"][-1]  # "Now" stays last, not numbered


def test_apply_twice_changes_nothing():
    once = story_phases.apply(_ema5())
    assert story_phases.apply(once) is once and [s["n"] for s in _numbered(once)] == list(range(1, 7))
