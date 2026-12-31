"""The coach speaks about every strategy trade (coach/trades.py + home/today.py, owner 28 Dec 2026: "First link builder strategy to
coach so that conch guide us in home screen"): builder rules, RSI 52/32 and the paper engines; plain words, no instruction."""
from __future__ import annotations

import json
from datetime import date, datetime
from pathlib import Path

from bots.tradegenome_sentinel.alerts import board, store
from bots.tradegenome_sentinel.coach import trades as ct
from bots.tradegenome_sentinel.home import today
from bots.tradegenome_sentinel.tests.test_sentinel_coach_card import need_node, node
from bots.tradegenome_sentinel.tests.test_sentinel_today import DAY_OK, ENG, LIVE, SELF_OK, SELF_STOP, card

REPO = Path(__file__).resolve().parents[3]
SAMPLE = json.loads((REPO / "storage" / "bot-sentinel" / "strategy-ir" / "nifty-0920-straddle.v1.json").read_text(encoding="utf-8"))
LABELS = {"nifty": "NIFTY", "mcx_natgas": "MCX Natural gas"}


def ist(h, m, d=28):
    return int(datetime(2026, 12, d, h, m, tzinfo=ct.IST).timestamp() * 1000)


ROW = {"version_id": 69, "version_number": 5, "market": "nifty", "stage": "paper", "since": "2026-12-24T10:00:00+00:00", "ir_file": "x"}


def leg(side, kind, strike, entry, exit_, stopped=False, exit_ms=None, again=0, n=1):
    return {"n": n, "again": again, "side": side, "kind": kind, "strike": strike, "expiry": "2026-12-29", "lots": 1, "qty": 65, "entry": entry, "exit": exit_, "exit_ms": exit_ms,
            "stopped": stopped, "atm_ref": 25193.0, "atm_now": 25183.0}


def rows(rec, now, ir=None, row=ROW, trading=None):
    return ct.builder([row], lambda r: {"ir": ir or SAMPLE["ir"]}, lambda v, m: rec, now, LABELS, trading)


