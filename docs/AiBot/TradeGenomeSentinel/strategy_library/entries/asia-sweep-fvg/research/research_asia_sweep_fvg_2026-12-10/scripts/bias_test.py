"""PREREGISTRATION_4: bias-0.1 as filter / confirmation. Needs the repo root on sys.path (Sentinel code, read only)."""
import json
import sys
from datetime import UTC, datetime
from decimal import Decimal
from pathlib import Path

ROOT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(ROOT))
import load  # noqa: E402
from bots.tradegenome_sentinel import observer_mtf as om  # noqa: E402
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.facts.regime import REGIME_03, regime  # noqa: E402
from bots.tradegenome_sentinel.setups import stage_a_bias as B  # noqa: E402
from engine2 import Cfg2  # noqa: E402
from grid import control, data, run, stats  # noqa: E402

OUT = Path(__file__).resolve().parents[1] / "results"


def regimes(market: str) -> dict:
    raw = {}
    for p in sorted(load.ARCHIVE[market].rglob("*.json")):
        body = json.loads(p.read_text(encoding="utf-8")).get("response_body")
        for r in (json.loads(body).get("data") or []) if body else []:
            at = datetime.fromtimestamp(int(r["time"]) / 1000, UTC)
            raw[at] = Bar(Timeframe.M1, at, *(Decimal(str(r[k])) for k in ("open", "high", "low", "close")), None)
    ser = om.all_series(raw, max(raw))
    return {tf.label: [om.regime_row(x) for x in regime(ser[tf], REGIME_03)]
            for tf in (Timeframe.M15, Timeframe.M30, Timeframe.H1, Timeframe.H4)}


def biaser(reg):
    cache = {}

    def at(t_ms):
        if t_ms not in cache:
            cache[t_ms] = B.at(B.DEFAULT, reg, t_ms)["direction"]
        return cache[t_ms]
    return at


RULES = {"0.1": Cfg2(), "0.2": Cfg2(entry="middle", be=False),
         "cand1": Cfg2(box="C", entry="far", wait=3, min_x=0.0, rr=4.0, be=False),
         "cand2": Cfg2(box="C", fvg="shift", entry="far", wait=3, min_x=0.0, rr=4.0, be=False),
         "cand3": Cfg2(box="B", win=26, swing=3, entry="middle", wait=5, min_x=0.0, rr=4.0, be=False)}
WANT = {"buy": "long", "sell": "short"}


def gates(bias):
    return {"none": None,
            "filter": lambda side, t: bias(t) != WANT["sell" if side == "buy" else "buy"],
            "confirm": lambda side, t: bias(t) == WANT[side]}


def main():
    bias = {m: biaser(regimes(m)) for m in ("xau", "xag")}
    sets = {"dev": data("xau", "2026-02-19", "2026-06-24"), "oos": data("xau", "2026-06-24", "2026-11-11"),
            "all": data("xau", "2026-02-19", "2026-11-11"), "silver": data("xag", "2026-02-19", "2026-11-11")}
    rows = []
    for rn, c in RULES.items():
        for mode in ("none", "filter", "confirm"):
            r = {"rule": rn, "mode": mode}
            for k, (ss, ema) in sets.items():
                g = gates(bias["xag" if k == "silver" else "xau"])[mode]
                m = "xag" if k == "silver" else "xau"
                ts = [t for s in ss if (t := __import__("engine2").trade(s, c, *load.COSTS[m], ema=ema, gate=g))]
                r[k] = stats(ts)
                if k == "all":
                    r[k]["beats"] = control(m, ss, ts, c)
            d, o = r["dev"], r["oos"]
            r["pass"] = (d["net"] > 0 and d["pf"] >= 1.2 and o["net"] > 0 and o["pf"] >= 1.2 and o["n"] >= 20
                         and r["all"]["beats"] >= 90 and r["silver"]["net"] > 0)
            rows.append(r)
            print(f'{rn:6} {mode:8} dev {d["n"]:3} {d["net"]:+7.1f} pf {d["pf"]:4} | oos {o["n"]:3} {o["net"]:+7.1f} pf {o["pf"]:4} '
                  f'| all beats {r["all"]["beats"]:5} | silver {r["silver"]["n"]:3} {r["silver"]["net"]:+7.1f} | {"PASS" if r["pass"] else "fail"}')
    (OUT / "bias_test.json").write_text(json.dumps(rows, indent=1))


if __name__ == "__main__":
    main()
