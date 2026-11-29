"""Measures (PREREGISTRATION.md §3), the same-risk random control (§4) and the pass line (§5)."""
from __future__ import annotations

import csv
import json
from collections import defaultdict
from datetime import UTC, datetime
from pathlib import Path

import numpy as np

import load
from engine import IST_MS, Market, Params, Trade

RESULTS = Path(__file__).resolve().parents[1] / "results"
SEEDS = 200


def pf(x: np.ndarray) -> float:
    g, l = x[x > 0].sum(), -x[x < 0].sum()
    return float(g / l) if l > 0 else (float("inf") if g > 0 else 0.0)


def measures(trades: list[Trade], dev: tuple[int, int], mk: Market) -> dict:
    if not trades:
        return {"trades": 0}
    net = np.array([t.net for t in trades])
    gross = np.array([t.gross for t in trades])
    r = np.array([t.r for t in trades])
    eq = np.cumsum(net)
    dd = float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min())
    streak = worst = 0
    for x in net:
        streak = streak + 1 if x <= 0 else 0
        worst = max(worst, streak)
    third = (dev[1] - dev[0]) / 3
    thirds = [float(net[[dev[0] + k * third <= t.setup.t_entry < dev[0] + (k + 1) * third for t in trades]].sum())
              for k in range(3)]
    reasons = defaultdict(int)
    for t in trades:
        reasons[t.reason] += 1
    hold = np.median([(t.xmin - t.setup.emin + 1) for t in trades])
    return {
        "trades": len(trades), "win_pct": round(100 * float((net > 0).mean()), 1),
        "pf": round(pf(net), 3), "pf_gross": round(pf(gross), 3),
        "avg_r": round(float(r.mean()), 3), "median_r": round(float(np.median(r)), 3),
        "avg_net_pts": float(net.mean()), "total_net_pts": float(net.sum()), "total_gross_pts": float(gross.sum()),
        "fees_pct_of_gross_abs": round(100 * float((gross - net).sum() / max(abs(gross).sum(), 1e-12)), 1),
        "avg_risk_pts": float(np.mean([t.risk for t in trades])),
        "max_dd_pts": dd, "worst_streak": worst, "median_hold_min": float(hold),
        "thirds_net_pts": thirds, "thirds_positive": sum(x > 0 for x in thirds),
        "exits": dict(reasons),
        "net_wo_best3": float(np.sort(net)[:-3].sum()) if len(net) > 3 else 0.0,
        "atr_pts": float(np.median(mk.atr)),
    }


def split(trades: list[Trade], key) -> dict:
    g = defaultdict(list)
    for t in trades:
        g[key(t)].append(t)
    out = {}
    for k, ts in sorted(g.items()):
        net = np.array([t.net for t in ts])
        out[k] = {"n": len(ts), "win_pct": round(100 * float((net > 0).mean()), 1), "pf": round(pf(net), 2),
                  "avg_r": round(float(np.mean([t.r for t in ts])), 3), "net_pts": round(float(net.sum()), 4)}
    return out


def month_ist(t: Trade) -> str:
    return datetime.fromtimestamp((t.setup.t_entry + IST_MS) / 1000, UTC).strftime("%Y-%m")


def random_control(mk: Market, trades: list[Trade], P: Params) -> dict:
    """PREREGISTRATION §4: same entry minute and price, coin-flip side, same risk size (stop and target mirrored)."""
    if not trades:
        return {}
    same = np.array([t.net for t in trades])
    opp = []
    for t in trades:
        x = mk.walk(t.setup, P, side=-t.setup.side, risk=t.risk)
        opp.append(np.nan if x is None else x.net)
    opp = np.array(opp)
    rng = np.random.default_rng(20261130)
    pfs = []
    for _ in range(SEEDS):
        v = np.where(rng.random(len(trades)) < 0.5, same, opp)
        pfs.append(pf(v[~np.isnan(v)]))
    pfs = np.array(pfs)
    return {"p95_pf": round(float(np.percentile(pfs, 95)), 3), "median_pf": round(float(np.median(pfs)), 3),
            "share_ge_real": round(float((pfs >= pf(same)).mean()), 3), "opposite_all_pf": round(pf(opp), 3)}


def verdict(M: dict, RC: dict, tf_gross: dict | None = None) -> dict:
    checks = {
        "trades>=100": M.get("trades", 0) >= 100,
        "pf>=1.20": M.get("pf", 0) >= 1.20,
        "avg_r>0": M.get("avg_r", -1) > 0,
        "beats_random_p95": bool(RC) and M.get("pf", 0) > RC.get("p95_pf", 9e9),
        "thirds>=2": M.get("thirds_positive", 0) >= 2,
        "net_without_best3>0": M.get("net_wo_best3", -1) > 0,
    }
    if tf_gross is not None:
        checks["gross_pf>1_at_4M_and_6M"] = all(v > 1.0 for v in tf_gross.values())
    return {"pass": all(checks.values()), "checks": checks}


def evaluate(mk: Market, P: Params, control: bool = True, tf_gross: dict | None = None):
    trades, info = mk.run(P)
    M = measures(trades, mk.m.dev, mk)
    RC = random_control(mk, trades, P) if control else {}
    return {"market": mk.mk, "tf": mk.tf, "variant": P.label(), "params": dict(P.__dict__),
            **info, **M, "random": RC, "tf_gross": tf_gross, "verdict": verdict(M, RC, tf_gross),
            "by_side": split(trades, lambda t: "buy" if t.setup.side == 1 else "sell"),
            "by_session": split(trades, lambda t: load.session_of(t.setup.t_entry, mk.mk)),
            "by_month": split(trades, month_ist), "data_sha256": mk.m.sha256}, trades


ATTEMPTS = RESULTS / "attempts.csv"
COLS = ["market", "tf", "variant", "setups", "skipped", "trades", "win_pct", "pf", "pf_gross", "avg_r", "median_r",
        "total_net_pts", "max_dd_pts", "thirds_positive", "net_wo_best3", "rand_p95_pf", "pass"]


def log_attempt(res: dict, phase: str) -> None:
    new = not ATTEMPTS.exists()
    with ATTEMPTS.open("a", newline="") as fh:
        w = csv.writer(fh)
        if new:
            w.writerow(["phase"] + COLS)
        w.writerow([phase] + [res.get(c, "") if c not in ("rand_p95_pf", "pass") else
                              (res["random"].get("p95_pf", "") if c == "rand_p95_pf" else res["verdict"]["pass"])
                              for c in COLS])


def dump(name: str, obj) -> None:
    (RESULTS / name).write_text(json.dumps(obj, indent=1, default=str))
