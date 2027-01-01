"""The strategy factory's test of one video (SB-4 P3, owner 18 Dec 2026 "go P3").

A draft's reading set (built by Laravel from ONE Gemini answer: the AI's reading, its vague points' other options, its
alternatives) is tested here, on our data only, no AI:

1. Screen: every reading that passed the checker, in ONE pass (ir_eval.past_irs, the shared feature store) on the
   development months (the bench's window up to where the sealed months begin), with fees and a same-risk random
   control.
2. Final: the best screened reading (highest net R) through the full bench once: all our data incl. the sealed last
   two months, 1,000 random runs, the second market.
3. Verdict, with the tries counted: PASSED needs the bench's "held up" AND a random control raised for the number of
   readings tried (ahead of 100 x (1 - 0.05 / tries) % of random runs) AND a positive sealed period; PROMISING = the
   best reading made money and beat at least 80 % of random runs; else FAILED.

The verdict goes back to the draft (`php artisan lab:factory verdict <id> <file>`; Sentinel never writes Laravel
tables), to storage/bot-sentinel/factory/draft-<id>.json and to the owner as one Telegram note. Nothing trades: paper
for a Passed reading is the next piece (owner's 18 Dec decision: Passed goes to paper by itself, at most 5 at once).
"""
from __future__ import annotations

import json
import time
import types
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import publish

OUT = publish.REPO / "storage" / "bot-sentinel" / "factory"
SCREEN_RUNS = 300


def testable(mk: str | None) -> bool:
    """A market the bench has candles for: CoinDCX markets, and the private ones (NIFTY)."""
    from bots.tradegenome_sentinel import markets
    from bots.tradegenome_sentinel.strategies import bench
    try:
        return mk in bench.PRIVATE or markets.get(mk).venue == "coindcx"
    except (KeyError, ValueError, TypeError):
        return False


def start(draft_id: int) -> None:
    """The factory test in its own low-priority process, so drafting (and the builder job) never wait for it."""
    import subprocess
    import sys
    subprocess.Popen(["nice", "-n", "19", sys.executable, "-m", "bots.tradegenome_sentinel.publiclab", "factory", str(int(draft_id))],
                     cwd=str(publish.REPO), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)


def _engine(ir: dict):
    from bots.tradegenome_sentinel.strategies import ir_eval
    return types.SimpleNamespace(past=lambda mins, since_ms=None, s=None: ir_eval.past_ir(ir, mins, since_ms=since_ms, s=s))


def screen(readings: list[dict], market: str, minutes: dict, start: int, end: int, runs: int = SCREEN_RUNS) -> list[dict]:
    """Every reading on the development months, in one pass: trades, net R, win %, share of random runs beaten."""
    from bots.tradegenome_sentinel.strategies import bench, ir_eval, tracker
    outs = ir_eval.past_irs([r["ir"] for r in readings], minutes, since_ms=start)
    dev = {t: v for t, v in minutes.items() if start <= t < end}
    rows = []
    for r, o in zip(readings, outs):
        ts = [t for t in bench.priced(tracker.setups(o, start), market, minutes=minutes, ir=r["ir"]) if t["exit_ms"] < end] if not o.get("error") else []
        a = bench.agg(ts)
        rr = bench.random_runs(ts, dev, market, runs) if ts else []
        rows.append({"key": r["key"], "label": r["label"], "trades": a["trades"], "net_r": round(a["net_r"], 2) if ts else 0.0,
                     "win_pct": a["win_pct"], "random_beaten_pct": round(100 * sum(x < a["net_r"] for x in rr) / len(rr), 1) if rr else None,
                     "error": o.get("error"), **costs(ts, market)})
    return rows


