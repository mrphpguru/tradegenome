"""The Telegram side of Place SL (61_PLACE_SL.md), run inside the decisions listener: the proposal message, the PIN
keypad, the checks on a fresh CoinDCX read, the order, and the reply. The digits typed so far live only in memory."""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.protect import core

NAMES = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "ngfvg": "FVG after CHoCH", "trend200": "EMA200 trendline F1"}


def _reads():
    from bots.tradegenome_sentinel.account import client
    return {"positions": lambda pair: client.positions([pair]), "orders": client.orders, "prices": client.prices}


def _place(position_id: str, stop: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_stop(position_id, stop)


def proposal_text(p: dict) -> str:
    risk = abs(core._d(p["entry"]) - core._d(p["stop"]))
    usd = risk * core._d(p["qty"])
    head = f"{'🟢' if p['side'] == 'long' else '🔴'} {'LONG' if p['side'] == 'long' else 'SHORT'} {p['label']} filled"
    lines = [head, f"Entry {p['entry']} · Qty {p['qty']}", f"SL by the rule: {p['stop']} ({NAMES.get(p['engine'], p['engine'])})",
             f"Risk {risk} pts ≈ ${usd:.2f}", f"Approve with your PIN by {core.ist(p['expires_ms'])} IST. It closes only this position."]
    if p["mode"] == "dry":
        lines.insert(0, "DRY RUN: nothing will be sent to CoinDCX")
    return "\n".join(lines)


def offer_keys(pid: str, stop: str) -> dict:
    return {"inline_keyboard": [[{"text": f"🛡 Place SL {stop}", "callback_data": f"sl|{pid}"}, {"text": "Not now", "callback_data": f"slno|{pid}"}]]}


def keypad(pid: str) -> dict:
    d = lambda x: {"text": x, "callback_data": f"pin|{pid}|{x}"}  # noqa: E731
    return {"inline_keyboard": [[d("1"), d("2"), d("3")], [d("4"), d("5"), d("6")], [d("7"), d("8"), d("9")],
                                [{"text": "Cancel", "callback_data": f"slno|{pid}"}, d("0"), {"text": "⌫", "callback_data": f"pin|{pid}|back"}]]}


class Protector:
    def __init__(self, api, token: str, chat: str, path: Path = core.STATE, audit_path: Path = core.AUDIT, reads=None, place=None,
                 alerts_root: Path = store.ROOT, now_ms=core._now_ms):
        self.api, self.token, self.chat, self.path, self.audit_path = api, token, chat, path, audit_path
        self.reads, self.place, self.alerts_root, self.now_ms = reads, place, alerts_root, now_ms
        self.typed: dict[str, str] = {}

    def _call(self, method: str, **params) -> None:
        for k in ("reply_markup",):
            if isinstance(params.get(k), dict):
                params[k] = json.dumps(params[k])
        self.api(self.token, method, {"chat_id": self.chat, **params} if method != "answerCallbackQuery" else params)

    def say(self, text: str) -> None:
        self._call("sendMessage", text=text, disable_web_page_preview="true")

    def _edit(self, p: dict, text: str, markup: dict | None = None) -> None:
        if not p.get("message_id"):
            return
        params = {"message_id": str(p["message_id"]), "text": text}
        if markup:
            params["reply_markup"] = markup
        try:
            self._call("editMessageText", **params)
        except Exception:  # noqa: BLE001 - "message is not modified" and the like: the reply message still goes out
            pass

    def _audit(self, event: str, p: dict | None = None, **facts) -> None:
        core.audit(event, self.audit_path, **({k: p.get(k) for k in ("id", "market", "side", "qty", "entry", "stop", "mode")} if p else {}), **facts)

    # ---- the loop: new proposals ---------------------------------------------------------------------------------------

    def tick(self, views: dict) -> None:
        st = core.load(self.path)
        new = core.propose(st, views, self.now_ms(), self.alerts_root)
        if not new:
            return
        core.save(st, self.path, self.now_ms())  # before sending: a lot is never offered twice
        for p in new:
            out = self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": proposal_text(p), "reply_markup": json.dumps(offer_keys(p["id"], p["stop"]))})
            st = core.load(self.path)
            st["proposals"][p["id"]]["message_id"] = ((out or {}).get("result") or {}).get("message_id")
            core.save(st, self.path, self.now_ms())
            self._audit("offered", p, engine=p["engine"], setup=p["setup_key"])

    # ---- Telegram ------------------------------------------------------------------------------------------------------

    def owns(self, data: str) -> bool:
        return data.split("|", 1)[0] in ("sl", "slno", "pin")

    def lock(self) -> None:
        st = core.load(self.path)
        st["mode"], st["close_mode"] = "off", "off"
        core.save(st, self.path, self.now_ms())
        self.typed.clear()
        self._audit("locked from phone")
        self.say("🔒 Order placing (Place SL and Close) is OFF. It can be turned on again only on the home machine.")

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        parts = str(cb.get("data")).split("|")
        st = core.load(self.path)
        p = st["proposals"].get(parts[1]) if len(parts) > 1 else None
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"]})
        if not p or p["state"] in ("done", "refused", "dismissed", "failed", "placing"):
            return
        if parts[0] == "slno":
            p["state"] = "dismissed"
            self.typed.pop(p["id"], None)
            core.save(st, self.path, self.now_ms())
            self._audit("dismissed", p)
            self._edit(p, proposal_text(p) + "\n\nNot placed: you chose Not now. Place your SL in the CoinDCX app.")
            return
        if not core.active(st) or self.now_ms() > p["expires_ms"]:
            return self._finish(st, p, "refused", "order placing is off" if not core.active(st) else "the 10 minutes to approve it are over")
        if not st.get("pin"):
            return self._finish(st, p, "refused", "no PIN is set on the home machine")
        if parts[0] == "sl":
            p["state"] = "pin"
            core.save(st, self.path, self.now_ms())
            self.typed[p["id"]] = ""
            self._edit(p, self._pin_text(p, ""), keypad(p["id"]))
            return
        if parts[0] == "pin" and p["state"] == "pin" and len(parts) == 3:
            typed = self.typed.get(p["id"], "")
            typed = typed[:-1] if parts[2] == "back" else (typed + parts[2])[:core.PIN_LEN]
            self.typed[p["id"]] = typed
            if len(typed) < core.PIN_LEN:
                self._edit(p, self._pin_text(p, typed), keypad(p["id"]))
                return
            self.typed.pop(p["id"], None)
            self.submit(st, p, typed)

    def _pin_text(self, p: dict, typed: str) -> str:
        dots = "●" * len(typed) + "○" * (core.PIN_LEN - len(typed))
        return f"{'DRY RUN · ' if p['mode'] == 'dry' else ''}Enter PIN to place SL {p['stop']} on {p['side'].upper()} {p['label']} {p['qty']}\n{dots}"

    def submit(self, st: dict, p: dict, pin: str) -> None:
        if not core.pin_ok(st, pin):
            locked = core.wrong_pin(st)
            core.save(st, self.path, self.now_ms())
            self._audit("wrong pin", p, wrong=st["wrong"])
            if locked:
                p["state"] = "refused"
                core.save(st, self.path, self.now_ms())
                self._edit(p, proposal_text(p) + "\n\n🔒 Wrong PIN 3 times. Nothing placed.")
                self.say("🔒 Wrong PIN 3 times. Order placing is OFF and locked. Unlock it on the home machine. Place your SL in the CoinDCX app.")
                return
            self.typed[p["id"]] = ""
            self._edit(p, f"Wrong PIN ({st['wrong']} of {core.MAX_WRONG}).\n" + self._pin_text(p, ""), keypad(p["id"]))
            return
        st["wrong"] = 0
        reads = self.reads or _reads()
        try:
            positions, orders, prices = reads["positions"](p["pair"]), reads["orders"](), reads["prices"]()
        except Exception as e:  # noqa: BLE001 - any failed read means nothing is placed
            return self._finish(st, p, "refused", f"CoinDCX could not be read ({type(e).__name__})")
        why, position_id = core.check(st, p, positions, orders, prices, self.now_ms())
        if why:
            return self._finish(st, p, "refused", why)
        p["state"] = "placing"
        core.save(st, self.path, self.now_ms())  # before the order: a second press can never place it again
        if p["mode"] == "dry" or st["mode"] == "dry":
            self._audit("dry run passed", p, position=position_id)
            return self._finish(st, p, "done", None, dry=True)
        try:
            reply = (self.place or _place)(position_id, p["stop"])
        except Exception as e:  # noqa: BLE001 - told plainly, never retried by itself
            self._audit("order failed", p, error=str(e)[:300])
            return self._finish(st, p, "failed", str(e)[:200])
        core.count_placed(st, self.now_ms())
        self._audit("placed", p, position=position_id, reply=str(reply)[:500])
        try:
            from bots.tradegenome_sentinel.account import wallets
            row = wallets.find(reads["positions"](p["pair"]), p["pair"], p.get("wallet") or wallets.DEFAULT) or {}
            seen = row.get("stop_loss_trigger")
        except Exception:  # noqa: BLE001
            seen = None
        self._finish(st, p, "done", None, seen=seen)

    def _finish(self, st: dict, p: dict, state: str, why: str | None, dry: bool = False, seen=None) -> None:
        st["proposals"][p["id"]] = {**p, "state": state, "why": why}
        core.save(st, self.path, self.now_ms())
        what = f"{p['side'].upper()} {p['label']} {p['qty']}, SL {p['stop']}"
        if dry:
            text = f"DRY RUN ✅ All checks passed. Would place {what}. Nothing was sent to CoinDCX."
        elif state == "done":
            shown = f"CoinDCX now shows SL {seen}." if seen else "Check the CoinDCX app shows it."
            text = f"✅ SL placed: {what} (the position's own stop, stop market). {shown}"
        else:
            text = f"⛔ NOT placed: {why}. Place your SL in the CoinDCX app now."
            if state == "refused":
                self._audit("refused", p, why=why)
        self._edit(p, proposal_text(p) + "\n\n" + text.split(". ")[0] + ".")
        self.say(text)
