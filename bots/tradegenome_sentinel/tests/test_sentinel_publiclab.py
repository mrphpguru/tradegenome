"""The public strategy lab's publisher (doc 111): education only, the SEBI 30-day lag for Indian markets, nothing of
the owner's money, and files that match contracts/public_lab.schema.json."""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import guard, publish

REPO = Path(__file__).resolve().parents[3]
CFG = publish.config()
DAY = publish.DAY_MS
NOW = 1_797_000_000_000


def reg(engine="ema5", market="xau", **kw):
    return {"strategies": [{"id": "s1", "engine": engine, "name": "Test rule", "version": "1.0", "timeframe": "3M",
                            "idea": "Price returns to the EMA after a gap.", "rules": [{"step": "1", "text": "Wait for a gap."}],
                            "evidence": [{"period": "Development", "result": "+3R", "note": "best of several"}],
                            "markets": {market: {"status": "live", "since": "2026-11-01", "baseline": "b.json"}}, **kw}]}


def trade(entry, exit_, status="win", **kw):
    return {"entry_ms": entry, "exit_ms": exit_, "side": "short", "entry": "100", "stop": "101", "target": "98",
            "exit": "98", "status": status, "net_pts": "2" if status == "win" else "-1", "risk_pts": "1",
            "net_usd": "12.5", "skipped": False, **kw}


def answers(rows):
    return lambda sid, m: {"out": {"baseline": {"stats": {"trades": 10, "wins": 6, "win_pct": 60, "net_pts": 5,
                                                           "worst_streak": 2, "net_usd": 987654}}},
                           "raw": {"rows": rows}}


def story(*a, **k):
    return {"frame": {"from_ms": NOW - 40 * DAY, "to_ms": NOW - 39 * DAY}, "steps": [{"phase": "entered", "ms": NOW - 40 * DAY + 600_000}],
            "facts": [{"name": "Best", "value": "+1.1R"}], "notes": ["owner note"], "position": {"qty": 3}}


def bars(conn, pair, lo, hi):
    return [[t, "100", "101", "99", "100.5"] for t in range(lo - lo % 60_000, hi, 60_000)]


def build(tmp_path, rows, market="xau", **kw):
    return publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers(rows), get_story=story,
                         get_bars=bars, registry=reg(market=market, **kw))


def test_coindcx_paper_trades_show_one_day_late_and_only_when_closed(tmp_path):
    rows = [trade(NOW - 3 * DAY, NOW - 2 * DAY), trade(NOW - 10 * 3600_000, NOW - 9 * 3600_000),
            trade(NOW - 5 * DAY, None, status="open"), trade(NOW - 4 * DAY, NOW - 4 * DAY + 60_000, skipped=True)]
    r = build(tmp_path, rows)
    assert r["written"] == ["s1__xau"] and r["refused"] == []
    d = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert [t["entry_ms"] for t in d["paper"]["trades"]] == [NOW - 3 * DAY], "yesterday's trade and the open one wait"
    assert d["paper"]["shown_until_ms"] == NOW - DAY and d["tag"]["lag_days"] == 1 and d["tag"]["rule_link"] is None
    assert d["paper"]["stats"] == {"trades": 1, "wins": 1, "win_pct": 100.0, "net_r": 2.0, "avg_r": 2.0,
                                   "worst_losing_streak": 0, "fees_included": True}


def test_nifty_waits_30_days_and_links_the_sebi_circular(tmp_path):
    rows = [trade(NOW - 40 * DAY, NOW - 40 * DAY + 3600_000), trade(NOW - 20 * DAY, NOW - 20 * DAY + 3600_000)]
    build(tmp_path, rows, market="nifty")
    d = json.loads((tmp_path / "strategy/s1__nifty.json").read_text())
    assert [t["entry_ms"] for t in d["paper"]["trades"]] == [NOW - 40 * DAY], "20 days old is still too fresh (SEBI)"
    assert d["tag"]["lag_days"] == 30 and "SEBI" in d["tag"]["label"] and d["tag"]["rule_link"].startswith("https://www.sebi.gov.in/")
    rp = json.loads((tmp_path / d["paper"]["trades"][0]["replay"]).read_text())
    assert max(b[0] for b in rp["bars"]) < NOW - 30 * DAY, "no replay bar is fresher than the lag"


