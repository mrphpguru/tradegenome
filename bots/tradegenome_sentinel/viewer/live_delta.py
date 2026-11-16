"""Live view updates as patches (ld-0.1, owner 16 Nov 2026): the page loads the whole Live view once, then each 5 s
poll carries only what changed since the view the page already holds. Display transport only — the page rebuilds
exactly the view the server computed (tests/test_sentinel_live_delta.py checks patch(old, diff(old, new)) == new,
in Python and in the page's JavaScript).

A patch node is one of
  {"=": value}                      replace with value
  {"o": {key: node}, "x": [keys]}   object: changed / added keys, removed keys
  {"l": [drop, keep, tail]}         list: old[drop : drop + keep] followed by the tail values
  {"i": [ids or null, {id: node}]}  list of rows with a unique "id": the new order of ids (null = unchanged order), and
                                    the rows that changed or are new; every other row is the old row with that id
The top level is always an object node. The server keeps the last views it sent (by token); a page whose token is
unknown (a restart, an evicted view) gets the full view again.
"""
from __future__ import annotations

import threading
from collections import OrderedDict

VERSION = "ld-0.1"
_SAME = object()


def _keyed(rows: list) -> list | None:
    if not rows or not all(type(r) is dict and "id" in r for r in rows):
        return None
    ids = [r["id"] for r in rows]
    return ids if len(set(ids)) == len(ids) else None


def _list(a: list, b: list):
    if len(a) == len(b) and all(x is y or x == y for x, y in zip(a, b)):
        return _SAME
    ia, ib = _keyed(a), _keyed(b)
    if ia is not None and ib is not None:
        old = dict(zip(ia, a))
        changes = {}
        for i, r in zip(ib, b):
            if i in old:
                d = diff(old[i], r)
                if d is not _SAME:
                    changes[i] = d
            else:
                changes[i] = {"=": r}
        return {"i": [None if ia == ib else ib, changes]}
    if not b:
        return {"=": b}
    first = b[0]
    drop = next((k for k, x in enumerate(a) if x is first or x == first), None)
    if drop is None:
        return {"=": b}
    keep = 0
    while drop + keep < len(a) and keep < len(b) and (a[drop + keep] is b[keep] or a[drop + keep] == b[keep]):
        keep += 1
    return {"l": [drop, keep, b[keep:]]}


def diff(a, b):
    """The node turning `a` into `b`, or _SAME when they are equal."""
    if a is b:
        return _SAME
    if type(a) is dict and type(b) is dict:
        o = {}
        for k, v in b.items():
            if k in a:
                d = diff(a[k], v)
                if d is not _SAME:
                    o[k] = d
            else:
                o[k] = {"=": v}
        x = [k for k in a if k not in b]
        if not o and not x:
            return _SAME
        return {"o": o, "x": x} if x else {"o": o}
    if type(a) is list and type(b) is list:
        return _list(a, b)
    if type(a) is type(b) and a == b:
        return _SAME
    return {"=": b}


def top(a: dict, b: dict) -> dict:
    d = diff(a, b)
    return {"o": {}} if d is _SAME else d


def patch(a, node):
    """Apply a node (the Python twin of the page's LiveDelta.apply); never changes `a`."""
    if "=" in node:
        return node["="]
    if "o" in node:
        out = dict(a)
        for k, n in node["o"].items():
            out[k] = patch(a.get(k), n)
        for k in node.get("x", []):
            out.pop(k, None)
        return out
    if "l" in node:
        drop, keep, tail = node["l"]
        return a[drop:drop + keep] + tail
    if "i" in node:
        ids, changes = node["i"]
        old = {r["id"]: r for r in a}
        order = ids if ids is not None else [r["id"] for r in a]
        return [patch(old.get(i), changes[i]) if i in changes else old[i] for i in order]
    raise ValueError(f"unknown patch node: {sorted(node)}")


class Views:
    """The last views sent, by token, so the next poll can be answered with a patch. Views share their unchanged
    parts (the Live source caches them), so keeping a few dozen costs little."""

    def __init__(self, size: int = 48) -> None:
        self.size, self.seq, self.lock = size, 0, threading.Lock()
        self.views: OrderedDict[str, dict] = OrderedDict()

    def put(self, view: dict) -> str:
        with self.lock:
            self.seq += 1
            token = f"{self.seq:x}"
            self.views[token] = view
            while len(self.views) > self.size:
                self.views.popitem(last=False)
            return token

    def get(self, token: str) -> dict | None:
        with self.lock:
            return self.views.get(token)

    def answer(self, view: dict, have: str | None) -> dict:
        """The response to a poll: {"token", "base", "patch"} when the page holds a known view, else the full view with
        its token."""
        old = self.get(have) if have else None
        token = self.put(view)
        if old is None or old.get("hours") != view.get("hours"):
            return {**view, "token": token, "delta": VERSION}
        return {"token": token, "base": have, "patch": top(old, view), "delta": VERSION}
