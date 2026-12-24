"""Trend line ways side by side: the runs fixed in ../README.md (read it first; change nothing here after a result).

    python run.py --code <checkout with .env> dev <market>
    python run.py --code <checkout with .env> sealed <market> <way>
    python run.py report

--code: the checkout whose rule engine and database settings are used. Reads the database, writes only ../results.
"""
from __future__ import annotations

import argparse
import json
import random
import resource
import subprocess
import sys
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
RESULTS = HERE.parent / "results"
MARKETS = ("xau", "xag", "cl", "natgas")
WAYS = ("break", "retest", "bounce")
DATA_FROM, SEALED_FROM, END = "2026-01-01", "2026-10-24", "2026-12-24"  # IST days, END not included
RUNS = 1000
MIN = 60_000
HOLD_MIN = 3 * 1440
SIDE_1H = [{"side": "any", "all": [{"block": "trend_line_side", "params": {"tf": "1h", "side": "with_direction"}}]}]
NEIGHBOURS = {
    "side_1h": {"ways": SIDE_1H},
    "tf_30m": {"tf": "30m"},
    "swing_3": {"swing": 3},
    "target_3r": {"r": 3},
    "stop_line": {"stop": "line"},
}
VERSIONS = {"base": {}, **NEIGHBOURS}


def rule(market: str, way: str, tf: str = "15m", swing: int = 5, r: float = 2, stop: str = "swing", ways: list | None = None) -> dict:
    return {"ir_version": 1, "vocabulary_version": 1, "key": f"tl-{way}", "name": f"Trend line {way}", "market": market, "tf": tf,
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "trend_line", "window": {"from": "00:00", "to": "23:59"},
                       "params": {"tf": tf, "what": way, "join": "wick", "touches": 2, "slope": "both", "swing": swing, "confirm": "first"}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": stop, "offset_pts": 0, "min_atr": 1}},
            "target": {"block": "target", "params": {"kind": "r", "r": r}}, "manage": [], "exit": [], **({"ways": ways} if ways else {})}


def flipped(t: dict, f: dict, last: int, cost) -> float | None:
    """Net R of the same entry, stop distance and target on the other side (stop first when a minute touches both)."""
    e, d = float(t["entry"]), float(t["risk_pts"])
    sg = -1 if t["side"] == "long" else 1
    stop, tgt = e - sg * d, e + sg * abs(float(t["target"]) - e)
    ms, end, xp = t["entry_ms"], min(t["entry_ms"] + HOLD_MIN * MIN, last), None
    while ms <= end:
        c = f.get(ms)
        if c:
            xp = c[3]
            if (c[2] <= stop) if sg == 1 else (c[1] >= stop):
                xp = stop
                break
            if (c[1] >= tgt) if sg == 1 else (c[2] <= tgt):
                xp = tgt
                break
        ms += MIN
    return None if xp is None else (sg * (xp - e) - cost(e, xp, sg)) / d


def share_below(net: float, runs: list[float]) -> float | None:
    return round(100 * sum(x < net for x in runs) / len(runs), 1) if runs else None


def coin_flips(ts: list[dict], f: dict, last: int, cost) -> list[float]:
    pairs = [(t["r"], o) for t in ts if (o := flipped(t, f, last, cost)) is not None]
    rng = random.Random(7)
    return [sum(p[rng.random() < 0.5] for p in pairs) for _ in range(RUNS)] if pairs else []


