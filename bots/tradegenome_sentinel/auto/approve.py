"""▶ Place … (PIN) on the strategy's card, in the trade bot (owner 30 Nov 2026: one click and the trade is executed).

The trade bot only checks your PIN — the same PIN and the same 3-wrong lock as Place SL and Close (protect/core.py) —
and drops an approval file for the auto job (auto/offers.py). It never sends an order itself: the auto job is the only
process that opens a position (99_AUTO_TRADE_EXECUTION.md §2). The keypad replaces the card's buttons while you type;
Cancel or a finished PIN puts them back. The 6 digits may also be sent as one message (deleted at once), like Close:
a second tap on the same key while Telegram still waits for the first is dropped by the phone (owner 7 Dec 2026, a
NATGAS Place never got its right PIN on a slow night).
"""
from __future__ import annotations

import json
import re
import time

from bots.tradegenome_sentinel.auto import offers
from bots.tradegenome_sentinel.protect import core as protect_core

PREFIXES = ("ap", "apk", "apx", "apc", "lt")
UNLOCK_MS = 5 * 60_000  # owner 8 Dec 2026 ("A"): after a right PIN, other cards for 5 min need ▶ Place + ✅ Confirm, no PIN
PIN_RE = re.compile(r"^\d{6}$")
TAKE_RE = re.compile(r"^(take|late|take (it|now|it now|it late|late|trade|trade now|the trade))[\s.!]*$", re.I)  # a reply on the card (doc 109)


def confirm_keys(oid: str, o: dict) -> dict:
    """Two different buttons: one stray tap never places (owner 8 Dec 2026)."""
    try:
        from bots.tradegenome_sentinel import markets  # noqa: PLC0415
        name = markets.get(o["market"]).name
    except Exception:  # noqa: BLE001
        name = str(o.get("market", "")).upper()
    return {"inline_keyboard": [[{"text": f"✅ Confirm {o['label']} {name}", "callback_data": f"apc|{oid}"}],
                                [{"text": "Cancel", "callback_data": f"apx|{oid}"}]]}


def keypad(oid: str) -> dict:
    k = lambda x: {"text": x, "callback_data": f"apk|{oid}|{x}"}  # noqa: E731
    return {"inline_keyboard": [[k("1"), k("2"), k("3")], [k("4"), k("5"), k("6")], [k("7"), k("8"), k("9")],
                                [{"text": "Cancel", "callback_data": f"apx|{oid}"}, k("0"), {"text": "⌫", "callback_data": f"apk|{oid}|back"}]]}


