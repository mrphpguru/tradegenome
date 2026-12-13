"""'Still fails if…' and 'Try it yourself' for the public lab (doc 111 §3.1 / §3.6, owner 13 Dec 2026: "do all end to end").

Same entries, other exits. For every published strategy x market whose backtest trades carry prices, each trade is
replayed on the stored 1-minute candles with a plain exit set: a fixed stop (the rule's stop distance x a factor), a
fixed target in R of that stop (or none) and a time limit (the rule's own time exit when it had one, else the rule's
longest hold, at most 3 days). Every trade keeps its own costs in points. Stop and target in the same minute count as
the stop. This is a description of the same entries under other exits, labelled so on the page; it is never a claim
about the rule's own management (trails, break-even), whose result is the main backtest.

Writes storage/bot-sentinel/public-variants/<id>__<market>.json = {"version", "still_fails_if": [...], "try_it": {...}};
the publisher copies it into the strategy file (publish.grids). Runs nightly at low priority:
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab variants
"""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import guard, publish

OUT = publish.REPO / "storage" / "bot-sentinel" / "public-variants"
STOPS = (0.5, 0.75, 1.0, 1.5, 2.0)
TARGETS = (1.0, 2.0, 3.0, None)
MAX_HOLD_MS = 3 * publish.DAY_MS
MIN_TRADES = 20
STOP_WORDS = {0.5: "Stop half as wide", 0.75: "Stop 25 % tighter", 1.0: "The rule's stop", 1.5: "Stop 1.5× wider",
              2.0: "Stop twice as wide"}


def _f(v) -> float | None:
    try:
        return None if v is None else float(v)
    except (TypeError, ValueError):
        return None


def priced(trades: list[dict]) -> list[dict]:
    """Backtest trades with entry, stop, exit and times, and their costs in points."""
    out = []
    for t in trades or []:
        e, s, x = _f(t.get("entry")), _f(t.get("stop")), _f(t.get("exit"))
        net = _f(t.get("net_pts"))
        if None in (e, s, x, net) or t.get("entry_ms") is None or t.get("exit_ms") is None or e == s:
            continue
        side = 1 if t.get("side") == "long" else -1
        out.append({"entry_ms": int(t["entry_ms"]), "exit_ms": int(t["exit_ms"]), "side": side, "entry": e,
                    "risk": abs(e - s), "cost": max((x - e) * side - net, 0.0), "kind": t.get("exit_kind")})
    return out


def replay_exit(t: dict, bars_: list[list], stop_x: float, target_r: float | None, until_ms: int) -> float | None:
    """Net result in R of the trade's own stop x stop_x, under the plain exits; None without candles."""
    d = t["risk"] * stop_x
    e, side = t["entry"], t["side"]
    stop = e - side * d
    target = None if target_r is None else e + side * d * target_r
    last = None
    for b in bars_:
        ms = int(b[0])
        if ms < t["entry_ms"]:
            continue
        if ms > until_ms:
            break
        hi, lo, cl = float(b[2]), float(b[3]), float(b[4])
        last = cl
        if (lo <= stop) if side == 1 else (hi >= stop):
            return round((-d - t["cost"]) / d, 4)
        if target is not None and ((hi >= target) if side == 1 else (lo <= target)):
            return round((d * target_r - t["cost"]) / d, 4)
    if last is None:
        return None
    return round(((last - e) * side - t["cost"]) / d, 4)


def grid(trades: list[dict], get_bars) -> dict | None:
    """{(stop_x, target_r): (trades, net_r, wins)} for the strategy's priced trades."""
    ts = priced(trades)
    if len(ts) < MIN_TRADES:
        return None
    longest = min(max(t["exit_ms"] - t["entry_ms"] for t in ts), MAX_HOLD_MS)
    cells: dict = {}
    for t in sorted(ts, key=lambda x: x["entry_ms"]):
        until = t["exit_ms"] if t["kind"] == "time" else t["entry_ms"] + longest
        b = get_bars(t["entry_ms"], until)
        if not b:
            continue
        for sx in STOPS:
            for tr in TARGETS:
                r = replay_exit(t, b, sx, tr, until)
                if r is None:
                    continue
                n, net, w, peak, dd = cells.get((sx, tr), (0, 0.0, 0, 0.0, 0.0))
                net += r
                peak = max(peak, net)
                cells[(sx, tr)] = (n + 1, net, w + (1 if r > 0 else 0), peak, min(dd, net - peak))
    return cells or None


