"""Part A — the live record (README.md): every near miss the live loop messaged and followed ("Result recorded only"),
next to the real EMA5 paper trades of the same days, from the running Sentinel's own state files. Writes
results/live.json. Read-only; nothing is recomputed, so these are exactly the results the loop recorded."""
from __future__ import annotations

import json
import sys
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import load  # noqa: E402

from bots.tradegenome_sentinel import appmap, session_catalog  # noqa: E402

MARKETS = ("xau", "xag")


def r_of(t: dict) -> Decimal | None:
    if t.get("status") not in ("win", "loss") or not t.get("stop"):
        return None
    risk = abs(Decimal(t["entry"]) - Decimal(t["stop"]))
    return Decimal(t["net_pts"]) / risk if risk else None


def tally(ts: list[dict], dp: int) -> dict:
    done = [t for t in ts if t.get("status") in ("win", "loss") and not t.get("overlap")]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    usd = sum((Decimal(t.get("net_usd") or 0) for t in done), Decimal(0))
    r = sum((r_of(t) or Decimal(0) for t in done), Decimal(0))
    wins = sum(t["status"] == "win" for t in done)
    return {"trades": len(done), "wins": wins, "losses": len(done) - wins,
            "win_pct": round(wins * 100 / len(done), 1) if done else None, "net_pts": str(round(pts, dp)),
            "net_usd": str(round(usd, 2)), "net_r": str(round(r, 2)), "avg_r": str(round(r / len(done), 3)) if done else None,
            "open": sum(t.get("status") in ("open", "waiting") for t in ts), "overlap": sum(bool(t.get("overlap")) for t in ts)}


def main() -> int:
    out = {}
    for mk in MARKETS:
        rec = load.live_record(mk)
        dp = 2 if mk == "xau" else 4
        near, real = rec["near"], rec["trades"]
        first = min((t["entry_ms"] for t in near), default=None)
        real_same = [t for t in real if first is not None and t["entry_ms"] >= first]
        rows = []
        for t in sorted(near, key=lambda x: x["entry_ms"]):
            url = rec["links"].get(t["conf_ms"])  # at_ms of a near_ready message = its confirm candle
            r = r_of(t)
            rows.append({"entry_ms": t["entry_ms"], "when": load.ist(t["entry_ms"]), "side": t["side"], "status": t["status"],
                         "entry": t.get("entry"), "stop": t.get("stop"), "target": t.get("target"), "exit": t.get("exit"),
                         "net_pts": t.get("net_pts"), "net_usd": t.get("net_usd"), "r": str(round(r, 2)) if r is not None else None,
                         "session": session_catalog.label(session_catalog.session_of(t["entry_ms"])),
                         "chart": appmap.from_local(url) if url else None})
        sess = {}
        for t in near:
            sess.setdefault(session_catalog.label(session_catalog.session_of(t["entry_ms"])), []).append(t)
        out[mk] = {"name": load.NAME[mk], "since_ms": first, "since": load.ist(first) if first else None,
                   "near": tally(near, dp), "real_same_days": tally(real_same, dp), "real_all": tally(real, dp),
                   "sessions": {k: tally(v, dp) for k, v in sorted(sess.items())}, "rows": rows,
                   "messages": len(rec["links"])}
        print(mk, out[mk]["near"], "| real same days", out[mk]["real_same_days"])
    (load.STUDY / "results" / "live.json").write_text(json.dumps(out, indent=1), encoding="utf-8")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
