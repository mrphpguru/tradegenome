"""Which saved option rules and paper trades move if MCX legs pick ATM on the future their expiry settles on (owner 25 Dec
2026, MCX natural gas: the stored future_ref is the FRONT future, so the January options were read against the December
future, 28 points away; options/position.expiry_price).

    python -m bots.tradegenome_sentinel.strategies.atm_ref_diff [--days N] [--out file.json]

For every approved builder rule whose legs trade an MCX underlying (one with future_prefix): its chart trades over the
official window (or the last N days), each priced twice by options/position.run, once on today's reference (the
underlying's atm_from, "future") and once on "expiry_future"; per rule: trades, how many open other strikes, and the
rupee totals after charges. Then every option paper trade on record (storage/bot-sentinel/strategy-paper): its legs
re-opened at its entry on both references. Read-only; run it under nice in the work copy, never the live one.
"""
from __future__ import annotations

import argparse
import json
import sys
import time
from pathlib import Path

from bots.tradegenome_sentinel.options import catalog, position
from bots.tradegenome_sentinel.strategies import bench, engine_diff, ir_eval, tracker

DAY_MS = 86_400_000
PAPER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-paper"


def mcx_legs(ir: dict) -> dict | None:
    pos = ir.get("position") or {}
    und = catalog.underlying(pos.get("underlying") or "") if pos.get("instrument") == "options" else None
    return und if und and und.get("future_prefix") else None


def _strikes(p: dict) -> list:
    return [lg.get("strike") for lg in p.get("legs") or []]


def rules(minutes_of=bench.load_minutes, folder: Path | None = None, chain_of=position.chain_for, now_ms: int | None = None,
          days: int | None = None, on_row=None) -> list[dict]:
    now_ms = now_ms or int(time.time() * 1000)
    start = tracker.ist_midnight_ms(bench.DATA_FROM)
    if days:
        start = max(start, now_ms - int(days) * DAY_MS)
    out = []
    for e in engine_diff.exports(folder):
        ir = e["ir"]
        if not mcx_legs(ir):
            continue
        row = {"version_id": e.get("version_id"), "name": ir.get("name"), "market": ir_eval.market_of(ir), "trades": 0,
               "moved": 0, "net_inr_now": 0.0, "net_inr_expiry": 0.0, "opened_now": 0, "opened_expiry": 0, "examples": []}
        try:
            chain = chain_of(ir)
            mins = minutes_of(row["market"], start - ir_eval.warm_days(ir) * DAY_MS, now_ms)
            setups = ir_eval.past_ir(ir, mins, since_ms=start, positions=True, expiries=getattr(chain, "expiries", None))["setups"]
        except Exception as x:  # noqa: BLE001 — one rule's error is reported, the others still run
            row["error"] = str(x)
            out.append(row)
            continue
        for x in setups:
            if not x.get("entry_ms") or x.get("status") == "pending" or not x.get("exit_ms"):
                continue
            a = position.run(ir["position"], x, chain, ref="future")
            b = position.run(ir["position"], x, chain, ref="expiry_future")
            row["trades"] += 1
            row["opened_now"] += bool(a.get("opened"))
            row["opened_expiry"] += bool(b.get("opened"))
            row["net_inr_now"] += a.get("net_inr") or 0.0
            row["net_inr_expiry"] += b.get("net_inr") or 0.0
            if _strikes(a) != _strikes(b) or a.get("opened") != b.get("opened"):
                row["moved"] += 1
                if len(row["examples"]) < 5:
                    row["examples"].append({"entry_ms": x["entry_ms"], "side": x.get("side"), "now": _strikes(a), "expiry": _strikes(b),
                                            "net_now": a.get("net_inr"), "net_expiry": b.get("net_inr")})
        row["net_inr_now"], row["net_inr_expiry"] = round(row["net_inr_now"], 2), round(row["net_inr_expiry"], 2)
        out.append(row)
        if on_row:
            on_row(row)
    return out


def paper(folder: Path | None = None, exports_folder: Path | None = None, chain_of=position.chain_for) -> list[dict]:
    irs = {int(e["version_id"]): e["ir"] for e in engine_diff.exports(exports_folder) if e.get("version_id") is not None}
    out = []
    for p in sorted((folder or PAPER).glob("v*__*.json")):
        try:
            body = json.loads(p.read_text(encoding="utf-8"))
            vid = int(p.name[1:].split("__")[0])
        except (OSError, ValueError):
            continue
        ir = irs.get(vid)
        if body.get("unit") != "inr" or not ir or not mcx_legs(ir):
            continue
        chain = chain_of(ir)
        for t in body.get("trades") or []:
            sg = 1 if t.get("side") == "long" else -1
            a, _ = position.open_legs(ir["position"], int(t["entry_ms"]), sg, chain, ref="future")
            b, _ = position.open_legs(ir["position"], int(t["entry_ms"]), sg, chain, ref="expiry_future")
            sa, sb = [lg["strike"] for lg in a or []], [lg["strike"] for lg in b or []]
            out.append({"file": p.name, "entry_ms": t["entry_ms"], "side": t.get("side"), "net_inr": t.get("net_inr"),
                        "now": sa, "expiry": sb, "moved": sa != sb})
    return out


def main(argv: list[str] | None = None) -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--days", type=int)
    ap.add_argument("--out")
    a = ap.parse_args(argv)

    def show(r: dict) -> None:
        print(f"v{r['version_id']} {r['name']} ({r['market']}): {r['trades']} trades, {r['moved']} on other strikes, "
              f"₹ {r['net_inr_now']:+,.0f} now → ₹ {r['net_inr_expiry']:+,.0f}" + (f" error {r['error']}" if r.get("error") else ""), flush=True)
    rs = rules(days=a.days, on_row=show)
    ps = paper()
    print(f"paper: {len(ps)} MCX option trades, {sum(p['moved'] for p in ps)} would open other strikes", flush=True)
    for p in ps:
        if p["moved"]:
            print(f"  {p['file']} {time.strftime('%Y-%m-%d %H:%M', time.gmtime(p['entry_ms'] / 1000))} UTC {p['now']} → {p['expiry']}", flush=True)
    if a.out:
        Path(a.out).write_text(json.dumps({"rules": rs, "paper": ps}, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main(sys.argv[1:])
