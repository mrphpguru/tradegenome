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
