"""Everything that happens to a strategy reaches "What happened" and "All alerts" (alerts/strategy_news.py + alerts/board.py + home/today.py,
owner 28 Dec 2026)."""
from __future__ import annotations

import json
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import __main__ as loop
from bots.tradegenome_sentinel.alerts import board, irpaper, rsi5232, store
from bots.tradegenome_sentinel.alerts import strategy_news as news
from bots.tradegenome_sentinel.home import today
from bots.tradegenome_sentinel.tests.test_sentinel_alerts_board import need_node, node
from bots.tradegenome_sentinel.tests.test_sentinel_coach_trades import SAMPLE, ist, leg

NOW = datetime.fromtimestamp(ist(15, 30) / 1000, UTC)
CONF = ist(9, 40)
CARD = f"irpaper|v69|{CONF}"
E = {"ir": {**SAMPLE["ir"], "name": "NIFTY straddle"}}


def trade(tmp_path, market="nifty", steps=("ready", "entered", "leg", "result", "seconds")) -> dict:
    """The messages of one straddle, in the runner's own words, saved as the loop saves them."""
    call = {**leg("sell", "CE", 25250, 73.55, 92.35, True, ist(9, 43)), "parts": [{"why": "leg_stop", "px": 92.35, "qty": 65, "ms": ist(9, 43)}]}
    put = {**leg("sell", "PE", 25250, 100.9, 114.0, True, ist(10, 15), n=2), "parts": [{"why": "leg_stop", "px": 114.0, "qty": 65, "ms": ist(10, 15)}]}
    x = {"conf_ms": CONF, "entry_ms": CONF, "exit_ms": ist(15, 15), "side": "long",
         "position": {"opened": True, "status": "loss", "net_inr": -2143.04, "charges_inr": 69.5, "exit_kind": "leg_stops", "exit_ms": ist(10, 15), "legs": [call, put]},
         "seconds": {"net_inr": -1421.28, "exit_ms": ist(10, 14), "exit_kind": "leg_stops"}, "news": {"what": "out", "at": ist(9, 43), "leg": {**call, "part": call["parts"][0]}}}
    m = {**store.MARKETS, **store.rule_markets()}[market]
    at = dict(ready=ist(9, 40), entered=ist(9, 41), leg=ist(9, 43), result=ist(10, 15), seconds=ist(10, 18))
    names = {"ready": "Order placed (paper)", "entered": "IN THE TRADE (paper)", "leg": "One leg changed", "result": "Result", "seconds": "Checked every second"}
    cards = []
    for s in steps:
        rid = f"r-{s}"
        store.record(m, {"id": rid, "kind": "irpaper", "event": s, "irpaper_key": f"v69|{CONF}", "version": 5, "card": CARD, "at_utc": news._iso(at[s]), "at_ms": at[s],
                         "title": f"TradeGenome · {m.label} options · NIFTY straddle (paper) {s}", "text": irpaper.text(s, x, E, m.label), "url": "http://127.0.0.1:8780/?mode=live"}, tmp_path)
        cards.append({"row": rid, "step": names[s]})
    store._write(store.folder(m, tmp_path) / "cards.json", {"cards": {CARD: {"head": "🧩 old head", "steps": cards, "state": "done"}}})
    return x


def history(tmp_path, orders=lambda since: []):
    return board.history(2, NOW, tmp_path, tmp_path / "decisions", orders=orders)


def test_a_builder_trade_shows_its_result_in_rupees_and_every_leg_that_closed(tmp_path):
    trade(tmp_path)
    h = history(tmp_path)[0]
    assert (h["outcome"], h["money"], h["step"]) == ("lost", "−₹2,143", "Result")  # the every-second check that came later does not hide it
    assert h["card_head"] == "NIFTY · NIFTY straddle, version 5" and h["story_url"].endswith(f"/story/69/{CONF}")
    assert [s["step"] for s in h["steps"]][-1] == "Checked every second" and all("(paper)" not in s["line"] for s in h["steps"])
    f = today.compose({}, [], [h], {}, now_ms=ist(15, 30))["feed"][0]
    assert f["title"] == "NIFTY · NIFTY straddle, version 5" and f["money"] == "−₹2,143" and f["url"].endswith(f"/story/69/{CONF}")
    assert f["text"].startswith("Loss −₹2,143 after ₹70 charges") and "100.9 to 114.0, −₹851" in f["text"] and len(f["steps"]) == 4
    assert any("closed by its stop: 73.55 to 92.35" in s["text"] and "Whole trade now" in s["text"] for s in f["steps"])


