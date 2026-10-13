"""Early Watch: display and log only. The 13 October rally (4156.16 -> 4205.61) is the regression case: the six rules
said WAIT for the whole move because the confirmed structure stayed LH/LL; Early Watch must show the sweep of the 4H
swing low at 07:15 and the structure break at 07:45. It never reads a later candle and never feeds the engine."""
import ast
import json
from datetime import datetime, time, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import early_watch as EW
from bots.xau_screenshot.coach.auto import AutoOptions, run_auto
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse

from test_xau_coach_auto import World

PACKAGE = Path(EW.__file__).resolve().parents[1]
CASE = json.loads((PACKAGE / "fixtures" / "early_watch" / "candles_20261013_110947.json").read_text(encoding="utf-8"))
ROWS = CASE["response"]["data"]
CANDLES = [c for c in parse_candles(CASE["response"])
           if c.closes_at <= datetime.fromisoformat(CASE["fetched_at"])]


def at(h, m, s=0):
    return datetime(2026, 10, 13, h, m, s, tzinfo=CHART_TZ)


def upto(h, m):
    """The completed candles a live fetch just after the h:m candle closed would hold."""
    return [c for c in CANDLES if c.opened_at <= at(h, m)]


def alerts_by_candle():
    out = {}
    for i, c in enumerate(CANDLES):
        if c.opened_at.date() == at(0, 0).date() and c.opened_at.time() >= time(4, 0):
            out[f"{c.opened_at:%H:%M}"] = EW.early_watch(CANDLES[max(0, i - 298): i + 1])
    return out


def test_13_october_sweep_of_the_4h_low_at_0715():
    (a,) = EW.early_watch(upto(7, 15))
    assert a.kind == EW.SWEEP_RECLAIM and a.side == EW.BULLISH
    assert a.level == D("4158.06") and a.extension == D("1.90") and a.previous_push == D("15.15")
    assert a.fading and a.htf == "4H swing low 4160.39"
    assert "closed back above it at 4170.68" in a.text


def test_13_october_structure_break_from_0745_counted_every_candle():
    found = alerts_by_candle()
    assert all(not found[t] for t in found if t < "07:15")
    assert [a.kind for a in found["07:15"]] == [EW.SWEEP_RECLAIM]
    assert not found["07:30"]
    breaks = {t: a for t, alerts in found.items() for a in alerts if a.kind == EW.STRUCTURE_BREAK}
    assert min(breaks) == "07:45" and breaks["07:45"].candles == 1 and breaks["07:45"].level == D("4175.84")
    assert breaks["10:45"].candles == 13 and "engine still reads LH/LL" in breaks["10:45"].text


def test_the_engine_said_wait_through_the_same_rally():
    for h, m in ((7, 15), (7, 45), (8, 15), (9, 15), (10, 0), (10, 15)):
        assert _view(h, m).decision == "WAIT"


def _staircase(n=40, step=D("2")):
    start = at(0, 0)
    return [Candle(start + BAR * i, D(4000) + step * i, D(4001) + step * i, D(3999) + step * i, D(4000) + step * i)
            for i in range(n)]


def test_quiet_trend_has_no_alerts():
    assert EW.early_watch(_staircase()) == ()
    assert EW.early_watch([]) == ()


def test_log_alerts_appends_one_row_per_candle_and_nothing_when_quiet(tmp_path):
    path = tmp_path / "early_watch.jsonl"
    cs = upto(7, 15)
    EW.log_alerts(cs[-1], (), "WAIT", [4], path)
    assert not path.exists()
    EW.log_alerts(cs[-1], EW.early_watch(cs), "WAIT", [4, 5], path)
    (row,) = [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()]
    assert row["definition"] == EW.DEFINITION and row["candle"] == at(7, 15).isoformat()
    assert row["signal"] == "WAIT" and row["failing_rules"] == [4, 5]
    assert row["alerts"][0]["kind"] == EW.SWEEP_RECLAIM and row["alerts"][0]["htf"] == "4H swing low 4160.39"


def _market(now):
    ms = now.timestamp() * 1000
    rows = [r for r in ROWS if r["time"] + 900_000 <= ms]
    forming = next((r for r in ROWS if r["time"] <= ms < r["time"] + 900_000), None)
    if forming is not None:
        rows.append(forming | {"high": forming["open"], "low": forming["open"], "close": forming["open"]})
    return CandleResponse(fetched_at=now, payload={"s": "ok", "data": rows})


def test_auto_logs_beside_the_learning_log_never_in_storage(tmp_path):
    w = World(at(8, 0, 20), answers=["4"], provider=lambda world: _market(world.now))
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    assert run_auto(opts, w.fetch, w.sleep, w.clock, w.ask, w.say) == 0
    rows = [json.loads(line) for line in (tmp_path / "early_watch.jsonl").read_text(encoding="utf-8").splitlines()]
    assert [r["candle"] for r in rows] == [at(7, 45).isoformat()]
    assert rows[0]["signal"] == "WAIT" and rows[0]["alerts"][0]["kind"] == EW.STRUCTURE_BREAK


def test_engine_modules_never_import_early_watch():
    for rel in ("rules.py", "market_data/structure.py", "market_data/facts_builder.py", "backtest/replay.py",
                "backtest/ladder.py", "coach/context.py"):
        tree = ast.parse((PACKAGE / rel).read_text(encoding="utf-8"))
        names = {n.module for n in ast.walk(tree) if isinstance(n, ast.ImportFrom) and n.module}
        assert not any("early_watch" in n for n in names), rel


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.update()
    r.destroy()


def _view(h, m):
    now = at(h, m) + BAR + timedelta(seconds=20)
    series = split_forming(parse_candles(_market(now).payload), now)
    ctx = build_context(series, now)
    return build_view(ctx, rule_question(ctx))


def test_desktop_tags_the_decision_band_and_fills_the_tab_without_growing_the_window(root):
    win = CoachWindow(root, DesktopBridge())
    quiet = _view(6, 0)
    assert quiet.early_watch == () and quiet.early_tag == ""
    win.handle("candle", quiet)
    root.update_idletasks()
    height = root.winfo_reqheight()
    assert win.early_tag.winfo_manager() == "" and "EARLY WATCH" not in win.copy_text()

    view = _view(7, 15)
    assert view.decision == "WAIT" and view.early_tag == "▲ sweep & reclaim 4158.06 at 4H"
    win.handle("candle", view)
    root.update_idletasks()
    assert win.early_tag.winfo_manager() == "place" and win.early_tag.cget("text") == f"EARLY WATCH · {view.early_tag}"
    assert win.early_tag.cget("bg") == win.decision.cget("bg")
    assert "Sweep & reclaim bullish" in win.early.cget("text") and "4H swing low 4160.39" in win.early.cget("text")
    assert "EARLY WATCH (display only)" in win.copy_text()
    assert root.winfo_reqheight() == height

    assert _view(8, 15).early_tag == "▲ structure break 4175.84 · 3 candles"
