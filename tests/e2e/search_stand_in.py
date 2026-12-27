"""Runs one queued search for tests/e2e/find_better_version.mjs: the real publiclab/search.py job (rounds, checks, exam,
progress, stop, finish through artisan) on made-up money instead of option prices. Throw-away database only.
  python3 tests/e2e/search_stand_in.py <search id> <plan file> <win|lose>"""
import math
import sys
import time
from datetime import date, timedelta
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2]))
from bots.tradegenome_sentinel.publiclab import search  # noqa: E402
from bots.tradegenome_sentinel.strategies import ir_eval  # noqa: E402

sid, plan_file, how = int(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
days = [d.isoformat() for i in range(210) if (d := date(2026, 6, 17) + timedelta(days=i)).weekday() < 5]
moves = {d: 40 + 90 * abs(math.sin(i * 1.7)) for i, d in enumerate(days)}


def money(ir: dict) -> tuple[float, float]:
    """What the rule makes on an average day, and how far its days swing."""
    pos = ir["position"]
    h, m = (ir["setup"][0].get("window") or {}).get("from", "09:20").split(":")
    loss = next((x["value"] for x in pos["exits"] if x["kind"] == "loss_inr"), 4000)
    bought = sum(1 for leg in pos["legs"] if leg["side"] == "buy")
    late = abs(int(h) * 60 + int(m) - 580) / 10  # best at 09:40
    if how == "lose":
        return -150 - 12 * late, 900 + loss / 5
    return 230 - 45 * late - 60 * abs(loss - 1500) / 500 + 30 * bought, (700 + loss / 4) * (0.7 if bought else 1)


def weeks(ir: dict, lo: int, hi: int) -> search.Held:
    """A trade begun on every day, each open for nine more; best sold near ₹30 and out 4 days before expiry."""
    out, pos = search.Held(), ir["position"]
    sold = float(pos["legs"][0]["strike"]["inr"])
    left = next((x["value"] for x in pos["exits"] if x["kind"] == "before_expiry_days"), 0)
    for i, d in enumerate(days):
        if lo <= search._ms(d) < hi:
            out[d] = 900 - 40 * abs(sold - 30) - 180 * abs(left - 4) + 2600 * math.sin(i * 0.9)
            out.at[d], out.expiry[d] = (i * 10, (i + 9) * 10 + 5), d[:8] + "28"
    return out


def price(irs, lo, hi, tell=None):
    if ir_eval.held_position(irs[0]):
        return [weeks(ir, lo, hi) for ir in irs]
    out = []
    for ir in irs:
        a, b = money(ir)
        out.append({d: a + b * math.sin(i * 2.3) for i, d in enumerate(days) if lo <= search._ms(d) < hi})
    for i in range(0, len(days), 30):
        if tell:
            tell(i / len(days), days[i], [dict(list(o.items())[:i + 1]) for o in out])
        time.sleep(0.05 if len(irs) > 1 else 0.9)  # the version itself, alone: slow enough to be seen
    return out


search.result_of = lambda plan, progress=None, stopped=None, **kw: {
    **search.Search(plan, price, moves, tell=progress.put, stopped=stopped).go(), "engine": ir_eval.ENGINE_VERSION}
print(search.artisan("start", str(sid)))
print(search.child({"id": sid, "plan_file": str(plan_file)}, folder=plan_file.parent, send=lambda text: print("NOTE", text)))
