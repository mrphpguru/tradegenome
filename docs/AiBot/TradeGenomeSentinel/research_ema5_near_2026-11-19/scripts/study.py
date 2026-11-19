"""EMA5 near misses: what would they have done? (README.md). Writes results/data.json.

For every market and every window the study may read, the live engine's scan runs twice: with the real gap filter
(min_gap) and with the near-miss filter (near_min). Three sets of trades:
  current  = the real EMA5 setups (what the rule takes now)
  lowered  = every setup with the near-miss filter (what the rule would take with the filter lowered)
  near     = lowered minus current, by setup key: the near misses (exactly the live loop's near_view)
Each trade: entry at the entry candle's first minute open, the rule's stop / target (rule 0.6: setup extreme + buffer,
1R), stop first when both are in one minute, the market's fee per fill. Counted one at a time (a setup whose entry
comes before the open trade's exit is skipped), as the live test. R = net points / risk points.

Random baseline: as many random entries as the near set, at random 3M candle opens in the same window, each with a
side and a risk drawn from the near set's own, 1R target, same fees; 1,000 runs; where the near set's total R falls.

  bots/.venv/bin/python scripts/study.py            (from the live tree's venv, any working directory)
"""
from __future__ import annotations

import bisect
import json
import random
import sys
import time
from collections import defaultdict
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import load  # noqa: E402

from bots.tradegenome_sentinel import session_catalog  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

MARKETS = ("xau", "xag", "cl", "natgas", "btc", "eth")
RANDOM_RUNS = 1000
MIN_RANDOM = 10
SEED = 20261119


def session(ms: int) -> str:
    return session_catalog.label(session_catalog.session_of(ms))


