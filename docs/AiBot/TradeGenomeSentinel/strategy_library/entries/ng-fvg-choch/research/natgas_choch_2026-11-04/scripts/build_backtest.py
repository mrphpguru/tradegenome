"""Backtest of natural gas rules A and B (doc 58) on all stored data, every session, with chart data for each signal. Read-only, no orders. All of it is seen data, so it can only describe.
Usage: build_backtest.py coindcx | build_backtest.py dukascopy
coindcx reads sentinel_raw_candles. dukascopy reads storage/external-data/dukascopy/gascmdusd/raw and is a CFD, not our market: its own file, never mixed. Its candles are the bid and ask middle, so its spread is not charged.
"""
from __future__ import annotations

import json
import lzma
import struct
import sys
from bisect import bisect_left
from datetime import UTC, date, datetime
from decimal import Decimal
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import build_days as B  # noqa: E402
import paper_daily as P  # noqa: E402

DAY = P.DAY
HOUR = 3_600_000
OUT = HERE.parent / "results" / "backtest"
RAW = P.REPO / "storage" / "external-data" / "dukascopy" / "gascmdusd" / "raw"
NOTES = {
    "coindcx": "CoinDCX B-NATGAS_USDT, our market. Fees and 1 tick of stop slippage charged, funding not.",
    "crude": "CoinDCX B-CL_USDT, our market. Same rule in crude's own ticks. Fees and 1 tick of stop slippage charged, funding not. This data never shaped the rule.",
    "dukascopy": "Dukascopy GAS.CMD/USD CFD, not our market. Bid and ask middle, so spread is not charged. Contract changes can jump, and many minutes are missing. Rough check only.",
}


def dukascopy_minutes() -> dict:
    out = {}
    files = {}
    for p in sorted(RAW.rglob("*.bi5")):
        files.setdefault(date(int(p.parts[-3]), int(p.parts[-2]), int(p.name[:2])), {})[p.name[3:6]] = p
    for d, sides in sorted(files.items()):
        if len(sides) != 2:
            continue
        base = int(datetime(d.year, d.month, d.day, tzinfo=UTC).timestamp() * 1000)
        bid, ask = (list(struct.iter_unpack(">5if", lzma.decompress(sides[s].read_bytes()))) for s in ("BID", "ASK"))
        for b, a in zip(bid, ask):
            if b[0] != a[0] or (b[5] <= 0 and a[5] <= 0):
                continue
            # records: seconds, open, close, low, high (price x 10,000), volume
            mid = [round((b[i] + a[i]) / 2 / 10_000, 3) for i in (1, 4, 3, 2)]
            out[base + b[0] * 1000] = tuple(Decimal(str(x)) for x in mid)
    return out


def load(source: str):
    if source == "coindcx":
        minutes, marks, _, b3, b15, _, _ = B.load()
        return minutes, [m for m in marks if m["label"] == "CHoCH"], b3, b15
    from bots.tradegenome_sentinel.alerts import ngfvg

    rows, marks, b3, b15 = ngfvg.structure(dukascopy_minutes())
    return rows, [{**m, "label": "CHoCH"} for m in marks], b3, b15


