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


def test_a_gap_that_ended_without_a_return_candle_still_has_a_story():
    """Owner 1 Dec 2026: a near-miss card that ended at step 1 opened no story. Now: gap (forming) → ended, silent."""
    from decimal import Decimal as D
    from bots.tradegenome_sentinel.alerts import ema5
    t0 = 1_796_119_380_000
    m3 = [(t0 + k * M3, (D("3657"), D("3658"), lo, D("3657.5"))) for k, lo in enumerate([D("3655"), D("3657.14"), D("3657.3"), D("3656.0")])]
    em = [D("3656.2"), D("3656.40"), D("3656.42"), D("3656.44")]
    st = story_phases.apply(ema5._gap_story(m3, em, {"min_gap": "1.00"}, "short", t0 + M3, True))
    steps = _numbered(st)
    assert [s["phase"] for s in steps] == ["forming", "ended"] and not any(s["ring"] for s in steps)
    assert steps[0]["step"] == "Gap starts · g 0.74" and "touched EMA5 3656.44 again" in steps[1]["now"]
    assert ema5._gap_story(m3, em, {"min_gap": "1.00"}, "short", t0 + 99 * M3, True) is None


def test_not_confirmed_is_ended_and_silent():
    """Owner 1 Dec 2026: a setup that formed and was not confirmed ends the story (no order, nothing to do)."""
    st = _ema5()
    st["steps"] = st["steps"][:1] + [{"step": "Not confirmed", "tf": "3M", "ms": T0 + 5 * M3, "at": T0 + 4 * M3, "text": "the setup ended here"}]
    steps = _numbered(story_phases.apply(st))
    assert [s["phase"] for s in steps] == ["forming", "forming", "setup", "ended"] and not steps[-1]["ring"]
    assert steps[-1]["now"].startswith("Story over, no trade: not confirmed")


def test_a_tapped_candle_finds_the_stories_with_a_step_on_it():
    """Owner 1 Dec 2026: tap a candle → the stories with a numbered step on it; a near miss says it is not a setup."""
    real = story_phases.candle_steps("ema5|short|1", story_phases.apply(_ema5()))
    near = story_phases.candle_steps("ema5_near|short|2", story_phases.apply(_ema5(near=True)))
    assert real["count"] == 6 and not real["near"] and near["near"] and real["side"] == "sell" and real["name"] == "EMA5"
    assert real["steps"][2] == {"n": 3, "phase": "setup", "step": "Return candle", "from_ms": T0 + 3 * M3, "to_ms": T0 + 4 * M3, "at_ms": T0 + 3 * M3}
    hit = story_phases.on_candle([real, near], T0 + 3 * M3, T0 + 4 * M3)  # the return candle's 3M bar
    assert [(r["id"], r["step"]["n"]) for r in hit] == [("ema5|short|1", 3), ("ema5_near|short|2", 3)]
    assert story_phases.on_candle([real], T0 + 10 * M3, T0 + 11 * M3) == []  # a candle with no step: nothing
    q15 = T0 - T0 % M15  # a 15M candle holding steps 1–4: the story's first step on it
    assert story_phases.on_candle([real], q15, q15 + M15)[0]["step"]["n"] == 1
    assert story_phases.candle_steps("x|y", None) is None


def test_the_page_uses_the_same_candle_rule(tmp_path):
    import json, shutil, subprocess
    import pytest
    if shutil.which("node") is None:
        pytest.skip("node not installed")
    real = story_phases.candle_steps("ema5|short|1", story_phases.apply(_ema5()))
    app = (Path(__file__).resolve().parents[1] / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    fn = app[app.index("function candleStories("):app.index("function candleStoryLines(")]
    for t0, t1 in ((T0 + 3 * M3, T0 + 4 * M3), (T0, T0 + M15), (T0 + 10 * M3, T0 + 11 * M3)):
        js = subprocess.run(["node", "-e", fn + f"process.stdout.write(JSON.stringify(candleStories({json.dumps([real])}, {t0}, {t1})))"],
                            capture_output=True, text=True, check=True).stdout
        assert json.loads(js) == story_phases.on_candle([real], t0, t1)
    js = subprocess.run(["node", "-e", fn + f"process.stdout.write(JSON.stringify(nearestStoryStep({json.dumps([real])}, {T0 + 10 * M3}, {T0 + 11 * M3})))"],
                        capture_output=True, text=True, check=True).stdout
    assert json.loads(js)["step"]["n"] == 5  # an empty candle names the nearest step (owner 1 Dec: never a silent card)
    assert "No story on this candle." in app
    assert 'data-step-n="${r.step.n}"' in app and "⚪ not a setup" in app and "Story.open(sc.dataset.story, sc.dataset.stepN)" in app
    server = (Path(__file__).resolve().parents[1] / "viewer" / "server.py").read_text(encoding="utf-8")
    assert '"/api/stories/steps"' in server and "story_phases.candle_steps(sid, st)" in server
