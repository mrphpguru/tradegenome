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


# ---- any number of strategies (mockup 135, owner 28 Dec 2026: "if strategy list grow how you handel all here") -----------
from datetime import datetime  # noqa: E402
from pathlib import Path  # noqa: E402

import pytest  # noqa: E402

from bots.tradegenome_sentinel.coach import trades as ct  # noqa: E402
from bots.tradegenome_sentinel.tests.test_sentinel_coach_card import need_node  # noqa: E402

LABELS = {"xau": "GOLD", "natgas": "NATGAS", "xag": "SILVER"}


def ist(h, m, d=28):
    return int(datetime(2026, 12, d, h, m, tzinfo=ct.IST).timestamp() * 1000)


def gold(**over):
    return {"key": "k1", "status": "open", "side": "short", "entry": "3610.00", "stop": "3620.00", "target": "3600.00", "entry_ms": ist(14, 0), "overlap": False} | over


def older(states, live=None, cards=None, prices=None, rate=100.0):
    return ct.older(states, live or {"xau": ["ema5"]}, cards or {}, prices or {"xau": 3603.0}, rate, LABELS, ist(16, 0))


def test_an_older_strategys_open_trade_has_its_rupees_after_fees_and_its_story():
    t, = older({"xau": {"ema5": {"trades": [gold(), gold(key="k2", overlap=True)]}}})
    assert (t["state"], t["side"], t["name"], t["label"]) == ("open", "SELL", "EMA5", "GOLD") and t["say"] == "SELL at 3610.00. Stop 3620.00, target 3600.00."
    assert t["inr"] == round((7 - 0.0001 * (3610 + 3603)) * 0.40 * 100, 2) and "story=ema5%7Ck1" in t["url"] and t["look"] is None
    assert older({"xau": {"ema5": {"trades": [gold()]}}}, rate=None)[0]["inr"] is None


def test_a_trade_that_used_most_of_its_risk_needs_a_look_not_one_whose_stop_is_in_profit():
    st = lambda **o: {"xau": {"ema5": {"trades": [gold(**o)]}}}  # noqa: E731
    assert older(st(), prices={"xau": 3618.0})[0]["look"] == "Close to its stop" and older(st(), prices={"xau": 3617.9})[0]["look"] is None
    assert older(st(trail_stop="3604.00"), prices={"xau": 3603.9})[0]["look"] is None


def test_what_an_older_strategy_did_today_and_what_it_waits_for():
    won = gold(status="win", exit_ms=ist(11, 4), net_usd="2.99")
    t, = older({"xau": {"ema5": {"trades": [gold(key="y", status="loss", exit_ms=ist(20, 0, 27), net_usd="-5"), won]}}})
    assert (t["state"], t["inr"], t["today"]) == ("over", 299.0, {"n": 1, "inr": 299.0}) and t["say"] == "Closed at 11:04 AM. Waits for its signal."
    both, = older({"xau": {"ema5": {"trades": [won, gold(key="n")]}}})
    assert both["state"] == "open" and both["today"]["n"] == 1
    news, = older({"xau": {"newsbr": {"next": {"t0": ist(19, 0)}}}}, {"xau": ["newsbr"]})
    assert news["next"] == ist(19, 0) and news["say"] == "Waits for the news of 7:00 PM."
    ready, = older({}, {"natgas": ["ngfvg"]}, {"natgas": [card("ngfvg", "ready", "STAND_ASIDE")]})
    assert (ready["state"], ready["look"], ready["say"]) == ("ready", "Setup ready, your rules say stand aside", "SELL at 3.791.")
    row = {"key": "g", "stage": "closed", "s": 1, "entry": 3.8, "stop": 3.7, "exit_ms": ist(12, 0), "usdt": -1.5}
    gas, = older({"natgas": {"ngfvg": {"last": [row, {"key": "v", "stage": "void", "s": 1}]}}}, {"natgas": ["ngfvg"]})
    assert gas["today"] == {"n": 1, "inr": -150.0}
    down, = ct.with_trouble([gas], {"natgas": {"trouble": {"ngfvg": {"since_ms": ist(15, 0), "said": True}}}})
    assert down["look"] == "Cannot run since 3:00 PM" and down["cant"]


def test_the_loss_limit_and_an_old_price_ask_for_a_look():
    ir = {"position": {"exits": [{"kind": "loss_inr", "value": 2000}]}}
    assert ct.near_limit(ir, [], -1690.0) == "₹310 from its loss limit" and ct.near_limit(ir, [], -1500.0) is None and ct.near_limit(ir, [], -2100.0) == "At its loss limit"
    assert ct.trading_now("nifty", ist(15, 29)) and not ct.trading_now("nifty", ist(15, 31)) and ct.trading_now("mcx_natgas", ist(23, 40)) and not ct.trading_now("nifty", ist(12, 0), lambda d: False)
    assert [ct.exchange(k) for k in ("nifty", "mcx_crude", "xau")] == ["NSE", "MCX", "Crypto"]


