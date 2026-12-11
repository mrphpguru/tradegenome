"""Asia sweep FVG 5M 1.0 (alerts/asiafvg.py, doc 112): parity with the research engine on the archived gold minutes
(research_asia_sweep_fvg_2026-12-10, PREREGISTRATION_10: 48 trades / +21.95R), candles, one synthetic session's stages,
the messages and the story."""
from __future__ import annotations

import json
import sys
from datetime import date, datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.alerts import asiafvg  # noqa: E402

ROOT = Path(__file__).resolve().parents[3]
ARCHIVE = ROOT / "storage" / "bot-sentinel" / "archive" / "1"
BASELINE = ROOT / "bots" / "tradegenome_sentinel" / "strategies" / "baselines" / "asia-sweep-fvg_1.0_xau.json"
NY = ZoneInfo("America/New_York")
M1, M5 = 60_000, 300_000
D = date(2026, 12, 7)  # a Monday, New York winter time


def ny(h: int, m: int = 0, days: int = 0) -> int:
    return int(datetime(2026, 12, 7, h, m, tzinfo=NY).timestamp() * 1000) + days * 86_400_000


def synthetic() -> list[tuple]:
    """Box 100-110 (13-17 NY), flat 105 until 20:00, then: swing low 103.5, sweep to 112, shift close 103.2, FVG 107-109,
    fill 108, +1R, target 100."""
    bars = [(t, 105.0, 110.0 if i == 3 else 106.0, 100.0 if i == 5 else 104.0, 105.0) for i, t in enumerate(range(ny(13), ny(17), M5))]
    bars += [(t, 105.0, 105.0, 105.0, 105.0) for t in range(ny(18), ny(20), M5)]
    path = [(105, 106, 104, 105.5), (105.5, 106.5, 104.5, 106), (106, 108, 103.5, 107), (107, 109, 106, 108.5), (108.5, 112, 108, 110),
            (110, 111, 109, 109.5), (109.5, 109, 103, 103.2), (103.2, 107, 104, 106), (106, 108.5, 105.5, 107.5), (107.5, 108, 103.9, 104.5),
            (104.5, 104, 99.9, 100.5)]
    bars += [(ny(20) + i * M5, *map(float, p)) for i, p in enumerate(path)]
    return bars


def test_one_session_sweep_shift_fvg_fill_be_target():
    x = asiafvg.day(synthetic(), D)
    assert x["stage"] == "closed" and x["side"] == "short" and (x["hi"], x["lo"]) == (110.0, 100.0)
    assert x["ext"] == 112.0 and x["swing"] == 103.5 and x["fvg"] == (107.0, 109.0) and x["entry"] == 108.0
    assert x["stop"] == pytest.approx(112.1) and x["target"] == 100.0 and x["be_ms"] == ny(20, 45)
    assert x["exit_kind"] == "tp" and x["exit_ms"] == ny(20, 50)
    assert x["r"] == pytest.approx(round((8 - 0.0001 * 208) / 4.1, 3))
    assert asiafvg.trade(x)["status"] == "win"


def test_stages_before_the_fill():
    b = synthetic()
    assert asiafvg.day(b[:30], D)["stage"] == "forming"  # box not closed
    w = [x for x in b if x[0] < ny(20, 40)]  # FVG known, limit not filled yet
    y = asiafvg.day(w, D)
    assert y["stage"] == "box" and y["pending"]["side"] == "sell" and y["pending"]["entry"] == 108.0
    assert y["pending"]["valid_to"] == ny(20, 40) + 25 * M1
    assert "LIMIT READY" in asiafvg.limit_text("GOLD", y["pending"])


def test_candles_drop_the_unfinished_bucket_and_closed_hours():
    t0 = ny(19, 0)
    mins = {t0 + i * M1: (1, 2, 0.5, 1.5) for i in range(7)}  # 19:00-19:06: one full 5M candle + 2 minutes
    mins[ny(17, 10)] = (9, 9, 9, 9)  # the daily break: never read
    c = asiafvg.candles(mins)
    assert c == [(t0, 1.0, 2.0, 0.5, 1.5)]


def test_messages_and_story_name_every_step():
    b = synthetic()
    x = asiafvg.day(b, D)
    assert "SELL" in asiafvg.ready_text("GOLD", x) or "IN THE TRADE" in asiafvg.ready_text("GOLD", x)
    assert "move SL" in asiafvg.be_text("GOLD", x)
    assert "Target hit" in asiafvg.result_text("GOLD", x, asiafvg.score([asiafvg.trade(x)]))
    st = asiafvg._story(b, x)
    kinds = {c["kind"] for c in st["candles"]}
    assert kinds == {"sweep", "shift", "fvg"} and any(lv["label"].startswith("1R") for lv in st["levels"])
    assert [p["price"] for p in st["path"]] == [pytest.approx(112.1), pytest.approx(x["be_px"])]


def archive_minutes(first: date, last: date) -> dict:
    out = {}
    d = first
    while d <= last:
        p = ARCHIVE / f"{d:%Y}" / f"{d:%m}" / f"{d:%Y-%m-%d}.json"
        if p.exists():
            for r in json.loads(json.loads(p.read_text(encoding="utf-8"))["response_body"]).get("data") or []:
                out[int(r["time"])] = (float(r["open"]), float(r["high"]), float(r["low"]), float(r["close"]))
        d += timedelta(days=1)
    return out


@pytest.mark.skipif(not ARCHIVE.exists(), reason="gold archive not in this checkout")
def test_parity_with_the_research_trades_sep_to_nov():
    """The research's trades (the baseline, built by the same engine and matched trade for trade to research engine2 on
    11 Dec: 48 / +21.95R) for the sessions 1 Sep .. 30 Nov, re-found on the archive files."""
    mins = archive_minutes(date(2026, 8, 30), date(2026, 12, 2))
    got = asiafvg.past(mins, since_ms=int(datetime(2026, 9, 1, tzinfo=NY).timestamp() * 1000))["setups"]
    got = [(s["key"], s["side"], s["r"]) for s in got if s["key"] < "asiafvg|2026-12-01"]
    want = {(f"asiafvg|{datetime.fromtimestamp(t['entry_ms'] / 1000, NY).date()}", t["side"], t["r"]) for t in json.loads(BASELINE.read_text())["trades"]}
    assert len(got) >= 8 and set(got) <= want, set(got) - want  # entries fall before midnight NY: entry date = session date
