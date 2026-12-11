"""Education-only checks for anything the public lab publishes (doc 111 §6, memory truth-lab): no advice words, and
nothing of the owner's money. A finding means the file is not written; the words come from config/public_lab.json."""
from __future__ import annotations

import re

PRIVATE_KEYS = {"net_usd", "usd", "qty", "lots", "wallet", "real", "pnl", "pnl_usd", "pnl_inr", "position", "fills",
                "notes", "balance", "account"}


def _texts(v, path=""):
    if isinstance(v, dict):
        for k, x in v.items():
            if k in ("rule_link", "replay", "url", "link"):
                continue
            yield from _texts(x, f"{path}.{k}")
    elif isinstance(v, list):
        for i, x in enumerate(v):
            yield from _texts(x, f"{path}[{i}]")
    elif isinstance(v, str):
        yield path, v


def _keys(v, path=""):
    if isinstance(v, dict):
        for k, x in v.items():
            yield f"{path}.{k}", k
            yield from _keys(x, f"{path}.{k}")
    elif isinstance(v, list):
        for i, x in enumerate(v):
            yield from _keys(x, f"{path}[{i}]")


def check(obj, cfg: dict) -> list[str]:
    """Every problem found, as 'where: what'. Empty = fine to publish. The disclaimer itself is exempt."""
    bad = []
    words = [w.lower() for w in cfg["forbidden_words"]]
    pattern = re.compile(r"\b(" + "|".join(re.escape(w) for w in words) + r")\b", re.I)
    for where, text in _texts(obj):
        if text == cfg["disclaimer"] or where.endswith(".label") and text in cfg["lag_label"].values():
            continue
        m = pattern.search(text)
        if m:
            bad.append(f"{where}: '{m.group(0)}' in “{text[:80]}”")
    for where, k in _keys(obj):
        if k in PRIVATE_KEYS:
            bad.append(f"{where}: private field '{k}'")
    return bad
