"""Saved chart layouts of the multi-chart page by name (mockup 95, doc 90 L3): every pane's market, timeframe and group,
the links, the text size and whether the tools show. Kept on this machine so every device opens the same ones; the
Wall is one of them. Checked here, never trusted from the page."""
from __future__ import annotations

import json
import re
import threading
from pathlib import Path

LAYOUTS = ("1", "2v", "2h", "3", "4", "6", "8")
TEXTS = ("normal", "large", "xlarge")
LINKS = ("cross", "time", "group", "tf")
MAX_SAVED = 40
_LOCK = threading.Lock()


class LayoutError(ValueError):
    pass


def _clean(raw: dict, markets: set[str]) -> dict:
    name = str(raw.get("name") or "").strip()
    if not 1 <= len(name) <= 40:
        raise LayoutError("give the layout a name of 1 to 40 characters")
    if raw.get("layout") not in LAYOUTS:
        raise LayoutError("unknown arrangement")
    panes = raw.get("panes")
    if not isinstance(panes, list) or not 1 <= len(panes) <= 8:
        raise LayoutError("a layout has 1 to 8 panes")
    out = []
    for p in panes:
        p = p if isinstance(p, dict) else {}
        tf, g = str(p.get("tf") or ""), p.get("g")
        if p.get("m") not in markets or not re.fullmatch(r"[0-9]{1,3}[MHDW]", tf) or g not in (None, 0, 1, 2):
            raise LayoutError("a pane has an unknown market, timeframe or group")
        out.append({"m": p["m"], "tf": tf, "g": g})
    links = raw.get("links") if isinstance(raw.get("links"), dict) else {}
    text = raw.get("text") or "normal"
    if text not in TEXTS:
        raise LayoutError("unknown text size")
    return {"name": name, "layout": raw["layout"], "panes": out, "links": {k: bool(links.get(k)) for k in LINKS},
            "text": text, "tools": raw.get("tools", True) is not False}


def load(path: Path) -> list[dict]:
    try:
        v = json.loads(path.read_text(encoding="utf-8"))
        return v["layouts"] if isinstance(v.get("layouts"), list) else []
    except (OSError, ValueError, AttributeError, KeyError):
        return []


def act(path: Path, body: dict, markets: set[str]) -> tuple[int, dict]:
    """{"op": "save", "layout": {...}} keeps it under its name (replacing one of the same name); {"op": "delete",
    "name": ...} removes it. Returns every saved layout."""
    with _LOCK:
        saved = load(path)
        try:
            if body.get("op") == "save":
                lay = _clean(body.get("layout") if isinstance(body.get("layout"), dict) else {}, markets)
                saved = [x for x in saved if x.get("name") != lay["name"]] + [lay]
                if len(saved) > MAX_SAVED:
                    raise LayoutError(f"at most {MAX_SAVED} saved layouts: delete one first")
            elif body.get("op") == "delete":
                saved = [x for x in saved if x.get("name") != body.get("name")]
            else:
                raise LayoutError("unknown action")
        except LayoutError as e:
            return 400, {"error": str(e)}
        path.parent.mkdir(parents=True, exist_ok=True)
        tmp = path.with_suffix(".tmp")
        tmp.write_text(json.dumps({"layouts": saved}, indent=1, ensure_ascii=False), encoding="utf-8")
        tmp.replace(path)
        return 200, {"layouts": saved}
