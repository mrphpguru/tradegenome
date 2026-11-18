"""Daily paper record of rule N (doc 59): FVG after CHoCH, first touch from 23:00 to 05:30 IST, natural gas and crude. Run after the 06:00 archive. Reads the database only, places no orders, needs no numpy.
Recomputes from the start date each time, so a missed day fills itself in. Usage: paper_night.py | paper_night.py --check (proves the code against the known results to 4 Nov, writes nothing).
"""
from __future__ import annotations

import gc
import json
import sys
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir())))
import guard  # noqa: E402

from bots.tradegenome_sentinel.alerts import ngfvg  # noqa: E402

START = int(datetime(2026, 11, 6, tzinfo=UTC).timestamp() * 1000)
CHECK_CUT = int(datetime(2026, 11, 5, tzinfo=UTC).timestamp() * 1000)
SESSION = "23:00-05:30"
LABELS = {"natgas": ("Natural gas", 8768), "cl": ("Crude", 8774)}
RESULTS = HERE.parent / "results" / "paper_night.json"
BACKUP = next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir()) / "storage" / "bot-sentinel" / "natgas_paper" / "night.json"
EXPECTED = {"natgas": (49, 30, 8.8), "cl": (64, 41, 15.8)}


def reason(x: dict) -> str:
    stage = x["stage"]
    if stage in ("none", "waiting"):
        return "No valid FVG."
    if stage in ("setup", "cancelled"):
        return "Price did not come back before the cancel."
    if stage == "dead":
        return f"Stop would be {x['ticks']} ticks, under {ngfvg.MIN_STOP}." if x.get("small_stop") else f"Reached the limit at {ngfvg.ist(x['touch_ms'])}, outside 23:00 to 05:30."
    if stage == "skipped":
        return "An earlier trade was still open."
    return "Taken."


def book(eng, minutes, since: int) -> list[dict]:
    rows, marks, b3, b15 = eng.structure(minutes)
    sigs, times = eng.signals(rows, marks, b3, b15, since)
    return eng.book(rows, times, sigs, "A", SESSION)


def summary(rows: list[dict]) -> dict:
    done = [x for x in rows if x["stage"] == "closed"]
    return {"signals": len(rows), "trades": len(done), "open": sum(x["stage"] == "open" for x in rows), "won": sum(x["r"] > 0 for x in done), "net_r": round(sum(x["r_exact"] for x in done), 2), "usdt": round(sum(x["usdt"] for x in done), 2)}


def check() -> None:
    guard.start()
    ok = True
    for key, eng in ngfvg.MARKETS.items():
        minutes = {t: v for t, v in eng.history_minutes().items() if t < CHECK_CUT}
        s = summary(book(eng, minutes, 0))
        got = (s["trades"], s["won"], round(s["net_r"], 1))
        print(key, s, "expected", EXPECTED[key], flush=True)
        ok = ok and got == EXPECTED[key]
        del minutes
        gc.collect()
    print("CHECK OK" if ok else "CHECK FAILED", "peak MB", round(guard.peak_mb()))
    sys.exit(0 if ok else 1)


def main() -> None:
    if "--check" in sys.argv:
        check()
    guard.start()
    doc = {"built_utc": datetime.now(UTC).isoformat(), "start_day": "2026-11-06", "session": SESSION, "markets": {}}
    for key, eng in ngfvg.MARKETS.items():
        minutes = eng.history_minutes()
        rows = book(eng, minutes, START)
        out = []
        for x in rows:
            row = {"day": datetime.fromtimestamp((x["at"] - 1) / 1000, UTC).date().isoformat(), "signal": ngfvg.ist(x["at"]), "side": x["side"], "stage": x["stage"], "reason": reason(x)}
            if "entry" in x:
                row.update(gap=[x["low"], x["high"]], gap_ticks=x["gap"], entry=x["entry"], stop=x["stop"], target=x["target"], stop_ticks=x["ticks"], candle_ms=x["candle"])
            if "fill_ms" in x:
                row.update(fill=ngfvg.ist(x["fill_ms"]), fill_ms=x["fill_ms"])
            if x["stage"] == "closed":
                row.update(exit=ngfvg.ist(x["exit_ms"]), exit_ms=x["exit_ms"], exit_kind=x["exit_kind"], r=x["r"], usdt=x["usdt"])
            out.append(row)
        doc["markets"][key] = {"label": LABELS[key][0], "port": LABELS[key][1], "qty": eng.qty, "dp": eng.dp, "data_to": max(minutes) // 1000, "summary": summary(rows), "rows": out}
        print(datetime.now(UTC).isoformat(), key, doc["markets"][key]["summary"], flush=True)
        del minutes, rows
        gc.collect()
    text = json.dumps(doc, indent=1)
    BACKUP.parent.mkdir(parents=True, exist_ok=True)
    for path in (RESULTS, BACKUP):
        tmp = path.with_suffix(".tmp")
        tmp.write_text(text, encoding="utf-8", newline="\n")
        tmp.replace(path)


if __name__ == "__main__":
    main()
