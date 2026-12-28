"""Markets and the Strategies page of one market (mockup 136, owner 28 Dec 2026): every market with MCX, each strategy's paper
record beside its own test, one verdict, and a page that stays short with any number of strategies."""
from __future__ import annotations

import json
import pickle
import shutil
import subprocess
import threading
from datetime import datetime
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.coach import trades as ct
from bots.tradegenome_sentinel.home import desk, prices, server
from bots.tradegenome_sentinel.strategies import tracker

NAMES = {"nifty": "NIFTY", "mcx_crude": "Crude oil", "mcx_gold": "Gold", "xau": "Gold"}


def ist(h, m, day=28):
    return int(datetime(2026, 12, day, h, m, tzinfo=ct.IST).timestamp() * 1000)


def nums(**o):
    return {"since_ms": ist(9, 0, 1), "n": 20, "won": 9, "net": 100.0, "fall": 50.0, "last20": None, "test": {"n": 100, "won": 50.0, "avg": 10.0, "fall": 80.0}} | o


def trade(i="v69|nifty|1", mk="nifty", **o):
    return {"id": i, "market": mk, "label": mk, "name": "Straddle", "stage": "paper", "state": "open", "inr": 250.0, "say": "2 legs open.", "ends": "", "url": "http://127.0.0.1:80/s", "today": {"n": 0, "inr": None}} | o


def test_one_verdict_says_how_paper_stands_beside_its_test():
    assert desk.verdict(None)[1] == "No paper trade yet" and desk.verdict(nums(n=1, won=1))[1] == "Too early to judge, 1 trade"
    assert desk.verdict(nums()) == ["go", "In line with its test"]
    assert desk.verdict(nums(fall=80.1)) == ["stop", "Fell deeper than its test ever did"]
    assert desk.verdict(nums(last20=8)) == ["hold", "Weak lately: 8 of its last 20 trades won"]
    assert desk.verdict(nums(n=17, won=4, test=nums()["test"] | {"won": 45.0})) == ["hold", "Won 4 of 17, its test won 45%"]
    assert desk.verdict(nums(test=None))[1] == "No test to compare with"


def test_the_exchange_says_when_it_opens():
    assert desk.hours("NSE", ist(17, 0)) == {"open": False, "say": "Closed, opens tomorrow, 9:15 AM"}
    assert desk.hours("NSE", ist(17, 0), lambda d: d.day != 29)["say"] == "Closed, opens Wed 30 Dec, 9:15 AM"
    assert desk.hours("MCX", ist(17, 0)) == {"open": True, "say": "Open until 11:55 PM"} and desk.hours("Crypto", ist(3, 0))["open"]


def test_every_market_is_there_and_dollars_become_rupees():
    live = [{"key": "xau", "name": "Gold", "port": 8766, "price": "3600", "dp": 2, "open": "3500", "change_pct": 2.86, "spark": [[1, 3500.0], [2, 3600.0]], "fresh": True, "session": True, "state": "LIVE"}]
    fronts = {"mcx_crude": {"price": 5400.0, "prev": 5000.0, "dp": 0, "sub": "January future", "spark": [1.0, 2.0]}}
    heads = {"ema5|xau": nums() | {"cur": "$"}, "rsi5232|0.1": nums(n=9) | {"cur": "₹"}}
    rows = [trade(nums=nums(n=2, won=1)), trade("v69|nifty|2", nums=nums(n=2, won=1)), trade("ema5|xau|k", "xau"), trade("rsi5232|0.1", nums=nums(n=3, won=0, test=None), state="waiting")]
    tested = [{"version_id": v, "version_number": 1, "name": name, "market": "nifty", "unit": "inr", "trades": 5, "net": 1.0, "fall": None, "path": "/x"} for v, name in ((69, "Running"), (70, "Iron fly"), (71, "TEST page"))]
    d = desk.compose(rows, live, fronts, heads, {"ema5|xau": "ema5-snapback", "v69": "straddle"}, tested, NAMES, ist(17, 0), 100.0, system={"mysql": True, "alerts_age": 1})
    m = {x["key"]: x for x in d["markets"]}
    assert [x["x"] for x in d["markets"]] == ["NSE", "MCX", "MCX", "Crypto"] and d["trouble"] == []
    assert (m["mcx_crude"]["price"], m["mcx_crude"]["change_pct"], m["mcx_crude"]["title"], m["mcx_crude"]["port"]) == (5400.0, 8.0, "MCX Crude oil", None)
    assert m["mcx_gold"]["price"] is None and m["mcx_gold"]["running"] == []  # no stored price: said as a dash, never a guess
    gold, = m["xau"]["running"]
    assert gold["nums"]["net"] == 10000.0 and gold["nums"]["test"]["avg"] == 1000.0 and gold["page"] == "ema5-snapback"
    a, b, rsi = m["nifty"]["running"]
    assert (a["again"], b["again"]) == (False, True) and rsi["nums"]["n"] == 3 and rsi["nums"]["test"]["n"] == 100  # its own trades, the tracker's test
    assert [t["name"] for t in m["nifty"]["tested"]] == ["Iron fly"]
    late = desk.compose([], [live[0] | {"fresh": False}], {}, {}, {}, [], NAMES, ist(17, 0), None, system={"mysql": False})
    assert late["trouble"] == ["The database is off", "Crypto Gold: feed late"]