def _t(tr: float | None) -> str:
    return f"{tr:g}R" if tr else "none"


def tables(cells: dict, rule_target: float | None, rule_net_r: float | None = None) -> tuple[list[dict], dict]:
    """still_fails_if rows and the try_it dials + cells (the page's shapes, contract v8)."""
    def row(change, key):
        n, net, w, _p, _dd = cells.get(key, (0, 0.0, 0, 0.0, 0.0))
        return {"change": change, "trades": n, "net_r": round(net, 1) if n else None,
                "win_pct": round(100 * w / n, 1) if n else None, "random_beaten_pct": None}
    base = (1.0, rule_target)
    first = row("Same entries, plain exits with the rule's stop" + (f" and {rule_target:g}R target" if rule_target else ", no target"), base)
    # the page shows the rule itself ("As written") first; this row only when the plain exits differ from it (a trail)
    rows = [] if rule_net_r is not None and first["net_r"] is not None and abs(first["net_r"] - rule_net_r) < 0.5 else [first]
    rows += [row(STOP_WORDS[sx], (sx, rule_target)) for sx in (0.5, 0.75, 1.5, 2.0)]
    rows += [row(f"Target {tr:g}R" if tr else "No target (stop or time only)", (1.0, tr)) for tr in TARGETS if tr != rule_target]
    stop_label = {0.5: "0.5× (half)", 0.75: "0.75× tighter", 1.0: "As written", 1.5: "1.5× wider", 2.0: "2× wider"}
    dials = [{"id": "stop", "label": "Stop", "options": [{"v": f"{sx:g}", "label": stop_label[sx]} for sx in STOPS], "default": "1"},
             {"id": "target", "label": "Target", "options": [{"v": _t(tr), "label": (f"{tr:g}R" if tr else "No target")} for tr in TARGETS],
              "default": _t(rule_target)}]
    out_cells = {f"stop={sx:g}|target={_t(tr)}": {"trades": n, "net_r": round(net, 1), "win_pct": round(100 * w / n, 1) if n else None,
                                                  "worst_drop_r": round(dd, 1)}
                 for (sx, tr), (n, net, w, _p, dd) in cells.items()}
    try_it = {"dials": dials, "cells": out_cells,
              "note": "Same entries; only the exit changed: a fixed stop, a fixed target in R of that stop, and the rule's time "
                      "limit. Fees per trade in points. Not the rule's own management."}
    return rows, try_it


def rule_target_r(trades: list[dict]) -> float | None:
    """The rule's own fixed target in R, when its trades show one (target price set), rounded to 1R steps."""
    rs = []
    for t in trades or []:
        e, s, tp = _f(t.get("entry")), _f(t.get("stop")), _f(t.get("target"))
        if None not in (e, s, tp) and e != s:
            rs.append(abs(tp - e) / abs(e - s))
    if not rs:
        return None
    r = round(sorted(rs)[len(rs) // 2])
    return float(r) if r in (1, 2, 3) else None


def run(out: Path = publish.OUT, dest: Path = OUT, cfg: dict | None = None, conn=None, get_bars=None) -> dict:
    cfg = cfg or publish.config()
    if conn is None and get_bars is None:
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
    from bots.tradegenome_sentinel import markets
    idx = json.loads((out / "index.json").read_text(encoding="utf-8"))
    done, skipped = [], []
    for s in idx.get("strategies") or []:
        key = f"{s['id']}__{s['market']}"
        doc = json.loads((out / "strategy" / f"{key}.json").read_text(encoding="utf-8"))
        bt = doc.get("backtest_trades") or []
        pair = markets.get(s["market"]).pair
        gb = get_bars or (lambda lo, hi, p=pair: publish.bars(conn, p, lo, hi))
        cells = grid(bt, gb)
        if not cells:
            skipped.append({"key": key, "why": f"fewer than {MIN_TRADES} backtest trades with prices"})
            continue
        rows, try_it = tables(cells, rule_target_r(bt), (doc.get("backtest") or {}).get("net_r"))
        body = {"version": doc["version"], "still_fails_if": rows, "try_it": try_it}
        if guard.check(body, cfg):
            skipped.append({"key": key, "why": "words guard"})
            continue
        publish._write(dest, f"{key}.json", body)
        done.append(key)
    return {"done": done, "skipped": skipped}
