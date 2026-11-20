"""Real-time replay (owner 19 Nov): 0.5× / 1× real speeds, the candle forming inside the minute from the 1M OHLC
(viewer/static/replay.js Replay.pathAt / formingAt), and the page carrying the speeds."""
import json
import shutil
import subprocess
from pathlib import Path

import pytest

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str):
    script = ('const Replay = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Replay;")();\n'
              f"process.stdout.write(JSON.stringify((() => {{ {body} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(STATIC / "replay.js")], capture_output=True, text=True,
                                     encoding="utf-8", check=True).stdout)


M1 = [{"t": 0, "ct": 60, "o": "10", "h": "13", "l": "9", "c": "12"},  # green: low first, then high
      {"t": 60, "ct": 120, "o": "12", "h": "12.5", "l": "8", "c": "8.5"},  # red: high first, then low
      {"t": 120, "ct": 180, "o": "8.5", "h": "9", "l": "8", "c": "8.8"},
      {"t": 180, "ct": 240, "o": "8.8", "h": "10", "l": "8.6", "c": "9.9"}]


@need_node
def test_the_minute_walks_open_nearer_extreme_other_extreme_close():
    got = node('const m = {o: "10", h: "13", l: "9", c: "12"}; return [0, 1/6, 1/3, 0.5, 2/3, 1].map((f) => Replay.pathAt(m, f));')
    assert got[0] == {"o": 10, "h": 10, "l": 10, "c": 10}
    assert got[1]["c"] == 9.5 and got[1]["l"] == 9.5 and got[1]["h"] == 10  # half way down to the low
    assert got[2] == {"o": 10, "h": 10, "l": 9, "c": 9}
    assert got[3]["c"] == 11 and got[3]["h"] == 11 and got[3]["l"] == 9
    assert got[5] == {"o": 10, "h": 13, "l": 9, "c": 12}  # the minute's own OHLC at its close
    red = node('return Replay.pathAt({o: "12", h: "12.5", l: "8", c: "8.5"}, 1/3);')
    assert red["c"] == 12.5 and red["h"] == 12.5  # red: the high first


@need_node
def test_the_3m_candle_forms_from_its_minutes():
    js = f"const m1 = {json.dumps(M1)};"
    # 1:30 into the 3M bucket [0, 180): minute 0 closed, minute 1 half way (high 12.5 passed, falling to the low)
    f = node(js + "return Replay.formingAt(m1, 90, 180);")
    assert f["t"] == 0 and f["ct"] == 180 and f["forming"] and f["o"] == "10" and f["h"] == "13" and float(f["c"]) < 12.5
    assert node(js + "return Replay.formingAt(m1, 180, 180);") is None  # on the boundary: the closed candle is drawn as usual
    nxt = node(js + "return Replay.formingAt(m1, 200, 180);")  # 20 s into the next bucket: only minute 3, a third in
    assert nxt["t"] == 180 and nxt["o"] == "8.8" and abs(float(nxt["c"]) - 8.6) < 1e-9
    one = node(js + "return Replay.formingAt(m1, 30, 60);")  # 1M itself
    assert one["t"] == 0 and one["o"] == "10" and one["l"] == "9" and float(one["c"]) == 11  # half way: low 9 → high 13


def test_the_page_offers_half_and_real_speed():
    page = (STATIC / "index.html").read_text(encoding="utf-8")
    assert '<option value="r0.5">0.5× real</option>' in page and '<option value="r1">1× real</option>' in page
    assert '<option value="1" selected>3M ×1</option>' in page  # the step replay stays the default
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "replayForming(S.tf)" in app and 'setAsOfSec(S.asOf + 0.25 * +v.slice(1))' in app


def test_the_forming_candle_shows_at_every_speed():
    """Owner 20 Nov: at "3M ×1" a 15M / 1H / 4H candle stayed empty, then appeared whole; it forms at every speed."""
    from pathlib import Path
    app = (Path(__file__).resolve().parents[1] / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    fn = app[app.index("function replayForming(tf) {"):app.index("function replayClock()")]
    assert "realClock" not in fn and "Replay.formingAt" in fn


def test_replaying_today_stops_at_the_latest_minute():
    """Owner 20 Nov: replaying today ran past now (18:18 at 13:38) with markings moving and no candles."""
    from pathlib import Path
    app = (Path(__file__).resolve().parents[1] / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    fn = app[app.index("function replayEnd() {"):app.index("function setAsOf(v)")]
    assert 'S.day.source === "live"' in fn and 'bars["1M"]' in fn
    assert "Math.min(replayEnd(), t)" in app and 'S.asOf >= replayEnd()' in app and "Math.ceil((replayEnd() - S.day.start) / 180)" in app
