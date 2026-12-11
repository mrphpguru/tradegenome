"""Which setup a real trade came from (decisions/setup_tag.py, 66_TRADE_SETUP_TAG.md): asked once per new lot in either
wallet, a matching Sentinel setup first, changeable, never guessed, and sent to the journal with the wallet."""
import json
from types import SimpleNamespace as NS

from bots.tradegenome_sentinel.decisions import setup_tag

NOW = 1794189600000
XAU = "B-XAU_USDT"
MATCH = {"engine": "ema5", "key": "1794180990", "at_ms": NOW - 20 * 60_000, "side": "short", "entry": "4131", "stop": "4140"}


def world(tmp_path, match=MATCH):
    calls = []

    def api(token, method, params):
        calls.append((method, params))
        return {"ok": True, "result": {"message_id": 70 + len(calls)}}
    tg = setup_tag.Tagger(api, "t", "42", tmp_path / "tags.json", setups=lambda m: [], now_ms=lambda: NOW)
    tg.match = lambda lot, cands: match if lot["side"] == "short" else None
    return tg, calls


def views(opened=NOW - 60_000):
    return {XAU: {"lots": [{"key": "dcx:B-XAU_USDT:da31", "side": "short", "qty": "0.002", "entry": "4130.89", "opened_ms": opened}]},
            f"{XAU}@USDT": {"lots": [{"key": "dcx:B-XAU_USDT:2bef", "side": "long", "qty": "0.002", "entry": "4132.30", "opened_ms": opened}]}}


def sent(calls):
    return [p for m, p in calls if m == "sendMessage"]


def press(tg, rid, code):
    tg.press({"id": "q", "data": f"stg|{rid}|{code}", "message": {"message_id": 71, "chat": {"id": 42}}})


def test_each_new_lot_is_asked_once_with_the_match_first(tmp_path):
    tg, calls = world(tmp_path)
    tg.tick(views())
    tg.tick(views())  # the same lots again: not asked twice
    msgs = sent(calls)
    assert len(msgs) == 2
    assert msgs[0]["text"].startswith("🆕 GOLD SHORT 0.002 @ 4130.89 · ₹ INR") and "✓ Matches the EMA5 setup sent at" in msgs[0]["text"]
    first = json.loads(msgs[0]["reply_markup"])["inline_keyboard"]
    assert first[0][0]["text"].startswith("EMA5 · ") and first[0][0]["text"].endswith("✓ matches")
    assert "$ USDT" in msgs[1]["text"] and "Matches" not in msgs[1]["text"]
    labels = [b["text"] for row in json.loads(msgs[1]["reply_markup"])["inline_keyboard"] for b in row]
    assert labels == ["EMA5", "EMA buy 15M", "FVG after CHoCH", "EMA200 trendline F1", "Asia box breakout", "News bracket", "Asia sweep FVG 5M", "Own idea"]


def test_an_old_lot_is_recorded_but_not_asked(tmp_path):
    tg, calls = world(tmp_path)
    tg.tick(views(opened=NOW - 3 * 3600_000))
    assert not sent(calls) and all(r["asked"] is False for r in setup_tag.load(tmp_path / "tags.json")["lots"].values())


def test_a_tap_saves_the_setup_with_its_alert_and_can_be_changed(tmp_path):
    tg, calls = world(tmp_path)
    tg.tick(views())
    rid = setup_tag.load(tmp_path / "tags.json")["lots"]["dcx:B-XAU_USDT:da31"]["id"]
    press(tg, rid, "ema5")
    assert setup_tag.tags(tmp_path / "tags.json") == {"dcx:B-XAU_USDT:da31": ("ema5", "1794180990", None)}
    edit = [p for m, p in calls if m == "editMessageText"][-1]
    shown = [b["text"] for row in json.loads(edit["reply_markup"])["inline_keyboard"] for b in row]
    assert "✅ Setup: EMA5 (alert" in edit["text"] and shown[0].startswith("✅ EMA5 · ")
    press(tg, rid, "own")  # changed: the alert link goes
    assert setup_tag.tags(tmp_path / "tags.json") == {"dcx:B-XAU_USDT:da31": ("own", None, None)}


def test_a_tap_from_another_chat_or_an_unknown_trade_saves_nothing(tmp_path):
    tg, calls = world(tmp_path)
    tg.tick(views())
    rid = setup_tag.load(tmp_path / "tags.json")["lots"]["dcx:B-XAU_USDT:da31"]["id"]
    tg.press({"id": "q", "data": f"stg|{rid}|ema5", "message": {"message_id": 71, "chat": {"id": 999}}})
    press(tg, "sffff", "ema5")
    press(tg, rid, "magic")
    assert setup_tag.tags(tmp_path / "tags.json") == {}