def test_nothing_of_the_owners_money_is_published(tmp_path):
    build(tmp_path, [trade(NOW - 3 * DAY, NOW - 2 * DAY)])
    for p in tmp_path.rglob("*.json"):
        text = p.read_text()
        for k in ('"net_usd"', '"qty"', '"notes"', '"position"', '"wallet"', "owner note", "987654"):
            assert k not in text, f"{k} in {p.name}"


def test_replay_story_uses_public_words_and_pauses_at_the_entry(tmp_path):
    build(tmp_path, [trade(NOW - 40 * DAY + 600_000, NOW - 40 * DAY + 3600_000)])
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    assert rp["story"]["facts"] == [{"name": "Furthest in favour", "value": "+1.1R"}]
    assert rp["pause_ms"] == NOW - 40 * DAY + 600_000 and rp["bars"][0][0] <= rp["pause_ms"]


def test_advice_words_stop_a_strategy_from_being_published(tmp_path):
    r = build(tmp_path, [trade(NOW - 3 * DAY, NOW - 2 * DAY)], idea="The best setup, you should buy now.")
    assert r["written"] == [] and r["refused"][0]["id"] == "s1"
    assert not (tmp_path / "strategy/s1__xau.json").exists()


def test_guard_finds_words_and_private_fields_but_not_the_disclaimer():
    assert guard.check({"a": CFG["disclaimer"], "tag": {"label": CFG["lag_label"]["nse"]}}, CFG) == []
    bad = guard.check({"idea": "Guaranteed profit", "x": [{"qty": 1}]}, CFG)
    assert any("Guaranteed" in b for b in bad) and any("qty" in b for b in bad)
    assert guard.check({"idea": "A safety stop"}, CFG) == [], "whole words only"


def test_option_strategies_stay_off_the_public_site(tmp_path):
    r = build(tmp_path, [trade(NOW - 40 * DAY, NOW - 39 * DAY)], market="nifty", engine="rsi5232")
    assert r["written"] == []


def test_files_carry_every_field_the_contract_requires(tmp_path):
    """No JSON-schema library in the venvs: the contract's required fields and kinds are checked directly."""
    schema = json.loads((REPO / "contracts/public_lab.schema.json").read_text())
    required = {v["properties"]["kind"]["const"]: v["required"] for v in schema["oneOf"]}
    tag_req = schema["$defs"]["tag"]["required"]
    build(tmp_path, [trade(NOW - 40 * DAY + 600_000, NOW - 40 * DAY + 3600_000)])
    kinds = set()
    for p in tmp_path.rglob("*.json"):
        d = json.loads(p.read_text())
        kinds.add(d["kind"])
        assert set(required[d["kind"]]) <= set(d), (p.name, set(required[d["kind"]]) - set(d))
        assert d["v"] == 4
        for t in [d.get("tag")] + [s.get("tag") for s in d.get("strategies", [])]:
            if t is not None:
                assert set(tag_req) <= set(t)
    assert kinds == {"index", "strategy", "replay"}


def test_lags_and_links_come_from_the_one_config():
    assert CFG["lag_days"] == {"nse": 30, "mcx": 30, "coindcx": 1}
    assert CFG["rule_link"].startswith("https://www.sebi.gov.in/legal/circulars/may-2026/")


