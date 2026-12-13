"""The public strategy lab's publisher (doc 111): education only, the SEBI 30-day lag for Indian markets, nothing of
the owner's money, and files that match contracts/public_lab.schema.json."""
from __future__ import annotations

import json
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.publiclab import guard, publish

REPO = Path(__file__).resolve().parents[3]
CFG = publish.config()
DAY = publish.DAY_MS
NOW = 1_797_000_000_000


SHEET = {"id": "s1", "version": "1.0", "rules": [{"part": p, "title": p.title(), "text": f"The {p} of the test rule."}
                                                for p in publish.NEEDED_PARTS]}


@pytest.fixture(autouse=True)
def _sheet(tmp_path_factory, monkeypatch):
    d = tmp_path_factory.mktemp("rules")
    (d / "s1.json").write_text(json.dumps(SHEET), encoding="utf-8")
    monkeypatch.setattr(publish, "RULES", d)
    return d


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
        assert d["v"] == publish.V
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
    assert d["versions"] == [{"version": "1.0", "date": "2026-12-01", "change": "first", "current": True, "credit": None}]
    assert d["next_session_ms"] > NOW and d["next_session_ms"] - NOW <= DAY
    i = json.loads((tmp_path / "index.json").read_text())
    assert i["v"] == publish.V and {s["market"] for s in i["strategies"]} == {"xau", "xag"}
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
    assert rp["v"] == publish.V and rp["tf_ms"] == 180_000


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
    (publish.RULES / "s1.json").write_text(json.dumps({**SHEET, "version": "2.0"}), encoding="utf-8")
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


def test_v5_rule_sheet_in_full_or_not_published(tmp_path, _sheet):
    """Owner 12 Dec 2026: "entry exit risk target etc must be in details". Every needed part, for this version."""
    build(tmp_path, [])
    doc = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert [r["part"] for r in doc["rules"]] == list(publish.NEEDED_PARTS)
    assert all(r["title"] and r["text"] for r in doc["rules"])
    (_sheet / "s1.json").write_text(json.dumps({**SHEET, "rules": SHEET["rules"][:-1]}), encoding="utf-8")
    res = build(tmp_path / "b", [])
    assert res["written"] == [] and "costs" in res["refused"][0]["why"][0]
    (_sheet / "s1.json").write_text(json.dumps({**SHEET, "version": "0.9"}), encoding="utf-8")
    assert "version" in build(tmp_path / "c", [])["refused"][0]["why"][0]


def test_v5_rule_sheet_fills_each_markets_own_numbers(_sheet):
    sheet = {**SHEET, "values": {"xau": {"gap": "1.00"}, "xag": {"gap": "0.03"}}}
    sheet["rules"] = [dict(r, text="Gap more than {gap}.") if r["part"] == "setup" else r for r in SHEET["rules"]]
    (_sheet / "s1.json").write_text(json.dumps(sheet), encoding="utf-8")
    st = reg()["strategies"][0]
    setup = lambda m: next(r["text"] for r in publish.rule_sheet(st, m)[0] if r["part"] == "setup")
    assert setup("xau") == "Gap more than 1.00." and setup("xag") == "Gap more than 0.03."
    assert publish.rule_sheet(st, "cl")[0] is None


def test_every_published_strategy_has_a_full_rule_sheet():
    """The real sheets in publiclab/rules: one per public strategy, its current version, every needed part, no
    advice words, and every market's numbers filled."""
    from bots.tradegenome_sentinel.strategies import tracker
    for st in tracker.registry()["strategies"]:
        if st.get("engine") in publish.NO_PUBLIC_ENGINES:
            continue
        for mk, ms in st["markets"].items():
            if not ms.get("baseline"):
                continue
            rules, why = publish.rule_sheet(st, mk, folder=Path(publish.__file__).parent / "rules")
            assert rules, f"{st['id']} {mk}: {why}"
            assert guard.check({"rules": rules}, CFG) == [], st["id"]


def test_v5_what_if_one_lakh_compounds_r_after_costs():
    ts = [{"entry_ms": i, "exit_ms": NOW - (10 - i) * DAY, "r": r} for i, r in enumerate([1.0, -1.0, 2.0], start=1)]
    wi, per = publish.what_if(ts)
    one = next(c for c in wi["choices"] if c["risk_pct"] == 1.0)
    assert one["end"] == round(100_000 * 1.01 * 0.99 * 1.02)
    assert per[1] == {"before": 100_000, "after": 101_000, "change": 1_000} and per[2]["change"] == -1_010
    assert one["max_drawdown_pct"] == 1.0 and wi["label"] == "past test, not a forecast" and wi["start"] == 100_000
    assert publish.what_if([]) == (None, {})