def test_the_journal_gets_the_wallet_and_the_tag(monkeypatch, tmp_path):
    from bots.tradegenome_sentinel.account import __main__ as am
    from bots.tradegenome_sentinel.account import client as cl
    from bots.tradegenome_sentinel.account import lots as lo
    from bots.tradegenome_sentinel.viewer import journal as jn

    posted = []

    def ticket(method, path, body=None):
        if method == "GET":
            return 200, {"strategies": [{"name": "CoinDCX Gold — Discretionary", "version_id": 15}]}
        posted.append(body)
        return 200, {"trade": {"id": 1, "added": 0, "status": "open"}}
    monkeypatch.setattr(jn, "ticket", ticket)
    monkeypatch.setattr(am, "PAIRS", {"xau": XAU})
    monkeypatch.setattr(am, "STRATEGY_NAMES", {"xau": "CoinDCX Gold"})
    monkeypatch.setattr(am, "LOTS_VIEW", tmp_path / "lots.json")
    monkeypatch.setattr(am, "LOT_LEVELS", tmp_path / "levels.json")
    monkeypatch.setattr(setup_tag, "tags", lambda: {"k": ("ema5", "1794180990", None)})
    monkeypatch.setattr(cl, "positions", lambda pairs: [])
    monkeypatch.setattr(cl, "orders", lambda: [])
    monkeypatch.setattr(cl, "trades", lambda pair, a, b: [])
    monkeypatch.setattr(lo, "link", lambda *a, **k: {})
    monkeypatch.setattr(lo, "view", lambda *a, **k: {"lots": []})
    monkeypatch.setattr(lo, "build", lambda *a, **k: ([NS(key="k", fills=[], closed=True, split=False, direction="short")], 0, None, None))
    state = {}
    am.sync_once(state, False, lambda *a: None)
    assert posted[0]["wallet"] == "INR" and posted[0]["setup"] == "ema5" and posted[0]["setup_key"] == "1794180990"
    am.sync_once(state, False, lambda *a: None)
    assert len(posted) == 1  # nothing changed: not sent again
    monkeypatch.setattr(setup_tag, "tags", lambda: {"k": ("own", None, None)})
    am.sync_once(state, False, lambda *a: None)
    assert len(posted) == 2 and posted[1]["setup"] == "own" and "setup_key" not in posted[1]  # a changed tag is sent again


# ---- /setups, /tag and the reviews -------------------------------------------------------------------------------------

from datetime import date  # noqa: E402

from bots.tradegenome_sentinel.decisions import real_results  # noqa: E402

OUT = {"by": "setup", "min_sample": 5, "total_trades": 7, "untagged": 1, "rows": [
    {"key": "ema5", "label": "EMA5", "trades": 6, "wins": 4, "losses": 2, "win_rate": "0.6666", "avg_r": "0.41", "r_sample": 6,
     "expectancy": "1.2", "total_pnl": "7.2000", "enough_data": True},
    {"key": "untagged", "label": "Not tagged", "trades": 1, "wins": 0, "losses": 1, "win_rate": "0.0000", "avg_r": None, "r_sample": 0,
     "expectancy": "-2", "total_pnl": "-2.0000", "enough_data": False}]}


def test_setups_queries_are_parsed():
    today = date(2026, 11, 9)
    q = real_results.parse("/setups", today)
    assert (q["from"], q["to"], q["by"], q["setup"], q["wallet"]) == ("2026-10-11", "2026-11-09", "setup", None, None)
    q = real_results.parse("/setups month both usdt", today)
    assert (q["from"], q["by"], q["wallet"]) == ("2026-11-01", "setup_wallet", "USDT")
    q = real_results.parse("/setups ema5 all", today)
    assert (q["from"], q["by"], q["setup"]) == ("2020-01-01", "wallet", "ema5")  # one setup: split by wallet
    assert real_results.parse("/setups fvg", today)["setup"] == "ngfvg"


def test_review_periods():
    assert real_results.period_range("week", "2026-11-02") == ("2026-11-02", "2026-11-08")
    assert real_results.period_range("month", "2026-12") == ("2026-12-01", "2026-12-31")
    assert real_results.period_range("quarter", "2026 Q4") == ("2026-10-01", "2026-12-31")
    assert real_results.period_range("quarter", "2026 Q1") == ("2026-01-01", "2026-03-31")


def test_setups_text_is_facts_with_sample_sizes():
    seen = []

    def ticket(method, path, body=None):
        seen.append(path)
        return 200, OUT
    t = real_results.text("/setups month", date(2026, 11, 9), ticket)
    assert seen == ["analytics/setups?from=2026-11-01&to=2026-11-09&by=setup"]
    assert "EMA5: 6 trades · 4W 2L · win 67% · avg +0.41R (6 with R) · +7.20 USDT" in t
    assert "Not tagged: 1 trade" in t and "Small sample: 1 of 2 groups" in t and "1 of 7 not tagged: /tag" in t
    for word in ("should", "because", "good", "bad", "better", "worse"):
        assert word not in t.lower()
    assert "did not answer" in real_results.text("/setups", date(2026, 11, 9), lambda *a: (502, {"message": "down"}))
    assert real_results.text("/setups help").startswith("/setups shows")