def costs(ts: list[dict], market: str) -> dict:
    """What costs do to a reading (owner 18 Dec 2026: draft 11 made money BEFORE costs): buys / sells, R before costs,
    median stop and median cost in price points, and the cost as a share of the stop (0.5 = every trade starts −0.5 R)."""
    from statistics import median
    from bots.tradegenome_sentinel.strategies import bench
    if not ts:
        return {"buys": 0, "sells": 0, "gross_r": 0.0, "stop_pts": None, "cost_pts": None, "cost_share": None}
    risk = [float(t["risk_pts"]) for t in ts]
    cost = [(1 if t["side"] == "long" else -1) * (float(t["exit"]) - float(t.get("roll_pts") or 0) - float(t["entry"])) - float(t["net_pts"])
            for t in ts]  # what the bench's cost model took (cost-1: fees, or fees + spread + slippage), rolls included
    gross = sum(t["r"] + c / r for t, c, r in zip(ts, cost, risk) if r)
    return {"buys": sum(t["side"] == "long" for t in ts), "sells": sum(t["side"] == "short" for t in ts), "gross_r": round(gross, 2),
            "stop_pts": round(median(risk), 4), "cost_pts": round(median(cost), 4),
            "cost_share": round(median(c / r for c, r in zip(cost, risk) if r), 2)}


def decide(final: dict, tries: int) -> tuple[str, str]:
    """passed / promising / failed and the reason in plain words, with the tries counted."""
    need = round(100 * (1 - 0.05 / max(1, tries)), 1)
    full, rnd, sealed = final["full"], final["test"]["random_beaten_pct"] or 0, final["test"]["sealed"]
    if final["verdict"] == "held_up" and rnd >= need and sealed["net_r"] > 0:
        return "passed", f"held up on all our data and the sealed months, ahead of {rnd:g} % of random runs (needed {need:g} % for {tries} tries)"
    if full["trades"] and full["net_r"] > 0 and rnd >= 80:
        return "promising", f"made {full['net_r']:+.1f} R and beat {rnd:g} % of random runs, short of the {need:g} % needed for {tries} tries"
    return "failed", (f"{full['net_r']:+.1f} R after costs, ahead of only {rnd:g} % of random runs" if full["trades"] else "no trades")


