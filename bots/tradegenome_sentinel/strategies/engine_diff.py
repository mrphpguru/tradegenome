"""Old rule engine vs this one on every approved builder rule (owner 23 Dec 2026: a fix that changes what the engine finds
says which saved, paper or tested rules move before it goes live).

    python -m bots.tradegenome_sentinel.strategies.engine_diff <old git rev> [--only-ema] [--days N] [--out file.json]

Loads the old strategies/ir_eval.py from git beside this one, runs both over the official window (DATA_FROM to now, with
this engine's warm-up read before it) on each market's stored 1-minute bars, and lists per rule version: trades old /
new, how many are the same (start time, side, entry), and the first few that differ. Signals only: option legs are not
priced (no chain is loaded). Read-only; run it under nice in the work copy, never the live one.
"""
from __future__ import annotations

import argparse
import importlib.util
import json
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from bots.tradegenome_sentinel.strategies import bench, ir_eval, tracker

DAY_MS = 86_400_000


def old_engine(rev: str):
    src = subprocess.run(["git", "-C", str(tracker.REPO), "show", f"{rev}:bots/tradegenome_sentinel/strategies/ir_eval.py"],
                         check=True, capture_output=True, text=True).stdout
    path = Path(tempfile.mkdtemp()) / "ir_eval_old.py"
    path.write_text(src, encoding="utf-8")
    spec = importlib.util.spec_from_file_location("bots.tradegenome_sentinel.strategies.ir_eval_old", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def exports(folder: Path | None = None) -> list[dict]:
    out = []
    for p in sorted((folder or ir_eval.FOLDER).glob("*.v*.json")):
        try:
            out.append(json.loads(p.read_text(encoding="utf-8")))
        except (OSError, ValueError):
            continue
    return out


def _key(x: dict) -> tuple:
    return x.get("conf_ms"), x.get("side"), str(x.get("entry"))


def _run(mod, ir: dict, mins: dict, since: int) -> list[dict]:
    legs = (ir.get("position") or {}).get("instrument") == "options"
    try:
        return mod.past_ir(ir, mins, since_ms=since, positions=legs)["setups"]
    except Exception as e:  # noqa: BLE001 — one rule's error is reported, the others still run
        return [{"error": str(e)}]


def compare(rev: str, only_ema: bool = False, minutes_of=bench.load_minutes, folder: Path | None = None,
            now_ms: int | None = None, on_row=None, days: int | None = None) -> list[dict]:
    old = old_engine(rev)
    now_ms = now_ms or int(time.time() * 1000)
    start = tracker.ist_midnight_ms(bench.DATA_FROM)
    if days:  # a lighter look: only the last `days` days (plus each market's warm-up)
        start = max(start, now_ms - int(days) * DAY_MS)
    rows, cache = [], {}
    todo = [e for e in exports(folder) if not only_ema or ir_eval.ema_uses(e["ir"])]
    warm = {}
    for e in todo:  # one load per market, far enough back for its slowest EMA
        mk = ir_eval.market_of(e["ir"])
        warm[mk] = max(warm.get(mk, 0), ir_eval.warm_days(e["ir"]))
    for e in sorted(todo, key=lambda x: ir_eval.market_of(x["ir"])):
        ir = e["ir"]
        mk = ir_eval.market_of(ir)
        if mk not in cache:
            cache.clear()  # one market's minutes in memory at a time
            cache[mk] = minutes_of(mk, start - warm[mk] * DAY_MS, now_ms)
        mins = cache[mk]
        a, b = _run(old, ir, mins, start), _run(ir_eval, ir, mins, start)
        ka, kb = [_key(x) for x in a], [_key(x) for x in b]
        same = len(set(ka) & set(kb))
        rows.append({"version_id": e.get("version_id"), "key": ir.get("key"), "name": ir.get("name"), "market": mk,
                     "emas": ir_eval.ema_uses(ir), "old": len(a), "new": len(b), "same": same,
                     "only_old": sorted(set(ka) - set(kb))[:5], "only_new": sorted(set(kb) - set(ka))[:5],
                     "errors": [x["error"] for x in a + b if "error" in x][:2]})
        if on_row:
            on_row(rows[-1])
    return rows


def main(argv: list[str] | None = None) -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("rev")
    ap.add_argument("--only-ema", action="store_true")
    ap.add_argument("--out")
    ap.add_argument("--days", type=int, help="only the last N days (lighter on a busy machine); default the whole official window")
    a = ap.parse_args(argv)
    def show(r: dict) -> None:  # each rule as soon as it is done (a slow machine shows progress)
        flag = "same" if r["old"] == r["new"] == r["same"] else "CHANGED"
        print(f"{flag:8} v{r['version_id']} {r['key']} ({r['market']}) EMAs {r['emas']}: old {r['old']} new {r['new']} same {r['same']}"
              + (f" errors {r['errors']}" if r["errors"] else ""), flush=True)

    rows = compare(a.rev, a.only_ema, on_row=show, days=a.days)
    if a.out:
        Path(a.out).write_text(json.dumps(rows, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main(sys.argv[1:])