def test_tag_asks_about_older_untagged_trades_and_tags_the_journal(tmp_path):
    tg, calls = world(tmp_path)
    posted = []

    def ticket(method, path, body=None):
        if method == "GET":
            return 200, {"trades": [{"key": "dcx:B-XAU_USDT:old1", "symbol": "XAUUSDT", "direction": "short", "wallet": "INR",
                                     "status": "closed", "quantity": "0.004", "entry": "4079.2575", "opened_at": "2026-11-07T17:43:00+00:00"}]}
        posted.append(body)
        return 200, {"trade": {"id": 1}}
    tg.ticket = ticket
    reply = tg.ask_untagged()
    msg = sent(calls)[-1]["text"]
    assert reply.startswith("1 trade without a setup") and msg.startswith("🏷 GOLD SHORT 0.004 @ 4079.2575 · ₹ INR · opened 07 Nov 23:13 IST · closed")
    rid = setup_tag.load(tmp_path / "tags.json")["lots"]["dcx:B-XAU_USDT:old1"]["id"]
    press(tg, rid, "own")
    assert posted == [{"key": "dcx:B-XAU_USDT:old1", "setup": "own"}]
    assert "Saved in the journal." in [p for m, p in calls if m == "editMessageText"][-1]["text"]
    tg.ticket = lambda method, path, body=None: (200, {"trades": []}) if method == "GET" else (404, {})
    assert tg.ask_untagged().startswith("Every CoinDCX trade of the last 14 days has a setup")


def test_every_telegram_setup_is_accepted_by_the_journal():
    """Each Telegram setup button must be a SentinelSetup value: on 10 Nov 'trend200' was missing from the PHP enum, so
    the journal refused (HTTP 422) every update of that trade, its exit included, and it showed open for a day."""
    import re
    from pathlib import Path

    from bots.tradegenome_sentinel.decisions import setup_tag
    php = (Path(__file__).resolve().parents[3] / "app/Domain/Execution/Enums/SentinelSetup.php").read_text(encoding="utf-8")
    assert {k for k, _ in setup_tag.CHOICES} <= set(re.findall(r"case \w+ = '([a-z0-9_]+)';", php))


# ---- a lot Sentinel placed itself (One-click ▶ Place + PIN, 99 §15) is tagged, not asked ---------------------------------

INTENTS = [{"id": "o1", "state": "filled", "market": "xau", "wallet": "INR", "at_ms": NOW - 50_000},
           {"id": "o2", "state": "filled", "market": "xau", "wallet": "USDT", "at_ms": NOW - 3 * 3600_000}]
OFFERS = {"o1": {"signal": {"engine": "ngfvg", "key": "1796039100000", "side": "short"}},
          "o2": {"signal": {"engine": "ema5", "key": "long|1", "side": "long"}}}


def test_placed_by_sentinel_matches_market_wallet_side_and_time():
    hit = setup_tag.placed_by_sentinel("xau", "INR", "short", NOW - 60_000, INTENTS, OFFERS)
    assert hit == {"engine": "ngfvg", "key": "1796039100000", "offer": "o1", "opened_by": "one_click"}
    assert setup_tag.placed_by_sentinel("xau", "INR", "long", NOW - 60_000, INTENTS, OFFERS) is None, "other side"
    assert setup_tag.placed_by_sentinel("xau", "USDT", "long", NOW - 60_000, INTENTS, OFFERS) is None, "3 h apart"
    assert setup_tag.placed_by_sentinel("cl", "INR", "short", NOW - 60_000, INTENTS, OFFERS) is None


def test_a_sentinel_lot_is_tagged_with_opened_by_and_never_asked(tmp_path, monkeypatch):
    tg, calls = world(tmp_path)
    posted = []
    tg.ticket = lambda method, path, body=None: posted.append((path, body)) or (200, {})
    monkeypatch.setattr(setup_tag, "placed_by_sentinel",
                        lambda m, w, side, opened, *a: {"engine": "ngfvg", "key": "1796039100000", "offer": "o1", "opened_by": "one_click"} if w == "INR" else None)
    tg.tick(views())
    msgs = sent(calls)
    assert len(msgs) == 1 and "$ USDT" in msgs[0]["text"], "only the hand lot is asked"
    assert setup_tag.tags(tmp_path / "tags.json")["dcx:B-XAU_USDT:da31"] == ("ngfvg", "1796039100000", "one_click")
    assert posted == [("trades/tag", {"key": "dcx:B-XAU_USDT:da31", "setup": "ngfvg", "opened_by": "one_click",
                                      "setup_key": "1796039100000"})]
