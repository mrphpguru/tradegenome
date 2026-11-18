"""EMA5 0.6 on silver: the pre-registered backtest (README §1). One run.

Run from the live checkout's venv (it reads the database and the live engine's code):
  cd ~/sentinel/tradegenome && bots/.venv/bin/python <this file>

Writes results/result.json and results/index.html next to this script's folder; caches the minutes in the scratch
directory given by EMA5_SILVER_CACHE (default /tmp), never in git.
"""
from __future__ import annotations

import json
import os
import pickle
import random
import statistics
import sys
from datetime import UTC, datetime
from decimal import Decimal
from pathlib import Path

LIVE = Path.home() / "sentinel" / "tradegenome"
sys.path.insert(0, str(LIVE))

from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402
from bots.tradegenome_sentinel.store.db import connect  # noqa: E402
from bots.tradegenome_sentinel.strategies import tracker  # noqa: E402

HERE = Path(__file__).resolve().parents[1]
CACHE = Path(os.environ.get("EMA5_SILVER_CACHE", "/tmp"))
ms = lambda d: int(datetime.fromisoformat(d).replace(tzinfo=UTC).timestamp() * 1000)  # noqa: E731
START = int(datetime(2026, 2, 19, tzinfo=UTC).timestamp() * 1000) - 330 * 60_000  # 19 Feb IST midnight
HALF = ms("2026-08-01") - 330 * 60_000
END = ms("2026-11-03")
FEE = Decimal("0.000118")
SIZE = Decimal("13")
RUNS = 1000

SILVER = {**ema5.DEFAULTS, **ema5.RULE_06, "min_gap": "0.03", "cancel": "0.01", "confirm": "0.01", "stop_buffer": "0.03",
          "near_min": "0.02", "stop": "0.31", "target": "0.31"}


def minutes(pair: str) -> dict:
    p = CACHE / f"ema5_silver_{pair}_{END}.pkl"
    if p.exists():
        return pickle.loads(p.read_bytes())
    c = connect().cursor()
    c.execute("SELECT open_ms, open, high, low, close FROM sentinel_raw_candles WHERE pair=%s AND resolution='1' "
              "AND open_ms<%s ORDER BY open_ms", (pair, END))
    out = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in c.fetchall()}
    p.write_bytes(pickle.dumps(out))
    return out


def run(mins: dict, s: dict, fee: Decimal) -> list[dict]:
    ema5.FEE = fee  # the engine reads its module fee at each step
    rows = ema5.past(mins, ema5.settings_of(s), 10_000)["setups"]
    out = []
    for x in rows:
        if x["skipped"] or x["status"] not in ("win", "loss") or x["entry_ms"] < START:
            continue
        e, ex = Decimal(x["entry"]), Decimal(x["exit"])
        risk = abs(Decimal(x["stop"]) - e)
        net = (e - ex if x["side"] == "short" else ex - e) - (e + ex) * fee  # exact: the engine rounds net points to 2 dp
        out.append({**x, "risk": risk, "net_exact": net, "r": float(net / risk)})
    return out


def follow(keys, mins, i0, entry, risk, short, fee) -> float:
    """Net R of one side from this entry: stop / 1R target on the 1M candles, both in one minute = stop."""
    stop = entry + risk if short else entry - risk
    tgt = entry - risk if short else entry + risk
    for t in keys[i0:]:
        _, h, lo, _ = mins[t]
        hs = h >= stop if short else lo <= stop
        ht = lo <= tgt if short else h >= tgt
        if hs or ht:
            x = stop if hs else tgt
            gross = (entry - x) if short else (x - entry)
            return float((gross - (entry + x) * fee) / risk)
    return 0.0


def tally(tr: list[dict], size: Decimal) -> dict:
    n = len(tr)
    if not n:
        return {"trades": 0}
    rs = [t["r"] for t in tr]
    pts = [t["net_exact"] for t in tr]
    gw = sum(p for p in pts if p > 0)
    gl = -sum(p for p in pts if p <= 0)
    eq = peak = dd = 0.0
    run_ = worst = 0
    for r in rs:
        eq += r
        peak, dd = max(peak, eq), max(dd, peak - eq)
        run_ = run_ + 1 if r <= 0 else 0
        worst = max(worst, run_)
    return {"trades": n, "won": sum(t["status"] == "win" for t in tr), "win_pct": round(100 * sum(t["status"] == "win" for t in tr) / n, 1),
            "net_r": round(sum(rs), 2), "avg_r": round(sum(rs) / n, 3), "pf": round(float(gw / gl), 2) if gl else None,
            "net_pts": float(round(sum(pts), 2)), "usd": float(round(sum(pts) * size, 2)), "worst_dd_r": round(dd, 2),
            "worst_run": worst, "avg_risk": float(round(sum(t["risk"] for t in tr) / n, 4))}


