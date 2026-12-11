"""Runs PREREGISTRATION.md: python3 run.py <market> <period> [--variations]. Writes results/<market>_<period>.json."""
from __future__ import annotations

import json
import random
import sys
from datetime import date, timedelta
from itertools import product
from pathlib import Path

from engine import Cfg, Session, manage, trade
from load import COSTS, PERIODS, minutes

OUT = Path(__file__).resolve().parents[1] / "results"
_BARS: dict = {}


def sessions(market: str, a: str, z: str) -> list[Session]:
    bars = _BARS.setdefault(market, minutes(market))
    d, end, out = date.fromisoformat(a), date.fromisoformat(z), []
    while d < end:
        if d.weekday() in (6, 0, 1, 2, 3):
            out.append(Session(bars, d))
        d += timedelta(days=1)
    return out


def run(market: str, ss: list[Session], cfg: Cfg) -> list[dict]:
    fee, slip, buf = COSTS[market]
    return [t for s in ss if (t := trade(s, cfg, fee, slip, buf))]


def stats(ts: list[dict]) -> dict:
    n = len(ts)
    if not n:
        return {"trades": 0}
    rs = [t["r"] for t in ts]
    win = sum(r for r in rs if r > 0)
    loss = -sum(r for r in rs if r < 0)
    gross = sum(abs(t["gross"]) for t in ts)
    top3 = sorted(rs, reverse=True)[:3]
    eq = pk = dd = 0.0
    for r in rs:
        eq += r
        pk = max(pk, eq)
        dd = max(dd, pk - eq)
    by = {w: sum(t["why"] == w for t in ts) for w in ("tp", "sl", "be", "time")}
    side = {s: round(sum(t["r"] for t in ts if t["side"] == s), 2) for s in ("sell", "buy")}
    return {"trades": n, "won_pct": round(100 * sum(r > 0 for r in rs) / n, 1), "net_r": round(sum(rs), 2),
            "pf": round(win / loss, 2) if loss else None, "avg_r": round(sum(rs) / n, 3),
            "without_best3": round(sum(rs) - sum(top3), 2), "max_dd_r": round(dd, 2),
            "fees_pct_of_gross_moves": round(100 * sum(t["fees"] for t in ts) / gross, 1) if gross else None,
            "median_risk_pts": round(sorted(t["risk"] for t in ts)[n // 2], 2),
            "median_hold_min": sorted(t["hold_min"] for t in ts)[n // 2], "exits": by, "net_r_by_side": side,
            "sides": {s: sum(t["side"] == s for t in ts) for s in ("sell", "buy")}}


def control(market: str, ss: list[Session], ts: list[dict], cfg: Cfg, runs: int = 2000, seed: int = 7) -> dict:
    fee, slip, _ = COSTS[market]
    by_day = {s.d.isoformat(): s for s in ss}
    both = {}
    for t in ts:
        s = by_day[t["day"]]
        both[t["day"]] = {side: manage(s, side, t["entry"], t["risk"], t["fill_i"], cfg, slip, fee)["r"] for side in ("buy", "sell")}
    rng = random.Random(seed)
    nets = sorted(sum(v[rng.choice(("buy", "sell"))] for v in both.values()) for _ in range(runs))
    real = sum(t["r"] for t in ts)
    return {"runs": runs, "median_net_r": round(nets[runs // 2], 2), "p90_net_r": round(nets[int(runs * 0.9)], 2),
            "rule_beats_pct": round(100 * sum(n < real for n in nets) / runs, 1)}


def be_effect(market: str, ss: list[Session], ts: list[dict], cfg: Cfg) -> dict:
    """R saved vs given up by break-even, trade by trade (lesson 10)."""
    fee, slip, _ = COSTS[market]
    by_day = {s.d.isoformat(): s for s in ss}
    off = Cfg(cfg.entry, cfg.wait, False, cfg.rr, cfg.min_cost_x)
    saved = given = 0.0
    for t in ts:
        r_off = manage(by_day[t["day"]], t["side"], t["entry"], t["risk"], t["fill_i"], off, slip, fee)["r"]
        d = t["r"] - r_off
        saved += max(d, 0)
        given += max(-d, 0)
    return {"r_saved": round(saved, 2), "r_given_up": round(given, 2)}


def main() -> None:
    market, period = sys.argv[1], sys.argv[2]
    a, z = PERIODS[market][period]
    ss = sessions(market, a, z)
    v02 = "--rule=0.2" in sys.argv
    cfg = Cfg("middle", 5, False) if v02 else Cfg()
    ts = run(market, ss, cfg)
    res = {"market": market, "period": period, "from": a, "to": z, "sessions": len(ss),
           "sessions_with_box": sum(s.ok for s in ss), "rule": "0.2" if v02 else "0.1", "result": stats(ts), "control": control(market, ss, ts, cfg),
           "break_even": be_effect(market, ss, ts, cfg)}
    if "--variations" in sys.argv:
        mid = len(ss) // 2
        rows = []
        for e, w, be in product(("edge", "middle"), (3, 5, 10), (True, False)):
            c = Cfg(e, w, be)
            all_, h1, h2 = run(market, ss, c), run(market, ss[:mid], c), run(market, ss[mid:], c)
            rows.append({"entry": e, "wait": w, "be": be, "all": stats(all_), "half1_net_r": stats(h1).get("net_r"),
                         "half2_net_r": stats(h2).get("net_r")})
        res["variations"] = rows
    res["trades"] = [{k: (round(v, 3) if isinstance(v, float) else v) for k, v in t.items()
                      if k in ("day", "side", "fill_ms", "entry", "ext", "risk", "fvg", "why", "r", "hold_min", "be_armed")} for t in ts]
    OUT.mkdir(exist_ok=True)
    (OUT / f"{market}_{period}{'_v02' if v02 else ''}.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")
    print(json.dumps({k: v for k, v in res.items() if k not in ("trades", "variations")}, indent=1))
    for r in res.get("variations", []):
        s = r["all"]
        print(f'{r["entry"]:6} {r["wait"]:>2}m be={int(r["be"])}  n={s.get("trades")} net={s.get("net_r")} pf={s.get("pf")} '
              f'won={s.get("won_pct")}%  halves {r["half1_net_r"]} / {r["half2_net_r"]}')


if __name__ == "__main__":
    main()
