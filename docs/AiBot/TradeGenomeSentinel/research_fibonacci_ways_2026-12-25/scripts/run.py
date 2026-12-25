"""Fibonacci pullbacks and their targets side by side: the runs fixed in ../README.md (read it first; change nothing here after a
result). Same method, controls and pass line as the trend line study: its run.py is loaded and only the rule, the ways and the
versions differ.

    python run.py --code <checkout with .env> dev <market>
    python run.py --code <checkout with .env> sealed <market> <way>
    python run.py report
"""
from __future__ import annotations

import importlib.util
from pathlib import Path

HERE = Path(__file__).resolve().parent
_spec = importlib.util.spec_from_file_location("trend_line_ways_run", HERE.parents[1] / "research_trend_line_ways_2026-12-24" / "scripts" / "run.py")
study = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(study)

NEIGHBOURS = {
    "part_38_50": {"part": "38_50"},
    "part_62_79": {"part": "62_79"},
    "swing_3": {"swing": 3},
    "swing_8": {"swing": 8},
    "stop_1_5atr": {"min_atr": 1.5},
}


def rule(market: str, way: str, tf: str = "15m", swing: int = 5, min_atr: float = 1, part: str = "50_62") -> dict:
    what, target = way.split(".")
    return {"ir_version": 1, "vocabulary_version": 1, "key": f"fb-{what}-{target}", "name": f"Fibonacci {what} {target}", "market": market, "tf": tf,
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "zone", "window": {"from": "00:00", "to": "23:59"},
                       "params": {"tf": tf, "what": what, "zone": "fib", "part": part, "swing": swing}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": "line", "offset_pts": 0, "min_atr": min_atr}},
            "target": {"block": "target", "params": {"kind": "r", "r": 2} if target == "2r" else {"kind": target}}, "manage": [], "exit": []}


study.RESULTS = HERE.parent / "results"
study.WAYS = (*(f"{what}.{target}" for what in ("bounce", "sweep") for target in ("2r", "move_end", "move_127", "move_162")), "retest.2r", "break.2r")
study.NEIGHBOURS, study.VERSIONS = NEIGHBOURS, {"base": {}, **NEIGHBOURS}
study.rule = rule

if __name__ == "__main__":
    study.main()