def test_an_open_builder_trade_says_its_legs_its_money_and_what_can_end_it(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.data import native
    ir = {**SAMPLE["ir"], "position": {**SAMPLE["ir"]["position"], "exits": [{"kind": "loss_inr", "value": 2000}]}}
    rec = {"trades": [], "open": [{"conf_ms": ist(9, 40), "entry_ms": ist(9, 40), "at_ms": ist(10, 1), "side": "long", "net_inr": -764.0, "legs": [
        leg("sell", "CE", 25250, 73.55, 92.35, True, ist(9, 43)), leg("sell", "PE", 25250, 100.9, 96.5, n=2), leg("sell", "CE", 25250, 72.6, 69.95, again=1)]}]}
    t = rows(rec, ist(10, 1), ir)[0]
    assert (t["state"], t["inr"], t["tag"]) == ("open", -764.0, "paper") and t["name"].endswith(", version 5")
    assert t["say"] == "2 legs open, 1 closed. NIFTY is 67 below the sold 25,250 put and sold 25,250 call."
    assert t["ends"].startswith("Ends at ₹2,000 loss") and "PM" in t["ends"]
    assert t["url"].endswith(f"/story/69/{ist(9, 40)}")
    (tmp_path / "strategy-paper").mkdir()  # doc 116 item 116-2: legs on a market with a chart open there, an MCX rule keeps the Story page
    for f in ("v69__nifty.json", "v69__mcx_natgas.json"):
        (tmp_path / "strategy-paper" / f).write_text('{"unit": "inr"}', encoding="utf-8")
    monkeypatch.setattr(native, "STORAGE", tmp_path)
    assert f"mode=live&story=irpaper%7Cv69%7C{ist(9, 40)}" in rows(rec, ist(10, 1), ir)[0]["url"]
    assert "/story/69/" in rows(rec, ist(10, 1), ir, {**ROW, "market": "mcx_natgas"})[0]["url"]
    assert "Prices of 10:01 AM." in rows(rec, ist(10, 30), ir)[0]["say"]


def test_a_finished_trade_shows_its_result_today_then_the_next_start():
    done = {"conf_ms": ist(9, 20), "entry_ms": ist(9, 20), "net_inr": -2143.04, "exit_ms": ist(15, 15), "legs": [leg("sell", "CE", 25250, 73.55, 92.35, True, ist(10, 15))]}
    t = rows({"trades": [done], "open": []}, ist(14, 50))[0]
    assert t["state"] == "over" and t["inr"] == -2143.04 and t["say"].startswith("Every leg closed at 10:15 AM. Next possible start: tomorrow, 9:20 AM.")
    nxt = rows({"trades": [done], "open": []}, ist(8, 0, 29))[0]
    assert nxt["state"] == "waiting" and nxt["say"] == "Next possible start: 9:20 AM." and nxt["inr"] is None
    shut = rows({"trades": [done], "open": []}, ist(14, 50), trading=lambda d: d != date(2026, 12, 29))[0]  # the exchange's holiday
    assert "Wed 30 Dec, 9:20 AM" in shut["say"]


def test_a_rule_held_toward_expiry_shows_its_first_start_only_before_it_ever_traded():
    ir = {**SAMPLE["ir"], "market": "mcx_natgas", "exit": [], "setup": [{"id": "t", "block": "at_time", "params": {"after_min": 60, "tf": "15m"}, "window": {"session": "mcx_session"}}],
          "position": {**SAMPLE["ir"]["position"], "exits": [{"kind": "profit_inr", "value": 2000}, {"kind": "before_expiry_days", "value": 3}]}}
    row = {**ROW, "market": "mcx_natgas", "since": "2026-12-28T08:57:00+00:00"}
    t = rows(None, ist(14, 50), ir, row)[0]
    assert t["label"] == "MCX Natural gas" and t["say"] == "Next possible start: tomorrow, 10:00 AM."
    assert ct.ends(ir).startswith("Ends at ₹2,000 profit") and "3 trading days before the expiry" in ct.ends(ir)
    held = [{**leg("sell", "CE", 310, 8, 7.95, True, None), "expiry": "2027-01-21"}]
    assert "on Mon 18 Jan, 3 trading days before the expiry" in ct.ends(ir, held)
    old = {"conf_ms": ist(10, 0, 1), "entry_ms": ist(10, 0, 1), "net_inr": 1.0, "legs": [leg("sell", "CE", 335, 8, 4, True, ist(9, 0, 10))]}
    assert rows({"trades": [old], "open": []}, ist(14, 50), ir, row)[0]["say"] == "Waits for its next start."


def rsi_answer():
    return {"versions": [{"version": "0.1", "status": "open", "side": "CE", "story": "rsi5232|k", "since_ms": ist(12, 15, 22), "net_inr": 3147.0,
                          "legs": [{"role": "sold", "typ": "CE", "strike": 27000}, {"role": "hedge", "typ": "CE", "strike": 27500}]}, {"version": "0.2", "status": "sat_out"}],
            "rsi": [[ist(13, 15), ist(14, 15), 43.8]]}


def test_rsi_5232_says_what_ends_it_and_when_it_is_checked_next():
    a, b = ct.rsi5232(rsi_answer(), {}, 25341.6, ist(14, 50))
    assert a["inr"] == 3147.0 and a["tag"] == "paper, day 7" and a["say"] == "2 legs open. NIFTY is 1,658 below the sold 27,000 call."
    assert a["ends"] == "Ends when an hourly candle closes with RSI above 52. RSI is 43.8, next check 3:15 PM." and a["next"] == ist(15, 15)
    assert b["state"] == "waiting"
    down = ct.rsi5232(None, {"rsi5232": {"pos": {"side": "CE", "since_ms": ist(12, 15, 22), "legs": rsi_answer()["versions"][0]["legs"]}}}, 25341.6, ist(14, 50))[0]
    assert down["state"] == "open" and down["inr"] is None and "can't be read right now" in down["say"]


def test_rsi_5232_keeps_todays_finished_trade_until_the_day_ends():
    legs = [{"role": "sold", "typ": "PE", "strike": 25000, "open_px": 322.65, "close_px": 300.0, "close_ms": ist(14, 15)}, {"role": "hedge", "typ": "PE", "strike": 24500, "open_px": 48.95, "close_px": 40.0, "close_ms": ist(14, 15)}]
    st = {"rsi5232": {"pos": None, "trades": [{"key": "PE|5", "until_ms": ist(14, 15), "since_ms": ist(10, 16), "net_pts": 12.0, "legs": legs}]}}
    t = ct.rsi5232(None, st, 25341.6, ist(14, 50))[0]
    assert (t["state"], t["inr"], [lg["open"] for lg in t["legs"]]) == ("over", 780.0, [False, False]) and t["url"].endswith("story=rsi5232|PE|5")
    assert t["say"] == "Every leg closed at 2:15 PM. Waits for the next RSI signal."
    assert ct.rsi5232(None, st, 25341.6, ist(9, 20, 29))[0]["state"] == "waiting"  # the next day it stands in Story only


def test_today_speaks_about_every_open_trade_and_lists_them_under_their_market():
    live = [{**LIVE[0], "label": "GOLD"}, {**LIVE[1], "key": "nifty", "label": "NIFTY"}]
    answers = {"xau": {"day": DAY_OK, "self": SELF_OK, "cards": [card("ema5", "open")]}, "nifty": {"day": DAY_OK, "self": SELF_OK, "cards": []}}
    gas = rows(None, ist(14, 50), row={**ROW, "market": "mcx_natgas", "since": "2026-12-28T08:57:00+00:00"})
    ts = ct.order(ct.rsi5232(rsi_answer(), {}, 25341.6, ist(14, 50)) + gas)
    t = today.compose(answers, live, [], ENG, ts, ist(14, 50))
    assert (t["verdict"]["lead"], t["verdict"]["emph"]) == ("Two strategy trades are open:", "GOLD and NIFTY.") and "Nothing waits for you right now." in t["verdict"]["sub"]
    assert [b["q"] for b in t["spine"]] == ["Day", "Focus", "Trust", "Trigger", "Self"]
    assert t["spine"][1]["a"] == "2 trades open" and t["spine"][1]["w"] == "GOLD EMA5 · NIFTY RSI 52/32, version 0.1"
    assert t["spine"][3]["a"] == "Next check 3:15 PM" and "RSI above 52" in t["spine"][3]["w"]
    m = {r["key"]: r for r in t["markets"]}
    assert m["nifty"]["genome"] == ["go"] * 5 and m["nifty"]["state"] == "open" and len(m["nifty"]["trades"]) == 2 and m["nifty"]["line"] == ""
    assert m["mcx_natgas"]["port"] is None and m["mcx_natgas"]["label"] == "MCX Natural gas" and [r["key"] for r in t["markets"]][-1] == "mcx_natgas"
    stop = today.compose({**answers, "xau": {**answers["xau"], "self": SELF_STOP}}, live, [], ENG, ts, ist(14, 50))
    assert stop["verdict"]["emph"] == "stand aside." and "Open now, each by its own rule: GOLD and NIFTY." in stop["verdict"]["sub"]
    quiet = today.compose({"nifty": answers["nifty"]}, live[1:], [], ENG, gas, ist(14, 50))
    assert quiet["verdict"]["emph"] == "Your strategies are watching." and quiet["verdict"]["sub"].startswith("Next possible start: MCX Natural gas")
    text = json.dumps([t, stop, quiet]).lower()
    for w in ("buy now", "sell now", "should", "must ", " will ", "recommend", "take the trade", "enter now", "watch the"):
        assert w not in text, w


def test_the_paper_engines_without_a_coach_setup_are_listed_too():
    st = {"xau": {"asiabo": {"trades": [{"key": "a", "status": "open", "entry": "3600.00", "stop": "3580.00", "target": None, "entry_ms": ist(9, 0), "exit_at": ist(21, 30)}, {"key": "b", "status": "win"}]}, "ema5": {"trades": [{"key": "c", "status": "open"}]}}}
    t, = ct.engines(st, {"xau": "GOLD"}, ist(14, 50))
    assert t["name"] == "Asia box breakout" and t["say"] == "In the trade at 3600.00. Stop 3580.00." and t["ends"] == "Ends at its stop or at 9:30 PM."


def test_builder_and_rsi_messages_are_setups_not_system_also_on_mcx(tmp_path):
    gas = store.rule_markets()["mcx_natgas"]
    f = store.folder(gas, tmp_path)
    f.mkdir(parents=True)
    now = datetime(2026, 12, 28, 9, 0, tzinfo=board.UTC)
    (f / "fired.jsonl").write_text(json.dumps({"id": "1", "kind": "irpaper", "event": "result", "title": "TradeGenome · x (paper) result", "text": "Result: loss −₹985", "at_utc": "2026-12-28T08:00:00Z"}) + "\n", encoding="utf-8")
    r, = board.history(2, now, tmp_path, tmp_path / "d", read_minutes=lambda *a: {})
    assert (r["category"], r["outcome"], r["market"]) == ("setups", "lost", "mcx_natgas") and board.category({"kind": "rsi5232"}) == "setups"


@need_node
def test_the_chart_shows_the_same_trades_as_cards_and_in_the_market_list():
    gas = rows(None, ist(14, 50), row={**ROW, "market": "mcx_natgas", "since": "2026-12-28T08:57:00+00:00"})
    rec = {"trades": [], "open": [{"conf_ms": ist(9, 40), "entry_ms": ist(9, 40), "at_ms": ist(14, 49), "side": "long", "net_inr": -764.0,
                                   "legs": [leg("sell", "CE", 25250, 73.55, 92.35, True, ist(9, 43)), leg("sell", "PE", 25250, 100.9, 96.5, n=2)]}]}
    ts = json.loads(json.dumps(ct.order(rows(rec, ist(14, 50)) + gas)))
    assert [(x["name"], x["open"], x["inr"]) for x in ts[0]["legs"]] == [("25,250 call", False, -1222.0), ("25,250 put", True, 286.0)]
    card_, away, near, far = node('return [COACH.trades(A, "nifty"), COACH.tradesElsewhere(A, "xau"), COACH.tradeLines(A, "nifty"), COACH.tradeLines(A, "mcx_natgas")];', ts)
    assert "Nothing for you to do" in card_ and "closed 92.35" in card_ and "now 96.50" in card_ and "−₹764" in card_ and "Its story" in card_
    assert "NIFTY" in away and "/story/69/" in away and "Natural gas" not in away
    assert "1 leg open" in near and "starts tomorrow, 9:20 AM" in far
    for w in ("should", "must ", " will ", "recommend"):
        assert w not in card_.lower()


def test_the_viewer_only_passes_the_home_services_trades_on():
    from bots.tradegenome_sentinel.viewer import coach_api
    assert coach_api.trades(lambda: {"trades": [1]}) == {"trades": [1]}

    def down():
        raise OSError
    assert coach_api.trades(down) == {"trades": [], "error": "OSError"}


def test_a_rule_says_its_month_and_how_it_stands_beside_its_backtest():
    done = lambda d, v, m=12: {"conf_ms": 1, "entry_ms": int(datetime(2026, m, d, 9, 20, tzinfo=ct.IST).timestamp() * 1000), "exit_ms": int(datetime(2026, m, d, 15, 15, tzinfo=ct.IST).timestamp() * 1000), "net_inr": v, "legs": []}  # noqa: E731
    rec = {"trades": [done(27, 500.0, 11), done(24, 300.0), done(28, -2143.04)], "open": []}
    r, = ct.builder([{**ROW, "run_id": 106}], lambda r: {"ir": SAMPLE["ir"]}, lambda v, m: rec, ist(14, 50), LABELS, None, lambda run: [100.0, 300.0] if run == 106 else None)
    assert r["record"] == "December: 2 finished trades, −₹1,843. Since the start: 3 finished trades, −₹1,343. Average here −₹448, its backtest +₹200 a trade over 2 trades."
    assert ct.record_line([], ist(14, 50)) == "" and ct.record_line([], ist(14, 50), [100.0]) == "December: no finished trade yet. Its backtest averaged +₹100 a trade over 1 trade."
    assert rows(rec, ist(14, 50))[0]["record"].startswith("December: 2 finished trades") and "backtest" not in rows(rec, ist(14, 50))[0]["record"]
    a = ct.rsi5232(None, {"rsi5232": {"trades": [{"net_pts": 10.0, "legs": [{"close_ms": ist(9, 30)}]}]}}, None, ist(14, 50))[0]
    assert a["record"] == "December: 1 finished trade, +₹650."


def test_a_rule_off_paper_says_that_it_only_finishes_its_trade():
    row = {**ROW, "stage": "ending"}
    done = {"conf_ms": ist(9, 20), "entry_ms": ist(9, 20), "net_inr": -100.0, "exit_ms": ist(15, 15), "legs": [leg("sell", "CE", 25250, 73.55, 92.35, True, ist(10, 15))]}
    t = rows({"trades": [done], "open": []}, ist(14, 50), row=row)[0]
    assert t["next"] is None and t["say"].endswith("Off paper: no new start.") and t["tag"] == "off paper, finishing its trade"
