"""The weekly strategy review in TradeGenome Lens (doc 101 §6, owner 30 Nov 2026): the tracker's own facts, nothing
judged under 20 trades, three closing lines, sent once a week from Monday 07:30 IST and on request."""
from datetime import UTC, date, datetime

from bots.tradegenome_sentinel.lens import review, understand

WEEK = review.week_start_ms(date(2026, 11, 30))


class Src:
    def __init__(self, full):
        self.full = full

    def strategies(self):
        return {"cards": [{"id": "ema5-snapback", "name": "EMA5", "status": "live", "market": {"key": "xau", "label": "Gold"}},
                          {"id": "x", "name": "Old", "status": "retired", "market": {"key": "xau", "label": "Gold"}}]}, None

    def strategy_detail(self, sid, market):
        return self.full, None


FULL = {"paper": {"since_live": {"trades": 64}, "setups": [{"entry_ms": WEEK + 3_600_000, "skipped": False}, {"entry_ms": WEEK - 1}]},
        "health": {"level": "watch", "text": "Watch: something differs from the backtest"},
        "real": {"by_how": {"hand": {"trades": 9, "gap_r": -0.2}, "one_click": {"trades": 0}, "auto": {"trades": 0}}},
        "missed": {"setups": 59, "early": False, "by_reason": {"unknown": {"setups": 27, "paper_r": 2.89},
                                                              "left": {"setups": 16, "paper_r": 0.76},
                                                              "no_answer": {"setups": 11, "paper_r": 2.31}}}}


def test_the_review_states_the_facts_and_what_we_do():
    t = review.text(Src(FULL), date(2026, 11, 30))
    assert t.startswith("📋 WEEKLY REVIEW · week of 30 Nov") and "Old" not in t, "live strategies only"
    assert "Market: watch (paper n = 64) · this week 1 setup" in t
    assert "by hand 9 · -0.20 R/trade (too early)" in t, "under 20: shown, not judged"
    assert "Not traded: 59 → +5.96 R on paper" in t
    assert "🔎 What deviated:" in t and "switch on One-click — 11 cards with no tap made +2.31 R" in t
    assert "find out why 27 setups have no record" in t
    assert "Left cost" not in t, "Left made only +0.76 R: below the 2 R that counts"


def test_too_early_everywhere_says_so_plainly():
    small = {**FULL, "paper": {"since_live": {"trades": 4}, "setups": []},
             "missed": {"setups": 3, "early": True, "by_reason": {"no_answer": {"setups": 3, "paper_r": 3.0}}}}
    t = review.text(Src(small), date(2026, 11, 30))
    assert "Market: too early (paper n = 4)" in t and "(too early)" in t
    assert "nothing beyond noise" in t, "nothing judged under 20"


def test_sent_once_a_week_from_monday_0730_ist_and_never_at_a_deploy():
    st = {}
    assert review.due(st, datetime(2026, 11, 30, 17, 0, tzinfo=UTC)) is False and st["review_week"] == "2026-W49"
    assert review.due(st, datetime(2026, 12, 7, 1, 59, tzinfo=UTC)) is False, "Monday 07:29 IST"
    assert review.due(st, datetime(2026, 12, 7, 2, 0, tzinfo=UTC)) is True and st["review_week"] == "2026-W50"
    assert review.due(st, datetime(2026, 12, 8, 2, 0, tzinfo=UTC)) is False, "once a week"
    st2 = {"review_week": "2026-W49"}
    assert review.due(st2, datetime(2026, 12, 9, 5, 0, tzinfo=UTC)) is True, "Lens was down on Monday: sent later that week"


def test_asking_for_it():
    for text in ("weekly review", "what deviated?", "how did my strategies do this week"):
        assert understand.understand(text).topic == "review", text


def test_weekly_review_picks_three_stories_to_learn_from():
    """Doc 102 (owner 1 Dec 2026): the week's latest win, latest loss and one VOID / skip, each with its story link."""
    from bots.tradegenome_sentinel.lens import review
    week = 1_796_000_000_000
    s = [{"id": "a", "at_ms": week + 1, "r": 0.98, "stage": "closed", "outcome": "target · +0.98R"},
         {"id": "b", "at_ms": week + 2, "r": 1.9, "stage": "closed", "outcome": "target · +1.90R"},
         {"id": "c", "at_ms": week + 3, "r": -1.05, "stage": "closed", "outcome": "SL · -1.05R"},
         {"id": "d", "at_ms": week + 4, "r": None, "stage": "void", "outcome": "VOID · target first"},
         {"id": "e", "at_ms": week - 5, "r": 3.0, "stage": "closed", "outcome": "last week"}]
    assert [x["id"] for x in review.pick(s, week)] == ["b", "c", "d"]  # b is the later of the two wins
    assert review.pick(s[:1], week) == s[:1] and review.pick([], week) == []


def test_the_review_carries_the_bias_line_and_its_finding():
    full = {"paper": {"since_live": {"trades": 30}}, "health": {"level": "ok"},
            "by_condition": {"bias": {"paper": {"with": {"trades": 24, "win_pct": 70.8, "net_usd": 28.3},
                                                "wait": {"trades": 86, "win_pct": 54.7, "net_usd": 25.7},
                                                "against": {"trades": 14, "win_pct": 57.1, "net_usd": 9.0}}}}}
    lines, found = review.block({"id": "ema5-snapback", "name": "EMA5", "market": {"label": "Gold"}}, full, 0)
    assert "   Bias at entry (paper): with 24 · 71% · +$28 | wait 86 · 55% · +$26 | against 14 · 57% · +$9* (* under 20: too early)" in lines
    assert not found
    full["by_condition"]["bias"]["paper"]["against"] = {"trades": 25, "win_pct": 40.0, "net_usd": -12.0}
    full["by_condition"]["bias"]["paper"]["with"]["trades"] = 25
    _, found = review.block({"id": "ema5-snapback", "name": "EMA5", "market": {"label": "Gold"}}, full, 0)
    assert any("against the bias lost on paper" in f[0] for f in found)