def engine_rows(eng, rows, times, sigs, rule, session):
    """The live engine's book in the shape of paper_daily's rows, for the page. Crude: paper_daily is natural gas only."""
    from bots.tradegenome_sentinel.alerts import ngfvg

    out = []
    for x in eng.book(rows, times, sigs, rule, session):
        day = datetime.fromtimestamp((x["at"] - 1) / 1000, UTC).date().isoformat()
        row = {"day": day, "signal": ngfvg.ist(x["at"]), "at": x["at"] // 1000, "t_ms": x["t"], "side": x["side"], "broke": x["broke"], "level": x["level"], "status": "no trade"}
        stage = x["stage"]
        if "entry" in x:
            row.update(gap=[x["low"], x["high"]], gap_ticks=x["gap"], fvg_candle=ngfvg.ist(x["candle"]), candle_ms=x["candle"], ready=ngfvg.ist(x["ready"]), entry=x["entry"])
        if stage in ("none", "waiting"):
            row["reason"] = "No valid FVG."
        elif stage in ("cancelled", "setup"):
            row["reason"] = "Price did not come back before the cancel."
        elif stage == "dead":
            row["reason"] = f"Stop would be {x['ticks']} ticks, under 5." if x.get("small_stop") else f"Reached the limit at {ngfvg.ist(x['touch_ms'])}, outside {session}."
        elif stage == "skipped":
            row["reason"] = "An earlier trade was still open."
        elif stage in ("open", "closed"):
            row.update(fill=ngfvg.ist(x["fill_ms"]), fill_ms=x["fill_ms"], stop=x["stop"], target=x["target"], stop_ticks=x["ticks"], reason="Taken.", status=stage)
            if stage == "closed":
                row.update(exit=ngfvg.ist(x["exit_ms"]), exit_ms=x["exit_ms"], exit_day=datetime.fromtimestamp(x["exit_ms"] / 1000, UTC).date().isoformat(), exit_kind=x["exit_kind"], px=x["px"], r=x["r"], usdt=x["usdt"], mark_r=round(x["r_exact"], 4))
        out.append(row)
    return out


def main():
    guard.start()
    source = sys.argv[1]
    eng = None
    if source == "crude":
        from bots.tradegenome_sentinel.alerts import ngfvg

        eng = ngfvg.CRUDE
        minutes, raw_marks, b3, b15 = eng.structure(eng.history_minutes())
        marks = raw_marks
        sigs, times = eng.signals(minutes, marks, b3, b15, 0)
    else:
        minutes, marks, b3, b15 = load(source)
        sigs, times = P.signals(minutes, marks, b3, b15, 0)
    rules = {}
    last_exit = {}
    for name, test in P.RULES.items():
        rules[name] = {}
        for session in P.SESSIONS:
            rows = engine_rows(eng, minutes, times, sigs, name, session) if eng else P.record(minutes, times, sigs, test, session)
            done = [x for x in rows if x["status"] == "closed"]
            for x in done:
                last_exit[x["day"]] = max(last_exit.get(x["day"], 0), x["exit_ms"])
            rules[name][session] = {"summary": P.summary(rows), "rows": rows}
            print(source, name, session, rules[name][session]["summary"], flush=True)
    folder = OUT / source
    folder.mkdir(parents=True, exist_ok=True)
    (OUT / ".gitignore").write_text("*\n", encoding="utf-8", newline="\n")
    k3, k15 = sorted(b3), sorted(b15)
    days = sorted({x["day"] for book in rules.values() for b in book.values() for x in b["rows"]})
    for day in days:
        a = int(datetime.fromisoformat(day).replace(tzinfo=UTC).timestamp() * 1000)
        end = max(a + DAY + 2 * HOUR, last_exit.get(day, 0) + 2 * HOUR)
        m15 = [[k // 1000, *b15[k]] for k in k15[bisect_left(k15, a - 2 * DAY):bisect_left(k15, end)]]
        m3 = [[k // 1000, *b3[k]] for k in k3[bisect_left(k3, a - 8 * HOUR):bisect_left(k3, end)]]
        (folder / f"{day}.json").write_text(json.dumps({"m15": m15, "m3": m3}, separators=(",", ":")), encoding="utf-8", newline="\n")
    doc = {"source": source, "note": NOTES[source], "built_utc": datetime.now(UTC).isoformat(), "data_from": times[0] // 1000, "data_to": times[-1] // 1000, "main_session": P.MAIN_SESSION, "rules": rules}
    (OUT / f"{source}.json").write_text(json.dumps(doc, separators=(",", ":")), encoding="utf-8", newline="\n")
    print(source, "days", len(days), "minutes", len(times), "peak MB", round(guard.peak_mb()), flush=True)


if __name__ == "__main__":
    main()
