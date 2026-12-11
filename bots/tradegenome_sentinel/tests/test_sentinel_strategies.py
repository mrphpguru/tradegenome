"""Strategy tracking (strategies/tracker.py, 49_STRATEGY_TRACKING.md): measures, journal linking, health checks, and
the registry / baseline files. No network, no database."""
import json
from datetime import UTC, datetime, timedelta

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
    from bots.tradegenome_sentinel import markets
    assert keys == {"xau", "xag", "natgas", "cl", "btc", "eth", "nifty"} and keys == set(markets.keys()) == set(ip.PROFILES)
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
    monkeypatch.setattr(tracker, "SOURCE", "inline")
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


# ---- doc 101 §3 (owner 30 Nov 2026: facts only) -----------------------------------------------------------------------

def _p(ms, side="short", entry="83.65", stop="84.30", exit_="83.00", status="win", net="0.6"):
    return {"entry_ms": ms, "side": side, "entry": entry, "stop": stop, "exit": exit_, "status": status, "net_pts": net,
            "risk_pts": str(abs(__import__("decimal").Decimal(stop) - __import__("decimal").Decimal(entry)))}


def test_q2_execution_cost_in_r_split_by_how_and_too_early_under_20():
    paper = [_p(1), _p(2), _p(3, status="loss", exit_="84.30", net="-0.7")]
    links = {1: {"how": "one_click", "entry": "83.65", "gross_pts": "0.65"},
             2: {"how": "hand", "entry": "83.60", "gross_pts": "0.50"},
             3: {"how": "one_click", "entry": "83.65", "gross_pts": "-0.67"}}
    by = tracker.gap_by_how(paper, links, fee=__import__("decimal").Decimal(0))
    assert by["one_click"]["trades"] == 2 and by["one_click"]["early"] is True
    assert by["hand"]["slip_r"] == round(0.05 / 0.65, 3), "a short filled lower than the rule: worse"
    assert by["auto"] == {"trades": 0, "early": True, "gap_r": None, "gap_r_total": None, "slip_r": None}


def test_q3_missed_setups_get_their_reason_from_the_records():
    paper = [_p(1_000_000), _p(2_000_000), _p(3_000_000, status="loss", exit_="84.30", net="-0.65"), _p(4_000_000)]
    auto = [{"market": "cl", "outcome": "skip", "hash": "aaaaaaaaaaaa00",
             "signal": {"engine": "ngfvg", "side": "short", "entry": "83.65", "at_ms": 900_000},
             "gates": [{"name": "tested window", "ok": False, "level": "hard"}]},
            {"market": "cl", "outcome": "would_send", "hash": "bbbbbbbbbbbb00",
             "signal": {"engine": "ngfvg", "side": "short", "entry": "83.65", "at_ms": 1_990_000}, "gates": []}]
    offers = {"bbbbbbbbbbbb": {"state": "expired"}}
    left = [{"market": "cl", "engine": "ngfvg", "side": "SELL", "action": "left", "at": "1970-01-01T00:48:00+00:00",
             "notes": [{"text": "news soon"}]}]  # cards say SELL / BUY
    m = tracker.missed(paper, {4_000_000: {"how": "hand"}}, "ngfvg", "cl", left, auto, offers)
    reasons = {r["entry_ms"]: r["reason"] for r in m["rows"]}
    assert reasons == {1_000_000: "outside_window", 2_000_000: "offer_expired", 3_000_000: "left"}
    assert m["by_reason"]["outside_window"] == {"setups": 1, "paper_r": 0.92} and m["early"] is True
    assert [r for r in m["rows"] if r["reason"] == "left"][0]["note"] == "news soon"


def test_q3_card_answers_no_tap_and_took_without_a_trade():
    paper = [_p(1_000_000), _p(2_000_000)]
    cards = [{"market": "cl", "engine": "ngfvg", "side": "SELL", "action": None, "at": "1970-01-01T00:15:00+00:00", "notes": []},
             {"market": "cl", "engine": "ngfvg", "side": "SELL", "action": "took", "at": "1970-01-01T00:32:00+00:00", "notes": []}]
    m = tracker.missed(paper, {}, "ngfvg", "cl", cards, [], {})
    assert {r["entry_ms"]: r["reason"] for r in m["rows"]} == {1_000_000: "no_answer", 2_000_000: "took_unlinked"}


def test_tag_labels_each_trade_as_the_tables_count_it():
    """owner 6 Dec 2026: a tap on any number shows its trades, so each trade carries the tables' own labels."""
    from bots.tradegenome_sentinel import session_catalog as sc
    from bots.tradegenome_sentinel.strategies import periods, tracker
    ms = 1771443000000
    rows = [{"entry_ms": ms, "side": "short"}, {"entry_ms": None}]
    out = tracker.tag(rows, "xau", conds={"ema200_15m": {str(ms): "above"}})
    assert out[0]["ses"] == sc.label(sc.session_of(ms, "xau"))
    assert out[0]["tday"] == periods.trading_day(ms, "xau").isoformat()
    assert out[0]["c"] == {"ema200_15m": "above"}
    assert "ses" not in out[1] and "ses" not in rows[0]  # copies: the baseline itself is never changed
    assert tracker.month(ms) == "2026-02"


