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
KNOWN = {
    ("dark", "ink-3"), ("light", "ink-3"), ("light", "go"), ("light", "stop"), ("light", "hold"),
    ("light", "up"), ("light", "dn"),
}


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
    raw = [m for m in re.findall(r"#[0-9a-fA-F]{3,6}\b|rgba?\([^)]*\)", comp) if m.lower() != "#fff"]
    assert raw == []