def main() -> None:
    xag = minutes("B-XAG_USDT")
    keys = sorted(xag)
    at = {t: i for i, t in enumerate(keys)}
    tr = run(xag, SILVER, FEE)
    res = {"rule": "ema5-snapback 0.6, silver values (README §1)", "settings": SILVER, "fee": str(FEE), "size": str(SIZE),
           "data": {"pair": "B-XAG_USDT", "minutes": len(xag), "from_ms": START, "to_ms": END}}
    res["all"] = tally(tr, SIZE)
    res["halves"] = {"19 Feb - 1 Aug": tally([t for t in tr if t["entry_ms"] < HALF], SIZE),
                     "1 Aug - 3 Nov": tally([t for t in tr if t["entry_ms"] >= HALF], SIZE)}
    res["by_month"] = {}
    for t in tr:
        res["by_month"].setdefault(tracker.month(t["entry_ms"]), []).append(t)
    res["by_month"] = {k: tally(v, SIZE) for k, v in sorted(res["by_month"].items())}
    sess: dict = {}
    for t in tr:
        sess.setdefault(tracker.session(t["entry_ms"]), []).append(t)
    res["by_session"] = {k: tally(v, SIZE) for k, v in sess.items()}

    # random-direction control: per trade both sides once, then 1,000 random draws
    both = []
    for t in tr:
        e, r = Decimal(t["entry"]), t["risk"]
        i0 = at[t["entry_ms"]]
        both.append((follow(keys, xag, i0, e, r, True, FEE), follow(keys, xag, i0, e, r, False, FEE)))
    check = sum(abs(b[0] - t["r"]) > 1e-9 for b, t in zip(both, tr))
    rng = random.Random(20261117)
    sums = [sum(b[rng.randrange(2)] for b in both) for _ in range(RUNS)]
    actual = res["all"].get("net_r", 0)
    res["random"] = {"runs": RUNS, "median_r": round(statistics.median(sums), 2), "as_good": sum(x >= actual for x in sums),
                     "as_good_pct": round(100 * sum(x >= actual for x in sums) / RUNS, 1),
                     "sell_side_mismatches": check, "all_buys_r": round(sum(b[1] for b in both), 2)}
    a = res["all"]
    res["verdict"] = ("PASS" if a.get("trades", 0) >= 30 and a["avg_r"] > 0 and res["random"]["as_good_pct"] <= 5 else "FAIL")

    # sensitivity only: gold's values x silver's median price / 4200
    med = statistics.median(float(v[3]) for t, v in xag.items() if t >= START)
    k = Decimal(str(med)) / Decimal(4200)
    q = lambda v: str(max(Decimal("0.01"), (Decimal(v) * k).quantize(Decimal("0.01"))))  # noqa: E731
    price = {**SILVER, "min_gap": q("1"), "cancel": q("0.25"), "confirm": q("0.35"), "stop_buffer": q("1")}
    res["price_scaled"] = {"median_price": round(med, 2), "settings": {x: price[x] for x in ("min_gap", "cancel", "confirm", "stop_buffer")},
                           "all": tally(run(xag, price, FEE), SIZE)}

    # gold, same code and period, gold's own values / fee / size, for comparison
    xau = minutes("B-XAU_USDT")
    gold = run(xau, {**ema5.DEFAULTS, **ema5.RULE_06}, Decimal("0.0001"))
    res["gold_same_period"] = tally(gold, ema5.LOTS)
    ema5.FEE = Decimal("0.0001")

    out = HERE / "results"
    (out / "result.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")
    (out / "trades.json").write_text(json.dumps([{k: t[k] for k in ("entry_ms", "exit_ms", "entry", "stop", "exit", "status", "net_pts")}
                                                  | {"r": round(t["r"], 4), "session": tracker.session(t["entry_ms"])} for t in tr]), encoding="utf-8")
    print(json.dumps({k: res[k] for k in ("all", "halves", "random", "verdict", "price_scaled", "gold_same_period")}, indent=1, default=str))


if __name__ == "__main__":
    main()