class Approver:
    def __init__(self, api, token: str, chat: str, offers_path=offers.OFFERS, approvals=offers.APPROVALS,
                 protect_path=protect_core.STATE, now_ms=lambda: int(time.time() * 1000), log=lambda *a: None,
                 late_root=offers.LATE_ASKS, alerts_root=None) -> None:
        from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
        self.late_root, self.alerts_root = late_root, alerts_root or store.ROOT
        self.api, self.token, self.chat, self.log = api, token, chat, log
        self.offers_path, self.approvals, self.protect_path, self.now_ms = offers_path, approvals, protect_path, now_ms
        self.typed: dict[str, str] = {}
        self.unlocked_until = 0  # memory only: after a restart, a wrong PIN, /lock or /stop the PIN is asked again
        self.confirming: set[str] = set()  # offers showing ✅ Confirm (shown inside the 5 min)
        self.cards: dict[str, dict] = {}  # offer → the card message whose keypad is open (for a PIN sent as a message)

    def owns(self, data: str) -> bool:
        return data.split("|", 1)[0] in PREFIXES

    def _answer(self, cb: dict, text: str = "", alert: bool = False) -> None:
        """The little note on the phone. Failing to show it (network, a tap answered too late) never loses the key."""
        try:
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": text[:200],
                                                         **({"show_alert": "true"} if alert else {})})
        except Exception as e:  # noqa: BLE001
            self.log("place PIN: note not shown:", type(e).__name__, str(e)[:160])

    def _say(self, text: str) -> None:
        try:
            self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": text})
        except Exception as e:  # noqa: BLE001
            self.log("place PIN: message not sent:", type(e).__name__, str(e)[:160])

    def _markup(self, msg: dict, markup: dict | None) -> None:
        try:
            self.api(self.token, "editMessageReplyMarkup", {"chat_id": self.chat, "message_id": str(msg["message_id"]),
                                                             "reply_markup": json.dumps(markup or {"inline_keyboard": []})})
        except Exception:  # noqa: BLE001 - "not modified" and the like
            pass

    def ask_late(self, market: str, row: dict) -> str:
        """↻ Take it late or a reply "take" (doc 109): only an ask for the auto job, never an order. Returns the answer."""
        from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
        tk = decisions.trade_of(row)
        if not tk:
            return "That message is not a setup."
        offers.ask_late(market, tk[0], tk[1], self.now_ms(), self.late_root)
        self.log("take late: asked for", market, tk[0], tk[1])
        return "↻ Checking the setup is still live… if it is, ▶ Place (PIN) shows on the card."

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        parts = str(cb.get("data")).split("|")
        oid = parts[1] if len(parts) > 1 else ""
        if parts[0] == "lt":
            from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
            found = decisions.find_row(oid, self.alerts_root)
            self._answer(cb, self.ask_late(*found) if found else "Not found: that setup is no longer in the record.")
            return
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
            self.unlocked_until = 0
            self._answer(cb, "Order placing is locked (wrong PIN 3 times) or no PIN is set: unlock on the T40.", alert=True)
            return
        if parts[0] == "apx":
            self.typed.pop(oid, None)
            self.confirming.discard(oid)
            self._answer(cb, "Not placed.")
            self._markup(msg, o.get("markup"))
            return
        if parts[0] == "apc":
            if oid in self.confirming and self.now_ms() <= self.unlocked_until:
                self.confirming.discard(oid)
                offers.approve(oid, self.now_ms(), self.approvals)
                self.log("place PIN: confirmed inside the 5 min for", oid)
                self._answer(cb, f"✅ Placing {o['label']} now…")
                self._markup(msg, o.get("markup"))
                return
            self.confirming.discard(oid)  # the 5 min ran out: the PIN again
            self.typed[oid], self.cards[oid] = "", msg
            self._answer(cb, "The 5 min after your PIN are over: type the PIN.", alert=True)
            self._markup(msg, keypad(oid))
            return
        if parts[0] == "ap" and self.now_ms() <= self.unlocked_until:
            self.typed.pop(oid, None)
            self.confirming.add(oid)
            self._answer(cb, (o["late_note"] + " · " if o.get("late_note") else "") + "Tap ✅ Confirm to place (PIN given in the last 5 min)",
                         alert=bool(o.get("late_note")))
            self._markup(msg, confirm_keys(oid, o))
            return
        if parts[0] == "ap":
            self.typed[oid], self.cards[oid] = "", msg
            self._answer(cb, f"{o['late_note']} · PIN to place {o['label']}" if o.get("late_note") else
                         f"PIN to place {o['label']} (or send the 6 digits as one message)",
                         alert=bool(o.get("late_note")))  # a late offer: what you lose / win now, as a box to read (doc 109)
            self._markup(msg, keypad(oid))
            return
        if parts[0] != "apk" or len(parts) != 3:
            self._answer(cb)
            return
        self.cards.setdefault(oid, msg)  # a keypad on screen is a Place pressed (also before a listener restart)
        typed = self.typed.get(oid, "")
        typed = typed[:-1] if parts[2] == "back" else (typed + parts[2])[:protect_core.PIN_LEN]
        self.typed[oid] = typed
        if len(typed) < protect_core.PIN_LEN:
            self._answer(cb, "●" * len(typed) + "○" * (protect_core.PIN_LEN - len(typed)))
            return
        self.typed.pop(oid, None)
        self._check(oid, o, st, typed, msg, note=lambda t, alert=False: self._answer(cb, t, alert))

    def _check(self, oid: str, o: dict, st: dict, typed: str, msg: dict, note) -> None:
        if not protect_core.pin_ok(st, typed):
            self.unlocked_until = 0
            locked = protect_core.wrong_pin(st)
            protect_core.save(st, self.protect_path)
            self.log("place PIN: wrong for", oid, f"({st['wrong']} of {protect_core.MAX_WRONG})")
            if locked:
                note("🔒 Wrong PIN 3 times: order placing is locked. Unlock it on the T40.", True)
                self._markup(msg, o.get("markup"))
                return
            self.typed[oid] = ""
            note(f"Wrong PIN ({st['wrong']} of {protect_core.MAX_WRONG}). Type it again, or send the 6 digits as one message.", True)
            return
        st["wrong"] = 0
        protect_core.save(st, self.protect_path)
        offers.approve(oid, self.now_ms(), self.approvals)
        self.unlocked_until = self.now_ms() + UNLOCK_MS
        self.log("place PIN: right for", oid)
        note(f"✅ PIN right: placing {o['label']} now…")
        self._markup(msg, o.get("markup"))

    def open_keypads(self) -> list[str]:
        now, all_ = self.now_ms(), offers.load(self.offers_path)
        return [oid for oid in self.typed if (all_.get(oid) or {}).get("state") == "offered" and now <= int(all_[oid].get("expires_ms", 0))]

    def typed_pin(self, msg: dict) -> bool:
        """6 digits sent as one message while a Place keypad is open: that offer's PIN. The message is deleted at once.
        False = not for us (no keypad open, or not 6 digits)."""
        if str((msg.get("chat") or {}).get("id")) != self.chat or not PIN_RE.match((msg.get("text") or "").strip()):
            return False
        all_, waiting = offers.load(self.offers_path), self.open_keypads()
        if not waiting:
            return False
        try:
            self.api(self.token, "deleteMessage", {"chat_id": self.chat, "message_id": str(msg["message_id"])})
        except Exception:  # noqa: BLE001 - told below; the PIN is still checked once
            self._say("I could not delete your PIN message. Delete it yourself.")
        if len(waiting) > 1:  # never guess which trade a PIN is for
            for oid in waiting:
                self.typed[oid] = ""
            self._say("Two Place keypads are open: tap the PIN on the trade's own card (or Cancel one and send it again).")
            return True
        oid = waiting[0]
        o = all_[oid]
        if "markup" not in o:
            o = {**o, "markup": offers.markup(oid, self.offers_path.parent / "markup.json")}
        st = protect_core.load(self.protect_path)
        if st.get("locked") or not st.get("pin"):
            self._say("Order placing is locked (wrong PIN 3 times) or no PIN is set: unlock on the T40.")
            return True
        self.typed.pop(oid, None)
        self._check(oid, o, st, msg["text"].strip(), self.cards.get(oid) or {}, note=lambda t, alert=False: self._say(t))
        return True


