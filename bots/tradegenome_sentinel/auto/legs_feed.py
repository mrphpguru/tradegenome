"""What a rule on paper holds right now, written by the paper runner for the leg trader (doc 115 §2): one small file per
rule and market. The paper trade is the only brain: the leg trader opens what it opened and closes what it closed, so a
live trade is the tested rule, leg by leg (stops, targets, trails, enter again) without a second copy of those rules."""
from __future__ import annotations

import json
import os
from pathlib import Path

from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "legs"
FEED = ROOT / "feed"
KEEP = 10


def want_lots(lg: dict, open_now: bool) -> int:
    """Lots of this leg the paper trade still holds. Its closing price of the last minute ("exit") is only a valuation."""
    if not open_now:
        return 0
    if "parts" not in lg:
        return int(lg["lots"])
    left = sum(p["qty"] for p in lg["parts"] if p["why"] == "exit")
    return round(left / lg["qty"] * lg["lots"])


def trade(x: dict) -> dict | None:
    p = x.get("position") or {}
    if not p.get("opened") or p.get("status") not in ("open", "win", "loss"):
        return None  # no_price included: a minute without prices says nothing about what to hold
    on = p["status"] == "open"
    return {"side": x["side"], "at_ms": int(x["entry_ms"]), "status": p["status"], "net_inr": p.get("net_inr"), "max_loss_inr": p.get("max_loss_inr"),
            "premium_inr": p.get("premium_inr"), "exit_kind": p.get("exit_kind"), "exit_ms": p.get("exit_ms"), "chart_exit": x.get("chart_exit"),
            "legs": [{"slot": f"{lg['n']}.{lg.get('again', 0)}", "n": lg["n"], "side": lg["side"], "kind": lg["kind"], "strike": lg["strike"], "expiry": lg["expiry"],
                      "lots": int(lg["lots"]), "entry": lg["entry"], "at_ms": lg["entry_ms"], "iv": lg.get("iv"), "atm_ref": lg.get("atm_ref"), "want": want_lots(lg, on)} for lg in p["legs"]]}


def write(row: dict, ir: dict, rows: list[dict], since: int, now_ms: int, root: Path = FEED) -> None:
    vid = int(row["version_id"])
    trades = {f"v{vid}|{x['conf_ms']}": t for x in rows if (x.get("conf_ms") or 0) >= since and (t := trade(x))}
    pos = ir["position"]
    body = {"version_id": vid, "name": ir["name"], "ir_file": row.get("ir_file"), "market": row["market"], "at_ms": now_ms, "underlying": pos["underlying"], "size": pos.get("size"),
            "exits": pos.get("exits") or [], "leg_rules": {str(i + 1): _rule(pos, lg) for i, lg in enumerate(pos["legs"])},
            "trades": dict(sorted(trades.items(), key=lambda kv: kv[1]["at_ms"])[-KEEP:])}
    root.mkdir(parents=True, exist_ok=True)
    p = root / f"v{vid}__{row['market']}.json"
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    os.replace(tmp, p)


def _rule(pos: dict, lg: dict) -> dict | None:
    from bots.tradegenome_sentinel.options import catalog
    return catalog.leg_rule(pos, lg)


def read(root: Path = FEED) -> list[dict]:
    out = []
    for p in sorted(root.glob("v*__*.json")) if root.exists() else []:
        try:
            out.append(json.loads(p.read_text(encoding="utf-8")))
        except (OSError, ValueError):
            continue
    return out