def test_the_days_price_uses_market_hours_only():
    rows = [(ist(15, 29, 24), 100), (ist(15, 31, 24), 500), (ist(9, 7), 900), (ist(9, 15), 101), (ist(15, 29), 110), (ist(15, 38), 700)]
    d = prices.day_of(rows, "nse")
    assert (d["price"], d["prev"], d["change_pct"], d["spark"]) == (110.0, 100.0, 10.0, [101.0, 110.0]) and prices.day_of([], "nse") is None
    assert prices.day_of([(ist(23, 54), 5.25)], "mcx")["dp"] == 2 and prices.day_of([(ist(23, 55), 5.2)], "mcx") is None


def test_the_headline_keeps_only_small_numbers_and_follows_the_file(tmp_path, monkeypatch):
    f = tmp_path / "s.pickle"
    monkeypatch.setattr(tracker, "stats_path", lambda sid, mk: f)
    monkeypatch.setattr(tracker, "_heads", {})
    assert tracker.headline("s", "xau") is None
    out = {"baseline": {"stats": {"trades": 200, "win_pct": 55.0, "net_usd": 400.0, "worst_dd_usd": 60.0}}, "health": {"checks": [{"key": "last_20", "level": "watch", "text": "last 20 paper trades won 40 % (backtest 55 %)"}]},
           "paper": {"since_ms": 5, "since_live": {"trades": 30, "wins": 12, "net_usd": -3.5, "worst_dd_usd": 20.0}, "trades": ["many"] * 9}}
    f.write_bytes(pickle.dumps({"out": out}))
    assert tracker.headline("s", "xau") == {"since_ms": 5, "n": 30, "won": 12, "net": -3.5, "fall": 20.0, "last20": 8, "test": {"n": 200, "won": 55.0, "avg": 2.0, "fall": 60.0}}


def test_a_builder_rules_record_stands_beside_its_backtest():
    assert ct.fall([100, -50, -80, 200, -20]) == 130
    x = ct.numbers([100.0, -50.0], [10.0, -5.0, 20.0, 15.0], 7)
    assert (x["n"], x["won"], x["net"], x["since_ms"]) == (2, 1, 50.0, 7) and x["test"] == {"n": 4, "won": 75.0, "avg": 10.0, "fall": 5.0}


def test_the_server_puts_the_background_numbers_beside_the_trades(monkeypatch):
    st = server.State()
    st.heads, st.tested = {"v69": {"id": "straddle", "cur": "₹", "nums": None}, "ema5|xau": {"id": "ema5-snapback", "cur": "$", "nums": nums()}}, [{"version_id": 69, "path": "/draft", "market": "nifty", "name": "x"}]
    monkeypatch.setattr(server, "STATE", st)
    monkeypatch.setattr(server, "_calendar", lambda venue: None)
    monkeypatch.setattr(server, "every_trade", lambda live, now_ms: ([trade(nums=nums()), trade("ema5|xau|k", "xau")], {}, None))
    m = {x["key"]: x for x in server.desk_view()["markets"]}
    assert {"nifty", "xau", "xag", "cl", "natgas", "mcx_crude", "mcx_natgas", "mcx_gold", "mcx_silver"} == set(m)
    assert (m["nifty"]["name"], m["xau"]["name"], m["mcx_crude"]["name"]) == ("NIFTY", "Gold", "Crude oil")
    assert m["nifty"]["running"][0]["page"] == "straddle" and m["xau"]["running"][0]["nums"]["n"] == 20


