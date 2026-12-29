"""The leg rows on the chart (doc 116 item 116-1, drawing 137): viewer/legs_rows.py turns the builder's finished Story into
the chart's `position` and asks sentinel@builder for a missing one; legs.js works out the rupees and words from it (Node).
All prices here are made up."""
import json
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.publiclab import builder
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


class Redis:
    def __init__(self):
        self.kv, self.left, self.jobs = {}, {}, []

    def get(self, k):
        return self.kv.get(k)

    def ttl(self, k):
        return self.left.get(k, builder.STORY_KEEP_S)

    def set(self, k, v, nx=False, ex=None):
        if nx and k in self.kv:
            return None
        self.kv[k] = v
        return True

    def delete(self, k):
        self.kv.pop(k, None)

    def rpush(self, k, v):
        self.jobs.append(json.loads(v))


def test_a_missing_story_is_asked_for_once_and_kept_beside_the_builders_own():
    r = Redis()
    assert lr.read(7, T0, "nifty", conn=(r, "p-")) == (None, lr.WAIT, 202)
    assert lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 202 and len(r.jobs) == 1
    assert r.jobs[0]["kind"] == "story" and r.jobs[0]["by"] == "chart"
    r.kv["p-" + builder.story_key(7, T0, None) + builder.CHART] = json.dumps(body(straddle()))
    st, why, code = lr.read(7, T0, "nifty", conn=(r, "p-"))
    assert code == 200 and st["position"]["net_inr"] == -5.0 and len(r.jobs) == 1  # a finished trade is never asked for again
    r.kv["p-" + builder.RESULT + f"chart:8:{T0}"] = json.dumps({"ok": False, "why": "No candles."})
    r.kv["p-" + builder.story_key(8, T0, None) + builder.CHART + ":asked"] = "1"
    assert lr.read(8, T0, "nifty", conn=(r, "p-")) == (None, "No candles.", 404)


def test_an_open_trades_story_is_made_again_when_old_and_shown_meanwhile():
    r, key = Redis(), "p-" + builder.story_key(7, T0, None)
    r.kv[key] = json.dumps(body(play([leg(1, "100 call", "sell", 10.0, None, 0, None), leg(2, "100 put", "sell", 9.0, None, 0, None)], None)))
    assert lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 200 and not r.jobs
    r.left[key] = builder.STORY_KEEP_S - lr.FRESH_S - 1
    assert lr.read(7, T0, "nifty", conn=(r, "p-"))[2] == 200 and len(r.jobs) == 1
    r2 = Redis(); r2.kv[key] = json.dumps(body(None))  # a rule on candles: no legs, its story stays in the builder
    assert lr.read(7, T0, "nifty", conn=(r2, "p-")) == (None, "no legs", 404) and not r2.jobs


def test_the_builder_keeps_the_charts_story_apart(monkeypatch):
    r = Redis()
    monkeypatch.setattr(builder, "story", lambda *a, **k: {"ok": True})
    monkeypatch.setattr(builder, "answer", lambda *a: None)
    for by in ("chart", None):
        builder.handle(r, "p-", {"kind": "story", "id": "x", "version": 7, "conf_ms": T0, "market": None, "by": by})
    key = "p-" + builder.story_key(7, T0, None)
    assert set(r.kv) == {key, key + builder.CHART}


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


def test_the_page_and_the_server_carry_it():
    page = (STATIC / "index.html").read_text(encoding="utf-8")
    assert page.index("legs.js") < page.index('"story.js"') < page.index('"app.js"') and 'href="legs.css"' in page
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert '"/legs.js"' in server and '"/legs.css"' in server
    story = (STATIC / "story.js").read_text(encoding="utf-8")
    assert 'typeof Legs !== "undefined"' in story  # the builder's Story page and the public lab have no legs.js