def test_v2_verdict_curve_other_markets_versions_and_next_session(tmp_path):
    rows = [trade(NOW - 3 * DAY, NOW - 2 * DAY)]
    bt = [{"exit_ms": NOW - 50 * DAY + i * DAY, "status": "win" if i % 2 else "loss", "net_pts": "2" if i % 2 else "-1",
           "risk_pts": "1"} for i in range(6)] + [{"exit_ms": NOW - 1000, "status": "win", "net_pts": "9", "risk_pts": "1"}]
    reg_ = reg(history=[{"version": "1.0", "date": "2026-12-01", "change": "first"}])
    reg_["strategies"][0]["markets"]["xau"]["public"] = {"random_beaten_pct": 99, "session": {"tz": "America/New_York", "start": "20:00", "end": "24:00", "days": [0, 1, 2, 3, 4, 5, 6]}}
    reg_["strategies"][0]["markets"]["xag"] = {"status": "live", "baseline": "b2.json"}
    reg_["strategies"][0]["markets"]["cl"] = {"status": "failed"}

    def ans(sid, mk):
        base = {"stats": {"trades": 6, "wins": 3, "net_pts": 3 if mk == "xau" else -4}}
        return {"out": {"baseline": base, "backtest_trades": bt if mk == "xau" else bt[:1]}, "raw": {"rows": rows}}
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=ans, get_story=story, get_bars=bars, registry=reg_)
    d = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert d["equity_curve"]["unit"] == "R" and d["equity_curve"]["points"][-1][1] == 3.0, "the fresh backtest trade waits for the lag"
    assert d["backtest"]["net_r"] == 3.0 and d["random_beaten_pct"] == 99.0
    assert d["verdict"]["code"] == "only_in", "held up here, lost on silver"
    assert {o["market"]: o["status"] for o in d["other_markets"]} == {"xag": "live", "cl": "failed"}
    assert d["versions"] == [{"version": "1.0", "date": "2026-12-01", "change": "first", "current": True}]
    assert d["next_session_ms"] > NOW and d["next_session_ms"] - NOW <= DAY
    i = json.loads((tmp_path / "index.json").read_text())
    assert i["v"] == 4 and {s["market"] for s in i["strategies"]} == {"xau", "xag"}
    silver = json.loads((tmp_path / "strategy/s1__xag.json").read_text())
    assert silver["verdict"]["code"] == "did_not_hold_up" or silver["verdict"]["code"] == "lost_in_test"


def test_verdict_words_are_past_facts_only():
    for code, words in publish.VERDICT_WORDS.items():
        assert guard.check({"w": words}, CFG) == [], code
    assert publish.verdict(None, None, None, {}, [])["code"] == "mixed"
    assert publish.verdict(2.0, None, None, {}, [])["code"] == "gained_in_test"
    assert publish.verdict(2.0, None, 99, {}, [])["code"] == "held_up"
    assert publish.verdict(2.0, None, 60, {}, [])["code"] == "did_not_hold_up"
    assert publish.verdict(-1, None, 99, {"verdict": "mixed"}, [])["code"] == "mixed"


def test_v3_every_backtest_trade_is_listed_and_the_newest_get_replays(tmp_path):
    bt = [{"entry_ms": NOW - (90 - i) * DAY, "exit_ms": NOW - (90 - i) * DAY + 3600_000, "side": "long", "entry": "100",
           "stop": "99", "target": "102", "exit": "102", "status": "win", "net_pts": "2", "risk_pts": "1"} for i in range(70)]
    bt.append({**bt[-1], "entry_ms": NOW - 3600_000, "exit_ms": NOW - 1000})  # inside the lag: not listed

    def ans(sid, mk):
        return {"out": {"baseline": {"stats": {"trades": 71}}, "backtest_trades": bt}, "raw": {"rows": []}}
    def story_at(market, engine, entry_ms):
        return {"frame": {"from_ms": entry_ms - 3600_000, "to_ms": entry_ms + 7200_000}, "tf_ms": 180_000,
                "steps": [{"phase": "entered", "ms": entry_ms}]}
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=ans, get_story=story_at, get_bars=bars, registry=reg())
    d = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert len(d["backtest_trades"]) == 70 and d["backtest_trades"][0]["entry"] == "100"
    with_replay = [t for t in d["backtest_trades"] if t["replay"]]
    assert len(with_replay) == CFG["max_backtest_replays"] and with_replay[-1] == d["backtest_trades"][-1]
    rp = json.loads((tmp_path / with_replay[0]["replay"]).read_text())
    assert rp["v"] == 4 and rp["tf_ms"] == 180_000


def test_a_replay_is_built_once_and_reused_until_the_version_changes(tmp_path):
    calls = []

    def story_at(market, engine, entry_ms):
        calls.append(entry_ms)
        return {"frame": {"from_ms": entry_ms - 3600_000, "to_ms": entry_ms + 7200_000}, "tf_ms": 180_000,
                "steps": [{"phase": "entered", "ms": entry_ms}]}
    rows = [trade(NOW - 40 * DAY, NOW - 40 * DAY + 3600_000)]
    run = lambda r: publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers(rows),  # noqa: E731
                                  get_story=story_at, get_bars=bars, registry=r)
    run(reg())
    run(reg())
    assert len(calls) == 1, "the second build reads the kept file, no story call to the viewer"
    d = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert d["paper"]["trades"][0]["replay"]
    run(reg(version="2.0"))
    assert len(calls) == 2, "a new rule version builds its replays again"


