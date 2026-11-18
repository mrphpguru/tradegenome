"""The coach's beats, plan and verdict (coach/beats.py, plan.py, answer.py; 79 §3–4, 82 §5–6): READY on a clean day,
STAND ASIDE for each hard limit, amber for a soft one, WAIT while forming, OPEN with its plan steps, the half-risk
brake, the trader's exit plan, hidden strategies, and descriptive words only."""
import copy
import json
from decimal import Decimal as D

import pytest

from bots.tradegenome_sentinel.coach import answer as ca
from bots.tradegenome_sentinel.coach import rules as cr
from bots.tradegenome_sentinel.coach.setups import Setup

NOW = 1_794_920_000_000
LIVE = {"xau": ["ema5", "emabuy", "trend200"], "xag": ["ema5"], "natgas": ["ngfvg"], "cl": ["ngfvg"]}
DOC = {"version": 2, "rules": cr.defaults(LIVE)}
CTX = {"now_ms": NOW, "bias": {"15M": "bear", "1H": "bear"}, "session": {"name": "LDN/NY overlap", "left_s": 7800},
       "atr_ratio": D("1.0"), "news": None, "feed_stale": False, "atr15": D("10"), "price": D("3861.0"),
       "liquidity": {"above": [{"price": "3880", "name": "1H high"}], "below": [{"price": "3842.10", "name": "PDL"}]},
       "day": {"trades": 1, "r": D("0.9"), "money": D("160"), "losses_in_row": 0, "last_loss_ms": None}, "week_r": D("1"), "month_pct": D("2")}
SIZING = {"wallets": {"INR": {"balance": "50000", "available": "50000"}, "USDT": {"balance": "600", "available": "600"}},
          "rate": D("102"), "exchange": {"quantity_increment": 0.001, "min_quantity": 0.001, "min_notional": 6.0}, "positions": []}


def ema5_ready(**kw):
    s = Setup("ema5", "xau", "short|1", "short", "ready", NOW - 30_000, "3861.20", "next open", "3874.60", "3847.80",
              {"kind": "full", "style": None}, [{"name": "gap", "done": True, "text": "gap 17:48"},
                                                {"name": "return", "done": True, "text": "return 17:54"},
                                                {"name": "confirm", "done": True, "text": "confirm 17:57 closed 3861.20"}])
    for k, v in kw.items():
        setattr(s, k, v)
    return s


def build(setups, ctx=None, doc=None, sizing=SIZING, market="xau"):
    return ca.build(market=market, rules_doc=doc or DOC, setups=setups, ctx=ctx or CTX, sizing=sizing)


def with_limits(**changes):
    doc = copy.deepcopy(DOC)
    for k, v in changes.items():
        doc["rules"]["limits"][k] |= v
    return doc


def test_ready_on_a_clean_day_with_its_plan_and_size():
    a = build([ema5_ready()])
    c = a["cards"][0]
    assert c["verdict"]["state"] == "READY" and "decision is yours" in c["verdict"]["reason"]
    assert c["plan"]["source"] == "strategy (tested)" and c["plan"]["name"] == "Full" and c["plan"]["rr"] == "1.00"
    assert c["plan"]["steps"][0].startswith("SL 3874.60") and "All out at 3847.80" in c["plan"]["steps"][1]
    assert c["size"]["qty"] == "0.274" and c["size"]["decided_by"] == "risk per trade" and a["risk_money"] == "375.00"
    assert [b["beat"] for b in c["beats"]][:3] == ["FOCUS", "FOCUS", "TRUST"]
    assert any(b["beat"] == "TRIGGER" and "tested exit" in b["text"] and b["status"] == "amber" for b in c["beats"])  # 1R, under 1.5


def test_each_hard_limit_stands_aside_with_its_reason():
    news = CTX | {"news": {"name": "US CPI", "at_ms": NOW + 9 * 60_000}}
    v = build([ema5_ready()], ctx=news)["cards"][0]["verdict"]
    assert v["state"] == "STAND_ASIDE" and "US CPI in 9 min" in v["reason"] and "±15 min" in v["reason"]
    bull = CTX | {"bias": {"15M": "bull", "1H": "bull"}}
    assert "against the 15M" in build([ema5_ready()], ctx=bull)["cards"][0]["verdict"]["reason"]
    lost = CTX | {"day": {"trades": 3, "r": D("-3.2"), "money": D("-900"), "losses_in_row": 1, "last_loss_ms": NOW - 3_600_000}}
    assert "daily stop" in build([ema5_ready()], ctx=lost)["cards"][0]["verdict"]["reason"]
    money = CTX | {"day": {"trades": 2, "r": None, "money": D("-1200"), "losses_in_row": 1, "last_loss_ms": NOW - 3_600_000}}
    assert "daily stop" in build([ema5_ready()], ctx=money)["cards"][0]["verdict"]["reason"]  # 3 × ₹375 = ₹1,125, R unknown
    cool = CTX | {"day": {"trades": 2, "r": D("-2"), "money": D("-750"), "losses_in_row": 2, "last_loss_ms": NOW - 5 * 60_000}}
    assert "cool-off, 10 min left" in build([ema5_ready()], ctx=cool)["cards"][0]["verdict"]["reason"]
    four = CTX | {"day": {"trades": 4, "r": D("1"), "money": D("300"), "losses_in_row": 0}}
    assert "today 4 trades of 4" in build([ema5_ready()], ctx=four)["cards"][0]["verdict"]["reason"]
    month = CTX | {"month_pct": D("-11")}
    assert "stand aside, review first" in build([ema5_ready()], ctx=month)["cards"][0]["verdict"]["reason"]
    stale = CTX | {"feed_stale": True}
    assert "feed is behind" in build([ema5_ready()], ctx=stale)["cards"][0]["verdict"]["reason"]


