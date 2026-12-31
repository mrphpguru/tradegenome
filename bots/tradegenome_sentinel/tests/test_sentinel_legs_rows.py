"""The leg rows on the chart (doc 116 items 116-1 and 116-2, drawing 137): viewer/legs_rows.py turns a finished Story into
the chart's `position` and asks sentinel@stories for a missing one; legs.js works out the rupees and words from it (Node).
All prices here are made up."""
import json
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.alerts import stories
from bots.tradegenome_sentinel.viewer import legs_rows as lr

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
MIN = 60_000
T0 = 1_798_431_000_000  # 28 Dec 2026, 09:40 IST


def leg(n, name, side, entry, out, a, z, again=0, strike=100.0, qty=10, why="leg_stop", px=None, stop=None, wait=None):
    end = [] if z is None else [[T0 + z * MIN, out]]
    return {"n": n, "again": again, "name": name, "side": side, "strike": strike, "qty": qty, "lots": 1, "expiry": "2026-12-29", "entry": entry,
            "from_ms": T0 + a * MIN, "to_ms": None if z is None else T0 + z * MIN, "exit": None if z is None else out,
            "parts": [] if z is None else [[T0 + z * MIN, out, qty, why]], "px": [[T0 + a * MIN, entry], *([[T0 + m * MIN, v] for m, v in px or []]), *end],
            "stop": [[T0 + a * MIN, s] for s in ([stop] if stop else [])], "base": [], "idle": [], "wait": wait}


def play(legs, end, net=None, charges=None, **k):
    return {"index": "NIFTY", "from_ms": T0, "to_ms": None if end is None else T0 + end * MIN, "last_ms": T0 + (end or 9) * MIN, "legs": legs,
            "limits": {"profit": 500.0, "loss": 300.0, "lock": {"at": 200.0, "keep": 50.0}}, "net": net, "charges": charges, **k}


def straddle():  # the call is stopped after 3 minutes, waits, is sold again at 20 and closes at 30; the put stays to 30
    return play([leg(1, "100 call", "sell", 10.0, 13.0, 0, 3, px=[(1, 11.0), (2, 12.0)], stop=12.5, wait={"to_ms": T0 + 20 * MIN, "price": 10.0}),
                 leg(2, "100 put", "sell", 9.0, 6.0, 0, 30, why="signal", px=[(3, 8.0), (20, 7.0)]),
                 leg(1, "100 call", "sell", 9.5, 9.0, 20, 30, again=1, why="signal")], 30, net=-5.0, charges=10.0)


def hybrid():
    return play([leg(1, "future", "buy", 100.0, 104.0, 0, 30, strike=None, why="signal", px=[(10, 95.0)]),
                 leg(2, "98 put", "buy", 3.0, 1.0, 0, 30, strike=98.0, why="signal", px=[(10, 5.0)])], 30, net=10.0, charges=10.0)


def body(p, **k):
    return {"ok": True, "market": "nifty", "story": {"strategy": "builder", "name": "Test", "tf": "15M", "tf_ms": 900_000, "steps": [{"ms": T0, "tf": "15M"}], "charts": [1], "legs": {"rows": []}, "play": p}, **k}


def test_every_entry_is_its_own_line_and_the_protecting_leg_is_named():
    p = lr.position(straddle(), "NIFTY")
    assert [(x["n"], x["again"], x["role"], x["cp"]) for x in p["legs"]] == [(1, 0, "sold", "call"), (1, 1, "sold", "call"), (2, 0, "sold", "put")]
    assert p["legs"][0]["close_px"] == 13.0 and p["legs"][0]["why"] == "leg_stop" and p["limits"] == {"profit": 500.0, "loss": 300.0}
    h = lr.position(hybrid(), "NIFTY")
    assert [(x["role"], x["cp"], x["tag"]) for x in h["legs"]] == [("bought", "future", "BOUGHT"), ("hedge", "put", "INSURANCE")]
    spread = [leg(1, "100 call", "buy", 10.0, 1.0, 0, 5), leg(2, "110 call", "sell", 4.0, 1.0, 0, 5)]
    assert lr.position(play(spread, 5), "NIFTY")["legs"][0]["role"] == "bought"  # the dearer bought leg is the trade, not its insurance
    assert lr.position(None, "") is None and lr.position({"legs": []}, "") is None


def test_the_story_is_only_for_its_own_market_and_opens_on_candles_that_show_it():
    st = lr.story_of(body(straddle()), "nifty")
    assert st["tf"] == "1M" and st["steps"][0]["tf"] == "1M" and st["multi"] and not {"play", "charts", "legs"} & set(st)
    assert lr.story_of(body(straddle()), "xau") is None and lr.story_of(body(None), "nifty") is None
    long = play([leg(1, "100 call", "sell", 10.0, 9.0, 0, 9000)], 9000)
    assert lr.story_of(body(long), "nifty")["tf"] == "15M"


