"""Today, the app's start page (doc 83): home/today.py turns every market's coach answer into the one sentence, the
Decision Spine's five beats and each market's genome; descriptive words only."""
import json

from bots.tradegenome_sentinel.home import today

DAY_OK = [{"beat": "DAY", "status": "ok", "text": "London", "source": "session catalog"}, {"beat": "DAY", "status": "ok", "text": "ATR normal"}]
SELF_OK = [{"beat": "SELF", "status": "ok", "text": "today 1 trade of 4"}, {"beat": "SELF", "status": "ok", "text": "today +0.9R · +160"}]
SELF_STOP = SELF_OK + [{"beat": "SELF", "status": "amber", "text": "brake: the week is at -11.1R, half risk this week"},
                       {"beat": "SELF", "status": "stop", "text": "brake: the month is at -23.7 % of the account: stand aside, review first"}]


def card(engine, stage, state="READY", side="short", trig="ok", entry="3.791"):
    return {"setup": {"engine": engine, "name": {"ngfvg": "FVG after CHoCH", "ema5": "EMA5"}[engine], "stage": stage, "side": side, "entry": entry,
                      "ready_if": "the 15:27 candle closes ≤ 3785.11" if stage == "forming" else None},
            "verdict": {"state": state, "title": "", "reason": "the setup is ready and every hard rule passes. The decision is yours."},
            "beats": [{"beat": "FOCUS", "status": "ok"}, {"beat": "TRUST", "status": "ok"}, {"beat": "TRIGGER", "status": trig}], "plan": {"name": "Full"}}


LIVE = [{"key": k, "label": k.upper(), "dp": 2, "price": "1", "change_pct": 0.1, "spark": [[0, 1], [1, 2]], "port": p} for k, p in (("xau", 1), ("natgas", 2), ("btc", 3))]
ENG = {"xau": ["ema5"], "natgas": ["ngfvg"]}


def test_the_month_brake_says_stand_aside_and_reddens_self_on_every_genome():
    a = {"xau": {"day": DAY_OK, "self": SELF_STOP, "cards": [card("ema5", "forming")]}, "natgas": {"day": DAY_OK, "self": SELF_STOP, "cards": [card("ngfvg", "ready", "STAND_ASIDE")]},
         "btc": {"day": DAY_OK, "self": SELF_STOP, "cards": []}}
    t = today.compose(a, LIVE, [], ENG)
    assert t["verdict"]["lead"] == "Today is a day to" and t["verdict"]["emph"] == "stand aside." and t["verdict"]["tone"] == "stop"
    assert "the month is at -23.7 % of the account" in t["verdict"]["sub"]
    assert [b["q"] for b in t["spine"]] == ["Day", "Focus", "Trust", "Trigger", "Self"]
    assert t["spine"][4]["a"] == "Stand aside" and t["spine"][4]["tone"] == "stop" and t["spine"][1]["a"] == "2 setups"
    m = {r["key"]: r for r in t["markets"]}
    assert m["natgas"]["genome"] == ["go", "go", "go", "go", "stop"] and m["xau"]["genome"] == ["go", "go", "go", "hold", "stop"]
    assert m["btc"]["genome"] == ["go", "", "", "", "stop"] and m["btc"]["line"] == "no live strategy"
    assert [r["key"] for r in t["markets"]] == ["natgas", "xau", "btc"]  # ready, forming, then the rest
    assert "your rules say stand aside" in m["natgas"]["line"]


def test_a_clear_day_names_the_ready_setup_or_says_none():
    a = {"xau": {"day": DAY_OK, "self": SELF_OK, "cards": []}, "natgas": {"day": DAY_OK, "self": SELF_OK, "cards": [card("ngfvg", "ready")]}}
    t = today.compose(a, LIVE[:2], [], ENG)
    assert (t["verdict"]["lead"], t["verdict"]["emph"], t["verdict"]["tone"]) == ("A setup is ready on", "NATGAS.", "go")
    assert t["spine"][3]["a"] == "1 ready" and t["spine"][3]["w"] == "NATGAS at 3.791" and t["spine"][4]["a"] == "Clear"
    quiet = today.compose({"xau": {"day": DAY_OK, "self": SELF_OK, "cards": []}}, LIVE[:1], [], ENG)
    assert quiet["verdict"]["lead"] == "No setup yet." and quiet["spine"][1]["a"] == "No setup"
    down = today.compose({"xau": {"error": "URLError"}}, LIVE[:1], [], ENG)
    assert down["markets"][0]["genome"] == ["", "", "", "", ""] and down["markets"][0]["error"] == "URLError"


def test_the_words_describe_never_instruct():
    a = {"xau": {"day": DAY_OK, "self": SELF_STOP, "cards": [card("ema5", "open")]}, "natgas": {"day": DAY_OK, "self": SELF_OK, "cards": [card("ngfvg", "ready")]}}
    for s in ([], ):
        text = json.dumps(today.compose(a, LIVE, [], ENG)).lower()
        for w in ("buy now", "sell now", "should", "must ", " will ", "recommend", "take the trade", "enter now", "watch the"):
            assert w not in text, w


def test_the_timeline_drops_telegrams_coloured_dot():
    h = [{"category": "setups", "event": "result", "at_ms": 1, "label": "NATGAS", "title": "TradeGenome · NATGAS SELL · FVG after CHoCH result",
          "text": "🔴 SELL NATGAS: Target hit at 10:22 IST\nmore", "outcome": "won", "result": {"r": 0.92}, "decision": None, "url": None}]
    f = today.compose({}, [], h, {})["feed"][0]
    assert f["text"] == "SELL NATGAS: Target hit at 10:22 IST" and f["title"] == "NATGAS SELL · FVG after CHoCH result"