def test_v5_trades_and_the_trade_card_carry_the_what_if(tmp_path):
    e = NOW - 40 * DAY
    build(tmp_path, [trade(e, e + 600_000)])
    doc = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    assert doc["paper"]["what_if"]["choices"][1]["end"] == 102_000  # +2R at 1 %
    assert doc["paper"]["trades"][0]["what_if_1"] == {"before": 100_000, "after": 102_000, "change": 2_000}
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    assert rp["v"] == publish.V and rp["summary"]["what_if_1"]["change"] == 2_000 and guard.check(doc, CFG) == []


def test_v5_watching_on_paper_when_no_backtest_yet():
    assert publish.verdict(None, None, None, {}, [], paper_trades=3)["code"] == "watching"
    assert publish.verdict(None, None, None, {}, [])["code"] == "mixed"


def _gallery_fixture(tmp_path):
    """A published strategy with one trailing win and one stop-out, each with its replay."""
    from bots.tradegenome_sentinel.publiclab import gallery  # noqa: F401
    e1, e2 = NOW - 50 * DAY, NOW - 45 * DAY
    bars_ = lambda e: [[e - 3600_000 + i * 60_000, "1", "1", "1", "1"] for i in range(400)]
    win = {"entry_ms": e1, "exit_ms": e1 + 3 * 3600_000, "result": "win", "r": 2.2, "replay": "replay/s1__xau__1.json"}
    loss = {"entry_ms": e2, "exit_ms": e2 + 600_000, "result": "loss", "r": -1.05, "replay": "replay/s1__xau__2.json"}
    rw = {"tf_ms": 900_000, "bars": bars_(e1), "summary": {"exit": {"reason": "trail"}},
          "story": {"steps": [{"ms": e1 - 900_000, "phase": "pending", "text": "the 15M close broke the flat line"},
                              {"ms": e1, "phase": "entered", "text": "entry 100, SL 98"},
                              {"ms": e1 + 3600_000, "phase": "entered", "sl": "100.1", "text": "+1R reached: SL to entry + 1"},
                              {"ms": e1 + 3 * 3600_000, "phase": "ended", "text": "trailing SL hit at 104: +2.20R"}]}}
    rl = {"tf_ms": 900_000, "bars": bars_(e2), "summary": {"exit": {"reason": "stop"}},
          "story": {"steps": [{"ms": e2, "phase": "entered", "text": "entry 100"},
                              {"ms": e2 + 600_000, "phase": "ended", "text": "SL hit at 98: -1.05R"}]}}
    for name, d in (("replay/s1__xau__1.json", rw), ("replay/s1__xau__2.json", rl)):
        publish._write(tmp_path, name, d)
    publish._write(tmp_path, "strategy/s1__xau.json", {"version": "1.0", "backtest_trades": [win, loss]})
    publish._write(tmp_path, "index.json", {"strategies": [{"id": "s1", "market": "xau"}]})
    return e1, e2


def test_v6_gallery_pictures_each_rule_part_from_real_trades(tmp_path):
    """Owner 12 Dec 2026: "put some real image as gallery to understand the rule"."""
    from bots.tradegenome_sentinel.publiclab import gallery
    e1, e2 = _gallery_fixture(tmp_path)
    seen = []

    def cap(jobs):
        seen.extend(jobs)
        for j in jobs:
            Path(j["path"]).parent.mkdir(parents=True, exist_ok=True)
            Path(j["path"]).write_bytes(b"RIFF")
        return [{"path": j["path"], "ok": True} for j in jobs]
    r = gallery.run(out=tmp_path, cfg=CFG, cap=cap)
    assert r["done"] == ["s1__xau"] and r["failed"] == []
    items = publish.gallery_items(tmp_path, "s1__xau", "1.0")
    assert [i["part"] for i in items] == ["setup", "entry", "management", "exit", "stop"]
    assert items[0]["at_ms"] == e1 - 900_000 and items[1]["at_ms"] == e1 + 3 * 900_000
    assert items[-1]["result"] == "loss" and items[-1]["entry_ms"] == e2 and items[-1]["caption"].startswith("Stop loss: SL hit at 98")
    assert all(i["caption"].endswith(".") and i["w"] == 800 for i in items)
    assert len(seen) == 10 and all("?shot=1&at=" in j["url"] and ("theme=light" in j["url"] or "theme=dark" in j["url"]) for j in seen)
    assert guard.check({"g": items}, CFG) == []
    assert gallery.run(out=tmp_path, cfg=CFG, cap=cap)["kept"] == ["s1__xau"], "once per version"
    assert publish.gallery_items(tmp_path, "s1__xau", "2.0") == [], "a new version needs new pictures"