def test_an_open_trade_a_trade_without_legs_and_an_mcx_one(tmp_path):
    trade(tmp_path, "mcx_natgas", ("ready", "entered", "leg"))
    h = history(tmp_path)[0]
    assert h["market"] == "mcx_natgas" and h["outcome"] == "open" and h["step"] == "One leg changed" and h["money"] is None
    none = {"kind": "irpaper", "event": "result", "text": "NIFTY · x (paper)\nNo trade: no price for the 25250 call."}
    assert board._said(none) == {"outcome": "no trade", "money": None} and board._line(none) == "No trade: no price for the 25250 call."


def test_an_rsi_trade_that_closed_is_won_or_lost_in_rupees(tmp_path):
    tr = {"side": "CE", "net_pts": -42.94, "legs": []}
    text = rsi5232.result_text("NIFTY", tr, {"wins": 1, "trades": 3, "net_pts": -177.0, "net_inr": -11504.0}, "opposite RSI signal")
    store.record(store.MARKETS["nifty"], {"id": "a", "kind": "rsi5232", "event": "result", "rsi5232_key": "CE|1", "card": "rsi5232|CE|1", "at_utc": news._iso(ist(11, 0)),
                                          "title": "TradeGenome · NIFTY · RSI 52/32 result", "text": text, "url": "http://127.0.0.1:8780/?mode=live"}, tmp_path)
    h = history(tmp_path)[0]
    assert (h["outcome"], h["money"]) == ("lost", "−₹2,791") and "after charges" in h["line"]


def test_everything_of_today_is_in_the_list_and_a_quiet_day_keeps_the_newest_few():
    row = lambda i, d=28: {"id": str(i), "at_ms": ist(9, i % 60, d), "label": "GOLD", "title": "t", "text": "x", "category": "setups", "event": "ready"}  # noqa: E731
    busy = [row(i) for i in range(20, 0, -1)] + [row(i, 27) for i in range(9, 0, -1)]
    assert len(today.compose({}, [], busy, {}, now_ms=ist(15, 30))["feed"]) == 20
    assert len(today.compose({}, [], [row(1, 27)] * 9, {}, now_ms=ist(15, 30))["feed"]) == today.FEED_MIN


def test_put_on_paper_and_taken_off_is_told_once():
    row = {"version_id": 78, "stage": "paper", "since": "2026-12-28T08:57:00+00:00"}
    old = {**row, "version_id": 69, "since": "2026-12-20T08:57:00+00:00"}
    st, now, name = {}, ist(15, 30), lambda r: f"rule {r['version_id']}"
    assert news.stage_rows(st, None, name, now) == [] and "stages" not in st  # Laravel has not answered yet
    first = news.stage_rows(st, [row, old], name, now)
    assert [(r["title"], r["event"], r["at_utc"]) for r in first] == [("rule 78", "on", "2026-12-28T08:57:00+00:00")]  # an old one is not news
    assert news.stage_rows(st, [row, old], name, now) == [] and news.stage_rows(st, None, name, now) == []
    assert news.stage_rows(json.loads(json.dumps(st)), [old], name, now, ending={"78"})[0]["text"].endswith("Its open trade is followed to its own end.")
    off = news.stage_rows(st, [old], name, now)
    assert [(r["title"], r["event"]) for r in off] == [("rule 78", "off")] and news.stage_rows(st, [old], name, now) == []


