"""PLAN.md: the live engine's book() over crude and natgas 1M (cache + live recorder), then the void rules."""
import glob
import json
import sys
from datetime import datetime, timezone, timedelta
from decimal import Decimal
from pathlib import Path

ROOT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(ROOT))
from bots.tradegenome_sentinel.alerts import ngfvg  # noqa: E402

LIVE = Path.home() / "sentinel" / "tradegenome" / "storage" / "bot-sentinel" / "instruments"
IST = timezone(timedelta(hours=5, minutes=30))
OUT = Path(__file__).resolve().parents[1] / "results"
END = int(datetime(2026, 12, 1, tzinfo=IST).timestamp() * 1000)


def minutes(key):
    d = {}
    for r in json.loads((LIVE / key / "cache" / f"{key}_usdt_1m.json").read_text())["rows"]:
        d[int(r["time"])] = tuple(Decimal(str(r[k])) for k in ("open", "high", "low", "close"))
    for f in sorted(glob.glob(str(LIVE / key / "live" / "1m" / "*.jsonl"))):
        for line in open(f):
            r = json.loads(line)
            d[int(r["t"])] = tuple(Decimal(r[k]) for k in ("o", "h", "l", "c"))
    return {t: v for t, v in sorted(d.items()) if t < END}


rows_out = []
for key in ("cl", "natgas"):
    eng = ngfvg.for_market(key)
    mins = minutes(key)
    rows, marks, b3, b15 = eng.structure(mins)
    sigs, times = eng.signals(rows, marks, b3, b15, 0)
    book = eng.book(rows, times, sigs, session=ngfvg.ALL_DAY, exclusive=False)
    tl = [t for t, *_ in rows] if isinstance(rows[0], (tuple, list)) else None
    idx = {int(r[0]): i for i, r in enumerate(rows)}
    if key == "cl":
        print("book keys:", sorted(book[-1].keys()))
        print("stages:", {s: sum(1 for x in book if x["stage"] == s) for s in {x["stage"] for x in book}})
    for x in book:
        if "entry" not in x or not x.get("fill_ms") or x["stage"] not in ("open", "closed"):
            continue
        s, e, st, tg = x["s"], float(x["entry"]), float(x["stop"]), float(x["target"])
        risk = abs(e - st)
        i0, i1 = idx.get(int(x["ready"])), idx.get(int(x["fill_ms"]))
        if i0 is None or i1 is None:
            continue
        away, tgt_first = 0.0, False
        for i in range(i0, i1):
            h, l = float(rows[i][2]), float(rows[i][3])
            fav = (h - e) if s == 1 else (e - l)
            away = max(away, fav / risk)
            if (h >= tg) if s == 1 else (l <= tg):
                tgt_first = True
        rows_out.append({"market": key, "side": s, "ready_ist": datetime.fromtimestamp(x["ready"] / 1000, IST).strftime("%Y-%m-%d %H:%M"),
                         "half": "A" if x["fill_ms"] < int(datetime(2026, 8, 1, tzinfo=IST).timestamp() * 1000) else "B",
                         "wait_min": (int(x["fill_ms"]) - int(x["ready"])) // 60000, "away_r": round(away, 2), "target_before_fill": tgt_first,
                         "closed": x["stage"] == "closed", "r": round(float(x.get("r_exact", x.get("r", 0)) or 0), 3) if x["stage"] == "closed" else None,
                         "session": x.get("session")})
(OUT / "fills.json").write_text(json.dumps(rows_out, indent=1))
print("fills", len(rows_out), {k: sum(1 for r in rows_out if r["market"] == k) for k in ("cl", "natgas")})