def test_the_chart_tells_the_plays_own_steps_each_on_its_candle():
    """Owner 30 Dec 2026 ("not clear where legs close, still open"): the chart's step list is the play's (which leg closed,
    which waits, which is open now), numbered on the market's price at that minute; no phone bells, no setup phases."""
    p = straddle()
    p["steps"] = [{"n": 1, "ms": T0, "when": "09:40", "title": "You sell the 100 call and the 100 put", "text": "a"},
                  {"n": 2, "ms": T0 + 3 * MIN, "when": "09:43", "title": "The 100 call hits its stop and closes", "text": "b"},
                  {"n": 3, "ms": T0 + 30 * MIN, "when": "10:10", "title": "The rule closes the trade", "text": "c"}]
    bars = [[T0 + k * MIN, 1, 2, 0, 100.0 + k] for k in range(40)]
    st = lr.story_of(body(p, bars=bars), "nifty")
    assert [(x["n"], x["step"], x["price"], x["phase"]) for x in st["steps"]] == [
        (1, "You sell the 100 call and the 100 put", 100.0, "entered"), (2, "The 100 call hits its stop and closes", 103.0, "entered"),
        (3, "The rule closes the trade", 130.0, "ended")]
    assert st["no_bells"] and st["phases"] == ["entered", "ended"] and st["steps"][0]["when"] is None


class Redis:
    def __init__(self):
        self.kv, self.jobs = {}, []

    def get(self, k):
        return self.kv.get(k)

    def set(self, k, v, nx=False, ex=None):
        if nx and k in self.kv:
            return None
        self.kv[k] = v
        return True

    def rpush(self, k, v):
        self.jobs.append((k, json.loads(v)))


KEY = "p-" + stories.key(7, T0, "nifty")


def test_a_missing_story_is_asked_of_sentinels_own_job_never_of_the_builder():
    r = Redis()
    assert lr.read(7, T0, "nifty", conn=(r, "p-")) == (None, lr.WAIT, 202)
    assert lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 202
    assert r.jobs == [("p-" + stories.WANT, {"version": 7, "conf_ms": T0, "market": "nifty"})]  # once, and not on builder:jobs
    r.kv[KEY] = json.dumps(body(straddle()))
    r.kv.pop(KEY + ":asked")
    st, _, code = lr.read(7, T0, "nifty", conn=(r, "p-"))
    assert code == 200 and st["position"]["net_inr"] == -5.0 and len(r.jobs) == 1  # a finished trade is never asked for again
    r.kv["p-" + stories.key(8, T0, "nifty") + ":why"] = "No candles."
    assert lr.read(8, T0, "nifty", conn=(r, "p-")) == (None, "No candles.", 404)
    r.kv["p-" + stories.key(9, T0, "nifty") + ":why"] = stories.NOT_PAPER  # research only: the builder tells it
    assert lr.read(9, T0, "nifty", conn=(r, "p-")) == (None, "no legs", 404)


def test_an_open_trades_story_is_shown_and_the_job_is_told_someone_looks():
    r = Redis()
    r.kv[KEY] = json.dumps(body(play([leg(1, "100 call", "sell", 10.0, None, 0, None), leg(2, "100 put", "sell", 9.0, None, 0, None)], None)))
    assert lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 200 and lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 200 and len(r.jobs) == 1
    r2 = Redis()
    r2.kv[KEY] = json.dumps(body(None))  # a rule on candles: no legs, its Story page tells it
    assert lr.read(7, T0, "nifty", conn=(r2, "p-")) == (None, "no legs", 404) and not r2.jobs


# ---- legs.js

def node(js, pos):
    script = ('const L = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Legs;")();\n'
              f"const P = L.norm(JSON.parse(process.argv[2])), T0 = {T0}, at = (m) => T0 + m * 60000;\n"
              f"process.stdout.write(JSON.stringify((() => {{ {js} }})()));")
    return json.loads(subprocess.run(["node", "-e", script, str(STATIC / "legs.js"), json.dumps(pos)], capture_output=True, text=True, encoding="utf-8", check=True).stdout)


@need_node
def test_rupees_at_each_moment_and_at_the_end():
    p = lr.position(straddle(), "NIFTY")
    got = node("return [0, 2, 3, 20, 30].map((m) => L.sum(P, at(m)));", p)
    assert [x["t"] for x in got] == [0, -20, -20, -10, 5]  # 2: call −20 · 3: call −30, put +10 · 20: put +20 · 30: −30 +5 +30
    assert got[2]["c"] == -30 and got[2]["o"] == 10
    assert round(got[-1]["t"] - p["charges"], 2) == p["net_inr"]
    assert node("return L.lanes(P).map((x) => x.length);", p) == [2, 1]