def test_a_strategy_that_cannot_run_is_told_when_it_lasts_and_when_it_runs_again():
    st, t, names = {"ema5": {"error": "x failed"}}, ist(12, 0), {"ema5": "EMA5"}
    assert news.trouble_rows(st, names, t) == [] and news.trouble_rows(st, names, t + 60_000) == []
    assert [r["event"] for r in news.trouble_rows(st, names, t + news.TROUBLE_MS)] == ["cant_run"]
    assert news.trouble_rows(st, names, t + 2 * news.TROUBLE_MS) == []
    st["ema5"]["error"] = None
    assert [r["event"] for r in news.trouble_rows(st, names, t + 3 * news.TROUBLE_MS)] == ["runs_again"]
    st["ema5"]["error"] = "a short one"
    news.trouble_rows(st, names, t)
    st["ema5"]["error"] = None
    assert news.trouble_rows(st, names, t + 1000) == [] and news.trouble_rows({**st, "ema5": {"error": "y"}}, {}, t) == []


def test_the_loop_writes_the_news_and_sends_nothing(tmp_path, monkeypatch):
    monkeypatch.setattr(irpaper, "_stages", {"at": 0, "rows": [], "all": [{"version_id": 78, "version_number": 5, "market": "mcx_natgas", "stage": "paper", "since": "2026-12-28T08:57:00+00:00", "ir_file": "x"}]})
    monkeypatch.setattr(irpaper, "export", lambda p: E)
    monkeypatch.setattr(loop.notify, "send", lambda *a, **k: 1 / 0)
    m, st = store.rule_markets()["mcx_natgas"], {}
    loop.pass_strategy_news(m, st, NOW, tmp_path)
    loop.pass_strategy_news(m, st, NOW, tmp_path)
    loop.pass_strategy_news(store.MARKETS["xau"], {}, NOW, tmp_path)
    h = history(tmp_path)
    assert [(r["market"], r["title"], r["line"], r["category"]) for r in h] == [("mcx_natgas", "NIFTY straddle, version 5", "Put on paper. Sentinel runs it from here.", "setups")]


def test_the_order_programs_steps_join_the_trades_card(tmp_path):
    trade(tmp_path)
    legs = tmp_path / "legs"
    (legs / "trades").mkdir(parents=True)
    base = {"key": f"v69|{CONF}|nifty|dry", "at_ms": ist(9, 42), "market": "nifty", "real": False, "legs": []}
    (legs / "decisions.jsonl").write_text(json.dumps({**base, "outcome": "skip", "why": "the signal is 138 s old"}) + "\n{half a li", encoding="utf-8")
    (legs / "trades" / "L1.json").write_text(json.dumps({"key": f"v69|{CONF}", "market": "nifty", "real": False, "state": "closed", "opened_ms": ist(9, 42), "done_ms": ist(10, 16), "money": {"net_inr": -1500, "charges_inr": 70}}), encoding="utf-8")
    log, sig = tmp_path / "log.jsonl", {"engine": "ema5", "key": "short|1", "side": "short"}
    log.write_text(json.dumps({"at_ms": ist(9, 50), "market": "xau", "wallet": "INR", "master": "dry", "signal": sig, "outcome": "skip", "why": "failed: grade", "hash": "ab"}) + "\n", encoding="utf-8")
    store.record(store.MARKETS["xau"], {"id": "e", "kind": "ema5", "event": "ready", "ema5_key": "short|1", "card": "ema5|short|1", "at_utc": news._iso(ist(9, 49)), "title": "t", "text": "SELL GOLD"}, tmp_path)
    steps = lambda since: news.order_steps(since, legs, log, tmp_path / "offers.json")  # noqa: E731
    h = {r["market"]: r for r in history(tmp_path, steps)}
    mine = [s["line"] for s in h["nifty"]["steps"] if s["step"] == news.DRY]
    assert mine == ["Not tried: the signal is 138 s old", "Closed: −₹1,500 after ₹70 charges."] and h["nifty"]["step"] == "Result"
    assert [s["line"] for s in h["xau"]["steps"]] == ["SELL GOLD", "INR: skipped, grade"] and h["xau"]["line"] == "SELL GOLD"
    alone = board._add_orders([], [{"market": "nifty", "card": "c", "at_ms": 1, "step": news.DRY, "line": "x", "real": False}])
    assert alone is None