def test_story_by_entry_id_is_routed():
    from bots.tradegenome_sentinel.viewer import server
    H = next(c for c in vars(server).values() if isinstance(c, type) and hasattr(c, "_story_entry"))
    assert set(H.ENTRY_DAYS) == {"ema5", "emabuy", "trend200", "ngfvg", "asiabo", "newsbr", "asiafvg"}


def test_viewer_reads_the_stats_job_answer_and_never_computes(monkeypatch, tmp_path):
    """Doc 110 §4: with SOURCE "job" a request only reads the job's file; the job recomputes only on a change."""
    from bots.tradegenome_sentinel.strategies import stats_job
    calls = []
    monkeypatch.setattr(tracker, "detail", lambda sid, market, now, ld, la, j=None: calls.append((sid, market)) or {"n": len(calls), "baseline": None, "_raw": {"rows": []}})
    monkeypatch.setattr(tracker, "STATS_DIR", tmp_path)
    monkeypatch.setattr(tracker, "_files", {})
    monkeypatch.setattr(tracker, "_records", lambda: ([], [], {}))
    monkeypatch.setattr(tracker, "SOURCE", "job")
    import pytest
    with pytest.raises(tracker.NotReady):
        tracker.detail_cached("ema5-snapback", "xau", None, {})
    assert calls == []
    trades = {"ema5": {"trades": [{"key": "a", "status": "open"}]}}
    monkeypatch.setattr(stats_job.alerts_store, "load_state", lambda m, *a: trades)
    now = datetime(2026, 12, 10, 12, tzinfo=UTC)
    first = stats_job.run_once({}, None, now)
    n = len(first)
    assert n >= 1 and "ema5-snapback/xau" in first
    assert stats_job.run_once({}, None, now + timedelta(minutes=1)) == []  # nothing changed: nothing recomputed
    trades["ema5"]["trades"][0]["status"] = "closed"
    again = stats_job.run_once({}, None, now + timedelta(minutes=2))
    assert "ema5-snapback/xau" in again and all(x.startswith("ema5-snapback/") for x in again)  # only the changed strategy
    got = tracker.detail_cached("ema5-snapback", "xau", None, {})
    assert got["n"] == max(i for i, c in enumerate(calls) if c == ("ema5-snapback", "xau")) + 1 and got["computed_ms"]
    assert stats_job.run_once({}, None, now + timedelta(days=1)) != []  # a new IST day: one fresh answer a day
    card = tracker.overview(now, {}, None)
    assert not any("error" in c for c in card["cards"] if c["id"] == "ema5-snapback" and c["market"]["key"] == "xau")


def test_an_auto_log_line_recomputes_only_its_own_strategy_and_market(monkeypatch, tmp_path):
    """10 Dec 2026: the records (decisions, auto log, offers) are global; one auto log line for ema200-trendline on
    gold recomputed all 12 strategy x market answers. Now only that strategy on that market."""
    from bots.tradegenome_sentinel.strategies import stats_job
    monkeypatch.setattr(tracker, "detail", lambda sid, market, now, ld, la, j=None: {"baseline": None, "_raw": {"rows": []}})
    monkeypatch.setattr(tracker, "STATS_DIR", tmp_path)
    monkeypatch.setattr(stats_job.alerts_store, "load_state", lambda m, *a: {})
    log, dec, offers = [], [], {}
    monkeypatch.setattr(tracker, "_records", lambda: (dec, log, offers))
    now = datetime(2026, 12, 10, 12, tzinfo=UTC)
    assert stats_job.run_once({}, None, now)
    assert stats_job.run_once({}, None, now) == []
    log.append({"market": "xau", "strategy": "ema200-trendline", "key": "k1", "outcome": "skip"})
    assert stats_job.run_once({}, None, now) == ["ema200-trendline/xau"]
    offers["o1"] = {"market": "cl", "strategy": "ng-fvg-choch", "state": "offered"}
    assert stats_job.run_once({}, None, now) == ["ng-fvg-choch/cl"]
    dec.append({"market": "xag", "engine": "ema5", "key": "x", "action": "took"})
    assert stats_job.run_once({}, None, now) == ["ema5-snapback/xag"]


def test_a_page_keeps_only_the_job_answer_and_reads_the_rows_again_for_a_period(monkeypatch, tmp_path):
    """11 Dec 2026 (doc 96 §7): every strategy x market's rows kept in a chart page grew it 33 -> 219 MB on the T40."""
    import pickle
    monkeypatch.setattr(tracker, "STATS_DIR", tmp_path)
    monkeypatch.setattr(tracker, "_files", {})
    monkeypatch.setattr(tracker, "_raws", {})
    monkeypatch.setattr(tracker, "SOURCE", "job")
    tracker.stats_path("ema5-snapback", "xau").write_bytes(pickle.dumps({"out": {"n": 1}, "raw": {"rows": [1, 2]}}))
    assert tracker.detail_cached("ema5-snapback", "xau", None, {}) == {"n": 1}
    assert tracker._raws == {}  # nothing but the answer is held
    seen = []
    monkeypatch.setattr(tracker, "period_view", lambda st, mk, out, raw, per: seen.append(raw) or {"ok": True})
    got = tracker.detail_cached("ema5-snapback", "xau", None, {}, None, object())
    assert got == {"n": 1, "period": {"ok": True}} and seen == [{"rows": [1, 2]}]
