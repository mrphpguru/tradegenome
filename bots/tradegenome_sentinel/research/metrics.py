"""P6 metrics (15_P6_SIMULATION_SPEC_SIM_0_1.md §10): descriptive, development only, no verdict. Every number comes
with its sample size; a zero denominator gives None, shown as "n/a (n = 0)". Decimal arithmetic in the engine's
context; display values are truncated, never rounded.
"""
from __future__ import annotations

import hashlib
import math
import random
from collections import Counter
from decimal import ROUND_DOWN, Decimal

ZERO = Decimal(0)
CENT = Decimal(1) / 100


def trunc2(d: Decimal | None) -> str:
    return "n/a" if d is None else str(d.quantize(CENT, rounding=ROUND_DOWN))


def _div(a: Decimal, b) -> Decimal | None:
    return None if not b else a / b


def funnel(records: list[dict]) -> dict:
    kinds = Counter(r["kind"] for r in records)
    S = len(records)
    X, B, K = kinds["excluded"], kinds["blocked"], kinds["cancelled"]
    T = kinds["trade"] + kinds["unresolved"]
    primary = lambda k: dict(Counter(r["codes"][0] for r in records if r["kind"] == k))
    applicable = lambda k: dict(Counter(c for r in records if r["kind"] == k for c in r["codes"]))
    closed = [r for r in records if r["kind"] == "trade"]
    return {
        "setups": S, "excluded": X, "blocked": B, "cancelled": K, "triggered": T, "closed": kinds["trade"],
        "unresolved": kinds["unresolved"],
        "excluded_by_code": primary("excluded"), "blocked_by_primary_code": primary("blocked"),
        "blocked_applicable_codes": applicable("blocked"), "cancelled_by_primary_code": primary("cancelled"),
        "cancelled_applicable_codes": applicable("cancelled"),
        "unresolved_by_reason": dict(Counter(r["reason"] for r in records if r["kind"] == "unresolved")),
        "conversion": _div(Decimal(T), S - X), "block_share": _div(Decimal(B), S - X),
        "cancel_share": _div(Decimal(K), S - X - B),
        "exit_reasons": dict(Counter(r["exit"]["reason"] for r in closed)),
        "ambiguous": sum(1 for r in closed if r["exit"]["ambiguous"]),
        "gap_fill": sum(1 for r in closed if r["exit"]["gap_fill"]),
        "gap_through_target": sum(1 for r in closed if r["exit"]["gap_through_target"]),
    }


def _row(r: dict, fee_model: str, slippage: Decimal) -> dict:
    return next(x for x in r["rows"] if x["fee_model"] == fee_model and x["slippage_per_fill"] == slippage)


def ordered(closed: list[dict]) -> list[dict]:
    """§10.4: by exit known time, then entry time, then candidate id."""
    return sorted(closed, key=lambda r: (r["exit"]["known_at"], r["entry"]["at"], r["candidate"]))


def _pf(values: list[Decimal]):
    wins = sum((v for v in values if v > 0), ZERO)
    losses = sum((v for v in values if v < 0), ZERO)
    if not values:
        return None
    if losses == 0:
        return "undefined (no losing trade)"
    return wins / -losses


def _drawdown(seq: list[tuple[str, Decimal]]) -> dict:
    cum, peak, peak_id = ZERO, ZERO, None
    best = {"value": ZERO, "peak_after": None, "trough_at": None}
    for cid, v in seq:
        cum += v
        if cum > peak:
            peak, peak_id = cum, cid
        if peak - cum > best["value"]:
            best = {"value": peak - cum, "peak_after": peak_id, "trough_at": cid}
    return best


def _streak(outcomes: list[str]) -> int:
    best = run = 0
    for o in outcomes:
        run = run + 1 if o == "loss" else 0
        best = max(best, run)
    return best