def test_watching_and_results_carry_the_builder_strategies(tmp_path, monkeypatch):
    monkeypatch.setattr("bots.tradegenome_sentinel.coach.rules.live_engines", lambda: {"nifty": ["rsi5232"]})
    t = {"say": "Waits for its next start.", "ends": "", "url": None, "inr": None, "tag": "paper", "state": "waiting", "score": {"trades": 2, "won": 1, "net": -500}}
    ts = [{**t, "id": "rsi5232|0.1", "market": "nifty", "label": "NIFTY", "name": "RSI 52/32, version 0.1", "state": "open", "inr": 2601.0, "say": "2 legs open.", "ends": "Ends at RSI 52.", "url": "u"},
          {**t, "id": "v78|mcx_natgas", "market": "mcx_natgas", "label": "MCX Natural gas", "name": "Gas, version 5"}]
    w = {x["market"]: x for x in board.watching({}, {}, tmp_path, ts)}
    assert [(s["name"], s["stage"], s["line"]) for s in w["nifty"]["strategies"]] == [("RSI 52/32, version 0.1", "open", "2 legs open. Ends at RSI 52.")]
    assert w["mcx_natgas"]["rules_only"] and w["mcx_natgas"]["strategies"][0]["stage"] == "watching"
    assert [(r["name"], r["score"]["net"], r["score"]["unit"]) for r in board.results(tmp_path, ts)] == [("RSI 52/32, version 0.1", -500, "₹"), ("Gas, version 5", -500, "₹")]


@need_node
def test_the_alerts_page_draws_them(tmp_path):
    trade(tmp_path)
    html = node('return ABoard.history(D, new Set(["setups"]), "all", (u) => u);', history(tmp_path))
    assert "lost −\u2060₹2,143" in html and "NIFTY · NIFTY straddle, version 5" in html and "📖 Its story" in html and "5 steps" in html
    w = {"watching": [{"market": "mcx_natgas", "label": "MCX Natural gas", "price": None, "atr15": None, "dp": 2, "alerts": [], "trades": [], "levels": [], "rules_only": True,
                       "strategies": [{"engine": "v78", "name": "Gas, version 5", "stage": "open", "side": None, "verdict": None, "line": "2 legs open.", "url": "http://x/s", "inr": -764.0}]}]}
    html = node('return ABoard.now(D, "all", (u) => u);', w)
    assert "−₹764" in html and "trade open" in html and 'href="http://x/s"' in html and "Price alert" not in html and "No price alert" not in html


def test_a_long_log_is_read_from_its_end_and_then_only_what_is_new(tmp_path, monkeypatch):
    p, read = tmp_path / "log.jsonl", []
    line = lambda i: json.dumps({"at_ms": i, "n": i, "gates": ["x" * 400]}) + "\n"  # noqa: E731
    p.write_text("".join(line(i) for i in range(1, 5001)), encoding="utf-8")
    real = news._lines
    monkeypatch.setattr(news, "_lines", lambda path, lo, hi, cut=False: read.append(hi - lo) or real(path, lo, hi, cut))
    monkeypatch.setattr(news, "BLOCK", 4096)
    assert [r["n"] for r in news._tail(p, 4951)] == list(range(4951, 5001)) and sum(read) < p.stat().st_size / 10
    read.clear()
    assert len(news._tail(p, 4990)) == 11 and read == [], "nothing new: the file is not opened"
    with p.open("a", encoding="utf-8") as f:
        f.write(line(5001) + line(5002)[:50])
    assert [r["n"] for r in news._tail(p, 4999)] == [4999, 5000, 5001]
    with p.open("a", encoding="utf-8") as f:
        f.write(line(5002)[50:])
    got = news._tail(p, 5001)
    assert [r["n"] for r in got] == [5001, 5002] and "gates" not in got[0]
    assert len(news._tail(p, 1)) == 5002  # an older question reads further back


def test_today_asks_the_viewers_while_it_reads_its_own_files(monkeypatch):
    import time

    from bots.tradegenome_sentinel.home import server
    monkeypatch.setattr(server, "viewers_read", lambda: time.sleep(0.3) or ("a", "l"))
    t = time.perf_counter()
    assert server._with_viewers(lambda: time.sleep(0.3) or "mine") == ("a", "l", "mine")
    assert time.perf_counter() - t < 0.5
