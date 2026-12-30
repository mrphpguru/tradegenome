"""Sentinel makes the Story of the trades it runs (doc 116 item 116-2, alerts/stories.py): when each trade is told again, that the
builder's own calculation is used, and what is kept where. All numbers here are made up."""
import json
import os

import pytest

from bots.tradegenome_sentinel.alerts import cards, stories
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.publiclab import builder

T0 = 1_798_431_000_000
NOW = T0 / 1000 + 600


class Redis:
    def __init__(self):
        self.kv = {}

    def set(self, k, v, ex=None):
        self.kv[k] = v

    def delete(self, k):
        self.kv.pop(k, None)

    def exists(self, k):
        return k in self.kv


class Desk:
    """The files the alert loop writes, and the job over them."""

    def __init__(self, folder):
        self.folder, self.calls, self.answer, self.r = folder, [], {"ok": True, "market": "nifty", "story": {}}, Redis()
        (folder / "stages.json").write_text(json.dumps([{"version_id": 7, "market": "nifty", "words": {"s1": "Start the trade when it is 09:30"}, "ir_file": None}]))
        self.job = stories.Stories(self.r, "p-", folder, self.tell)

    def tell(self, *a, **k):
        self.calls.append((a, k))
        return self.answer

    def record(self, open_=(), closed=(), name="v7__nifty"):
        (self.folder / f"{name}.json").write_text(json.dumps({"unit": "inr", "open": list(open_), "trades": list(closed)}))

    def runs(self, now):
        n = len(self.calls)
        self.job.pass_(now)
        return len(self.calls) - n


@pytest.fixture
def desk(tmp_path):
    return Desk(tmp_path)


def trade(at=1, stopped=False):
    return {"conf_ms": T0, "at_ms": T0 + at * 60_000, "legs": [{"n": 1, "again": 0, "stopped": stopped, "exit_ms": T0 + (3 if stopped else at) * 60_000}, {"n": 2, "again": 0}]}


def test_an_open_trade_is_told_at_once_then_calmly_and_at_once_when_a_leg_changes(desk):
    desk.record([trade()])
    assert desk.runs(NOW) == 1 and desk.calls[0] == ((7, T0, "nifty"), {"words": {"s1": "Start the trade when it is 09:30"}})
    assert json.loads(desk.r.kv["p-" + stories.key(7, T0, "nifty")])["ok"]
    assert desk.runs(NOW + 400) == 0  # no newer minute (a weekend, the night): nothing to tell
    desk.record([trade(5)])
    assert desk.runs(NOW + 100) == 0 and desk.runs(NOW + stories.EVERY_S) == 1
    desk.record([trade(6, stopped=True)])
    assert desk.runs(NOW + stories.EVERY_S + 10) == 1
    desk.record([trade(7, stopped=True)])
    assert desk.runs(NOW + stories.EVERY_S + 20) == 0  # the stopped leg's own numbers do not change any more


def test_a_trade_on_a_screen_is_told_every_minute_but_a_slow_one_less_often(desk):
    desk.record([trade()])
    desk.runs(NOW)
    desk.record([trade(3)])
    desk.job.want(json.dumps({"version": 7, "conf_ms": T0, "market": "nifty"}), NOW + 30)
    assert desk.runs(NOW + 30) == 0 and desk.runs(NOW + 61) == 1
    desk.job.made[(7, T0, "nifty")]["cost"] = 20.0
    desk.record([trade(4)])
    desk.job.want(json.dumps({"version": 7, "conf_ms": T0, "market": "nifty"}), NOW + 130)
    assert desk.runs(NOW + 130) == 0 and desk.runs(NOW + 262) == 1  # 20 s of work: 200 s apart at least


def test_a_closed_trade_is_told_at_its_close_and_once_more_with_its_last_candles(desk):
    end = T0 + 30 * 60_000
    desk.record([trade()])
    desk.runs(NOW)
    desk.record(closed=[{"conf_ms": T0, "exit_ms": end}])
    desk.answer = {"ok": True, "market": "nifty", "story": {"play": {"to_ms": end}}}
    assert desk.runs(end / 1000 + 60) == 1 and desk.runs(end / 1000 + 600) == 0
    late = (end + builder.TAIL_MS) / 1000 + 130
    assert desk.runs(late) == 1 and desk.runs(late + 90_000) == 0
    again = stories.Stories(desk.r, "p-", desk.folder, desk.tell)  # a restart: what is kept is not made again
    n = len(desk.calls)
    again.pass_(late + 90_000)
    assert len(desk.calls) == n


