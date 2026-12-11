"""1M candles for the Asia sweep FVG study, read-only from the repo's CoinDCX day archives (PREREGISTRATION.md).
Market hours only (OANDA style): no Fri 17:00 -> Sun 18:00 NY weekend, no 17:00-18:00 NY daily break."""
from __future__ import annotations

import json
from datetime import UTC, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

NY = ZoneInfo("America/New_York")
REPO = Path(__file__).resolve().parents[5]
ARCHIVE = {"xau": REPO / "storage/bot-sentinel/archive/1", "xag": REPO / "storage/bot-sentinel/instruments/xag/archive/1"}
# fee per fill, slippage per stop/market fill, SL buffer (= instrument/profile.py fee_rate, primary_slippage)
COSTS = {"xau": (0.0001, 0.10, 0.10), "xag": (0.000118, 0.01, 0.01)}
# periods (instrument/profile.py), NY session dates (the evening the Asia session starts)
PERIODS = {
    "xau": {"development": ("2026-02-19", "2026-06-24"), "validation": ("2026-06-24", "2026-08-17"),
            "holdout": ("2026-08-17", "2026-11-11")},
    "xag": {"development": ("2026-02-19", "2026-08-01"), "sealed": ("2026-08-01", "2026-11-11")},
}


def market_open(t_ms: int) -> bool:
    d = datetime.fromtimestamp(t_ms / 1000, NY)
    wd, hm = d.weekday(), d.hour * 60 + d.minute
    if 17 * 60 <= hm < 18 * 60:
        return False
    if wd == 5 or (wd == 4 and hm >= 17 * 60) or (wd == 6 and hm < 18 * 60):
        return False
    return True


def minutes(market: str) -> list[tuple[int, float, float, float, float]]:
    rows: dict[int, tuple] = {}
    for p in sorted(ARCHIVE[market].rglob("*.json")):
        body = json.loads(p.read_text(encoding="utf-8")).get("response_body")
        if not body:
            continue
        for r in json.loads(body).get("data") or []:
            t = int(r["time"])
            rows[t] = (t, float(r["open"]), float(r["high"]), float(r["low"]), float(r["close"]))
    return [rows[t] for t in sorted(rows) if market_open(t)]


if __name__ == "__main__":
    for m in ("xau", "xag"):
        b = minutes(m)
        print(m, len(b), datetime.fromtimestamp(b[0][0] / 1000, UTC), datetime.fromtimestamp(b[-1][0] / 1000, UTC))