def numbers(ts: list[dict], cost, middle: int) -> dict:
    n = len(ts)
    if not n:
        return {"trades": 0, "net_r": 0.0}
    rs = [t["r"] for t in ts]
    cs = [cost(float(t["entry"]), float(t["exit"]), 1 if t["side"] == "long" else -1) / float(t["risk_pts"]) for t in ts]
    won, lost = sum(r for r in rs if r > 0), -sum(r for r in rs if r < 0)
    eq = peak = fall = 0.0
    for r in rs:
        eq += r
        peak = max(peak, eq)
        fall = max(fall, peak - eq)
    rd = lambda v: round(v, 2)  # noqa: E731
    return {"trades": n, "win_pct": round(100 * sum(r > 0 for r in rs) / n, 1), "net_r": rd(sum(rs)), "per_trade_r": round(sum(rs) / n, 3),
            "gross_r": rd(sum(rs) + sum(cs)), "cost_r": rd(sum(cs)), "cost_per_trade_r": round(sum(cs) / n, 3), "net_double_cost_r": rd(sum(rs) - sum(cs)),
            "profit_factor": rd(won / lost) if lost else None, "worst_fall_r": rd(fall),
            "half_1_r": rd(sum(t["r"] for t in ts if t["entry_ms"] < middle)), "half_2_r": rd(sum(t["r"] for t in ts if t["entry_ms"] >= middle)),
            "without_best_3_r": rd(sum(sorted(rs)[:-3])), "long_r": rd(sum(t["r"] for t in ts if t["side"] == "long")),
            "short_r": rd(sum(t["r"] for t in ts if t["side"] == "short"))}


def passes(base: dict, neighbours: list[dict]) -> dict:
    return {"trades_60": base["trades"] >= 60,
            "net_and_double_cost": base["net_r"] > 0 and base.get("net_double_cost_r", 0) > 0,
            "both_halves": base.get("half_1_r", 0) > 0 and base.get("half_2_r", 0) > 0,
            "without_best_3": base.get("without_best_3_r", 0) > 0,
            "controls": (base.get("beats_random_pct") or 0) >= 99 and (base.get("beats_flip_pct") or 0) >= 95,
            "neighbours_3_of_5": sum(x["net_r"] > 0 for x in neighbours) >= 3}


class Market:
    """One market's candles for one period, and a rule's priced trades on them."""

    def __init__(self, market: str, frm: str, to: str, minutes_of=None):
        from bots.tradegenome_sentinel.strategies import bench, features, ir_eval, tracker
        self.bench, self.ir_eval, self.market = bench, ir_eval, market
        self.start, self.cut = tracker.ist_midnight_ms(frm), tracker.ist_midnight_ms(to)
        warm = max(ir_eval.warm_days(rule(market, w, **v)) for w in WAYS for v in VERSIONS.values())
        self.minutes = (minutes_of or bench.load_minutes)(market, self.start - warm * 1440 * MIN, self.cut)
        if not self.minutes:
            raise SystemExit(f"no candles for {market}")
        self.store = features.Store(self.minutes)
        self.start = max(self.start, self.store.first)
        self.middle = (self.start + self.cut) // 2
        self.tested = None

    def cost(self, entry: float, exit_: float, side: int) -> float:
        return self.bench.cost_pts(self.market, entry, exit_, side)

    def run(self, way: str, version: dict, control: bool) -> dict:
        got = self.ir_eval.past_ir(rule(self.market, way, **version), self.minutes, since_ms=self.start, store=self.store)
        self.store.days.clear()  # a version's per-day lines are of no use to the next one
        self.store.short_ema.clear()
        ts = [t for t in self.bench.priced(got["setups"], self.market) if t["exit_ms"] < self.cut and t["entry_ms"] >= self.start]
        out = numbers(ts, self.cost, self.middle)
        out["beats_flip_pct"] = share_below(sum(t["r"] for t in ts), coin_flips(ts, self.store.f, self.store.last, self.cost))
        if control and ts:
            if self.tested is None:
                self.tested = {t: v for t, v in self.minutes.items() if self.start <= t < self.cut}
            out["beats_random_pct"] = share_below(sum(t["r"] for t in ts), self.bench.random_runs(ts, self.tested, self.market, RUNS))
        out["short_history"] = got["short_ema"]
        return out


def about(m: Market, code: Path) -> dict:
    rev = subprocess.run(["git", "-C", str(code), "rev-parse", "HEAD"], capture_output=True, text=True).stdout.strip()
    return {"market": m.market, "from_ms": m.start, "to_ms": m.cut, "candles": len(m.minutes), "code": rev, "engine": m.ir_eval.ENGINE_VERSION,
            "costs": "fees and slippage in, funding not counted"}