def bootstrap(values: list[Decimal], seed: int, book: str, fee_model: str, slippage: Decimal, B: int) -> dict | None:
    n = len(values)
    if n == 0:
        return None
    key = hashlib.sha256(f"{seed}|{book}|{fee_model}|{slippage}".encode()).hexdigest()[:16]
    rng = random.Random(int(key, 16))
    means = sorted(sum(rng.choices(values, k=n), ZERO) / n for _ in range(B))
    return {"level": "90%", "lower": means[math.floor(0.05 * B)], "upper": means[math.ceil(0.95 * B) - 1],
            "B": B, "n": n}


def outcome_row(closed: list[dict], fee_model: str, slippage: Decimal) -> dict:
    seq = ordered(closed)
    rows = [(r, _row(r, fee_model, slippage)) for r in seq]
    n = len(rows)
    net_r = [x["net_r"] for _, x in rows]
    net_p = [x["net_points"] for _, x in rows]
    wins = [(r, x) for r, x in rows if x["outcome"] == "win"]
    losses = [(r, x) for r, x in rows if x["outcome"] == "loss"]
    mean = lambda xs: _div(sum(xs, ZERO), len(xs))
    dd_r = _drawdown([(r["candidate"], x["net_r"]) for r, x in rows])
    dd_p = _drawdown([(r["candidate"], x["net_points"]) for r, x in rows])
    return {
        "fee_model": fee_model, "slippage_per_fill": slippage, "n": n,
        "wins": len(wins), "losses": len(losses), "breakevens": n - len(wins) - len(losses),
        "win_rate": _div(Decimal(len(wins)), n),
        "avg_win_r": mean([x["net_r"] for _, x in wins]), "avg_loss_r": mean([x["net_r"] for _, x in losses]),
        "avg_win_points": mean([x["net_points"] for _, x in wins]),
        "avg_loss_points": mean([x["net_points"] for _, x in losses]),
        "expectancy_r": mean(net_r), "expectancy_points": mean(net_p),
        "sum_net_r": sum(net_r, ZERO), "sum_net_points": sum(net_p, ZERO),
        "profit_factor_r": _pf(net_r), "profit_factor_points": _pf(net_p),
        "max_drawdown_r": dd_r, "max_drawdown_points": dd_p,
        "max_losing_streak": _streak([x["outcome"] for _, x in rows]),
        "net_r_multiples_sorted": sorted(net_r),
        "display": {"expectancy_r": trunc2(mean(net_r)), "expectancy_points": trunc2(mean(net_p)),
                    "win_rate": trunc2(_div(Decimal(len(wins)), n)), "max_drawdown_r": trunc2(dd_r["value"])},
    }


def gross_block(closed: list[dict]) -> dict:
    n = len(closed)
    g_r = [r["gross"]["r"] for r in closed]
    g_p = [r["gross"]["points"] for r in closed]
    return {"n": n, "expectancy_r": _div(sum(g_r, ZERO), n), "expectancy_points": _div(sum(g_p, ZERO), n),
            "wins": sum(1 for v in g_r if v > 0), "losses": sum(1 for v in g_r if v < 0),
            "breakevens": sum(1 for v in g_r if v == 0), "gross_r_multiples_sorted": sorted(g_r),
            "mfe_r_sorted": sorted(r["mfe"]["r"] for r in closed), "mae_r_sorted": sorted(r["mae"]["r"] for r in closed),
            "mfe_points_sorted": sorted(r["mfe"]["points"] for r in closed),
            "mae_points_sorted": sorted(r["mae"]["points"] for r in closed)}