def test_v6_a_failed_capture_writes_no_manifest(tmp_path):
    from bots.tradegenome_sentinel.publiclab import gallery
    _gallery_fixture(tmp_path)
    r = gallery.run(out=tmp_path, cfg=CFG, cap=lambda jobs: [{"path": j["path"], "ok": False, "error": "timeout"} for j in jobs])
    assert r["failed"] and not (tmp_path / "gallery/s1__xau/gallery.json").exists()


def test_a_box_setup_is_shown_whole(tmp_path):
    """The Asia box picture showed only the box low: the replay opened 2 h before the setup, not at the box start."""
    e = NOW - 40 * DAY
    box0 = e - 9 * 3600_000

    def st(market, engine, entry_ms):
        return {"frame": {"from_ms": e - 3 * 3600_000, "to_ms": e + 3600_000}, "tf_ms": 900_000,
                "lines": [{"kind": "box", "points": [[box0, 101], [e - 3 * 3600_000, 101]]}],
                "steps": [{"phase": "pending", "ms": e - 3 * 3600_000}, {"phase": "entered", "ms": e}]}
    publish.build(now_ms=NOW, out=tmp_path, cfg=CFG, conn=object(), answers=answers([trade(e, e + 600_000)]), get_story=st,
                  get_bars=bars, registry=reg())
    rp = json.loads(next((tmp_path / "replay").glob("*.json")).read_text())
    assert rp["story"]["frame"]["from_ms"] == box0 and rp["bars"][0][0] <= box0 - publish.LEAD_MS


def test_v7_gallery_items_carry_their_rule_text_and_the_win_loss_pair():
    rules = [{"part": "entry", "text": "Sell at the open."}, {"part": "exit", "text": "At the stop or the target."},
             {"part": "stop", "text": "Above the high."}]
    items = [{"part": "entry", "result": "win"}, {"part": "target", "result": "win"}, {"part": "stop", "result": "loss"}]
    got = publish.with_rule_text(items, rules)
    assert [g["rule_text"] for g in got] == ["Sell at the open.", "At the stop or the target.", "Above the high."]
    assert [g["pair"] for g in got] == [None, "win", "loss"]


def test_v7_covers_print_name_badge_numbers_and_stay_until_the_text_changes(tmp_path):
    from bots.tradegenome_sentinel.publiclab import covers
    _gallery_fixture(tmp_path)
    doc = json.loads((tmp_path / "strategy/s1__xau.json").read_text())
    doc.update({"name": "Test rule", "market": {"name": "Gold"}, "verdict": {"code": "held_up"},
                "backtest": {"trades": 124, "net_r": 48.8}})
    publish._write(tmp_path, "strategy/s1__xau.json", doc)
    publish._write(tmp_path, "gallery/s1__xau/gallery.json", {"version": "1.0", "items": [
        {"part": "entry", "light": "gallery/s1__xau/2-light.webp", "dark": "gallery/s1__xau/2-dark.webp"}]})
    for n in ("2-light", "2-dark"):
        (tmp_path / f"gallery/s1__xau/{n}.webp").write_bytes(b"RIFF")
    pages = []

    def cap(jobs):
        for j in jobs:
            pages.append(j)
            Path(j["path"]).parent.mkdir(parents=True, exist_ok=True)
            Path(j["path"]).write_bytes(b"x")
        return [{"path": j["path"], "ok": True} for j in jobs]
    assert covers.covers(out=tmp_path, cfg=CFG, cap=cap)["done"] == ["s1__xau"]
    assert {(j["w"], j["h"]) for j in pages} == {(1200, 630), (480, 270)}
    crowd = next(j for j in pages if j["path"].endswith("-crowd.jpg"))
    assert "I beat the crowd" in crowd["html"] and "Test rule" in crowd["html"] and "Can you?" in crowd["html"]
    assert "48.8" not in crowd["html"] and "Held up" not in crowd["html"], "the card must not give the result away" and pages[0]["path"].endswith("cover/s1__xau.jpg")
    assert "✅ Held up in our test" in pages[0]["html"] and "124 trades · net +48.8 R after fees" in pages[0]["html"]
    assert "education only" in pages[0]["html"]
    assert publish.cover_of(tmp_path, "s1__xau")["og"] == "cover/s1__xau.jpg"
    assert publish.cover_of(tmp_path, "s1__xau")["crowd"] == "cover/s1__xau-crowd.jpg"
    assert covers.covers(out=tmp_path, cfg=CFG, cap=cap)["kept"] == ["s1__xau"]