def test_a_close_told_before_its_last_minute_was_stored_is_told_again_until_it_says_the_end(desk):
    """30 Dec 2026, NIFTY straddle: the paper record closed at 14:16 (time exit 14:15) and the Story made then still said
    "open" until its last candles an hour later; the owner saw "the trade is still open" after it had closed."""
    end = T0 + 30 * 60_000
    desk.record([trade()])
    desk.runs(NOW)
    desk.record(closed=[{"conf_ms": T0, "exit_ms": end}])
    desk.answer = {"ok": True, "market": "nifty", "story": {"play": {"to_ms": None}, "steps": [{"phase": "entered"}]}}
    assert desk.runs(end / 1000 + 10) == 1 and desk.runs(end / 1000 + 40) == 0 and desk.runs(end / 1000 + 75) == 1
    desk.answer = {"ok": True, "market": "nifty", "story": {"play": {"to_ms": end}}}
    assert desk.runs(end / 1000 + 140) == 1 and desk.runs(end / 1000 + 300) == 0


def test_an_old_or_unknown_trade_only_when_asked_and_a_research_version_never(desk):
    desk.record(closed=[{"conf_ms": T0, "exit_ms": T0 + 60_000}])
    later = NOW + 30 * 86_400
    assert desk.runs(later) == 0
    desk.job.want(json.dumps({"version": 7, "conf_ms": T0, "market": "nifty"}), later)
    desk.job.want(json.dumps({"version": 99, "conf_ms": T0, "market": "nifty"}), later)
    desk.job.want("not json", later)
    assert desk.runs(later) == 1 and desk.calls[-1][0][0] == 7
    assert desk.r.kv["p-" + stories.key(99, T0, "nifty") + ":why"] == stories.NOT_PAPER


def test_one_that_fails_says_why_and_is_tried_again_later(desk):
    desk.answer = {"ok": False, "why": "No nifty candles stored around that trade."}
    desk.record([trade()])
    assert desk.runs(NOW) == 1 and desk.r.kv["p-" + stories.key(7, T0, "nifty") + ":why"].startswith("No nifty candles")
    assert desk.runs(NOW + 30) == 0
    desk.answer = {"ok": True}
    assert desk.runs(NOW + 61) == 1 and "p-" + stories.key(7, T0, "nifty") + ":why" not in desk.r.kv

    def broken(*a, **k):
        raise RuntimeError("no database")
    assert stories.make(7, T0, "nifty", "nifty", None, broken) == {"ok": False, "why": "RuntimeError: no database"}


def test_the_calculation_is_the_builders_own(monkeypatch):
    monkeypatch.setattr(builder, "story", lambda *a, **k: {"ok": True, "was": (a, k)})
    assert stories.make(7, T0, "natgas", "ng", None)["was"] == ((7, T0, "ng"), {"words": None})


def test_story_links_open_the_chart_only_for_legs_on_a_market_with_a_chart(tmp_path, monkeypatch):
    monkeypatch.setattr(native, "STORAGE", tmp_path)
    (tmp_path / "strategy-paper").mkdir()
    p, chart, page = tmp_path / "strategy-paper" / "v69__nifty.json", "http://127.0.0.1:8780/?mode=live&show=x", cards.rule_story_url("irpaper|v69|5")
    assert cards.story_url("irpaper|v69|5", chart, 9) == page  # no record yet
    p.write_text(json.dumps({"summary": {}}))
    assert cards.story_url("irpaper|v69|5", chart, 9) == page  # a rule on candles
    p.write_text(json.dumps({"unit": "inr"}))
    os.utime(p, (1, 1))
    assert cards.story_url("irpaper|v69|5", chart, 9) == "http://127.0.0.1:8780/?mode=live&story=irpaper%7Cv69%7C5&step_at=9"
    assert cards.story_url("irpaper|v69|5", page) == page  # MCX: no chart