def cost_sensitivity(closed: list[dict], fee_models: list[str]) -> dict:
    """§10.5: exact break-even slippage per fill, valid because the trade set is the same in every row (G-5)."""
    out = {}
    for fm in fee_models:
        g = [r["gross"]["points"] for r in closed]
        f = [r["fees"][fm]["entry"] + r["fees"][fm]["exit"] for r in closed]
        m = [r["rows"][0]["market_fills"] for r in closed]
        R = [r["one_r"] for r in closed]
        pts = _div(sum((gi - fi for gi, fi in zip(g, f)), ZERO), sum(m))
        r_num = sum(((gi - fi) / ri for gi, fi, ri in zip(g, f, R)), ZERO)
        r_den = sum((Decimal(mi) / ri for mi, ri in zip(m, R)), ZERO)
        abs_g = sum((abs(x) for x in g), ZERO)
        out[fm] = {"breakeven_slippage_points_basis": pts, "breakeven_slippage_r_basis": _div(r_num, r_den),
                   "fee_share_of_abs_gross": _div(sum(f, ZERO), abs_g), "n": len(closed)}
    return out


def book_metrics(records: list[dict], fee_models: list[str], slippage_rows, slices, *, boot: dict | None,
                 book: str) -> dict:
    closed = [r for r in records if r["kind"] == "trade"]
    rows = []
    for fm in fee_models:
        for s in slippage_rows:
            row = outcome_row(closed, fm, s)
            if boot is not None:
                row["bootstrap_expectancy_r"] = bootstrap(row["net_r_multiples_sorted"], boot["seed"], book, fm, s,
                                                          boot["B"])
            rows.append(row)
    out = {"funnel": funnel(records), "gross": gross_block(closed), "rows": rows,
           "cost_sensitivity": cost_sensitivity(closed, fee_models), "breakdowns": {}}
    for sl in slices:
        groups: dict[str, list[dict]] = {}
        for r in records:
            v = r["direction"] if sl == "direction" else r["labels"].get(sl)
            groups.setdefault("none" if v is None else str(v), []).append(r)
        out["breakdowns"][sl] = {
            k: {"funnel": {kk: vv for kk, vv in funnel(g).items()
                           if kk in ("setups", "excluded", "blocked", "cancelled", "triggered", "closed", "unresolved")},
                "rows": [{kk: row[kk] for kk in ("fee_model", "slippage_per_fill", "n", "wins", "losses",
                                                  "expectancy_r", "sum_net_r", "sum_net_points")}
                         for row in (outcome_row([r for r in g if r["kind"] == "trade"], fm, s)
                                     for fm in fee_models for s in slippage_rows)]}
            for k, g in sorted(groups.items())}
    return out


def reconcile(records: list[dict], metrics: dict, fee_models: list[str], slippage_rows) -> list[str]:
    """§10.8: the failures (empty when every identity holds)."""
    bad = []
    f = metrics["funnel"]
    if f["setups"] != f["excluded"] + f["blocked"] + f["cancelled"] + f["triggered"]:
        bad.append("S != X + B + K + T")
    if f["triggered"] != f["closed"] + f["unresolved"]:
        bad.append("T != N + U")
    for k, key in (("blocked", "blocked_by_primary_code"), ("cancelled", "cancelled_by_primary_code"),
                   ("excluded", "excluded_by_code"), ("closed", "exit_reasons"), ("unresolved", "unresolved_by_reason")):
        if sum(f[key].values()) != f[k]:
            bad.append(f"{key} does not sum to {k}")
    for r in records:
        if r["kind"] != "trade":
            continue
        for x in r["rows"]:
            fees = r["fees"][x["fee_model"]]
            if r["gross"]["points"] - fees["entry"] - fees["exit"] - x["slippage_points"] != x["net_points"]:
                bad.append(f"{r['candidate']}: gross - fees - slippage != net")
            if x["net_points"] / r["one_r"] != x["net_r"]:
                bad.append(f"{r['candidate']}: net_r != net_points / 1R")
            if x["fees_points"] != fees["entry"] + fees["exit"]:
                bad.append(f"{r['candidate']}: fees_points != entry + exit")
    for sl, groups in metrics["breakdowns"].items():
        if sum(g["funnel"]["setups"] for g in groups.values()) != f["setups"]:
            bad.append(f"breakdown {sl} does not sum to the book")
    return bad