class Approvers:
    """The same ▶ Place + PIN for two traders: the crypto auto job, and trades with legs on NSE and MCX (their offer ids
    start with L; auto/legs_run.py). A PIN given for one never unlocks the other."""

    def __init__(self, crypto: Approver, legs: Approver) -> None:
        self.crypto, self.legs = crypto, legs
        self.ask_late, self.owns = crypto.ask_late, crypto.owns

    @property
    def unlocked_until(self) -> int:
        return max(self.crypto.unlocked_until, self.legs.unlocked_until)

    @unlocked_until.setter
    def unlocked_until(self, v: int) -> None:
        self.crypto.unlocked_until = self.legs.unlocked_until = v

    def press(self, cb: dict) -> None:
        parts = str(cb.get("data")).split("|")
        (self.legs if parts[0] != "lt" and parts[1:2] and parts[1].startswith("L") else self.crypto).press(cb)

    def typed_pin(self, msg: dict) -> bool:
        if self.crypto.open_keypads() and self.legs.open_keypads():
            for a in (self.crypto, self.legs):  # never guess which trade a PIN is for
                a.typed = {k: "" for k in a.typed}
            if PIN_RE.match((msg.get("text") or "").strip()):
                self.crypto._say("Two Place keypads are open: tap the PIN on the trade's own card (or Cancel one and send it again).")
                return True
            return False
        return self.crypto.typed_pin(msg) or self.legs.typed_pin(msg)
