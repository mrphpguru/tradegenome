"""Strategy tracking (strategies/tracker.py, 49_STRATEGY_TRACKING.md): measures, journal linking, health checks, and
the registry / baseline files. No network, no database."""
import json
from datetime import UTC, datetime

from bots.tradegenome_sentinel.instrument import profile as ip
from bots.tradegenome_sentinel.strategies import tracker

T = int(datetime(2026, 11, 2, 4, 0, tzinfo=UTC).timestamp() * 1000)  # Monday 09:30 IST


def tr(i, status, pts, side="short", risk="10"):
    return {"side": side, "entry_ms": T + i * 3_600_000, "exit_ms": T + i * 3_600_000 + 600_000, "status": status,
            "net_pts": pts, "risk_pts": risk, "skipped": False, "entry": "100", "exit": "90" if status == "win" else "110"}


def test_stats_drawdown_streak_and_splits():
    xs = [tr(0, "win", "9.98"), tr(1, "loss", "-10.02"), tr(2, "loss", "-10.02"), tr(3, "win", "9.98")]
    s = tracker.stats(xs, weeks=2)
    assert s["trades"] == 4 and s["wins"] == 2 and s["win_pct"] == 50.0 and s["worst_streak"] == 2
    assert s["worst_dd_usd"] == 8.02 and s["per_week"] == 2.0 and s["avg_risk_pts"] == 10.0  # 20.04 pts × 0.40
    assert tracker.split(xs, tracker.month) == {"2026-11": {"trades": 4, "wins": 2, "win_pct": 50.0, "net_usd": -0.03,
                                                             "avg_pts": -0.02, "pf": 1.0}}
    assert tracker.session(T) == "Asia" and tracker.session(T + 4 * 3_600_000) == "London"


def test_link_same_side_within_six_minutes_nearest_and_once():
    paper = [tr(0, "win", "9.98"), tr(1, "loss", "-10.02")]
    real = [{"id": 1, "side": "short", "opened_ms": T + 120_000}, {"id": 2, "side": "long", "opened_ms": T + 3_600_000},
            {"id": 3, "side": "short", "opened_ms": T + 3_600_000 + 7 * 60_000}, {"id": 4, "side": "short", "opened_ms": T - 60_000}]
    links, off = tracker.link(paper, real)
    assert links[T]["id"] == 4 and T + 3_600_000 not in links  # nearest wins; wrong side and 7 min never link
    assert sorted(r["id"] for r in off) == [1, 2, 3]


def test_execution_gap_slippage_and_result():
    p = tr(0, "win", "9.98")
    p["exit"] = "90"
    real = {"id": 9, "side": "short", "entry": "99.5", "gross_pts": "5", "opened_ms": T}
    g = tracker.execution_gap([p, tr(1, "loss", "-10.02")], {T: real})
    assert g["taken"] == 1 and g["skipped"] == 1 and g["avg_entry_slip_pts"] == 0.5  # sold 0.5 lower: worse
    assert g["avg_result_gap_pts"] == -5.0  # 5 pts vs the paper's 10 before fees


def test_health_levels():
    base = {"trades": 400, "win_pct": 55.0, "avg_pts": 0.8, "sd_pts": 14.0, "worst_dd_usd": 70.0, "worst_streak": 6,
            "per_week": 14.0, "avg_risk_pts": 12.0}
    good = tracker.stats([tr(i, "win" if i % 2 else "loss", "12" if i % 2 else "-11") for i in range(30)], weeks=2)
    h = tracker.health(base, good, [], True, None)
    assert h["level"] in ("ok", "watch") and all(c["level"] != "alert" for c in h["checks"])
    assert tracker.health(base, good, [], False, None)["level"] == "alert"  # wrong live settings
    bad = tracker.stats([tr(i, "loss", "-12") for i in range(30)], weeks=2)
    hb = tracker.health(base, bad, [], True, None)
    assert hb["level"] == "alert" and {c["key"] for c in hb["checks"] if c["level"] == "alert"} >= {"win_pct", "drawdown"}
    few = tracker.stats([tr(0, "loss", "-12")], weeks=0.1)
    assert tracker.health(base, few, [], True, None)["level"] == "early"


def test_every_check_has_a_short_label():
    """Lens and Telegram show the short label (owner 25 Nov 2026: readable at a glance); the long text stays for pages."""
    base = {"trades": 400, "win_pct": 55.0, "avg_pts": 0.8, "sd_pts": 14.0, "worst_dd_usd": 70.0, "worst_streak": 6,
            "per_week": 14.0, "avg_risk_pts": 12.0}
    bad = tracker.stats([tr(i, "loss", "-12") for i in range(30)], weeks=2)
    gap = {"taken": 9, "avg_entry_slip_pts": 0.5, "avg_result_gap_pts": -2.87, "result_gap_usd": -10.32}
    checks = tracker.health(base, bad, [], False, gap)["checks"]
    assert {c["key"] for c in checks} >= {"settings", "win_pct", "avg_pts", "drawdown", "streak", "slippage", "result_gap"}
    for c in checks:
        assert c["short"] and len(c["short"]) <= 48 and c["text"], c
    short = {c["key"]: c["short"] for c in checks}
    assert short["result_gap"] == "👤 You -2.87 pts a trade vs the rule"
    assert short["win_pct"] == "📉 Wins below the backtest range"
    assert short["slippage"] == "🎯 Your entries 0.5 pts worse than the rule's"


def test_registry_and_baseline_files_agree():
    reg = tracker.registry()
    keys = {m["key"] for m in reg["markets"]}
    assert keys == {"xau", "xag", "natgas", "cl", "btc", "eth"} and keys == set(ip.PROFILES)
    st = tracker.find("ema5-snapback")
    assert set(st["markets"]) <= keys and st["markets"]["xau"]["status"] == "live"
    b = tracker.baseline(st, "xau")
    assert b["version"] == st["version"] and b["settings"]["stop_mode"] == "setup" and b["stats"]["trades"] == len(b["trades"])
    from bots.tradegenome_sentinel.alerts import ema5
    assert {k: v for k, v in ema5.RULE_06.items()} == st["settings"]


def test_detail_cache_serves_kept_answer_and_refreshes_in_the_background(monkeypatch):
    calls = []
    monkeypatch.setattr(tracker, "detail", lambda sid, market, now, ld, la, j=None: calls.append(sid) or {"n": len(calls)})
    monkeypatch.setattr(tracker, "_cache", {})
    live = {"ema5": {"min_gap": "1"}}
    a = tracker.detail_cached("ema5-snapback", "xau", None, live)
    b = tracker.detail_cached("ema5-snapback", "xau", None, live)
    assert a["n"] == b["n"] == 1 and len(calls) == 1 and a["computed_ms"]  # fresh: from memory
    key = next(iter(tracker._cache))
    tracker._cache[key] = (tracker._cache[key][0] - tracker.CACHE_SECONDS - 1, tracker._cache[key][1])
    c = tracker.detail_cached("ema5-snapback", "xau", None, live)
    assert c["n"] == 1  # stale: the kept answer at once
    for _ in range(100):
        if len(calls) == 2 and not tracker._refreshing:
            break
        import time
        time.sleep(0.01)
    assert len(calls) == 2 and tracker.detail_cached("ema5-snapback", "xau", None, live)["n"] == 2
    tracker.detail_cached("ema5-snapback", "xau", None, {"ema5": {"min_gap": "2"}})  # settings changed: computed now
    assert len(calls) == 3
    import pytest
    with pytest.raises(KeyError):
        tracker.detail_cached("nope", "xau", None, live)
