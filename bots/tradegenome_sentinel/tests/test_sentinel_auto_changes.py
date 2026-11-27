"""The waiting auto-trade change line with Undo (decisions/auto_changes.py, 98_AUTO_TRADE_CONTROL_PANEL.md §6.2): one message
per waiting save, edited in place as it settles; Undo cancels only what still waits; owner chat only; a failed read
sends nothing."""
import json

from bots.tradegenome_sentinel.decisions import auto_changes
from bots.tradegenome_sentinel.decisions.__main__ import Listener

B1 = "default@2026-11-26T10:00:00.000Z"
B2 = "account@2026-11-26T10:06:00.000Z"


def row(i, batch, status="pending", text="Default · Risk per trade: 0.5 % of wallet → 0.75 % of wallet", **kw):
    return {"id": i, "batch": batch, "text": text, "status": status, "note": kw.get("note"),
            "requested_at": "2026-11-26T10:00:00Z", "effective_at": "2026-11-27T00:30:00Z", "applied_at": kw.get("applied_at")}


class World:
    def __init__(self, tmp_path, rows):
        self.rows, self.calls, self.posts, self.t = rows, [], [], 0.0
        self.code = 200
        self.w = auto_changes.ChangeWatch(self.api, "t", "42", tmp_path / "atc.json", ticket=self.ticket,
                                          clock=lambda: self.t, log=lambda *a: None)

    def api(self, token, method, params):
        self.calls.append((method, params))
        return {"ok": True, "result": {"message_id": 70 + len(self.calls)}}

    def ticket(self, method, path, body=None):
        if method == "GET":
            return (self.code, {"changes": self.rows}) if self.code == 200 else (self.code, {"message": "down"})
        self.posts.append((path, body))
        for r in self.rows:
            if r["id"] in body["ids"] and r["status"] == "pending":
                r["status"] = "cancelled"
        return 200, {"cancelled": body["ids"]}

    def sent(self, method="sendMessage"):
        return [p for m, p in self.calls if m == method]

    def tap(self, key, chat=42):
        self.w.press({"id": "q", "data": f"atc|{key}", "message": {"message_id": 71, "chat": {"id": chat}}})


def test_one_message_per_waiting_save_with_undo(tmp_path):
    w = World(tmp_path, [row(1, B1), row(2, B1, text="Default · Trades a day, max: 3 → 5"),
                         row(3, B2, text="Master switch: OFF → DRY (logs only, sends nothing)")])
    w.w.tick()
    w.w.tick(force=True)  # nothing new: no second message
    msgs = w.sent()
    assert len(msgs) == 2
    assert msgs[0]["text"] == ("⏳ Auto trade: a riskier change waits until 27 Nov 06:00 IST\n"
                               "• Default · Risk per trade: 0.5 % of wallet → 0.75 % of wallet\n"
                               "• Default · Trades a day, max: 3 → 5\n"
                               "↩ Undo keeps what is in force now.")
    assert json.loads(msgs[0]["reply_markup"])["inline_keyboard"] == [[{"text": "↩ Undo", "callback_data": "atc|1"}]]
    assert json.loads(msgs[1]["reply_markup"])["inline_keyboard"][0][0]["callback_data"] == "atc|3"


def test_undo_cancels_only_that_save_and_the_message_says_so(tmp_path):
    w = World(tmp_path, [row(1, B1), row(2, B1), row(3, B2)])
    w.w.tick()
    w.tap("1")
    assert w.posts == [("auto-trade/changes/cancel", {"ids": [1, 2]})]
    assert [r["status"] for r in w.rows] == ["cancelled", "cancelled", "pending"]
    answer = w.sent("answerCallbackQuery")[0]
    assert answer["text"] == "Undone: what was in force stays."
    edit = w.sent("editMessageText")[0]
    assert edit["message_id"] == "71" and edit["text"].startswith("↩ Auto trade: undone. What was in force stays.")
    assert json.loads(edit["reply_markup"])["inline_keyboard"] == []


def test_the_message_follows_the_panel_applied_replaced_refused(tmp_path):
    rows = [row(1, B1), row(2, B1)]
    w = World(tmp_path, rows)
    w.w.tick()
    rows[0].update(status="applied", applied_at="2026-11-27T00:30:00Z")
    rows[1].update(status="refused", note="above the ceiling")
    w.t = 31  # the next 30-second check
    w.w.tick()
    edit = w.sent("editMessageText")[-1]["text"]
    assert edit.startswith("Auto trade: this change is settled.")
    assert "(in force)" in edit and "(not applied)" in edit
    rows[1]["status"] = "applied"
    w.t = 62
    w.w.tick()
    assert w.sent("editMessageText")[-1]["text"].startswith("✅ Auto trade: in force since 27 Nov 06:00 IST")


def test_a_save_already_settled_when_first_seen_is_not_sent(tmp_path):
    w = World(tmp_path, [row(1, B1, status="replaced"), row(4, B2, status="applied", applied_at="2026-11-27T00:30:00Z")])
    w.w.tick()
    assert w.sent() == []


def test_nothing_waiting_after_undo_on_the_panel_and_another_chat_is_ignored(tmp_path):
    w = World(tmp_path, [row(1, B1)])
    w.w.tick()
    w.tap("1", chat=99)
    assert w.posts == [] and w.sent("answerCallbackQuery") == []
    w.rows[0]["status"] = "cancelled"  # undone on the panel meanwhile
    w.tap("1")
    assert w.posts == []
    assert w.sent("answerCallbackQuery")[0]["text"] == "Nothing is waiting any more."


def test_a_failed_read_sends_nothing_and_undo_points_to_the_panel(tmp_path):
    w = World(tmp_path, [row(1, B1)])
    w.code = 502
    w.w.tick()
    assert w.sent() == []
    w.tap("1")
    assert "/admin/auto-trade" in w.sent("answerCallbackQuery")[0]["text"]


def test_the_listener_routes_undo_to_the_change_watch(tmp_path):
    w = World(tmp_path, [row(1, B1)])
    w.w.tick()
    me = Listener("t", "42", w.api, root=tmp_path, changes=w.w)
    me.handle({"callback_query": {"id": "q", "data": "atc|1", "message": {"message_id": 71, "chat": {"id": 42}}}})
    assert w.posts == [("auto-trade/changes/cancel", {"ids": [1]})]
