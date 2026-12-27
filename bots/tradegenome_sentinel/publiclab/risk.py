"""The risk box (doc 111 §10.10): what following a strategy's backtest felt like, from its own trades. Stop size, fees
against the stop, how often the stop was hit, losing runs, the deepest drop and the climb back. Past facts only."""
from __future__ import annotations

from statistics import median

from bots.tradegenome_sentinel.publiclab.why import _exit

MIN_TRADES = 5


def _num(v) -> float | None:
    try:
        return None if v is None else float(v)
    except (TypeError, ValueError):
        return None


def _stop_pts(t: dict) -> float | None:
    e, s = _num(t.get("entry")), _num(t.get("stop"))
    if e is not None and s is not None and e != s:
        return abs(e - s)
    rp = _num(t.get("risk_pts"))
    return rp if rp else None


def _fee_pts(t: dict) -> float | None:
    e, x, net = _num(t.get("entry")), _num(t.get("exit")), _num(t.get("net_pts"))
    if e is None or x is None or net is None:
        return None
    x -= _num(t.get("roll_pts")) or 0.0  # held into the next future
    gross = (x - e) if t.get("side") == "long" else (e - x)
    fee = gross - net
    return fee if fee >= 0 else None


def risk_box(trades: list[dict]) -> dict | None:
    """None under MIN_TRADES trades. Every figure is None when the trades do not carry what it needs."""
    if len(trades) < MIN_TRADES:
        return None
    ordered = sorted(trades, key=lambda t: t["exit_ms"])
    stops = [p for p in (_stop_pts(t) for t in ordered) if p]
    stop_pct = [100 * _stop_pts(t) / _num(t["entry"]) for t in ordered if _stop_pts(t) and _num(t.get("entry"))]
    fee_share = [100 * f / s for f, s in ((_fee_pts(t), _stop_pts(t)) for t in ordered) if f is not None and s]
    known = [t for t in ordered if t.get("exit_kind") or (t.get("exit") is not None and t.get("stop") is not None)]
    stop_hits = sum(1 for t in known if _exit(t) == "stop")
    if not fee_share:  # no net points: a full stop's loss beyond -1 R is its fees and slippage
        fee_share = [100 * (-float(t["r"]) - 1) for t in ordered
                     if _exit(t) == "stop" and t.get("exit") == t.get("stop") and t.get("r") is not None and float(t["r"]) <= -1]

    rs = [t.get("r") for t in ordered]
    has_r = all(r is not None for r in rs)
    run = worst_run = 0
    run_r = worst_run_r = 0.0
    for t in ordered:
        if t.get("result") == "loss":
            run += 1
            run_r += float(t.get("r") or 0.0)
            if run > worst_run or (run == worst_run and run_r < worst_run_r):
                worst_run, worst_run_r = run, run_r
        else:
            run, run_r = 0, 0.0

    dd = None
    if has_r:
        total = peak = 0.0
        peak_i = 0
        deepest, from_i, to_i = 0.0, 0, 0
        for i, r in enumerate(rs):
            total += float(r)
            if total > peak:
                peak, peak_i = total, i + 1
            if total - peak < deepest:
                deepest, from_i, to_i = total - peak, peak_i, i + 1
        back = None
        if deepest < 0:
            level = sum(float(r) for r in rs[:from_i])
            total = sum(float(r) for r in rs[:to_i])
            for j in range(to_i, len(rs)):
                total += float(rs[j])
                if total >= level:
                    back = j + 1 - to_i
                    break
        dd = {"r": round(deepest, 2), "trades": to_i - from_i, "back_after": back,
              "recovered": back is not None or deepest == 0}

    wins = [float(t["r"]) for t in ordered if t.get("result") == "win" and t.get("r") is not None]
    losses = [float(t["r"]) for t in ordered if t.get("result") == "loss" and t.get("r") is not None]
    return {
        "trades": len(ordered),
        "stop_pts": round(median(stops), 4) if stops else None,
        "stop_pct": round(median(stop_pct), 3) if stop_pct else None,
        "fee_share_pct": round(median(fee_share), 1) if fee_share else None,
        "stop_hit_pct": round(100 * stop_hits / len(known), 1) if known else None,
        "stop_hits": stop_hits if known else None,
        "exits_known": len(known),
        "losing_run": worst_run,
        "losing_run_r": round(worst_run_r, 2) if has_r and worst_run else None,
        "drawdown": dd,
        "avg_win_r": round(sum(wins) / len(wins), 2) if wins else None,
        "avg_loss_r": round(sum(losses) / len(losses), 2) if losses else None,
        "worst_r": round(min(float(r) for r in rs), 2) if has_r else None,
    }
