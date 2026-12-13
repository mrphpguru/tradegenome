"""Face-offs and the session watch (doc 111 §3.1, owner 13 Dec 2026: "Finish 13 14")."""
import json
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.publiclab import faceoff as fo
from bots.tradegenome_sentinel.publiclab import guard, publish
from bots.tradegenome_sentinel.publiclab import sessions as se

CFG = publish.config()
IST = timezone(timedelta(hours=5, minutes=30))
DAY = publish.DAY_MS


def ms(*a):
    return int(datetime(*a, tzinfo=IST).timestamp() * 1000)


def strategy(tmp, sid, mk, trades, since=ms(2026, 11, 1), venue="coindcx", session=None):
    publish._write(tmp, f"strategy/{sid}__{mk}.json", {"id": sid, "name": sid.upper(), "market": {"key": mk, "name": {"xau": "Gold", "cl": "Crude oil"}.get(mk, mk), "venue": venue},
                                                       "paper": {"since_ms": since, "trades": trades}, "session": session, "tag": {}})


def t(exit_ms, r, res=None):
    return {"entry_ms": exit_ms - 3600_000, "exit_ms": exit_ms, "side": "long", "r": r, "result": res or ("win" if r > 0 else "loss")}


def test_first_period_pairs_one_per_market_and_is_final_a_day_after(tmp_path):
    strategy(tmp_path, "a", "xau", [t(ms(2026, 12, 1), 1)] * 5 + [t(ms(2026, 12, 20), 2.0)])
    strategy(tmp_path, "b", "xau", [t(ms(2026, 12, 2), 1)] * 3 + [t(ms(2026, 12, 21), -1.0)])
    strategy(tmp_path, "c", "xau", [t(ms(2026, 12, 2), 1)])
    strategy(tmp_path, "d", "cl", [t(ms(2026, 12, 2), 1)])
    strategy(tmp_path, "n", "nifty", [t(ms(2026, 12, 2), 1)] * 9, venue="nse")
    publish._write(tmp_path, "index.json", {"strategies": [{"id": x, "market": m} for x, m in
                                                           [("a", "xau"), ("b", "xau"), ("c", "xau"), ("d", "cl"), ("n", "nifty")]]})
    fo.run(out=tmp_path, cfg=CFG, now_ms=ms(2026, 12, 13, 18))
    d = json.loads((tmp_path / "faceoff/2026-12-15.json").read_text())
    assert d["title"] == "15 to 31 December" and d["picks_close_ms"] == d["from_ms"] == ms(2026, 12, 15)
    assert d["to_ms"] == ms(2027, 1, 1) - 1000 and d["final"] is False
    assert [(p["id"], p["a"]["key"], p["b"]["key"]) for p in d["pairs"]] == [("gold-1", "a__xau", "b__xau")], "one pair, CoinDCX only"
    assert d["pairs"][0]["result"]["winner"] is None and "kind" not in d
    fo.run(out=tmp_path, cfg=CFG, now_ms=ms(2027, 1, 2, 1))
    d = json.loads((tmp_path / "faceoff/2026-12-15.json").read_text())
    r = d["pairs"][0]["result"]
    assert d["final"] and (r["a_r"], r["a_n"], r["b_r"], r["b_n"], r["winner"]) == (2.0, 1, -1.0, 1, "a")
    assert json.loads((tmp_path / "faceoff/index.json").read_text())["current"] == "2027-01-01"
    assert guard.check(d, CFG) == []


def test_tie_rule_and_month_titles():
    a = {"net_r": 1.004, "losses": 2}
    assert fo.decide(a, {"net_r": 1.0, "losses": 3}) == "a" and fo.decide(a, {"net_r": 1.0, "losses": 2}) == "tie"
    assert fo.period("2027-01-01")["title"] == "January 2027"
    assert "2027-01-01" in fo.due_periods(ms(2026, 12, 26)) and "2027-01-01" not in fo.due_periods(ms(2026, 12, 20))


def test_session_watch_last_sessions_after_the_lag_with_box_and_trades(tmp_path):
    sess = {"tz": "Europe/London", "start": "06:00", "end": "16:00", "days": [0, 1, 2, 3, 4]}
    day = datetime(2026, 12, 9, tzinfo=timezone.utc)  # Wed
    start = int((day + timedelta(hours=6)).timestamp() * 1000)
    strategy(tmp_path, "asia-box-breakout", "xau", [t(start + 7200_000, 1.5)], session=sess)
    publish._write(tmp_path, "index.json", {"strategies": [{"id": "asia-box-breakout", "market": "xau"}]})
    bars = lambda lo, hi: [[m, "100", "101" if m < start else "102", "99", "100"] for m in range(lo, hi, 60_000)]
    now = int((day + timedelta(days=2, hours=1)).timestamp() * 1000)  # Fri 01:00 UTC: Wed's session is past the 1-day lag
    r = se.run(out=tmp_path, cfg=CFG, now_ms=now, get_bars=bars)
    assert r["written"] and all("asia-box-breakout__xau__" in w for w in r["written"])
    d = json.loads((tmp_path / "sessions/asia-box-breakout__xau__2026-12-09.json").read_text())
    assert d["kind"] == "session" and d["v"] == 1 and d["start_ms"] == start and d["bars"][0][0] == start - 6 * 3600_000
    assert all(isinstance(d["story"][k], list) for k in ("path", "touches", "candles", "series", "checks", "facts"))
    assert d["outcome"]["traded"] and d["outcome"]["entry_ms"] == start + 3600_000 and d["session_name"] == "London session"
    assert [ln["points"][0][1] for ln in d["story"]["lines"]] == [101.0, 99.0]
    assert [x["step"] for x in d["story"]["steps"]][:2] == ["Session opens", "Box complete"] or d["story"]["steps"][0]["n"] == 1
    assert "2026-12-10" not in " ".join(r["written"]), "Thursday's session ended less than a day ago"
    rows = se.listing(tmp_path, "asia-box-breakout__xau")
    assert rows[0]["date"] == "2026-12-09" and rows[0]["traded"] is True