def many(n=40, look=2):
    mk = [("nifty", "NIFTY"), ("mcx_natgas", "MCX Natural gas"), ("mcx_crude", "MCX Crude oil"), ("xau", "GOLD"), ("xag", "SILVER"), ("cl", "CRUDE"), ("btc", "BTC"), ("eth", "ETH")]
    out = []
    for i in range(n):
        k, label = mk[i % 6 if i < n - 2 else 6 + i % 2]
        state = "open" if i < 11 else "over" if i < 15 else "waiting"
        out.append({"id": f"v{i}|{k}|1", "market": k, "label": label, "name": f"Rule {i}", "tag": "paper", "stage": "paper", "state": state, "inr": 100.0 * (i - 5) if state != "waiting" else None,
                    "say": "2 legs open." if state == "open" else "Waits.", "ends": "Ends at 3:15 PM." if state == "open" else "", "next": ist(9, 20, 29) + i if state == "waiting" else None, "url": f"http://127.0.0.1:80/s/{i}",
                    "record": "December: 1 finished trade.", "look": "₹310 from its loss limit" if i < look else None, "today": {"n": int(state == "over"), "inr": 100.0 * (i - 5) if state == "over" else None}})
    return ct.order(out)


def test_the_coach_counts_many_trades_and_names_only_what_needs_a_look():
    t = today.compose({"xau": {"day": DAY_OK, "self": SELF_OK, "cards": []}}, LIVE[:1], [], ENG, many(), ist(14, 32))
    assert (t["verdict"]["lead"], t["verdict"]["emph"], t["verdict"]["tone"]) == ("Eleven strategy trades are open.", "Two need a look.", "hold")
    assert "Rule 0: ₹310 from its loss limit." in t["verdict"]["sub"] and "Rule 5" not in t["verdict"]["sub"]
    assert t["spine"][1]["w"].endswith(" · 8 more") and t["spine"][2]["w"].endswith(" · 8 more") and t["spine"][3]["a"] == "2 need a look"
    calm = today.compose({}, LIVE[:1], [], ENG, many(look=0), ist(14, 32))["verdict"]
    assert (calm["emph"], calm["tone"]) == ("Nothing needs a look.", "go")
    assert {m["x"] for m in t["markets"]} == {"NSE", "MCX", "Crypto"} and t["markets"][0]["key"] in ("nifty", "mcx_natgas")


def test_an_older_strategy_is_not_counted_twice_with_its_coach_card():
    ts = older({"xau": {"ema5": {"trades": [gold()]}}})
    t = today.compose({"xau": {"day": DAY_OK, "self": SELF_OK, "cards": [card("ema5", "open")]}}, LIVE[:1], [], ENG, ts, ist(16, 0))
    assert t["spine"][1]["a"] == "1 trade open" and t["verdict"]["lead"] == "One strategy trade is open on"


@need_node
@pytest.mark.parametrize("n", [4, 40])
def test_the_page_stays_short_with_any_number_of_strategies(n, tmp_path):
    import subprocess
    page = (Path(today.__file__).parent / "static" / "today.html").read_text(encoding="utf-8")
    code = page.split("<script>\n// Today")[1].split("</script>")[0].replace("load(); setInterval", "if (0) setInterval")
    data = today.compose({}, LIVE[:1], [], ENG, many(n, 1), ist(14, 32)) | {"now_ms": ist(14, 32), "system": {"mysql": True}}
    js = (f'const C0 = {{ innerHTML: "", addEventListener(k, f) {{ this[k] = f; }} }};'
          'const TG = { shell: () => C0, esc: (x) => String(x ?? ""), ic: () => "", sub() {}, hm: () => "10:00" }, document = { getElementById: () => null, addEventListener() {} };'
          'const AppLinks = { at: (p, r) => r, rehost: (u) => u, service: () => ({}) };\n// Today' + code +
          f'\nrender({json.dumps(data)}); const a = C0.innerHTML; const press = (d) => C0.click({{ target: {{ closest: () => ({{ dataset: d }}) }} }});'
          'press({ m: "nifty" }); press({ all: "now" }); const b = C0.innerHTML; press({ x: "MCX" }); console.log(JSON.stringify([a, b, C0.innerHTML]));')
    f = tmp_path / "t.js"
    f.write_text(js, encoding="utf-8")
    first, opened, mcx = json.loads(subprocess.run(["node", str(f)], capture_output=True, text=True, check=True, encoding="utf-8").stdout)
    assert first.count('class="now"') <= 5 and first.count('class="nxt"') <= 3 and first.count('class="mkt"') <= 8
    assert "undefined" not in first + opened + mcx and "NaN" not in first + opened + mcx and "₹310 from its loss limit" in first.split("Can start next")[0]
    if n == 40:
        assert "7 more open" not in first and "6 more open" in first and "2 quiet markets: BTC, ETH" in first and opened.count('class="now"') == 11 + 6
        assert "strategies?market=nifty" in opened and "NIFTY" not in mcx.split('class="cols"')[1]
