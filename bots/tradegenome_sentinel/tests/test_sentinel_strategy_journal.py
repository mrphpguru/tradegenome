"""Strategy bookkeeping (strategies/journal.py, owner 9 Dec 2026): the weekly snapshot, the week-by-week row and the
dated timeline from the registry, the library entry, LEARNINGS.md and the reviews."""
from bots.tradegenome_sentinel.strategies import journal, tracker

FULL = {"strategy": {"version": "0.6"}, "settings": {"ok": True},
        "paper": {"stats": {"trades": 124, "win_pct": 58.06, "net_usd": 63.01, "pf": 1.24, "sd_pts": 1},
                  "since_live": {"trades": 89, "net_usd": 38.01}, "by_month": {"2026-12": {"trades": 22}}},
        "baseline": {"stats": {"trades": 494, "net_usd": 165.78}},
        "by_condition": {"bias": {"paper": {"with": {"trades": 24, "net_usd": 28.34}, "against": {"trades": 14, "net_usd": 9.02}}},
                         "broken": {"error": "x"}},
        "sessions": {"rows": [{"label": "Asia", "paper": {"trades": 50}, "flag": None}]},
        "real": {"gap": {"signals": 124, "taken": 15, "avg_result_gap_pts": -1.83}, "by_how": {}, "trades": 93, "linked": 15},
        "missed": {"by_reason": {"left": {"setups": 16}}}, "health": {"level": "watch", "checks": [{"text": "ok"}]}}


def test_snapshot_keeps_what_is_compared_and_the_week_row(tmp_path):
    s = journal.compact(FULL)
    assert s["paper"] == {"trades": 124, "win_pct": 58.06, "net_usd": 63.01, "pf": 1.24} and "broken" not in s["conditions"]
    journal.save("ema5-snapback", "xau", s, "2026-12-09", tmp_path)
    journal.save("ema5-snapback", "xau", {**s, "paper": {**s["paper"], "trades": 140}}, "2026-12-14", tmp_path)
    snaps = journal.snapshots("ema5-snapback", "xau", tmp_path)
    assert [x["day"] for x in snaps] == ["2026-12-09", "2026-12-14"]
    row = journal.week_row(snaps[0])
    assert row["paper"] == [124, 58.06, 63.01, 1.24] and row["bias"] == {"with": [24, 28.34], "against": [14, 9.02]}
    assert row["taken"] == [15, 124, -1.83] and row["health"] == "watch"
    v = journal.view(tracker.find("ema5-snapback"), "xau", tmp_path)
    assert v["snapshots"] == 2 and v["weeks"][0]["day"] == "2026-12-14", "newest week first"


def test_timeline_is_dated_newest_first_from_what_exists():
    t = journal.timeline(tracker.find("ema5-snapback"), "xau")
    kinds = {x["kind"] for x in t}
    assert {"version", "lesson", "review"} <= kinds
    days = [x["day"] for x in t if x.get("day")]
    assert days == sorted(days, reverse=True)
    reviews = [x for x in t if x["kind"] == "review"]
    assert reviews[0]["day"] == "2026-12-09" and "REVIEW_2026-12-09.md" in {x["path"] for x in reviews}  # more than one review a day
    assert any(x["kind"] == "lesson" and "Bias engine" in x["text"] for x in t), "multi-line lessons are joined"