def follow(r: dict, s: dict, mins: dict, keys: list[int], fee: Decimal) -> dict | None:
    """One setup followed on the 1M candles. None when the entry minute is missing (end of data)."""
    first = mins.get(r["entry_ms"])
    if first is None:
        return None
    short = r["side"] == "short"
    p = first[0]
    lv = ema5.levels(ema5.open_trade(r, s, False), p)
    base = {"key": ema5.key(r), "side": r["side"], "entry_ms": r["entry_ms"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"],
            "entry": str(p), "gap_size": str(r.get("gap_size", "")), "session": session(r["entry_ms"])}
    if lv is None:
        return base | {"status": "void", "exit_ms": r["entry_ms"]}
    stop, target = lv
    risk = abs(p - stop)
    i = bisect.bisect_left(keys, r["entry_ms"])
    for t in keys[i:]:
        _, h, lo, _ = mins[t]
        hit_s = h >= stop if short else lo <= stop
        hit_t = lo <= target if short else h >= target
        if hit_s or hit_t:
            x = stop if hit_s else target
            net = ((p - x) if short else (x - p)) - (p + x) * fee
            return base | {"status": "loss" if hit_s else "win", "stop": str(stop), "target": str(target), "exit": str(x),
                           "exit_ms": t, "risk": str(risk), "net_pts": str(net), "r": str(net / risk)}
    return base | {"status": "open", "stop": str(stop), "target": str(target), "risk": str(risk)}


def one_at_a_time(trades: list[dict]) -> list[dict]:
    out, busy = [], -1
    for t in sorted(trades, key=lambda x: x["entry_ms"]):
        if t["entry_ms"] <= busy or t["status"] == "void":
            continue
        out.append(t)
        busy = t["exit_ms"] if t["status"] in ("win", "loss") else float("inf")
    return out


def tally(trades: list[dict], lots: Decimal, dp: int) -> dict:
    done = [t for t in trades if t["status"] in ("win", "loss")]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    r = sum((Decimal(t["r"]) for t in done), Decimal(0))
    wins = sum(t["status"] == "win" for t in done)
    return {"trades": len(done), "wins": wins, "losses": len(done) - wins,
            "win_pct": round(wins * 100 / len(done), 1) if done else None,
            "net_pts": str(round(pts, dp)), "net_usd": str(round(pts * lots, 2)), "net_r": str(round(r, 2)),
            "avg_r": str(round(r / len(done), 3)) if done else None, "open": sum(t["status"] == "open" for t in trades)}


def random_baseline(near: list[dict], m3, mins: dict, keys: list[int], fee: float, frm: int, to: int, rng) -> dict | None:
    done = [t for t in near if t["status"] in ("win", "loss")]
    if len(done) < MIN_RANDOM:
        return None
    opens = [t for t, _ in m3 if frm <= t < to and t in mins]
    if not opens:
        return None
    fmin = {t: tuple(float(v) for v in mins[t]) for t in keys if t >= frm}
    fkeys = [t for t in keys if t >= frm]
    sides = [t["side"] for t in done]
    risks = [float(t["risk"]) for t in done]
    actual = float(sum(Decimal(t["r"]) for t in done))
    totals = []
    for _ in range(RANDOM_RUNS):
        tot = 0.0
        for _ in range(len(done)):
            t0 = rng.choice(opens)
            short = rng.choice(sides) == "short"
            risk = rng.choice(risks)
            p = fmin[t0][0]
            stop, target = (p + risk, p - risk) if short else (p - risk, p + risk)
            i = bisect.bisect_left(fkeys, t0)
            for t in fkeys[i:i + 20_000]:
                _, h, lo, _ = fmin[t]
                hs, ht = (h >= stop, lo <= target) if short else (lo <= stop, h >= target)
                if hs or ht:
                    x = stop if hs else target
                    tot += (((p - x) if short else (x - p)) - (p + x) * fee) / risk
                    break
        totals.append(tot)
    totals.sort()
    below = sum(v < actual for v in totals)
    return {"runs": RANDOM_RUNS, "actual_r": round(actual, 2), "median_r": round(totals[len(totals) // 2], 2),
            "p5_r": round(totals[int(0.05 * len(totals))], 2), "p95_r": round(totals[int(0.95 * len(totals))], 2),
            "percentile": round(below * 100 / len(totals), 1)}


def run_window(market: str, s: dict, frm: int, to: int, rng) -> dict:
    u_fee, lots = load.fee(market), load.lots(market)
    dp = max(2, -load.ip.get(market).units.tick.as_tuple().exponent + 2)
    mins = load.minutes(market, frm, to)
    keys = sorted(mins)
    m3 = ema5.m3_candles(mins)
    em = ema5.ema(m3)
    cur, _, _ = ema5.scan(m3, em, s)
    low, _, _ = ema5.scan(m3, em, {**s, "min_gap": s["near_min"]})
    at = {t: i for i, (t, _) in enumerate(m3)}

    def gap_size(r):
        i = at[r["gap_ms"]]
        _, (_, h, lo, _) = m3[i]
        return lo - em[i] if r["side"] == "short" else em[i] - h
    keep = lambda r: frm <= r["entry_ms"] < to and ema5.side_on(s, r["side"])  # noqa: E731
    cur = [r for r in cur if keep(r)]
    low = [r | {"gap_size": gap_size(r)} for r in low if keep(r)]
    real = {ema5.key(r) for r in cur}
    near = [r for r in low if ema5.key(r) not in real]
    fol = lambda rs: [x for x in (follow(r, s, mins, keys, u_fee) for r in rs) if x]  # noqa: E731
    sets = {"current": fol(cur), "lowered": fol(low), "near": fol(near)}
    taken = {k: one_at_a_time(v) for k, v in sets.items()}
    out = {k: tally(taken[k], lots, dp) for k in sets}
    out["near_each"] = tally(sets["near"], lots, dp)  # every near miss on its own, no one-at-a-time skipping
    out["random"] = random_baseline(sets["near"], m3, mins, keys, float(u_fee), frm, to, rng)
    gap_filter, near_min = Decimal(s["min_gap"]), Decimal(s["near_min"])
    mid = near_min + (gap_filter - near_min) / 2
    bands = defaultdict(list)
    for t in sets["near"]:
        g = Decimal(t["gap_size"])
        bands["lower half" if g <= mid else "upper half"].append(t)
    out["bands"] = {k: tally(v, lots, dp) | {"from": str(round(near_min if k == "lower half" else mid, dp)),
                                             "to": str(round(mid if k == "lower half" else gap_filter, dp))} for k, v in sorted(bands.items())}
    sess = defaultdict(list)
    for t in sets["near"]:
        sess[t["session"]].append(t)
    out["sessions"] = {k: tally(v, lots, dp) for k, v in sorted(sess.items())}
    out["near_trades"] = sets["near"]
    out["from_ms"], out["to_ms"] = frm, to
    return out


def main() -> int:
    rng = random.Random(SEED)
    result = {"built_utc": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "markets": {}}
    for mk in MARKETS:
        t0 = time.time()
        s = load.settings(mk)
        end = load.db_end_ms(mk)
        mres = {"name": load.NAME[mk], "slug": load.SLUG[mk], "settings": {k: s[k] for k in (*load.SCALED, "sells", "buys", "stop_mode", "target_mode", "target_r")},
                "fee": str(load.fee(mk)), "lots": str(round(load.lots(mk), 4)), "windows": {}}
        if Decimal(s["near_min"]) >= Decimal(s["min_gap"]):
            mres["note"] = (f"The gap filter is {s['min_gap']}, the near-miss level {s['near_min']}: on this market's tick there is no "
                            "near-miss band, so there is nothing to study.")
            result["markets"][mk] = mres
            print(mk, "no band", flush=True)
            continue
        for name, frm, to in load.windows(mk, end):
            if to <= frm:
                continue
            mres["windows"][name] = run_window(mk, s, frm, to, rng)
            w = mres["windows"][name]
            print(f"{mk} {name:11} current {w['current']['trades']:4} {w['current']['net_r']:>8}R · near {w['near']['trades']:4} "
                  f"{w['near']['net_r']:>8}R · random pct {w['random'] and w['random']['percentile']}", flush=True)
        mres["seconds"] = round(time.time() - t0, 1)
        result["markets"][mk] = mres
    out = load.STUDY / "results" / "data.json"
    out.write_text(json.dumps(result, indent=1, default=str), encoding="utf-8")
    print("wrote", out)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
