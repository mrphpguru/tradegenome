"""DS-1 tokens (docs/DESIGN_SYSTEM.md §3): design/tokens.json is the one source. This writes the generated block in
the Sentinel stylesheet (home/static/tg.css) and the Laravel Tailwind theme (resources/css/tokens.css).
`--check` exits 1 when a generated file is out of date."""
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "design" / "tokens.json"
TG_CSS = ROOT / "bots" / "tradegenome_sentinel" / "home" / "static" / "tg.css"
TW_CSS = ROOT / "resources" / "css" / "tokens.css"
CHART_HTML = ROOT / "bots" / "tradegenome_sentinel" / "viewer" / "static" / "index.html"  # pages that carry the block inline
STRATEGIES_HTML = ROOT / "bots" / "tradegenome_sentinel" / "viewer" / "static" / "strategies.html"
DOC_HTML = ROOT / "bots" / "tradegenome_sentinel" / "home" / "static" / "doc.html"
MISSING_HTML = ROOT / "bots" / "tradegenome_sentinel" / "home" / "static" / "missing.html"
START, END = "/* @tokens:start (generated from design/tokens.json, do not edit) */", "/* @tokens:end */"


def _vars(d, prefix, indent="  "):
    return "\n".join(f"{indent}--{prefix}{k}: {v};" for k, v in d.items())


def scales(t, p=""):
    parts = [_vars({"ui": t["font"]["ui"], "num": t["font"]["num"], "voice": t["font"]["voice"]}, p),
             _vars(t["size"], p + "fs-"), _vars(t["space"], p + "sp-"), _vars(t["radius"], p + "r-"),
             _vars(t["shadow"], p + "shadow-"), _vars({"fast": t["motion"]["fast"], "base": t["motion"]["base"]}, p + "t-"),
             f"  --{p}text-scale: 1;"]
    return "\n".join(parts)


def text_scale(t, p=""):
    return "\n".join(f'[data-text="{k}"] {{ --{p}text-scale: {v}; }}' for k, v in t["text-scale"].items() if k != "normal")


def sentinel_block(t):
    c = t["color"]
    return "\n".join([
        START,
        ':root, [data-theme="dark"] {', _vars(c["dark"], ""), "  color-scheme: dark;", "}",
        '[data-theme="light"] {', _vars(c["light"], ""), "  color-scheme: light;", "}",
        ":root {", scales(t), "}",
        text_scale(t),
        "@media (prefers-reduced-motion: reduce) { :root { --t-fast: 0ms; --t-base: 0ms; } }",
        END,
    ])


def tailwind_file(t):
    c = t["color"]
    # Laravel: the same values under a tg- prefix, so Tailwind classes (bg-tg-s1, text-tg-ink-2, text-tg-up) follow the theme switch.
    return "\n".join([
        START,
        ':root, html[data-theme="dark"] {', _vars(c["dark"], "tg-"), "}",
        'html[data-theme="light"] {', _vars(c["light"], "tg-"), "}",
        ":root {", scales(t, "tg-"), "}",
        text_scale(t, "tg-"),
        "@media (prefers-reduced-motion: reduce) { :root { --tg-t-fast: 0ms; --tg-t-base: 0ms; } }",
        "@theme inline {",
        "\n".join(f"  --color-tg-{k}: var(--tg-{k});" for k in c["dark"]),
        "  --font-tg-ui: var(--tg-ui);\n  --font-tg-num: var(--tg-num);\n  --font-tg-voice: var(--tg-voice);",
        "\n".join(f"  --radius-tg-{k}: var(--tg-r-{k});" for k in t["radius"]),
        "}",
        END,
    ]) + "\n"


JOURNAL_CSS = ROOT / "public" / "css" / "tg-journal.css"
NEUTRALS = ["slate", "gray", "zinc", "neutral", "stone", "taupe", "mauve", "olive", "mist"]
HUES = {"primary": "accent", "indigo": "accent", "blue": "accent", "emerald": "go", "green": "go", "lime": "go", "rose": "stop", "red": "stop",
        "amber": "hold", "yellow": "hold", "orange": "chart-orange", "sky": "chart-sky", "cyan": "chart-sky", "teal": "chart-teal",
        "violet": "chart-violet", "purple": "chart-purple", "fuchsia": "chart-purple", "pink": "chart-pink"}
STEPS = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950]
DARK_PANELS = [f".bg-{f}-{n}" for f in ["primary", "slate", "gray", "zinc", "neutral", "stone"] for n in (800, 900, 950)] + [".bg-black"]


def _mix(a, pct, b):
    return f"color-mix(in oklab, var(--tg-{a}) {pct}%, var(--tg-{b}))"