def test_v7_weekly_post_counts_this_weeks_tests_in_plain_words(tmp_path):
    from bots.tradegenome_sentinel.publiclab import covers
    day = lambda ms: __import__("datetime").datetime.fromtimestamp(ms / 1000).strftime("%Y-%m-%d")
    docs = {"a": ("held_up", day(NOW - 2 * DAY)), "b": ("did_not_hold_up", day(NOW - 3 * DAY)), "c": ("held_up", day(NOW - 30 * DAY))}
    for sid, (code, d) in docs.items():
        publish._write(tmp_path, f"strategy/{sid}__xau.json", {"name": sid.upper(), "market": {"name": "Gold"}, "verdict": {"code": code},
                                                               "backtest": {"trades": 10, "net_r": 2.0}, "versions": [{"date": d, "current": True}]})
    publish._write(tmp_path, "index.json", {"strategies": [{"id": s, "market": "xau"} for s in docs]})
    r = covers.weekly(now_ms=NOW, out=tmp_path, cfg=CFG, cap=lambda jobs: [])
    post = json.loads((tmp_path / f"weekly/{r['week']}.json").read_text())
    assert r["tested"] == 2 and r["held_up"] == 1 and post["words"].startswith("This week in the TradeGenome Lab: 2 tested, 1 held up")
    assert "not advice" in post["words"] and guard.check(post, CFG) == []


def test_index_cards_carry_the_market_name(tmp_path):
    build(tmp_path, [])
    i = json.loads((tmp_path / "index.json").read_text())
    assert i["strategies"][0]["market_name"] == "Gold"


def test_every_verdict_has_short_badge_words():
    for code in publish.VERDICT_WORDS:
        v = publish.verdict(None, None, None, {"verdict": code}, [])
        assert v["short"] and len(v["short"]) <= 30 and guard.check(v, CFG) == []


def _bt(i, side, r, exit_kind):
    ms = 1_765_000_000_000 + i * 3_600_000 * 7  # spread across sessions
    return {"entry_ms": ms, "exit_ms": ms + 600_000, "side": side, "r": r, "net_pts": None, "result": "win" if r > 0 else "loss",
            "exit_kind": exit_kind, "exit": None, "stop": None, "target": None}


def test_why_splits_the_result_by_side_session_exit_and_time_with_sample_sizes():
    from bots.tradegenome_sentinel.publiclab import why
    ts = [_bt(i, "long", 2.0, "target") for i in range(6)] + [_bt(i + 6, "short", -1.0, "stop") for i in range(4)]
    w = why.where_from(ts, "xau", 99.5, [{"market": "xag", "name": "Silver", "net": -3.0}])
    assert w["unit"] == "R" and w["trades"] == 10 and w["net"] == 8.0
    by = {g["id"]: g for g in w["groups"]}
    assert [(r["label"], r["trades"], r["net"], r["small"]) for r in by["side"]["rows"]] == [("Long", 6, 12.0, False), ("Short", 4, -4.0, True)]
    assert {r["label"]: r["trades"] for r in by["exit"]["rows"]} == {"Target reached": 6, "Stop hit": 4}
    assert sum(r["trades"] for r in by["session"]["rows"]) == 10
    assert [r["trades"] for r in by["time"]["rows"]] == [5, 5]
    assert w["top"]["net"] == 10.0 and w["top"]["rest_net"] == -2.0
    assert "gained +8.0 R after fees" in w["text"] and "Silver" in w["text"] and "99.5 %" in w["text"]
    assert guard.check(w, publish.config()) == []


def test_why_is_left_out_below_five_trades_and_reads_points_without_r():
    from bots.tradegenome_sentinel.publiclab import why
    assert why.where_from([_bt(i, "long", 1.0, "target") for i in range(4)], "xau") is None
    ts = [{**_bt(i, "long", 1.0, "time"), "r": None, "net_pts": -5.0, "result": "loss"} for i in range(6)]
    w = why.where_from(ts, "nifty")
    assert w["unit"] == "pts" and w["net"] == -30.0 and "lost" in w["text"] and "The 5 largest losses" in w["text"]


