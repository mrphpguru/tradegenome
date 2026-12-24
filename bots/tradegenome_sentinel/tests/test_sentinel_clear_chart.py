"""⚙ Chart › Clear all (owner 24 Dec 2026): what it may change and what must stay on the chart."""
import re
from pathlib import Path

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