def test_a_soft_limit_is_amber_and_never_blocks():
    """The owner set the news window, against-15M and R:R to soft on 18 Nov (rules version 1)."""
    soft = with_limits(news_min={"hard": False}, against_15m={"hard": False})
    ctx = CTX | {"news": {"name": "US CPI", "at_ms": NOW + 9 * 60_000}, "bias": {"15M": "bull", "1H": "bull"}}
    a = build([ema5_ready()], ctx=ctx, doc=soft)
    assert a["cards"][0]["verdict"]["state"] == "READY"
    assert any(x["status"] == "amber" and "US CPI" in x["text"] for x in a["day"])
    assert any(b["status"] == "amber" and "against the 15M" in b["text"] for b in a["cards"][0]["beats"])
    warn = copy.deepcopy(DOC)
    warn["rules"]["counter_trend"] = "warn"
    assert build([ema5_ready()], ctx=CTX | {"bias": {"15M": "bull"}}, doc=warn)["cards"][0]["verdict"]["state"] == "READY"


def test_forming_waits_and_open_shows_its_plan():
    f = ema5_ready(stage="forming", entry=None, target=None, ready_if="the 17:57 candle closes ≤ 3864.25")
    c = build([f])["cards"][0]
    assert c["verdict"] == {"state": "WAIT", "title": "WAIT: EMA5 is forming", "reason": "ready if the 17:57 candle closes ≤ 3864.25"}
    assert c["size"] is None
    o = build([ema5_ready(stage="open", entry_kind="filled")])["cards"][0]
    assert o["verdict"]["state"] == "OPEN" and o["size"] is None and o["plan"]["steps"][1].startswith("All out at 3847.80")


def test_the_half_risk_brake_halves_the_size():
    ctx = CTX | {"day": {"trades": 3, "r": D("-1"), "money": D("-300"), "losses_in_row": 3, "last_loss_ms": NOW - 3_600_000}}
    a = build([ema5_ready()], ctx=ctx)
    assert a["half_risk"] and a["cards"][0]["size"]["qty"] == "0.137" and a["cards"][0]["size"]["half_risk"]
    assert any("half risk" in x["text"] for x in a["self"])


def test_the_traders_exit_plan_and_a_trail_strategy():
    doc = copy.deepcopy(DOC)
    doc["rules"]["exit_plan"]["ema5|xau"] = {"kind": "partial_trail", "style": "rsteps"}
    replay = {"ema5|xau": {"partial_trail:rsteps": {"kind": "partial_trail", "style": "rsteps", "n": 640, "avg_r": -0.009}}}
    c = ca.build(market="xau", rules_doc=doc, setups=[ema5_ready()], ctx=CTX, sizing=SIZING, replay=replay)["cards"][0]
    p = c["plan"]
    assert p["source"] == "your exit plan (measured)" and p["name"] == "50 % at 1R + B · R-steps" and p["replay"] == {"n": 640, "avg_r": -0.009}
    assert "At 3847.80 (+1R): book 50 %" in p["steps"][1] and "R-steps" in p["steps"][2] and p["rr_kind"] == "worst after the first booking"
    assert c["size"]["halves"] == ["0.137", "0.137"]
    eb = Setup("emabuy", "xau", "long|1", "long", "open", NOW, "3800", "filled", "3790", None, {"kind": "trail", "style": "rule"}, [])
    q = build([eb])["cards"][0]["plan"]
    assert q["name"] == "Trail only · its own trail" and "lowest low of the last 3 closed 15M candles" in q["steps"][1]


def test_only_allowed_strategies_and_no_setup():
    doc = copy.deepcopy(DOC)
    doc["rules"]["allowed"]["xau"] = ["emabuy"]
    a = build([ema5_ready()], doc=doc)
    assert a["cards"] == [] and a["not_allowed"] == ["ema5"] and a["none"]["state"] == "NONE"
    assert a["none"]["title"] == "No setup from your allowed strategies"


FORBIDDEN = ("buy now", "sell now", "enter now", "should", "must ", " will ", "guarantee", "recommend", "take the trade",
             "best trade", "sure", "easy money")


def test_the_words_describe_never_instruct():
    ctxs = [CTX, CTX | {"news": {"name": "US CPI", "at_ms": NOW + 9 * 60_000}}, CTX | {"bias": {"15M": "bull"}},
            CTX | {"day": {"trades": 3, "r": D("-3.5"), "money": D("-1300"), "losses_in_row": 3, "last_loss_ms": NOW - 60_000}, "month_pct": D("-12"), "week_r": D("-7")}]
    sets = [[ema5_ready()], [ema5_ready(stage="forming", entry=None, ready_if="the 17:57 candle closes ≤ 3864.25")],
            [ema5_ready(stage="open")], []]
    for ctx in ctxs:
        for st in sets:
            text = json.dumps(build(st, ctx=ctx)).lower()
            for w in FORBIDDEN:
                assert w not in text, (w, ctx.get("news"), [s.stage for s in st])