def test_risk_box_stop_size_fees_stop_hits_losing_run_and_the_deepest_drop():
    from bots.tradegenome_sentinel.publiclab import risk

    def t(i, r, result, kind, exit_):
        return {"entry_ms": i, "exit_ms": i + 1, "side": "long", "entry": "100", "stop": "98", "exit": exit_, "r": r,
                "net_pts": (float(exit_) - 100) - 0.2, "result": result, "exit_kind": kind}
    ts = [t(1, 2.0, "win", "target", "104"), t(2, -1.1, "loss", "stop", "98"), t(3, -1.1, "loss", "stop", "98"),
          t(4, -1.1, "loss", "stop", "98"), t(5, 1.0, "win", "time", "102"), t(6, 2.5, "win", "target", "105")]
    b = risk.risk_box(ts)
    assert b["stop_pts"] == 2.0 and b["stop_pct"] == 2.0 and b["fee_share_pct"] == 10.0
    assert b["stop_hits"] == 3 and b["stop_hit_pct"] == 50.0
    assert b["losing_run"] == 3 and b["losing_run_r"] == -3.3
    assert b["drawdown"] == {"r": -3.3, "trades": 3, "back_after": 2, "recovered": True}
    assert b["avg_win_r"] == 1.83 and b["avg_loss_r"] == -1.1 and b["worst_r"] == -1.1
    assert risk.risk_box(ts[:4]) is None
    assert guard.check(b, publish.config()) == []


def test_risk_box_reads_risk_points_when_rows_carry_no_prices_and_leaves_stop_hits_unknown():
    from bots.tradegenome_sentinel.publiclab import risk
    ts = [{"entry_ms": i, "exit_ms": i + 1, "side": "short", "risk_pts": 3.0, "net_pts": 1.0, "r": 0.33, "result": "win"} for i in range(6)]
    b = risk.risk_box(ts)
    assert b["stop_pts"] == 3.0 and b["stop_pct"] is None and b["stop_hit_pct"] is None and b["stop_hits"] is None


def test_variants_replay_the_same_entries_with_other_exits():
    """Owner 13 Dec 2026: 'Still fails if…' + 'Try it yourself' — same entries, other exits, costs kept."""
    from bots.tradegenome_sentinel.publiclab import variants as v
    t = {"entry_ms": 0, "exit_ms": 600_000, "side": "long", "entry": "100", "stop": "99", "exit": "99", "target": "102",
         "net_pts": "-1.1", "exit_kind": "stop"}
    p = v.priced([t])[0]
    assert p["risk"] == 1 and abs(p["cost"] - 0.1) < 1e-9
    up = [[i * 60_000, "100", "100.5" if i < 3 else "103", "99.5", "100"] for i in range(10)]  # 2R reached at minute 3
    assert v.replay_exit(p, up, 1.0, 2.0, 600_000) == round((2 - 0.1) / 1, 4)
    assert v.replay_exit(p, up, 0.5, 2.0, 600_000) == round((-0.5 - 0.1) / 0.5, 4), "half stop: 99.5 touched first minute"
    both = [[0, "100", "103", "98", "100"]]
    assert v.replay_exit(p, both, 1.0, 2.0, 600_000) < 0, "stop and target in one minute = the stop"
    flat = [[i * 60_000, "100", "100.2", "99.8", "100.1"] for i in range(5)]
    assert v.replay_exit(p, flat, 1.0, None, 240_000) == round((0.1 - 0.1) / 1, 4), "time exit at the last close"


