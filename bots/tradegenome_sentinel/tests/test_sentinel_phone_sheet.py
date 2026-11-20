"""The phone chart page's sheet (mockup 91, docs/DESIGN_SYSTEM.md F8; owner 20 Nov: "phone is not an exception"): the
page never scrolls on a phone; the deck and the side panel live in a sheet with three heights that pushes the chart and
never moves by itself (a ready setup or a closed trade lights its peek line)."""
from pathlib import Path

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
SERVER = Path(__file__).resolve().parents[1] / "viewer" / "server.py"


def test_the_sheet_is_served_and_loaded_before_the_app():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    assert '"/sheet.js"' in SERVER.read_text(encoding="utf-8")
    assert html.index('src="sheet.js"') < html.index('src="app.js"')


def test_three_heights_remembered_and_the_chart_keeps_a_strip():
    js = (STATIC / "sheet.js").read_text(encoding="utf-8")
    assert 'STATES = ["peek", "half", "full"]' in js and "MIN_CHART = 110" in js and 'localStorage.setItem(KEY, s)' in js
    assert 'matchMedia("(max-width: 760px)")' in js  # wider screens keep the deck under the chart and the panel beside it


def test_it_never_moves_by_itself_only_lights_the_line():
    js = (STATIC / "sheet.js").read_text(encoding="utf-8")
    ring = js[js.index("ring(kind)"):js.index("open(s)")]
    assert "set(" not in ring and 'classList.add("ring", kind)' in ring


def test_the_deck_feeds_the_peek_line():
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "function renderDeck() { renderDeckOnly(); sheetPeek(); }" in app
    peek = app[app.index("function peekLine()"):app.index("let sheetWas")]
    assert "S.posNow" in peek and "deckLevels()" in peek


def test_the_phone_page_does_not_scroll():
    css = (STATIC / "index.html").read_text(encoding="utf-8")
    block = css[css.index("DS3 · F8 (mockup 91)"):]
    assert "html, body { height: 100%; overflow: hidden; }" in block and "#chart { height: 100%; }" in block


def test_a_tap_on_the_bias_strip_opens_the_panel_then_scrolls():
    """Owner 20 Nov: with the panel closed, tapping the bias strip did nothing; it opens the panel (on a phone the sheet
    to Full, never lower than the user's own height) and then scrolls to the bias."""
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    fn = app[app.index("function showInPanel(el)"):app.index("function showInPanel(el)") + 400]
    assert 'Sheet.open("full")' in fn and "window.openSide()" in fn and "scrollIntoView" in fn
    assert 'showInPanel($("regime"))' in app
    js = (STATIC / "sheet.js").read_text(encoding="utf-8")
    assert "STATES.indexOf(s) > STATES.indexOf(state)" in js


def test_a_chart_pane_of_the_multi_chart_page():
    """Doc 90 R2 / R3 (DS4, owner 20 Nov): ?pane=1 shows the chart and its own bars only (no rail, side panel, deck, sheet
    or bottom bar), and tells the multi-chart page its market and timeframe; the page offers a layout only if every pane
    keeps 480 x 300 px."""
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    assert 'get("pane") === "1"' in html and "html.pane main > section.side" in html and 'id="multibtn"' in html
    assert 'if (!document.documentElement.classList.contains("pane")) TG.rail' in html
    assert 'classList.contains("pane")) Sheet.init()' in (STATIC / "sheet.js").read_text(encoding="utf-8")
    assert "tgPane: { path: location.pathname, tf: S.tf }" in (STATIC / "app.js").read_text(encoding="utf-8")
    home = Path(__file__).resolve().parents[1] / "home"
    multi = (home / "static" / "multi.html").read_text(encoding="utf-8")
    assert "MIN_W = 480, MIN_H = 300" in multi and '["8", 4, 2, "Eight"]' in multi and "?pane=1" in multi
    assert '"/multi"' in (home / "server.py").read_text(encoding="utf-8")
