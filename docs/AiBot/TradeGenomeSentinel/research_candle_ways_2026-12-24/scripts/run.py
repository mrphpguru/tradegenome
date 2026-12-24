"""Candle shapes side by side: the runs fixed in ../README.md (read it first; change nothing here after a result). Same method,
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

NEIGHBOURS = {
    "anywhere": {"where": "anywhere"},
    "at_level": {"where": "level"},
    "tall_1atr": {"min_atr": 1},
    "tf_30m": {"tf": "30m"},
    "target_3r": {"r": 3},
}


def rule(market: str, way: str, tf: str = "15m", where: str = "swing", min_atr: float = 0, r: float = 2) -> dict:
    params = {"tf": tf, "what": way, "where": where, "swing": 5, "min_atr": min_atr}
    if where == "level":
        params["items"] = ["lvl:prev_day", "session:asia"]
    return {"ir_version": 1, "vocabulary_version": 1, "key": f"cs-{way}", "name": f"Candle {way}", "market": market, "tf": tf,
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "candle_shape", "window": {"from": "00:00", "to": "23:59"}, "params": params}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": "swing", "offset_pts": 0, "min_atr": 1}},
            "target": {"block": "target", "params": {"kind": "r", "r": r}}, "manage": [], "exit": []}


study.RESULTS = HERE.parent / "results"
study.WAYS = ("engulfing", "rejection", "strong", "inside_break")
study.NEIGHBOURS, study.VERSIONS = NEIGHBOURS, {"base": {}, **NEIGHBOURS}
study.rule = rule

if __name__ == "__main__":
    study.main()