def test_a_page_gets_the_last_answer_at_once_and_a_newer_one_behind_it():
    calls, go = [], threading.Event()

    def work():
        calls.append(1)
        if len(calls) > 1:
            go.wait(5)
        return {"n": len(calls)}
    page = server.LastAnswer("x", work)
    assert page.get() == {"n": 1, "fresh": True} and page.get()["n"] == 1 and len(calls) == 1
    page.at -= 60
    assert page.get() == {"n": 1, "fresh": False} and page.get()["n"] == 1  # does not wait, and starts only one
    go.set()
    with page.lock:
        pass
    assert page.get() == {"n": 2, "fresh": True} and len(calls) == 2
    page.at -= 1000
    assert page.get()["n"] == 3  # too old to show


def test_the_builders_files_are_read_once_for_one_answer(monkeypatch):
    reads = []
    st = {"id": "r1", "name": "R", "version": "ir1", "timeframe": "", "idea": "", "engine": "ir:1", "markets": {"mcx_natgas": {"status": "paper"}}}
    monkeypatch.setattr(tracker, "_read_ir_strategies", lambda: reads.append(1) or [st | {"id": f"r{i}"} for i in range(30)])
    d = tracker.overview(datetime.now(ct.IST), {})
    assert len(reads) == 1 and sum(c["id"].startswith("r") and "error" not in c and c["status"] == "paper" for c in d["cards"]) == 30
    tracker.find("r5")
    assert len(reads) == 2, "the next answer reads them again"


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_the_pages_stay_short_and_whole_with_twenty_strategies(tmp_path):
    rows = [trade(f"v{i}|nifty|1", name=f"Rule {i}", state="open" if i < 12 else "waiting", nums=nums(n=i)) for i in range(20)]
    tested = [{"version_id": 100 + i, "version_number": 1, "name": f"Old {i}", "market": "nifty", "unit": "r" if i else "inr", "trades": 5, "net": -1.5, "fall": None, "path": "/x"} for i in range(9)]
    d = desk.compose(rows, [], {}, {}, {}, tested, NAMES, ist(17, 0), 100.0) | {"fresh": True}
    code = (Path(server.__file__).parent / "static" / "markets.html").read_text(encoding="utf-8").split("<script>\n// Markets, and")[1].split("</script>")[0].split("route();\nload();")[0]
    js = ('const C0 = { innerHTML: "" }; const TG = { shell: () => C0, esc: (x) => String(x ?? ""), ic: () => "", sub() {}, hm: () => "17:00" };'
          'const document = { addEventListener() {}, querySelectorAll: () => [] }, addEventListener = () => {}, AppLinks = { at: (p, r) => r, rehost: (u) => u, service: () => ({ port: 80 }) };\n// ' + code +
          f'\nD = {json.dumps(d)}; const out = []; const show = () => {{ render(); out.push(C0.innerHTML); }};'
          'show(); st.x = "MCX"; show(); st.key = "nifty"; show(); st.all = { act: 1, wait: 1, tested: 1 }; st.menu = true; show(); st.key = "all"; st.menu = false; show(); st.key = "mcx_gold"; show();'
          'st.key = "nifty"; st.show = "open"; show(); st.show = "closed"; show(); st.key = "all"; st.show = "waiting"; show(); console.log(JSON.stringify(out));')
    f = tmp_path / "t.js"
    f.write_text(js, encoding="utf-8")
    first, mcx, nifty, opened, every, empty, only_open, closed, waiting = json.loads(subprocess.run(["node", str(f)], capture_output=True, text=True, check=True, encoding="utf-8").stdout)
    assert not any(w in p for p in (first, mcx, nifty, opened, every, empty, only_open, closed, waiting) for w in ("undefined", "NaN", "null"))
    assert first.count('class="mrow"') == 4 and "12 trades are open" in first and "12 open</a>" in first and "strategies?market=nifty&show=open" in first and "+₹3,000" in first and mcx.count('class="mrow"') == 2
    assert nifty.count('class="srow"') == 8 + 5 and "4 more " in nifty and "3 more waiting" in nifty and "Old 0" not in nifty
    assert opened.count('class="srow"') == 20 and opened.count('class="trow"') == 5 and "4 more tested" in opened and 'class="menu"' in opened
    assert "20 running, 12 open" in every and "No strategy runs on MCX Gold yet." in empty
    # a tapped count shows exactly the strategies it counted, and a trade that closed meanwhile leaves an honest empty list
    assert (only_open.count('class="srow"'), waiting.count('class="srow"')) == (12, 8) and "Tested, not running" in only_open
    assert "0 closed today" in closed and "Nothing here now." in closed and mcx.count("No live chart yet") == 2
