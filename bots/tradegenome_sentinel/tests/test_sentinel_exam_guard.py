"""split-guard-1 (owner 1 Jan 2027): analyses see learning days only; exam days only for the scoring pipeline; every read of
exam days is in the audit log; the search's one-time exam is logged as scored."""
import json

import pytest

from bots.tradegenome_sentinel.strategies import bench, exam_guard, trade_report

NOW = 1_798_700_000_000
DAY = 86_400_000


def trades():
    lo, hi = exam_guard.window(NOW)
    return [{"entry_ms": lo - k * DAY, "exit_ms": lo - k * DAY + 30 * 60_000, "side": "long" if k % 2 else "short", "exit_kind": "stop", "r": -1.0 if k % 3 else 2.0} for k in range(1, 11)] + \
           [{"entry_ms": lo + k * DAY, "exit_ms": lo + k * DAY + 60_000, "side": "long", "exit_kind": "target", "r": 3.0} for k in range(1, 5)]


def test_the_window_is_the_searchs_sealed_days():
    w = bench.windows(NOW)
    assert exam_guard.window(NOW) == (w["sealed_from"], w["cut"]) and w["cut"] - w["sealed_from"] == bench.SEALED_DAYS * DAY


def test_an_analysis_sees_learning_days_only_and_the_ask_is_logged(tmp_path):
    log = tmp_path / "exam.jsonl"
    got = exam_guard.learning_only(trades(), "loss report", now_ms=NOW, log=log)
    assert len(got) == 10 and all(t["entry_ms"] < exam_guard.window(NOW)[0] for t in got)
    row = json.loads(log.read_text().splitlines()[-1])
    assert (row["who"], row["action"], row["trades"]) == ("loss report", "stripped", 4)


def test_only_the_scorers_read_exam_days_and_each_read_is_logged(tmp_path):
    log = tmp_path / "exam.jsonl"
    assert len(exam_guard.learning_only(trades(), "search exam", allow="search", now_ms=NOW, log=log)) == 14
    with pytest.raises(ValueError):
        exam_guard.learning_only(trades(), "a curious page", allow="report", now_ms=NOW, log=log)
    acts = [json.loads(x)["action"] for x in log.read_text().splitlines()]
    assert acts == ["scored", "refused"]


def test_the_trade_report_never_counts_an_exam_trade(tmp_path):
    r = trade_report.report(trades(), who="report", now_ms=NOW, log=tmp_path / "x.jsonl")
    assert r["trades"] == 10 and r["hidden"] == 4 and r["net_r"] == pytest.approx(sum(-1.0 if k % 3 else 2.0 for k in range(1, 11)))
    assert sum(x["n"] for x in r["splits"]["exit"]) == 10 and all(x["key"] != "target" for x in r["splits"]["exit"])
    assert {x["key"] for x in r["splits"]["side"]} == {"long", "short"}


def test_the_searchs_exam_is_logged_as_scored(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.publiclab import search
    seen = []
    monkeypatch.setattr(exam_guard, "audit", lambda who, action, lo, hi, *a, **k: seen.append((who, action)))
    s = search.Search.__new__(search.Search)
    s.p = {"exam": {"from": "2026-11-02", "to": "2026-12-30"}, "ir": {}, "checks": {"exam_days": 100}}
    s.stopped, s.tell, s.moves, s.begins = (lambda: False), (lambda **k: None), {}, 1
    s.price = lambda irs, lo, hi, tell: [{} for _ in irs]
    s.rule, s.tests = (lambda c: {}), [{"c": {}}]
    s.exam([0])
    assert seen == [("search", "scored")]


def test_sentinel_and_laravel_hide_the_same_days():
    """ExamWindowTest: on 1 Jan 2027 at 12:00 IST the exam days are 31 Oct to 30 Dec 2026 on both sides."""
    import time as _t
    now = int(_t.mktime(_t.strptime("2027-01-01 06:30", "%Y-%m-%d %H:%M")) * 1000) - int(_t.timezone * 1000) * 0
    lo, hi = exam_guard.window(1_798_785_000_000)  # 2027-01-01 12:00 IST
    day = lambda ms: _t.strftime("%Y-%m-%d", _t.gmtime(ms / 1000 + 19800))  # noqa: E731
    assert (day(lo), day(hi - 1)) == ("2026-10-31", "2026-12-30")


def test_an_analysis_reads_the_learning_candles_only(tmp_path):
    lo, hi = exam_guard.window(NOW)
    m = {lo - 60_000: 1, lo: 2, hi - 60_000: 3}
    log = tmp_path / "a.jsonl"
    assert exam_guard.learning_minutes(m, "rd", now_ms=NOW, log=log) == {lo - 60_000: 1}
    assert '"stripped"' in log.read_text() and '"minutes": 2' in log.read_text()


def test_the_builder_preview_ends_where_the_sealed_exam_days_begin(monkeypatch):
    """split-rule-1: the builder's look at a chart rule never shows the out-of-sample days."""
    from bots.tradegenome_sentinel.publiclab import builder
    asked = {}

    def mins(mk, lo, hi):
        asked["hi"] = hi
        return {}
    ir = {"market": "xau", "tz": "Europe/London", "setup": [], "entry": {}, "stop": {}, "target": {}}
    from bots.tradegenome_sentinel.strategies import ir_eval
    monkeypatch.setattr(ir_eval, "coverage", lambda ir, positions=False: [])
    monkeypatch.setattr(ir_eval, "market_of", lambda ir: "xau")
    monkeypatch.setattr(ir_eval, "warm_days", lambda ir: 1)
    builder.preview(ir, minutes_of=mins)
    assert asked["hi"] == exam_guard.window()[0]
