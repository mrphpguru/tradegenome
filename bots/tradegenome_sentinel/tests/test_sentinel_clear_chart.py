"""⚙ Chart › Clear all (owner 24 Dec 2026): what it may change and what must stay on the chart."""
import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
APP = (STATIC / "app.js").read_text(encoding="utf-8")


def body(name):
    return re.search(rf"^function {name}\([^)]*\) \{{\n(.*?)^\}}", APP, re.S | re.M).group(1)


def test_the_button_is_the_first_thing_in_the_chart_menu():
    page = (STATIC / "index.html").read_text(encoding="utf-8")
    menu = page[page.index('id="cfgpop"'):]
    assert menu.index('id="clearbtn"') < menu.index('id="ctype"')


def test_clearing_only_hides_and_deletes_nothing():
    text = "".join(body(n) for n in ("clearChart", "undoClear", "readKept", "applyKept", "initClear"))
    assert "fetch(" not in text and "DRAW_KEY" not in text and "S.draw" not in text
    assert re.findall(r"removeItem\(([^)]*\))\)", text) == ["clearKey()"]  # its own copy, never the usual settings


def test_every_switch_is_written_through_the_copy_of_a_cleared_chart():
    for key in ("STYLE_KEY", "SESS_KEY", "sessKey()", "Z01_KEY", "VOL_KEY", "RSI_KEY", "TMODE_KEY"):
        assert f"localStorage.setItem({key}" not in APP, key
    for key in ("[STYLE_KEY]", "[sessKey()]", "[Z01_KEY]", "[VOL_KEY]", "[RSI_KEY]", "[TMODE_KEY]"):
        assert key in body("clearChart"), key


def test_an_open_trade_is_drawn_whether_the_chart_is_cleared_or_not():
    for name in ("jnLines", "acctLines", "acctPositionLines", "drawJnBoxes", "drawAccountChip"):
        assert "S.clear" not in body(name), name


def run_js(expr):
    fn = re.search(r"^function strategyTradeOpen.*?^\}", APP, re.S | re.M).group(0)
    on = re.search(r"^function setupOnChart.*?^\}", APP, re.S | re.M).group(0)
    code = f"const S={{clear:{{}},asOf:1000,al:{{}},view:'analysis'}},TVOK=true;{fn}\n{on}\nconsole.log(JSON.stringify({expr}))"
    return json.loads(subprocess.run(["node", "-e", code], capture_output=True, text=True, check=True).stdout)


@pytest.mark.skipif(not shutil.which("node"), reason="node is not installed")
def test_a_cleared_chart_keeps_only_a_strategy_trade_that_is_running():
    row = {"entry": "3648.75", "entry_ms": 900_000, "status": "open", "skipped": False}
    rows = {
        "open": row,
        "closed": {**row, "status": "win", "exit_ms": 950_000},
        "closes after the replay time": {**row, "status": "loss", "exit_ms": 1_100_000},
        "starts after the replay time": {**row, "entry_ms": 1_100_000},
        "skipped": {**row, "skipped": True},
        "waiting": {**row, "entry": None, "status": "waiting"},
        "void": {**row, "status": "void"},
        "forming": {"state": "forming"},
    }
    shown = run_js(f"Object.entries({json.dumps(rows)}).filter(([k,x])=>setupOnChart(x,null)).map(([k])=>k)")
    assert shown == ["open", "closes after the replay time"]


def test_the_coach_draws_only_a_running_trade_on_a_cleared_chart():
    assert re.search(r'S\.clear \? \{ cards: .*stage === "open"', body("coachLines"))


def test_theme_colours_are_not_flipped_a_second_time():
    """PAL colours already follow light / dark; TH.c on top made the entry line near white on the light chart."""
    assert not re.search(r"(?<!// )TH\.c\((?:PAL|MARK_COLOR|l\.color|c\.lines)", APP)
