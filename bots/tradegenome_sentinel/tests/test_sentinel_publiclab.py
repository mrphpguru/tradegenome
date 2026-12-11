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
                                                           "worst_streak": 2, "net_usd": 99}}},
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
        for k in ('"net_usd"', '"qty"', '"notes"', '"position"', '"wallet"', "owner note", "99"):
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
        assert d["v"] == 1
        for t in [d.get("tag")] + [s.get("tag") for s in d.get("strategies", [])]:
            if t is not None:
                assert set(tag_req) <= set(t)
    assert kinds == {"index", "strategy", "replay"}


def test_lags_and_links_come_from_the_one_config():
    assert CFG["lag_days"] == {"nse": 30, "mcx": 30, "coindcx": 1}
    assert CFG["rule_link"].startswith("https://www.sebi.gov.in/legal/circulars/may-2026/")
