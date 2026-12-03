"""▶ Place … (PIN) on the strategy's card, in the trade bot (owner 30 Nov 2026: one click and the trade is executed).

The trade bot only checks your PIN — the same PIN and the same 3-wrong lock as Place SL and Close (protect/core.py) —
and drops an approval file for the auto job (auto/offers.py). It never sends an order itself: the auto job is the only
process that opens a position (99_AUTO_TRADE_EXECUTION.md §2). The keypad replaces the card's buttons while you type;
Cancel or a finished PIN puts them back.
"""
from __future__ import annotations

import json
import time

from bots.tradegenome_sentinel.auto import offers
from bots.tradegenome_sentinel.protect import core as protect_core

PREFIXES = ("ap", "apk", "apx")


def keypad(oid: str) -> dict:
    k = lambda x: {"text": x, "callback_data": f"apk|{oid}|{x}"}  # noqa: E731
    return {"inline_keyboard": [[k("1"), k("2"), k("3")], [k("4"), k("5"), k("6")], [k("7"), k("8"), k("9")],
                                [{"text": "Cancel", "callback_data": f"apx|{oid}"}, k("0"), {"text": "⌫", "callback_data": f"apk|{oid}|back"}]]}


class Approver:
    def __init__(self, api, token: str, chat: str, offers_path=offers.OFFERS, approvals=offers.APPROVALS,
                 protect_path=protect_core.STATE, now_ms=lambda: int(time.time() * 1000)) -> None:
        self.api, self.token, self.chat = api, token, chat
        self.offers_path, self.approvals, self.protect_path, self.now_ms = offers_path, approvals, protect_path, now_ms
        self.typed: dict[str, str] = {}

    def owns(self, data: str) -> bool:
        return data.split("|", 1)[0] in PREFIXES

    def _answer(self, cb: dict, text: str = "", alert: bool = False) -> None:
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": text[:190],
                                                     **({"show_alert": "true"} if alert else {})})

    def _markup(self, msg: dict, markup: dict | None) -> None:
        try:
            self.api(self.token, "editMessageReplyMarkup", {"chat_id": self.chat, "message_id": str(msg["message_id"]),
                                                             "reply_markup": json.dumps(markup or {"inline_keyboard": []})})
        except Exception:  # noqa: BLE001 - "not modified" and the like
            pass

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        parts = str(cb.get("data")).split("|")
        oid = parts[1] if len(parts) > 1 else ""
        o = offers.load(self.offers_path).get(oid)
        if o is not None and "markup" not in o:  # the card's buttons live beside the offers (the card worker's file)
            o = {**o, "markup": offers.markup(oid, self.offers_path.parent / "markup.json")}
        if not o or o.get("state") != "offered" or self.now_ms() > int(o.get("expires_ms", 0)):
            self.typed.pop(oid, None)
            self._answer(cb, "This offer is over (expired, placed or refused).", alert=True)
            self._markup(msg, o.get("markup") if o else None)
            return
        st = protect_core.load(self.protect_path)
        if st.get("locked") or not st.get("pin"):
            self._answer(cb, "Order placing is locked (wrong PIN 3 times) or no PIN is set: unlock on the T40.", alert=True)
            return
        if parts[0] == "apx":
            self.typed.pop(oid, None)
            self._answer(cb, "Not placed.")
            self._markup(msg, o.get("markup"))
            return
        if parts[0] == "ap":
            self.typed[oid] = ""
            self._answer(cb, f"PIN to place {o['label']}")
            self._markup(msg, keypad(oid))
            return
        if parts[0] != "apk" or len(parts) != 3 or oid not in self.typed:
            self._answer(cb)
            return
        typed = self.typed[oid]
        typed = typed[:-1] if parts[2] == "back" else (typed + parts[2])[:protect_core.PIN_LEN]
        self.typed[oid] = typed
        if len(typed) < protect_core.PIN_LEN:
            self._answer(cb, "●" * len(typed) + "○" * (protect_core.PIN_LEN - len(typed)))
            return
        self.typed.pop(oid, None)
        if not protect_core.pin_ok(st, typed):
            locked = protect_core.wrong_pin(st)
            protect_core.save(st, self.protect_path)
            if locked:
                self._answer(cb, "🔒 Wrong PIN 3 times: order placing is locked. Unlock it on the T40.", alert=True)
                self._markup(msg, o.get("markup"))
                return
            self.typed[oid] = ""
            self._answer(cb, f"Wrong PIN ({st['wrong']} of {protect_core.MAX_WRONG}). Type it again.", alert=True)
            return
        st["wrong"] = 0
        protect_core.save(st, self.protect_path)
        offers.approve(oid, self.now_ms(), self.approvals)
        self._answer(cb, f"✅ PIN right: placing {o['label']} now…")
        self._markup(msg, o.get("markup"))