@need_node
def test_a_leg_closed_in_two_parts():
    lg = leg(1, "100 call", "sell", 10.0, 6.0, 0, 9, px=[(5, 8.0)])
    lg["parts"] = [[T0 + 5 * MIN, 8.0, 4, "leg_target"], [T0 + 9 * MIN, 6.0, 6, "leg_target"]]
    assert node("return [4, 5, 9].map((m) => L.pl(P.legs[0], at(m)));", lr.position(play([lg], 9), "NIFTY")) == [0, 20, 32]


@need_node
def test_rsi_points_become_rupees():
    p = {"lot": 65, "side": "PE", "start_ms": T0, "end_ms": T0 + 30 * MIN, "net": 4.0, "nifty": [[T0, 101.0]],
         "legs": [{"name": "100 put · 29 Dec", "role": "sold", "open_ms": T0, "open_px": 10.0, "close_ms": T0 + 30 * MIN, "close_px": 5.0, "prices": [[T0, 10.0, "fill"]]}]}
    assert node("return [L.sum(P, at(30)).t, P.net_inr, P.charges, P.legs[0].strike, P.legs[0].cp];", p) == [325, 260, 65, 100, "put"]


@need_node
def test_the_words_tell_only_what_is_known_then_and_give_no_advice():
    p = lr.position(straddle(), "NIFTY")
    stop, later, over = node("return [4, 25, 30].map((m) => L.say(P, at(m))[0]);", p)
    assert "hit its stop" in stop and "The trade is not over" in stop and "comes back to ₹10.00" in stop and "9.5" not in stop
    assert "again if" not in later and over.startswith("<b>The trade is over.</b>") and "₹10 charges" in over
    early = node("return L.box(P, at(4), {});", p)
    assert "TRADE OVER" not in early and "9.50" not in early and "entered 2 times" not in early
    hy = node("return L.say(P, at(10))[0] + L.say(P, at(1))[0];", lr.position(hybrid(), "NIFTY"))
    assert "below your price" in hy and "pays part of a loss back" in hy
    for text in (stop, later, over, early, hy):
        low = text.lower()
        assert not any(f" {w} " in low for w in ("buy", "sell", "should", "will", "must", "recommend"))


@need_node
def test_a_long_trade_is_told_by_month_and_week_and_nothing_after_the_clock():
    day = 1440
    p = lr.position(play([leg(1, "100 call", "sell", 10.0, 4.0, 0, 40 * day, px=[(d * day, 10 - d * 0.1) for d in range(1, 40)])], 40 * day, net=50.0, charges=10.0), "NIFTY")
    whole, part = node("return [40, 30].map((d) => L.box(P, at(d * 1440), {}));", p)
    assert "Month by month, week by week" in whole and "February" in whole and "Trade over" in whole
    assert "February" not in part and "Trade over" not in part
    assert whole.count("<details") == whole.count("</details>")


@need_node
def test_the_trader_picks_which_open_trade_the_trading_view_shows():
    script = """
      const row = (id, state, legs = 2, market = "nifty") => ({ id, state, market, url: `/?story=${encodeURIComponent(id)}`, legs: Array(legs).fill({}) });
      globalThis.S = { mode: "live", view: "trading", trades: [row("a", "open"), row("b", "open", 1), row("c", "over"), row("d", "waiting"), row("e", "open", 0), row("f", "open", 2, "gold")] };
      globalThis.CMD = { key: "nifty" }; globalThis.innerWidth = 1366; globalThis.scheduleSessions = () => {}; globalThis.keepSet = () => {}; globalThis.document = { hidden: true };
      const src = require("fs").readFileSync(process.argv[1], "utf8").replace("return { idle, shown, chosen,", "return { u, choose, opens, idle, shown, chosen,");
      const L = new Function(src + "; return Legs;")(), out = [];
      out.push(L.opens().map((t) => t.id), L.shown(), L.chosen());
      globalThis.innerWidth = 360; L.u.P = {}; out.push(L.chosen()); globalThis.innerWidth = 1366; L.u.P = null;
      L.u.off = true; try { L.choose("b"); } catch { /* no page to draw on */ }
      out.push(L.shown(), L.chosen());
      S.view = "analysis"; out.push(L.shown()); S.view = "trading"; out.push(L.shown());
      S.trades[1].state = "over"; out.push(L.shown());
      S.mode = "replay"; out.push(L.shown());
      process.stdout.write(JSON.stringify(out));"""
    got = json.loads(subprocess.run(["node", "-e", script, str(STATIC / "legs.js")], capture_output=True, text=True, encoding="utf-8", check=True).stdout)
    assert got[:3] == [["a", "b"], "a", None]  # one leg is enough; closed, waiting, leg-less and other markets' trades are not in the switch
    assert got.pop(3) == "a"  # a phone: Story opens the trade that stands on the screen, picked or not
    assert got[3:5] == ["b", "b"]
    assert got[5:7] == [None, "b"]  # the pick stays when he comes back to Trading
    assert got[7:] == ["a", None]  # his trade closed: the next open one; Replay has no open trade


