"""The coach in the viewer (82_DECISION_COACH_C1_PLAN.md §7): coach/inputs.py shapes Sentinel's facts, coach.js renders
/api/coach (Node), and the page and the server carry it. The answers come from coach.answer.build, as in the viewer."""
import json
import shutil
import subprocess
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.coach import answer as ca
from bots.tradegenome_sentinel.coach import inputs as ci
from bots.tradegenome_sentinel.tests.test_sentinel_coach_answer import CTX, DOC, FORBIDDEN, NOW, SIZING, ema5_ready

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
COACH_JS = STATIC / "coach.js"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str, answer: dict):
    script = ('const COACH = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return COACH;")();\n'
              'const A = JSON.parse(process.argv[2]);\n'
              f"process.stdout.write(JSON.stringify((() => {{ {body} }})()));")
    out = subprocess.run(["node", "-e", script, str(COACH_JS), json.dumps(answer, default=str)], capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


def answer(setups, ctx=CTX):
    a = ca.build(market="xau", rules_doc=DOC, setups=setups, ctx=ctx, sizing=SIZING)
    return json.loads(json.dumps({**a, "liquidity": CTX["liquidity"], "price": "3861.0", "atr15": "10", "missing": []}, default=str))


# ---- coach/inputs.py

def test_bias_atr_and_liquidity():
    view = {"rows": [{"tf": "1H", "status": "closed", "dir": "turning_down"}, {"tf": "15M", "status": "closed", "dir": "up"},
                     {"tf": "4H", "status": "closed", "dir": "down"}]}
    assert ci.bias(view) == {"15M": "bull", "1H": "bear"} and ci.bias(None) == {"15M": None, "1H": None}
    bars = [(i, (D(100), D(102), D(100), D(101))) for i in range(200)]
    now, ratio = ci.atr(bars)
    assert now == D(2) and ratio == D(1)
    assert ci.atr(bars[:10]) == (None, None)
    lv = [{"price": "3880.000000", "name": "1D PDH"}, {"price": "3880", "name": "4H level"}, {"price": "3842.1", "name": "PDL"},
          {"price": "3870", "name": "1H EQ highs"}]
    assert ci.liquidity(lv, 3861.0) == {"above": [{"price": "3870", "name": "1H EQ highs"}, {"price": "3880", "name": "1D PDH · 4H level"}],
                                        "below": [{"price": "3842.1", "name": "PDL"}]}


def test_self_stats_counts_the_day_from_0530_ist():
    day0 = ci.day_start(NOW)
    assert day0 % 86_400_000 == 0 and day0 <= NOW
    t = lambda o, c, pnl, cur="USDT", r=None: {"status": "closed", "opened_ms": o, "closed_ms": c, "realized_pnl": pnl, "currency": cur, "realized_r": r}
    trades = [t(day0 - 7_200_000, day0 - 3_600_000, "-5"),  # yesterday (this month / week)
              t(day0 + 60_000, day0 + 600_000, "2"),  # today, a win (₹204)
              t(day0 + 700_000, day0 + 900_000, "-1.5"),  # loss ₹153
              t(day0 + 950_000, day0 + 1_000_000, "-200", "INR", "-1.2"),  # loss with its own R
              {"status": "open", "opened_ms": day0 + 1_100_000, "closed_ms": None, "realized_pnl": None}]
    s = ci.self_stats(trades, NOW, D("102"), D("375"), D("50000"))
    d = s["day"]
    assert d["trades"] == 4 and d["money"] == D("-149.0") and d["losses_in_row"] == 2 and d["last_loss_ms"] == day0 + 1_000_000
    assert d["r"] == D("204") / 375 + D("-153.0") / 375 + D("-1.2")
    assert s["month_pct"] is not None and s["week_r"] is not None
    gold = [{**x, "market_key": "xau"} for x in trades]  # R from each trade's own market's risk, whichever card asks
    by = ci.self_stats(gold, NOW, D("102"), {"xau": D("178.5"), "natgas": D("118.8")}, D("50000"))
    assert by["day"]["r"] == D("204") / D("178.5") + D("-153.0") / D("178.5") + D("-1.2")


def test_positions_take_each_lot_at_its_own_sl():
    pf = {"positions": [{"pair": "B-XAU_USDT", "side": "long", "qty": "0.2", "entry": "3800", "stop_loss": "3790", "margin": "INR",
                         "lots": [{"side": "long", "qty": "0.1", "entry": "3800", "stop_loss": "3795"},
                                  {"side": "long", "qty": "0.1", "entry": "3802", "stop_loss": None}]},
                        {"pair": "B-ETH_USDT", "market": "ETH", "side": "short", "qty": "1", "entry": "3000", "stop_loss": "3100", "margin": "USDT"}]}
    ps = ci.positions(pf, {"B-XAU_USDT": "xau"})
    assert [(p.market, p.wallet, p.qty, p.stop) for p in ps] == [("xau", "INR", D("0.1"), D("3795")), ("xau", "INR", D("0.1"), None),
                                                                 ("eth", "USDT", D("1"), D("3100"))]


# ---- coach.js

@need_node
def test_the_card_renders_verdict_beats_plan_and_size():
    a = answer([ema5_ready()])
    html = node("return COACH.render(A, 2);", a)
    assert "READY: your rules are met" in html and "EMA5" in html and "Plan: Full" in html and "Size 0.274" in html
    assert "decided by risk per trade" in html and "0.75 % = ₹375 per trade" in html and "Nothing is ordered from here" in html
    assert node("return COACH.lines(A);", a) == [{"price": 3861.2, "color": "#e7eaf0", "title": "coach entry", "style": 2},
                                                 {"price": 3874.6, "color": "#ef4444", "title": "coach SL", "style": 2},
                                                 {"price": 3847.8, "color": "#22c55e", "title": "coach target", "style": 2}]
    deck = node("return COACH.compact(A, 2);", a)
    assert "READY" in deck and "size 0.274" in deck


@need_node
def test_stand_aside_wait_none_and_open():
    news = CTX | {"news": {"name": "US <b>CPI</b>", "at_ms": NOW + 9 * 60_000}}
    html = node("return COACH.render(A, 2);", answer([ema5_ready()], news))
    assert "⛔ STAND ASIDE" in html and "US &lt;b&gt;CPI&lt;/b&gt;" in html and "<b>CPI" not in html
    f = node("return COACH.compact(A, 2);", answer([ema5_ready(stage="forming", entry=None, target=None, ready_if="the 17:57 candle closes ≤ 3864.25")]))
    assert "WAIT: EMA5 is forming" in f and "ready if the 17:57 candle closes ≤ 3864.25" in f
    n = answer([])
    assert "No setup from your allowed strategies" in node("return COACH.render(A, 2);", n)
    assert "3880.00" in node("return COACH.compact(A, 2);", n) and node("return COACH.lines(A);", n) == []
    o = node("return COACH.openSteps(A);", answer([ema5_ready(stage="open", entry_kind="filled")]))
    assert o["plan"] == "Full" and o["steps"][1].startswith("All out at 3847.80")
    assert node('return COACH.render({error: "boom"});', {}) == '<div class="cempty">The coach is not available: boom</div>'


@need_node
def test_the_rendered_words_describe_never_instruct():
    for st in ([ema5_ready()], [ema5_ready(stage="open")], []):
        html = node("return COACH.render(A, 2) + COACH.compact(A, 2);", answer(st)).lower()
        for w in FORBIDDEN:
            assert w not in html, w


def test_the_page_and_the_server_carry_the_coach():
    page = (STATIC / "index.html").read_text(encoding="utf-8")
    assert '<script src="coach.js"></script>' in page and 'id="coach"' in page
    assert page.index("coach.js") < page.index("app.js")
    server = (STATIC.parents[0] / "server.py").read_text(encoding="utf-8")
    assert '"/coach.js"' in server and '"/api/coach"' in server
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    assert "function loadCoach()" in app and "coachLines()" in app and "COACH.compact" in app


# ---- other markets (owner 18 Nov): a setup on crude shows while gold is on screen

def test_other_markets_summary_keeps_setups_ready_first(monkeypatch):
    from bots.tradegenome_sentinel.viewer import coach_api
    ready = answer([ema5_ready()])
    forming = answer([ema5_ready(stage="forming", entry=None, target=None, ready_if="x")])
    by_port = {8774: ready, 8772: forming, 8768: answer([])}
    monkeypatch.setattr(coach_api, "_OTHERS", {"at": 0.0, "data": None})
    monkeypatch.setattr(coach_api.cr, "live_engines", lambda: {"xau": ["ema5"], "xag": ["ema5"], "natgas": ["ngfvg"], "cl": ["ngfvg"]})
    d = coach_api.others("xau", fetch=lambda port: by_port.get(port, {"error": "URLError"}))
    assert [m["key"] for m in d["markets"]] == ["cl", "xag", "natgas"]
    assert d["markets"][0]["cards"] == [{"name": "EMA5", "side": "short", "stage": "ready", "state": "READY",
                                         "title": "READY: your rules are met", "reason": ready["cards"][0]["verdict"]["reason"],
                                         # doc 102 chip: the setup's phase, NOW sentence and story (EMA5's story joins in stage 3)
                                         "phase": ready["cards"][0]["setup"].get("phase"), "now": ready["cards"][0]["setup"].get("now"),
                                         "story": ready["cards"][0]["setup"].get("story")}]
    assert d["markets"][2]["cards"] == []


@need_node
def test_the_other_markets_strip_links_to_their_trading_view():
    d = {"markets": [{"key": "cl", "label": "CRUDE", "port": 8774, "cards": [{"name": "FVG after CHoCH", "side": "long", "stage": "ready",
                                                                             "state": "READY", "title": "READY: your rules are met", "reason": "r"}]},
                     {"key": "xag", "label": "SILVER", "port": 8772, "cards": []}]}
    html = node('return COACH.others(A, "https://t40.example");', d)
    assert 'href="https://t40.example:8774/?mode=live&amp;view=trading"' in html and "CRUDE" in html and "▲ ready" in html
    assert "SILVER" not in html
    assert node('return COACH.others(A, "h");', {"markets": []}) == ""
    assert "no setup right now" in node('return COACH.others(A, "h", true);', {"markets": []})


def test_a_request_never_waits_on_a_new_minute(monkeypatch):
    import threading, time
    from bots.tradegenome_sentinel.viewer import coach_api
    from bots.tradegenome_sentinel.alerts import store
    gate, calls = threading.Event(), []

    def slow(m, live, pf, rules):
        calls.append(1)
        gate.wait(5)
        return {"market": m.key, "n": len(calls)}
    monkeypatch.setattr(coach_api, "build", slow)
    monkeypatch.setattr(coach_api, "_CACHE", {"xau": (0, {"market": "xau", "n": 0})})  # last minute's answer
    monkeypatch.setattr(coach_api, "_BUSY", set())
    m = store.MARKETS["xau"]
    t0 = time.time()
    assert coach_api.get(m, None, dict, None) == {"market": "xau", "n": 0} and time.time() - t0 < 0.5
    assert coach_api.get(m, None, dict, None)["n"] == 0 and calls == [1]  # one computation at a time
    gate.set()
    for _ in range(50):
        if coach_api._CACHE["xau"][1]["n"] == 1:
            break
        time.sleep(0.05)
    assert coach_api.get(m, None, dict, None)["n"] == 1