def save(path: Path, body: dict) -> None:
    RESULTS.mkdir(exist_ok=True)
    path.write_text(json.dumps(body, indent=1) + "\n", encoding="utf-8")
    print(f"written {path.name}")


def dev(market: str, code: Path, minutes_of=None) -> dict:
    t0 = time.time()
    m = Market(market, DATA_FROM, SEALED_FROM, minutes_of)
    out = {**about(m, code), "ways": {}}
    for way in WAYS:
        rows = {name: m.run(way, v, name == "base") for name, v in VERSIONS.items()}
        checks = passes(rows["base"], [rows[n] for n in NEIGHBOURS])
        out["ways"][way] = {"versions": rows, "checks": checks, "candidate": all(checks.values())}
        print(f"{market} {way} done, {time.time() - t0:.0f} s", flush=True)
    out["seconds"], out["peak_mb"] = round(time.time() - t0), resource.getrusage(resource.RUSAGE_SELF).ru_maxrss // 1024
    return out


def sealed(market: str, way: str, code: Path, minutes_of=None) -> dict:
    m = Market(market, SEALED_FROM, END, minutes_of)
    row = m.run(way, {}, True)
    ok = row["trades"] >= 15 and row["net_r"] > 0 and (row.get("beats_flip_pct") or 0) >= 80
    return {**about(m, code), "way": way, "result": row, "passed": ok}


def report() -> None:
    cols = ("trades", "win_pct", "gross_r", "cost_r", "net_r", "half_1_r", "half_2_r", "without_best_3_r", "beats_random_pct", "beats_flip_pct")
    print("| market | way | version | " + " | ".join(cols) + " |\n|" + "---|" * (3 + len(cols)))
    for market in MARKETS:
        path = RESULTS / f"dev_{market}.json"
        if not path.exists():
            print(f"| {market} | not run yet |")
            continue
        for way, w in json.loads(path.read_text(encoding="utf-8"))["ways"].items():
            for name, x in w["versions"].items():
                print(f"| {market} | {way} | {name} | " + " | ".join("" if x.get(c) is None else str(x[c]) for c in cols) + " |")
            print(f"| {market} | {way} | {'CANDIDATE' if w['candidate'] else 'failed: ' + ', '.join(k for k, v in w['checks'].items() if not v)} |")
    for path in sorted(RESULTS.glob("sealed_*.json")):
        x = json.loads(path.read_text(encoding="utf-8"))
        print(f"sealed {x['market']} {x['way']}: {'PASSED' if x['passed'] else 'FAILED'} {x['result']}")


def main() -> None:
    a = argparse.ArgumentParser()
    a.add_argument("--code", type=Path, default=HERE.parents[4])
    a.add_argument("what", choices=["dev", "sealed", "report"])
    a.add_argument("market", nargs="?", choices=MARKETS)
    a.add_argument("way", nargs="?", choices=WAYS)
    a = a.parse_args()
    if a.what == "report":
        return report()
    if not a.market or (a.what == "sealed" and not a.way):
        raise SystemExit("name the market (and the way, for sealed)")
    code = a.code.expanduser().resolve()
    sys.path.insert(0, str(code))
    path = RESULTS / (f"dev_{a.market}.json" if a.what == "dev" else f"sealed_{a.market}_{a.way}.json")
    if path.exists():
        raise SystemExit(f"{path.name} is there already: a run is made once")
    if a.what == "dev":
        return save(path, dev(a.market, code))
    before = RESULTS / f"dev_{a.market}.json"
    if not before.exists() or not json.loads(before.read_text(encoding="utf-8"))["ways"][a.way]["candidate"]:
        raise SystemExit("REFUSED: only a candidate of the development run is opened on the sealed months")
    save(path, sealed(a.market, a.way, code))


if __name__ == "__main__":
    main()