def test_variants_tables_and_too_few_trades():
    from bots.tradegenome_sentinel.publiclab import variants as v
    trades = [{"entry_ms": i * 3600_000, "exit_ms": i * 3600_000 + 600_000, "side": "short", "entry": "100", "stop": "101",
               "exit": "98", "target": "98", "net_pts": "1.9", "exit_kind": "target"} for i in range(25)]
    bars_ = lambda lo, hi: [[m, "100", "100.2", "97.5", "98"] for m in range(lo, hi + 1, 60_000)]
    cells = v.grid(trades, bars_)
    assert v.rule_target_r(trades) == 2.0 and cells[(1.0, 2.0)][0] == 25
    rows, try_it = v.tables(cells, 2.0)
    assert rows[0]["change"].startswith("Same entries") and rows[0]["trades"] == 25 and rows[0]["net_r"] > 0
    same = v.tables(cells, 2.0, rows[0]["net_r"])[0]
    assert not same[0]["change"].startswith("Same entries"), "no repeat of the rule's own row when the plain exits match it"
    assert len(try_it["cells"]) == len(v.STOPS) * len(v.TARGETS)
    assert [d["id"] for d in try_it["dials"]] == ["stop", "target"] and try_it["dials"][1]["default"] == "2R"
    c = try_it["cells"]["stop=1|target=2R"]
    assert c["trades"] == 25 and c["net_r"] > 0 and c["worst_drop_r"] <= 0 and "stop=1.5|target=none" in try_it["cells"]
    assert guard.check({"rows": rows, "try_it": try_it}, CFG) == []
    assert v.grid(trades[:5], bars_) is None


def test_concept_lessons_are_plain_words_with_valid_quizzes():
    """Owner 13 Dec 2026: concept explainers with a replay and a 3-question quiz."""
    from bots.tradegenome_sentinel.publiclab import concepts
    d = concepts.lessons()
    assert len(d["lessons"]) == 6 and guard.check(d, CFG) == []
    for le in d["lessons"]:
        assert len(le["quiz"]) == 3 and le["pictures"] and le["sections"]
        assert all(0 <= q["answer"] < len(q["options"]) and q["why"] for q in le["quiz"]), le["slug"]
    slugs = {le["slug"] for le in d["lessons"]}
    assert all(set(v) <= slugs for v in d["strategies"].values())


def test_concepts_pick_a_real_moment_and_write_the_files(tmp_path):
    from bots.tradegenome_sentinel.publiclab import concepts
    e = NOW - 40 * DAY
    rp = {"tf_ms": 60_000, "bars": [[e + i * 60_000, "1", "1", "1", "1"] for i in range(30)], "summary": {"result": "win"},
          "story": {"steps": [{"ms": e - 60_000, "phase": "pending", "step": "Setup ready", "text": "box done"},
                              {"ms": e, "phase": "entered", "step": "In the trade", "text": "entry"},
                              {"ms": e + 600_000, "phase": "ended", "step": "Result", "text": "SL hit"}]}}
    publish._write(tmp_path, f"replay/s1__xau__{e}.json", rp)
    publish._write(tmp_path, "index.json", {"strategies": [{"id": "s1", "market": "xau", "name": "Test rule"}]})
    lessons = {"lessons": [{"slug": "breakout", "title": "Breakout", "summary": "A break.", "sections": [{"h": "What", "text": "Price leaves a range."}],
                            "pictures": [{"strategy": "s1", "market": "xau", "match": "Result", "caption": "The end"}],
                            "quiz": [{"q": "Q?", "options": ["a", "b"], "answer": 1, "why": "b"}]}],
               "strategies": {"s1": ["breakout"]}}
    p = tmp_path / "lessons.json"
    p.write_text(json.dumps(lessons), encoding="utf-8")
    jobs = []

    def cap(js):
        jobs.extend(js)
        for j in js:
            Path(j["path"]).parent.mkdir(parents=True, exist_ok=True)
            Path(j["path"]).write_bytes(b"RIFF")
        return [{"path": j["path"], "ok": True} for j in js]
    r = concepts.run(out=tmp_path, cfg=CFG, cap=cap, path=p)
    assert r["done"] == ["breakout"]
    doc = json.loads((tmp_path / "concepts/breakout.json").read_text())
    pic = doc["pictures"][0]
    assert pic["at_ms"] == e + 13 * 60_000 and pic["entry_ms"] == e
    assert pic["light"] == "concepts/breakout/1-light.webp" and doc["body"] == ["Price leaves a range."]
    assert doc["strategies"] == [{"id": "s1", "market": "xau", "name": "Test rule"}] and len(jobs) == 2
    assert concepts.run(out=tmp_path, cfg=CFG, cap=cap, path=p)["kept"] == ["breakout"]
    assert concepts.strategy_concepts("s1", tmp_path) == ["breakout"]


def test_rules_since_and_version_credit():
    st = {"version": "2", "history": [{"version": "1", "date": "2026-12-01"}, {"version": "2", "date": "2026-12-10", "credit": "a visitor"}]}
    assert publish.rules_since_ms(st) == 1796841000000
    assert publish.versions(st)[1]["credit"] == "a visitor" and publish.versions(st)[0]["credit"] is None
