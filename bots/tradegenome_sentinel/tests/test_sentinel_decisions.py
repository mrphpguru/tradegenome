"""The trader's decisions (decisions/, 60_TRADE_DECISIONS.md): buttons and reply notes saved against the right trade, only
from the configured chat, the paper record untouched, and the reviews by week, month and quarter."""
import json
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.decisions import core
from bots.tradegenome_sentinel.decisions.__main__ import Listener, journal_note

CHAT = "42"
NOW = datetime(2026, 11, 5, 16, 0, tzinfo=UTC)
GOLD = store.MARKETS["xau"]


def fired(root, **over):
    row = {"id": "ema5-1-a", "kind": "ema5", "at_utc": "2026-11-05T14:42:25+00:00", "title": "TradeGenome · GOLD SELL · EMA5 setup", "text": "\U0001F534 SELL GOLD: EMA5 setup ready\nEntry ≈ 4117.52",
           "url": "http://127.0.0.1:8766/?mode=live&show=x", "ema5_key": "short|1", "event": "ready", "ask": True, **over}
    store.record(GOLD, row, root)
    return row


def setup(tmp_path, ticket=None):
    calls = []
    api = lambda token, method, params: calls.append((method, params)) or {"ok": True}  # noqa: E731
    return Listener("t", CHAT, api, tmp_path / "d", tmp_path / "a", ticket), calls, tmp_path / "d", tmp_path / "a"


def said(calls):
    return [p["text"] for m, p in calls if m == "sendMessage"]


def press(me, data, chat=CHAT):
    me.handle({"callback_query": {"id": "c", "data": data, "message": {"message_id": 7, "chat": {"id": int(chat)}}}})


def reply(me, text, to, chat=CHAT):
    me.handle({"message": {"message_id": 9, "chat": {"id": int(chat)}, "text": text, "reply_to_message": {"text": to}}})


def test_only_tradable_messages_ask():
    assert core.asks({"kind": "ema5", "event": "ready"}) and not core.asks({"kind": "setup"}) and core.asks({"kind": "ngfvg", "event": "place"})
    assert not core.asks({"kind": "ema5", "event": "heads_up"}) and not core.asks({"kind": "ema5_near", "event": "near_ready"}) and not core.asks({"kind": "price"})
    assert not core.asks({"kind": "ngfvg", "event": "result"})


