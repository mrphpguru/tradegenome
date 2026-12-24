"""Level ways side by side: the runs fixed in ../README.md (read it first; change nothing here after a result). Same method,
controls and pass line as the trend line study: its run.py is loaded and only the rule, the ways and the versions differ.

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

BASE = ("lvl:prev_day", "session:asia")
NEIGHBOURS = {
    "day_only": {"items": ("lvl:prev_day",)},
    "more_levels": {"items": (*BASE, "lvl:prev_week", "session:london")},
    "tf_30m": {"tf": "30m"},
    "target_3r": {"r": 3},
    "stop_line": {"stop": "line"},
}


def rule(market: str, way: str, tf: str = "15m", items: tuple = BASE, r: float = 2, stop: str = "swing") -> dict:
    return {"ir_version": 1, "vocabulary_version": 1, "key": f"lv-{way}", "name": f"Level {way}", "market": market, "tf": tf,
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "level", "window": {"from": "00:00", "to": "23:59"},
                       "params": {"tf": tf, "what": way, "items": list(items), "confirm": "first"}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": stop, "offset_pts": 0, "min_atr": 1}},
            "target": {"block": "target", "params": {"kind": "r", "r": r}}, "manage": [], "exit": []}


study.RESULTS = HERE.parent / "results"
study.WAYS = ("break", "retest", "sweep", "bounce")
study.NEIGHBOURS, study.VERSIONS = NEIGHBOURS, {"base": {}, **NEIGHBOURS}
study.rule = rule

if __name__ == "__main__":
    study.main()
