"""Order blocks and supply / demand zones side by side: the runs fixed in ../README.md (read it first; change nothing here after a result). Same method,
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
    "size_smaller": {"swing": 3, "move_atr": 1.5},
    "size_bigger": {"swing": 8, "move_atr": 3},
    "stop_1_5atr": {"min_atr": 1.5},
    "tf_30m": {"tf": "30m"},
    "target_3r": {"r": 3},
}


def rule(market: str, way: str, tf: str = "15m", swing: int = 5, min_atr: float = 1, move_atr: float = 2, r: float = 2) -> dict:
    zone, what = way.split(".")
    return {"ir_version": 1, "vocabulary_version": 1, "key": f"zn-{zone}-{what}", "name": f"Zone {zone} {what}", "market": market, "tf": tf,
            "tz": "Europe/London", "days": ["mon", "tue", "wed", "thu", "fri"], "max_trades_per_day": 3, "side": "both", "direction_from": "s",
            "setup": [{"id": "s", "block": "zone", "window": {"from": "00:00", "to": "23:59"},
                       "params": {"tf": tf, "what": what, "zone": zone, "touches": 3, "height_atr": 0.5, "move_atr": move_atr, "swing": swing}}],
            "entry": {"block": "order", "params": {"type": "close"}},
            "stop": {"block": "stop", "params": {"at": "line", "offset_pts": 0, "min_atr": min_atr}},
            "target": {"block": "target", "params": {"kind": "r", "r": r}}, "manage": [], "exit": []}


study.RESULTS = HERE.parent / "results"
study.WAYS = tuple(f"{zone}.{what}" for zone in ("order_block", "supply_demand") for what in ("bounce", "retest", "sweep", "break"))
study.NEIGHBOURS, study.VERSIONS = NEIGHBOURS, {"base": {}, **NEIGHBOURS}
study.rule = rule

if __name__ == "__main__":
    study.main()