def test_button_saves_the_decision_against_that_trade(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    press(me, "left|ema5-1-a")
    d = core.load(droot)
    assert len(d) == 1 and d[0]["action"] == "left" and d[0]["market"] == "xau" and d[0]["engine"] == "ema5" and d[0]["key"] == "short|1" and d[0]["side"] == "SELL"
    assert "✋ Skipped. Why? (one tap)" in said(calls)[0] and "Ref: ema5-1-a" in said(calls)[0]  # owner 9 Dec: one-tap reason
    marks = [json.loads(p["reply_markup"]) for m, p in calls if m == "editMessageReplyMarkup"]
    assert marks[0]["inline_keyboard"][0][1]["text"] == "✓ Skip"
    press(me, "lr|busy|ema5-1-a")
    assert core.load(droot)[-1]["text"] == "reason: busy" and core.load(droot)[-1]["action"] == "left"
    press(me, "took|ema5-1-a")  # changed the mind: the newest counts
    assert core.trades(droot, aroot)[0]["action"] == "took"


def test_pressing_the_same_button_again_still_confirms(tmp_path):
    import urllib.error
    calls = []

    def api(token, method, params):
        calls.append((method, params))
        if method == "editMessageReplyMarkup":
            raise urllib.error.HTTPError("u", 400, "Bad Request: message is not modified", {}, None)
        return {"ok": True}
    me = Listener("t", CHAT, api, tmp_path / "d", tmp_path / "a", None)
    fired(tmp_path / "a")
    press(me, "took|ema5-1-a")
    assert core.load(tmp_path / "d")[0]["action"] == "took" and "Saved: TOOK" in said(calls)[0]


def test_another_chat_is_ignored(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    row = fired(aroot)
    press(me, "left|ema5-1-a", chat="99")
    reply(me, "hello", f"{row['title']}\n{row['text']}", chat="99")
    me.handle({"message": {"message_id": 1, "chat": {"id": 99}, "text": "/review"}})
    assert not calls and not core.load(droot)


def test_reply_on_a_message_saves_the_reason_and_asks_left_or_took(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    row = fired(aroot)
    reply(me, "SL too far", f"{row['title']}\n{row['text']}")
    d = core.load(droot)
    assert d[0]["action"] == "note" and d[0]["text"] == "SL too far" and d[0]["key"] == "short|1"
    asked = [p for m, p in calls if m == "sendMessage"][0]
    assert "Did you leave it or take it?" in asked["text"] and "reply_markup" in asked


def test_reply_on_the_saved_confirmation_links_by_its_ref(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    press(me, "left|ema5-1-a")
    reply(me, "SL too far", said(calls)[0])
    calls.clear()
    assert core.load(droot)[-1]["text"] == "SL too far"
    t = core.trades(droot, aroot)[0]
    assert t["action"] == "left" and t["notes"][0]["text"] == "SL too far"


def test_a_reply_that_links_to_nothing_is_not_saved(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot, kind="price", ema5_key=None)
    reply(me, "note", "some other message")
    assert not core.load(droot) and "Not saved" in said(calls)[0]
    me.handle({"message": {"message_id": 1, "chat": {"id": int(CHAT)}, "text": "hello"}})
    assert "Reply to a Sentinel message" in said(calls)[1]


def test_a_note_on_a_real_trade_goes_to_the_journal_and_a_failure_is_told(tmp_path):
    sent = []
    me, calls, droot, aroot = setup(tmp_path, ticket=lambda method, path, body: sent.append((method, path, body)) or (200, {}))
    row = {"id": "trade-1", "kind": "trade", "at_utc": "2026-11-05T14:00:00+00:00", "title": "TradeGenome · GOLD LONG · trade #74", "text": "x", "trade_id": 74, "event": "stop"}
    store.record(GOLD, row, aroot)
    reply(me, "SL hit, entered late", "TradeGenome · GOLD LONG · trade #74\nx")
    assert sent == [("POST", "trades/74/note", {"text": "SL hit, entered late"})]
    assert "Also saved in your journal." in said(calls)[0] and core.load(droot)[0]["journal"] == "saved"
    assert journal_note("74", "x", lambda m, p, b: (502, {"message": "down"})) == "failed: down"
    me.ticket = lambda m, p, b: (502, {"message": "journal not reachable"})
    reply(me, "again", "TradeGenome · GOLD LONG · trade #74\nx")
    assert "NOT in your journal" in said(calls)[1] and core.load(droot)[1]["text"] == "again"


def test_the_review_splits_took_left_and_undecided_by_period(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    fired(aroot, id="ema5-2-a", ema5_key="short|2", at_utc="2026-11-05T15:00:00+00:00")
    fired(aroot, id="ema5-3-a", ema5_key="short|3", at_utc="2026-11-05T15:30:00+00:00")
    store.save_state(GOLD, {"ema5": {"trades": [
        {"key": "short|1", "status": "win", "entry": "4117.52", "stop": "4142.95", "net_pts": "24.61", "net_usd": "9.84"},
        {"key": "short|2", "status": "loss", "entry": "4100", "stop": "4110", "net_pts": "-10.8", "net_usd": "-4.32"}]}}, aroot)
    press(me, "left|ema5-1-a")
    press(me, "took|ema5-2-a")
    r = core.review(droot, aroot)
    assert r["total"]["all"]["n"] == 3 and r["total"]["left"]["won"] == 1 and r["total"]["took"]["lost"] == 1 and r["total"]["open_choice"]["n"] == 1
    assert r["total"]["left"]["r"] == 0.97 and r["total"]["took"]["r"] == -1.08
    assert r["periods"]["week"][0]["period"] == "2026-11-02" and r["periods"]["month"][0]["period"] == "2026-11" and r["periods"]["quarter"][0]["period"] == "2026 Q4"
    text = core.summary_text("This week", r["periods"]["week"][0])
    assert "Effect of leaving: missed 0.97R on 1 winner, avoided 0.00R on 0 losers, net missed 0.97R" in text and "Small sample: 2 closed, need 30" in text
    assert "No decision (paper result): 0 won, 0 lost, +0.00R; 1 still open" in text
    me.handle({"message": {"message_id": 1, "chat": {"id": int(CHAT)}, "text": "/review"}})
    assert "This quarter" in said(calls)[-1]


def test_a_decision_does_not_touch_the_paper_record(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    state = {"ema5": {"trades": [{"key": "short|1", "status": "open", "entry": "1", "stop": "2"}]}}
    store.save_state(GOLD, state, aroot)
    before = {p.name: p.read_bytes() for p in store.folder(GOLD, aroot).iterdir()}
    press(me, "left|ema5-1-a")
    reply(me, "SL too far", said(calls)[0])
    assert {p.name: p.read_bytes() for p in store.folder(GOLD, aroot).iterdir()} == before


def test_reviews_are_sent_once_when_a_period_ends_and_not_on_first_run(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    press(me, "left|ema5-1-a")
    calls.clear()
    st = {}
    me.due_reviews(st, NOW)
    assert not said(calls)  # first run sends nothing already finished
    monday = datetime(2026, 11, 9, 2, 0, tzinfo=UTC)  # 07:30 IST
    me.due_reviews(st, datetime(2026, 11, 9, 0, 0, tzinfo=UTC))  # 05:30 IST: too early
    assert not said(calls)
    me.due_reviews(st, monday)
    assert len(said(calls)) == 1 and said(calls)[0].startswith("Weekly review: 2026-11-02")
    me.due_reviews(st, monday)
    assert len(said(calls)) == 1
    me.due_reviews(st, datetime(2026, 12, 1, 2, 0, tzinfo=UTC))
    assert any(x.startswith("Monthly review: 2026-11") for x in said(calls))
    me.due_reviews(st, datetime(2027, 1, 1, 2, 0, tzinfo=UTC))
    assert any(x.startswith("Quarterly review: 2026 Q4") for x in said(calls))


def test_a_setup_message_carries_the_buttons_and_only_then(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    got = []
    monkeypatch.setattr(loop.notify, "send", lambda title, text, url, channels=("push", "telegram"), buttons=None, bot="trade": got.append(buttons) or {"telegram": "sent"})
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, ema5_key="short|1", event="ready")
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, ema5_key="short|1", event="heads_up")
    rows = store.fired(GOLD, tmp_path)
    assert got[0]["inline_keyboard"][0][1]["callback_data"] == f"left|{rows[0]['id']}" and got[1] is None and rows[0]["ask"] and "ask" not in rows[1]
    assert len(got[0]["inline_keyboard"][0][1]["callback_data"]) <= 64


def test_a_failed_review_send_is_retried(tmp_path):
    import urllib.error
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot)
    press(me, "left|ema5-1-a")
    st = {}
    me.due_reviews(st, NOW)
    monday = datetime(2026, 11, 9, 2, 0, tzinfo=UTC)
    ok = me.api
    me.api = lambda token, method, params: (_ for _ in ()).throw(urllib.error.URLError("down"))
    try:
        me.due_reviews(st, monday)
    except urllib.error.URLError:
        pass
    assert st["reviews"]["week"] != "2026-11-02"  # not marked as sent
    me.api, calls[:] = ok, []
    me.due_reviews(st, monday)
    assert said(calls)[0].startswith("Weekly review: 2026-11-02")


def test_notes_on_your_own_trade_are_listed_not_counted(tmp_path):
    me, calls, droot, aroot = setup(tmp_path, ticket=lambda m, p, b: (200, {}))
    fired(aroot)
    store.record(GOLD, {"id": "trade-1", "kind": "trade", "at_utc": "2026-11-05T15:00:00+00:00", "title": "TradeGenome · GOLD LONG · trade #74", "text": "x", "trade_id": 74, "event": "stop"}, aroot)
    reply(me, "entered late", "TradeGenome · GOLD LONG · trade #74\nx")
    r = core.review(droot, aroot)
    assert r["total"]["all"]["n"] == 1 and r["total"]["open_choice"]["n"] == 1
    assert [t["setup"] for t in r["trades"]] == [False, True] and r["trades"][0]["notes"][0]["text"] == "entered late"


def test_setups_with_no_trade_breakeven_and_no_r_are_kept_apart(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    for i in range(1, 5):
        fired(aroot, id=f"ema5-{i}-a", ema5_key=f"short|{i}", at_utc=f"2026-11-05T1{i}:00:00+00:00")
        press(me, f"left|ema5-{i}-a")
    store.save_state(GOLD, {"ema5": {"trades": [
        {"key": "short|1", "status": "win", "entry": "100", "stop": "110", "net_pts": "10", "net_usd": "4"},
        {"key": "short|2", "status": "loss", "entry": "100", "stop": "110", "net_pts": "-12", "net_usd": "-5"},
        {"key": "short|3", "status": "void", "entry": "100", "stop": "110"}]}}, aroot)
    store.record(GOLD, {"id": "r4", "kind": "ema5", "at_utc": "2026-11-05T15:00:00+00:00", "title": "t", "text": "x", "ema5_key": "short|4", "event": "result",
                        "result": {"won": False, "r": None, "pts": 0, "usd": 0}}, aroot)
    lf = core.review(droot, aroot)["total"]["left"]
    assert (lf["n"], lf["won"], lf["lost"], lf["breakeven"], lf["no_trade"], lf["open"], lf["closed"], lf["r_n"]) == (4, 1, 2, 0, 1, 0, 3, 2)
    text = core.summary_text("t", core.review(droot, aroot)["total"])
    assert "Left (paper result): 1 won, 2 lost, -0.20R; 1 ended with no trade" in text
    assert "missed 1.00R on 1 winner, avoided 1.20R on 1 loser, net avoided 0.20R" in text
    assert "over 2 closed (1 more closed with no R)" in text
    assert core.outcome({"won": False, "r": 0}) == "breakeven" and core.outcome({"no_trade": "void"}) == "no trade" and core.outcome(None) == "open"


def test_a_no_trade_message_ends_the_setup_after_state_forgets_it(tmp_path):
    me, calls, droot, aroot = setup(tmp_path)
    fired(aroot, kind="ngfvg", id="ng-1", ngfvg_key="9", ema5_key=None, event="place")
    press(me, "left|ng-1")
    store.record(GOLD, {"id": "ng-2", "kind": "ngfvg", "at_utc": "2026-11-05T17:00:00+00:00", "title": "t", "text": "x", "ngfvg_key": "9", "event": "cancelled"}, aroot)
    assert core.trades(droot, aroot)[0]["result"] == {"no_trade": "not filled"}


def test_only_setups_that_reached_telegram_count_as_asked(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.alerts import __main__ as loop
    answers = iter([{"telegram": "sent"}, {"telegram": "error: URLError"}])
    monkeypatch.setattr(loop.notify, "send", lambda *a, **k: next(answers))
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, ema5_key="short|1", event="ready")
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, ema5_key="short|2", event="ready")
    loop.fire(GOLD, "ema5", "t", "x", None, tmp_path, push=False, ema5_key="short|3", event="ready")
    assert [r.get("ask", False) for r in store.fired(GOLD, tmp_path)] == [True, False, False]


def test_news_command_answers_with_the_calendar(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.news import board
    monkeypatch.setattr(board, "text", lambda now, q: f"NEWS for {q}")
    me, calls, _, _ = setup(tmp_path)
    me.message({"chat": {"id": CHAT}, "message_id": 5, "text": "/news week"})
    me.message({"chat": {"id": CHAT}, "message_id": 6, "text": "/events"})
    assert said(calls) == ["NEWS for /news week", "NEWS for /events"]


def test_start_links_from_the_position_card_open_the_pin_flows(tmp_path, monkeypatch):
    """doc 73 step 2: t.me/<bot>?start=sl_xau_USDT sends '/start sl_xau_USDT'; it starts the same flow as 🛡 under /trades."""
    calls = []
    closer = type("C", (), {"start": lambda self, m, k, w: calls.append((m, k, w)), "typed_pin": lambda self, msg: False})()
    sent = []
    me = Listener("t", CHAT, lambda tok, method, params: sent.append((method, params)) or {"ok": True}, tmp_path / "d", tmp_path / "a",
                  None, closer=closer)
    for arg, want in (("sl_xau_USDT", ("xau", "sl", "USDT")), ("tp_natgas_INR", ("natgas", "tp", "INR")), ("close_cl", ("cl", "close", "INR"))):
        me.message({"chat": {"id": CHAT}, "message_id": 1, "text": f"/start {arg}"})
        assert calls[-1] == want
    n = len(calls)
    me.message({"chat": {"id": CHAT}, "message_id": 1, "text": "/start sl_nowhere_INR"})
    me.message({"chat": {"id": "999"}, "message_id": 1, "text": "/start close_xau_INR"})  # not the owner's chat
    assert len(calls) == n
    from bots.tradegenome_sentinel.status import now
    monkeypatch.setattr(now, "text", lambda q, ms: f"TEXT {q}")
    monkeypatch.setattr(now, "keyboard", lambda q, rows: {})
    me.message({"chat": {"id": CHAT}, "message_id": 1, "text": "/start trades"})
    assert sent[-1][1]["text"] == "TEXT /trades"


def test_pressing_left_keeps_the_show_on_chart_row(tmp_path):
    calls = []
    me = Listener("t", CHAT, lambda token, method, params: calls.append((method, params)) or {"ok": True}, tmp_path / "d", tmp_path / "a", None)
    fired(tmp_path / "a")
    show = [{"text": "📈 Show on chart", "web_app": {"url": "https://t40.example:8766/?mode=live"}}]
    me.handle({"callback_query": {"id": "c", "data": "left|ema5-1-a", "message": {"message_id": 7, "chat": {"id": int(CHAT)},
               "reply_markup": {"inline_keyboard": [[{"text": "Left"}, {"text": "Took it"}], show]}}}})
    kb = [json.loads(p["reply_markup"]) for m, p in calls if m == "editMessageReplyMarkup"][0]["inline_keyboard"]
    assert kb[0][1]["text"] == "✓ Skip" and kb[1] == show
