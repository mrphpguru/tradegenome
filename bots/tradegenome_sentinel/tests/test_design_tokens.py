"""DS-1 design system (docs/DESIGN_SYSTEM.md): design/tokens.json is the one source; the generated stylesheets match
it; both themes have the same names; contrast can only get better (the known failures are fixed in DS5)."""
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "design"))
import build_tokens  # noqa: E402
import contrast  # noqa: E402

# Recorded 20 Nov 2026: today's colours under WCAG 2.2 AA. DS5 fixes them (a look change, approved in the gallery);
# until then no new pair may fail and these may only leave the list.
KNOWN = set()  # DS5 done 20 Nov (owner chose the shades): no pair fails; none may fail again


def test_generated_files_are_up_to_date():
    assert build_tokens.main(["--check"]) == 0, "run: python3 design/build_tokens.py"


def test_dark_and_light_have_the_same_names():
    t = json.loads(build_tokens.SRC.read_text())
    assert set(t["color"]["dark"]) == set(t["color"]["light"])


def test_no_new_contrast_failure():
    now = {(theme, fg) for theme, fg, _s, _r in contrast.failures()}
    assert now <= KNOWN, f"new contrast failures: {sorted(now - KNOWN)}"


def test_the_ratio_matches_wcag():
    assert round(contrast.ratio("#000000", "#ffffff"), 2) == 21.0 and round(contrast.ratio("#777777", "#ffffff"), 2) == 4.48


def test_every_token_reaches_both_apps():
    t = json.loads(build_tokens.SRC.read_text())
    tg, tw = build_tokens.TG_CSS.read_text(), build_tokens.TW_CSS.read_text()
    for k in t["color"]["dark"]:
        assert f"--{k}:" in tg and f"--tg-{k}:" in tw and f"--color-tg-{k}:" in tw


def test_the_gallery_is_served_and_its_own_style_has_no_raw_colour():
    """S4: the gallery shows the parts; its own <style> lays them out only (every colour is a token, S1)."""
    import re
    from bots.tradegenome_sentinel.home import server
    page = (server.STATIC / "design.html").read_text()
    own = page[page.index("<style>"):page.index("</style>")]
    assert not re.search(r"#[0-9a-fA-F]{3,6}\b|rgba?\(", own)
    assert '"/design"' in (ROOT / "bots/tradegenome_sentinel/home/server.py").read_text()


def test_components_use_tokens_only():
    """S1: the components block of tg.css takes every colour from a token (white text on the accent is the one literal)."""
    import re
    css = build_tokens.TG_CSS.read_text()
    comp = css[css.index("/* ───────────── components"):]
    raw = re.findall(r"#[0-9a-fA-F]{3,6}\b|rgba?\([^)]*\)", comp)
    assert raw == []


def test_the_visual_check_counts_faults_budget_and_errors():
    """DS2 (S7, S8): every fault, every budget over its limit and every page error becomes one stable key."""
    import check
    report = {"results": [
        {"page": "today", "size": "400", "theme": "dark", "issues": [{"kind": "overlap", "what": 'span "GOLD #,###.##" × b "x"'}],
         "timing": {"ready_ms": 2100, "js_css_kb": 120}, "errors": []},
        {"page": "chart-gold", "size": "1366", "theme": "light", "issues": [], "timing": {"ready_ms": 400, "js_css_kb": 512}, "errors": ["boom"]}]}
    assert check.keys(report) == {
        'today|400|dark|overlap|span "GOLD #,###.##" × b "x"', "today|400|dark|budget|ready_ms over 1500",
        "chart-gold|1366|light|budget|js_css_kb over 300", "chart-gold|1366|light|page-error|boom"}
    assert {p["id"] for p in check.pages()} >= {"today", "chart-gold", "design", "journal-login"}
    assert [s["id"] for s in check.SIZES] == ["400", "768", "1024", "1366", "2560", "3840@200"]  # a tablet both ways (owner 31 Dec 2026)


def test_a_screenshot_is_served_by_its_exact_name_only(tmp_path, monkeypatch):
    import re
    src = (ROOT / "bots/tradegenome_sentinel/home/server.py").read_text()
    pat = re.search(r're\.fullmatch\(r"([^"]+)"', src).group(1).replace("\\\\", "\\")
    assert re.fullmatch(pat, "chart-gold-3840@200-dark.png") and re.fullmatch(pat, "today-400-light.png")
    assert not re.fullmatch(pat, "../report.json") and not re.fullmatch(pat, "x.png/../../.env")


def test_the_chart_scripts_take_every_colour_from_the_tokens():
    """F27 (owner 20 Nov): the chart's drawing code asks palette.js by role; no colour is written into it (white text
    on a coloured fill is the on-accent token too, since DS5)."""
    import re
    static = ROOT / "bots" / "tradegenome_sentinel" / "viewer" / "static"
    found = {}
    for f in static.glob("*.js"):
        if f.name == "palette.js":
            continue
        raw = re.findall(r"#[0-9a-fA-F]{6}\b|rgba?\(\d[^)]*\)", f.read_text(encoding="utf-8"))
        if raw:
            found[f.name] = sorted(set(raw))
    assert found == {}


def test_the_app_bar_and_the_doc_page_take_their_colours_from_the_tokens():
    """F26 / F45: the bottom app bar on every page and the doc page (docs, mockups) use the tokens, never raw colours."""
    import re
    static = ROOT / "bots" / "tradegenome_sentinel" / "home" / "static"
    assert not re.findall(r"#[0-9a-fA-F]{6}\b", (static / "applinks.js").read_text(encoding="utf-8"))
    doc = (static / "doc.html").read_text(encoding="utf-8")
    assert build_tokens.START in doc and not re.findall(r"#[0-9a-fA-F]{3,6}\b", doc[doc.index(build_tokens.END):])


def test_the_checker_signs_in_and_opens_every_fold_out_and_pop_up():
    """Item 6 / F18 / F22 (owner 20 Nov): the pages behind the login are checked with the seed check user; each page is
    checked again with every fold-out open and with each pop-up, sheet and drawer open on its own (the missed Size
    pop-up, F47)."""
    import check
    pages = {p["id"]: p for p in check.pages()}
    assert {"journal-dashboard", "journal-today", "journal-account", "journal-terminal"} <= set(pages)
    assert all(p.get("login") for k, p in pages.items() if k.startswith("journal-") and k != "journal-login")
    assert check.CHART_OPENERS["sizesheet"] == "openSize" and check.login()["path"] == "/login"
    mjs = (ROOT / "design" / "check.mjs").read_text(encoding="utf-8")
    assert "function popupChecks(id)" in mjs and 'details:not([open])' in mjs and "storageState" in mjs