def journal_block(t):
    """The journal's Tailwind palette on the design tokens (F16): every scale step of every colour family points at a token
    (neutrals) or at a token mixed toward the page background / the ink (hues). The tokens switch with the theme, so both
    themes follow with no per-theme copy. Dark panels (bg-slate-900 …) keep their dark design in both themes: inside them
    the tokens take their light-theme values (the scale the panels were drawn with)."""
    neutral = {50: "var(--tg-bg)", 100: "var(--tg-s2)", 200: "var(--tg-rule)", 300: "var(--tg-rule-2)", 400: "var(--tg-ink-3)",
               500: _mix("ink-3", 50, "ink-2"), 600: "var(--tg-ink-2)", 700: _mix("ink-2", 50, "ink"), 800: _mix("ink-2", 20, "ink"),
               900: "var(--tg-ink)", 950: "var(--tg-ink)"}
    ramp = {50: (8, "bg"), 100: (14, "bg"), 200: (24, "bg"), 300: (40, "bg"), 400: (70, "bg"), 500: None, 600: None,
            700: (82, "ink"), 800: (65, "ink"), 900: (50, "ink"), 950: (35, "ink")}
    def scale(flip):  # flip: a dark panel, drawn with the light scale on a dark ground, reads step n as step 1000 - n
        out = []
        for f in NEUTRALS:
            out += [f"  --color-{f}-{n}: {neutral[1000 - n if flip else n]};" for n in STEPS]
        for f, tok in HUES.items():
            out += [f"  --color-{f}-{n}: {(lambda m: 'var(--tg-' + tok + ')' if ramp[m] is None else _mix(tok, ramp[m][0], ramp[m][1]))(1000 - n if flip else n)};" for n in STEPS]
        return out
    lines = ["  --font-sans: var(--tg-ui);", "  --font-mono: var(--tg-num);"] + scale(False)
    dark = t["color"]["dark"]
    panel_tokens = "\n".join([f"  --tg-{k}: {v};" for k, v in dark.items()] + scale(True))
    return "\n".join([
        START,
        ":root {", *lines, "}",
        ", ".join(DARK_PANELS) + " {  /* dark panels: the dark tokens, the scale read the other way round (50 <-> 950) */", panel_tokens, "}",
        # the page takes the token background, unless the body itself is a dark panel (the market terminals, F49)
        "body:not(" + ", ".join(DARK_PANELS) + ") { background-color: var(--tg-bg); color: var(--tg-ink); }",
        ".bg-white { background-color: var(--tg-s1); }",
        ":is(" + ", ".join(DARK_PANELS) + ") .bg-white { background-color: var(--tg-ink); }  /* a white chip in a dark panel stays light */",
        *[f".bg-white\\/{a} {{ background-color: color-mix(in oklab, var(--tg-s1) {a}%, transparent); }}" for a in (50, 60, 70, 80, 85, 90, 95)],
        "input, select, textarea { background-color: var(--tg-s1); color: var(--tg-ink); border-color: var(--tg-rule-2); }",
        # text on the accent fills (DS5 row 7, owner 20 Nov): dark on the light accent in the dark theme, white in the light
        ".text-white:is([class*=\"bg-primary-5\"], [class*=\"bg-primary-6\"], [class*=\"bg-primary-7\"], [class*=\"bg-indigo-6\"], [class*=\"bg-blue-6\"]) { color: var(--tg-on-accent); }",
        "::placeholder { color: var(--tg-ink-3); }",
        # shade 200 / 300 is a border in the token scale; as text (a separator, a ×, a —) it reads as muted text (item 6)
        ", ".join(f".text-{f}-{n}" for f in NEUTRALS for n in (200, 300)) + " { color: var(--tg-ink-3); }",
        "html[data-theme=\"dark\"] .shadow-sm, html[data-theme=\"dark\"] .shadow, html[data-theme=\"dark\"] .shadow-md { box-shadow: var(--tg-shadow-1); }",
        END,
    ])


def check_same_names(t):
    d, l = t["color"]["dark"], t["color"]["light"]
    if set(d) != set(l):
        raise SystemExit(f"tokens.json: dark and light must have the same names; differ: {sorted(set(d) ^ set(l))}")


def render():
    t = json.loads(SRC.read_text())
    check_same_names(t)
    out = {TW_CSS: tailwind_file(t)}
    j = JOURNAL_CSS.read_text()
    if START in j:
        out[JOURNAL_CSS] = j[:j.index(START)] + journal_block(t) + j[j.index(END) + len(END):]
    for f in (TG_CSS, CHART_HTML, STRATEGIES_HTML, DOC_HTML, MISSING_HTML):
        text = f.read_text()
        if START not in text:
            raise SystemExit(f"{f}: no generated block markers")
        i, j = text.index(START), text.index(END) + len(END)
        out[f] = text[:i] + sentinel_block(t) + text[j:]
    return out


def main(argv):
    out = render()
    stale = [p for p, s in out.items() if not p.exists() or p.read_text() != s]
    if "--check" in argv:
        for p in stale:
            print(f"out of date: {p.relative_to(ROOT)} (run python3 design/build_tokens.py)")
        return 1 if stale else 0
    for p in stale:
        p.write_text(out[p])
        print(f"wrote {p.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
