"""WCAG 2.2 contrast of the token pairs (docs/DESIGN_SYSTEM.md S6): text 4.5:1, marks (candles, up / down) 3:1."""
import json
from pathlib import Path

SRC = Path(__file__).resolve().parent / "tokens.json"
TEXT = ["ink", "ink-2", "ink-3", "accent", "go", "stop", "hold", "chart-teal", "chart-orange", "chart-sky", "chart-yellow", "chart-pink", "chart-purple", "chart-violet"]  # the chart hues are text too (level arrows, sessions)
MARKS = ["up", "dn"]
SURFACES = ["bg", "s1", "s2"]


def _lum(h):
    h = h.lstrip("#")
    r, g, b = (int(h[i:i + 2], 16) / 255 for i in (0, 2, 4))
    f = lambda c: c / 12.92 if c <= 0.03928 else ((c + 0.055) / 1.055) ** 2.4  # noqa: E731
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)


def ratio(a, b):
    x, y = sorted([_lum(a), _lum(b)], reverse=True)
    return (x + 0.05) / (y + 0.05)


def failures(tokens=None):
    t = tokens or json.loads(SRC.read_text())
    out = []
    for theme, c in t["color"].items():
        for fg, need in [(k, 4.5) for k in TEXT] + [(k, 3.0) for k in MARKS]:
            for s in SURFACES:
                r = ratio(c[fg], c[s])
                if r < need:
                    out.append((theme, fg, s, round(r, 2)))
    return out


if __name__ == "__main__":
    for f in failures():
        print(*f)