def run(draft_id: int, now_ms: int | None = None, artisan=None, minutes_of=None, send=None, out: Path | None = None) -> dict:
    from bots.tradegenome_sentinel.publiclab import draft as draft_mod
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    from bots.tradegenome_sentinel.strategies.ir_eval import SECOND
    art = artisan or draft_mod.artisan
    minutes_of = minutes_of or bench.load_minutes
    now_ms = now_ms or int(time.time() * 1000)
    got = art("lab:factory", "readings", str(draft_id))[0]
    readings = [r for r in got.get("readings") or [] if not r.get("errors")]
    v: dict = {"draft_id": draft_id, "family": got.get("family"), "made_ms": now_ms, "tries": len(readings), "readings": [],
               "skipped": [{"key": r["key"], "label": r["label"], "errors": r["errors"]} for r in got.get("readings") or [] if r.get("errors")]}
    for r in readings:
        r["market"] = ir_eval.market_of(r["ir"])
    v["skipped"] += [{"key": r["key"], "label": r["label"], "errors": [f"{r['market']} is not a market the bench has data for"]}
                     for r in readings if not testable(r["market"])]
    readings = [r for r in readings if testable(r["market"])]
    v["tries"] = len(readings)
    if not readings:
        v.update(result="failed", reason="no reading could be tested")
    else:
        w = bench.windows(now_ms)
        for mk in dict.fromkeys(r["market"] for r in readings):  # each market's readings in one pass on its own data
            group = [r for r in readings if r["market"] == mk]
            mins = minutes_of(mk, w["start"] - 7 * bench.DAY_MS, w["sealed_from"])
            v["readings"] += [{**row, "market": mk} for row in screen(group, mk, mins, w["start"], w["sealed_from"])]
        ok = [x for x in v["readings"] if x["trades"]]
        # SB-4 P4: does each reading trade the way the video's own examples show? (None = no example could be placed)
        from bots.tradegenome_sentinel.publiclab import fidelity
        fid = fidelity.check(readings, got.get("examples") or [], minutes_of=minutes_of) if got.get("examples") else {}
        for x in v["readings"]:
            x["fidelity"] = (fid.get(x["key"]) or {}).get("fidelity")
        faithful = [x for x in ok if x["fidelity"] is not None and x["fidelity"] >= fidelity.PASS]
        placed = any(x["fidelity"] is not None for x in v["readings"])
        if not ok:
            v.update(result="failed", reason="no reading made a trade on the development months")
        else:
            best = max(faithful or ok, key=lambda x: x["net_r"])  # the best FAITHFUL reading when the examples could be placed
            ir = next(r["ir"] for r in readings if r["key"] == best["key"])
            mk = best["market"]
            st = {"id": ir.get("key", "factory"), "engine": "factory", "engine_obj": _engine(ir), "markets": {mk: {}}}
            final = bench.bench(st, mk, second=SECOND.get(mk) if mk not in bench.PRIVATE else None, now_ms=now_ms, minutes_of=minutes_of)
            res, why = decide(final, len(readings))
            if placed and not faithful and res == "passed":  # money without matching the video's own trades is not a pass
                res, why = "promising", why + "; but no reading trades like the video's own examples"
            v["fidelity"] = {"examples": len(got.get("examples") or []), "placed": (fid.get(best["key"]) or {}).get("placed", 0),
                             "best": (fid.get(best["key"]) or {}).get("fidelity"), "rows": (fid.get(best["key"]) or {}).get("examples", []),
                             "question": fidelity.question(got.get("examples") or [], fid[best["key"]]) if best["key"] in fid else None}
            v.update(result=res, reason=why, best={"key": best["key"], "label": best["label"]},
                     final={**{k: final["full"][k] for k in ("trades", "net_r", "win_pct")}, **costs(final["trades"], mk),
                            "random_beaten_pct": final["test"]["random_beaten_pct"],
                            "sealed": final["test"]["sealed"], "second_market": final["test"]["second_market"], "bench_verdict": final["verdict"]})
    out = out or OUT
    out.mkdir(parents=True, exist_ok=True)
    path = out / f"draft-{draft_id}.json"
    path.write_text(json.dumps(v, indent=1, ensure_ascii=False, default=str), encoding="utf-8")
    art("lab:factory", "verdict", str(draft_id), str(path))
    text = note(v, got.get("source_url"))
    if send is None:
        from bots.tradegenome_sentinel.publiclab import channel
        tok, owner = channel.token(), channel.owner_chat()
        send = (lambda t: channel.send(tok, owner, {"caption": t[:4000]}, None)) if tok and owner else (lambda t: {"ok": False})
    send(text)
    return v


def note(v: dict, url: str | None) -> str:
    """The owner's one Telegram note (a conversation, not a dashboard: memory feedback-telegram-conversation)."""
    head = {"passed": "✅ Passed", "promising": "🟡 Promising", "failed": "❌ Failed"}[v["result"]]
    lines = [f"🏭 Factory · draft #{v['draft_id']}: {head}", v.get("reason", "")]
    if v.get("best"):
        f = v["final"]
        lines.append(f"Best of {v['tries']} readings: {v['best']['label']} · {f['trades']} trades, {f['net_r']:+.1f} R after costs"
                     + (f" ({f['gross_r']:+.1f} R before)" if f.get("gross_r") is not None else ""))
    f = v.get("fidelity") or {}
    if f.get("examples"):
        lines.append(f"Fidelity {f['best']}/100 on {f['placed']} of the video's {f['examples']} examples" if f.get("best") is not None
                     else f"Fidelity unknown: none of the video's {f['examples']} examples is on data we have")
    if url:
        lines.append(url)
    return "\n".join(x for x in lines if x)