def test_a_long_trade_replay_reaches_the_exit_and_keeps_the_first_step(tmp_path):
    """11 Dec 2026: Asia box replays ended ~4 h before the exit (cut at frame start + 600 min), so Play ran past the
    candles. Now the end is the exit (+15 min) and a too-long window is trimmed from the start, never past the first step."""
    e = NOW - 40 * DAY
    x = e + 30 * 3600_000  # a 30-hour trade, longer than max_replay_minutes

    def long_story(market, engine, entry_ms):
        return {"frame": {"from_ms": e - 6 * 3600_000, "to_ms": x}, "tf_ms": 900_000,
                "steps": [{"phase": "forming", "ms": e - 2 * 3600_000}, {"phase": "entered", "ms": e}]}
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers([trade(e, x)]), get_story=long_story,
                  get_bars=bars, registry=reg())
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    first, last = rp["bars"][0][0], rp["bars"][-1][0]
    assert last >= x, "the exit candle is inside"
    assert first <= e - 2 * 3600_000 - 3600_000 + 60_000, "an hour before the first numbered step is inside"
    assert rp["format"] == publish.REPLAY_FORMAT


def test_the_story_frame_starts_and_ends_inside_the_published_bars(tmp_path):
    """Owner 11 Dec 2026: the trade page opened on an empty chart: the story frame began hours before the first bar."""
    e = NOW - 40 * DAY

    def early(market, engine, entry_ms):
        return {"frame": {"from_ms": e - 20 * 3600_000, "to_ms": e + 3600_000}, "steps": [{"phase": "entered", "ms": e}]}
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers([trade(e, e + 1800_000)]), get_story=early,
                  get_bars=bars, registry=reg())
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    assert rp["story"]["frame"]["from_ms"] >= rp["bars"][0][0] + publish.LEAD_MS, "two hours of candles before the story starts"
    assert rp["story"]["frame"]["to_ms"] <= rp["bars"][-1][0] + 60_000


def test_v4_each_replay_carries_the_trade_card(tmp_path):
    """Owner 12 Dec 2026: when the story ends, people want the complete details of the trade."""
    e = NOW - 40 * DAY
    x = e + 3 * 3600_000
    t = trade(e, x, status="win", ses="London", exit_kind=None)
    t.update({"side": "long", "entry": "100", "stop": "98", "target": None, "exit": "103", "net_pts": "3", "risk_pts": "2"})

    def st(market, engine, entry_ms):
        return {"frame": {"from_ms": e - 3600_000, "to_ms": x}, "tf_ms": 900_000,
                "steps": [{"phase": "entered", "ms": e}, {"phase": "ended", "ms": x, "text": "time exit at 20:30 IST: +1.50R"}],
                "levels": [{"kind": "sl", "price": 98, "tip": "1.5 ATR inside the box"}]}

    def bars_(conn, pair, lo, hi):
        return [[m, "100", "104" if e <= m < x else "100.5", "99" if e <= m < x else "99.5", "101"] for m in range(lo - lo % 60_000, hi, 60_000)]
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers([t]), get_story=st, get_bars=bars_,
                  registry=reg(), get_bias=lambda pair, trades, conn: {e: {"relation": "with"}})
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    c = rp["summary"]
    assert c["side"] == "long" and c["result"] == "win" and c["r"] == 1.5 and c["net_pts"] == 3.0
    assert c["entry"] == {"ms": e, "price": "100"} and c["stop"] == {"price": "98", "words": "1.5 ATR inside the box"}
    assert c["target"] is None and c["exit"]["reason"] == "time" and "time exit" in c["exit"]["words"]
    assert c["held_ms"] == 3 * 3600_000 and c["best_r"] == 2.0 and c["worst_r"] == -0.5
    assert c["session"] == "London" and c["weekday"] and c["bias"] == "with the higher-timeframe trend"
    assert c["strategy"]["trades"] == 10 and set(c) >= {"rank", "fees_pts"}
    assert guard.check(rp, CFG) == []
