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


def check_same_names(t):
    d, l = t["color"]["dark"], t["color"]["light"]
    if set(d) != set(l):
        raise SystemExit(f"tokens.json: dark and light must have the same names; differ: {sorted(set(d) ^ set(l))}")


def render():
    t = json.loads(SRC.read_text())
    check_same_names(t)
    out = {TW_CSS: tailwind_file(t)}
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