@need_node
def test_a_phones_trading_view_holds_the_running_trades_and_todays_finished_ones():
    script = """
      const row = (id, state) => ({ id: "v1|nifty|" + id, state, market: "nifty", url: `/?story=${id}`, legs: state === "waiting" ? [] : [{}, {}] });
      globalThis.S = { mode: "live", view: "trading", trades: [row("done", "over"), row("run", "open")] };
      globalThis.CMD = { key: "nifty" }; globalThis.innerWidth = 360; globalThis.innerHeight = 700; globalThis.document = { hidden: true };
      const src = require("fs").readFileSync(process.argv[1], "utf8").replace("return { idle,", "return { u, idle,");
      const L = new Function(src + "; return Legs;")(), out = [];
      L.u.want = "done"; out.push(L.shown());
      L.u.chose = true; out.push(L.shown());
      S.trades.pop(); L.u.chose = false; out.push(L.shown());
      globalThis.innerWidth = 1366; out.push(L.shown()); globalThis.innerWidth = 360;
      S.trades = [row("w", "waiting")]; out.push(L.idle());
      S.coach = { cards: [{}] }; out.push(L.idle()); S.coach = null;
      S.trades = [{ ...row("w", "waiting"), id: "ema5|nifty" }]; out.push(L.idle());
      process.stdout.write(JSON.stringify(out));"""
    got = json.loads(subprocess.run(["node", "-e", script, str(STATIC / "legs.js")], capture_output=True, text=True, encoding="utf-8", check=True).stdout)
    assert got[:3] == ["run", "done", "done"]  # a running trade first; today's finished one when he picks it, or when nothing runs
    assert got[3] is None  # a laptop's Trading keeps to the running trades
    assert got[4:] == [True, False, False]  # nothing today: what the strategies wait for, unless the coach has a setup of its own


def test_a_version_0_2_paper_trade_has_one_id_everywhere():
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    live = (STATIC.parents[1] / "alerts" / "rsi5232_live.py").read_text(encoding="utf-8")
    assert 'key=(f"{tag}:" if tag else "")' in live  # the record's key names the version ...
    assert """sid = f"rsi5232|{pos['key']}\"""" in server  # ... so the page's id is that key, never the version twice (31 Dec: no money on v0.2)


def test_the_page_and_the_server_carry_it():
    page = (STATIC / "index.html").read_text(encoding="utf-8")
    assert page.index("legs.js") < page.index('"story.js"') < page.index('"app.js"') and 'href="legs.css"' in page
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert '"/legs.js"' in server and '"/legs.css"' in server
    story = (STATIC / "story.js").read_text(encoding="utf-8")
    assert 'typeof Legs !== "undefined"' in story  # the builder's Story page and the public lab have no legs.js


@need_node
def test_a_phones_story_says_each_step_in_short_whole_sentences():
    leg = {"name": "100 put", "role": "sold", "qty": 10, "open_ms": 60_000, "open_px": 5.0, "prices": [[60_000, 5.0]], "n": 1}
    pos = {"start_ms": 60_000, "end_ms": 600_000, "net_inr": -40, "lot": 10,
           "legs": [{**leg, "close_ms": 300_000, "close_px": 8.0, "why": "leg_stop", "again": 0},
                    {**leg, "open_ms": 420_000, "close_ms": 600_000, "close_px": 4.0, "why": "time", "again": 1}]}
    steps = [{"ms": 60_000, "step": "You sell the 100 put", "phase": "entered"}, {"ms": 300_000, "step": "The 100 put hits its stop and closes", "phase": "entered"},
             {"ms": 420_000, "step": "You sell the 100 put again", "phase": "entered"}, {"ms": 600_000, "step": "Closing time, what is open closes", "phase": "ended"},
             {"ms": 200_000, "step": "Held", "text": "NIFTY opened 36 points lower than the day before and closed up 111 at 25,260: 260 points above our 25,000.", "phase": "entered"}]
    got = node(f"const s = {json.dumps(steps)}; return s.map((x) => [L.head(P, x), L.tell(P, x)]);", pos)
    assert got == [["Opened", "Sold the 100 put."], ["Stop hit", "The 100 put hit its stop at 8.0: −₹30."], ["In again", "Sold the 100 put again."],
                   ["Trade over", "Closing time, what is open closes. Result −₹40 after charges."],
                   ["Day end", "NIFTY closed up 111 at 25,260: 260 points above our 25,000."]]
