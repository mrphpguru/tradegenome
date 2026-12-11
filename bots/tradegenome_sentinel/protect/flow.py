"""The Telegram side of Place SL (61_PLACE_SL.md), run inside the decisions listener: the proposal message, the PIN
keypad, the checks on a fresh CoinDCX read, the order, and the reply. The digits typed so far live only in memory.

SL + TP with one PIN (owner 25 Nov 2026): the card also shows the rule's target and offers "SL + TP" (both, one PIN),
"SL only" or "Change TP" (1R / 1.5R / 2R / 3R / the rule's target). The SL is placed first, exactly as before; the TP
only after it, on its own checks, so a refused TP never costs the SL and the reply says which was placed."""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.protect import core

NAMES = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "ngfvg": "FVG after CHoCH", "trend200": "EMA200 trendline F1", "asiabo": "Asia box breakout", "newsbr": "News bracket", "asiafvg": "Asia sweep FVG 5M"}


def _reads():
    from bots.tradegenome_sentinel.account import client
    return {"positions": lambda pair: client.positions([pair]), "orders": client.orders, "prices": client.prices}


def _place(position_id: str, stop: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_stop(position_id, stop)


def _place_tp(position_id: str, price: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_target(position_id, price)


def tp_line(p: dict) -> str:
    entry, stop, qty, tp = core._d(p["entry"]), core._d(p["stop"]), core._d(p["qty"]), core._d(p.get("tp"))
    if tp is None:
        return "🎯 No fixed target (the rule trails)" if p.get("trails") else "🎯 No target from the rule"
    gain, risk = abs(tp - entry), abs(entry - stop)
    r = f" · {gain / risk:.1f}R" if risk else ""
    return f"🎯 TP {p['tp']} ({p.get('tp_label') or 'your choice'}) · +{gain} pts ≈ +${gain * qty:.2f}{r}"


def proposal_text(p: dict) -> str:
    risk = abs(core._d(p["entry"]) - core._d(p["stop"]))
    usd = risk * core._d(p["qty"])
    head = f"{'🟢' if p['side'] == 'long' else '🔴'} {'LONG' if p['side'] == 'long' else 'SHORT'} {p['label']} filled"
    lines = [head, f"Entry {p['entry']} · Qty {p['qty']}", "",
             f"🛡 SL {p['stop']} ({NAMES.get(p['engine'], p['engine'])} rule) · −{risk} pts ≈ −${usd:.2f}", tp_line(p), "",
             f"Approve with your PIN by {core.ist(p['expires_ms'])} IST. It acts only on this position."]
    if p["mode"] == "dry":
        lines.insert(0, "DRY RUN: nothing will be sent to CoinDCX")
    return "\n".join(lines)


def offer_keys(p: dict) -> dict:
    pid = p["id"]
    no = [{"text": "Not now", "callback_data": f"slno|{pid}"}]
    if p.get("tp"):
        return {"inline_keyboard": [[{"text": "🛡 SL + 🎯 TP · one PIN", "callback_data": f"slt|{pid}"}],
                                    [{"text": "🛡 SL only", "callback_data": f"sl|{pid}"}, {"text": "🎯 Change TP ▸", "callback_data": f"tpc|{pid}"}],
                                    no]}
    return {"inline_keyboard": [[{"text": f"🛡 Place SL {p['stop']}", "callback_data": f"sl|{pid}"}],
                                [{"text": "🎯 Add a TP ▸", "callback_data": f"tpc|{pid}"}, *no]]}


def tp_options(p: dict) -> list[tuple[str, str]]:
    """1R / 1.5R / 2R / 3R from the real entry (R = entry to the rule's SL) and the rule's target, on the market's tick,
    beyond the entry; the price check comes at the PIN, on a fresh read."""
    from bots.tradegenome_sentinel.protect import close
    entry, stop = core._d(p["entry"]), core._d(p["stop"])
    s = 1 if p["side"] == "long" else -1
    risk = abs(entry - stop)
    cands = [(f"{k:g}R", entry + s * k * risk) for k in close.R_STEPS]
    if p.get("rule_tp"):
        cands.append(("rule target", core._d(p["rule_tp"])))
    out: list[tuple[str, str]] = []
    for label, v in cands:
        q = close._q(p["market"], v)
        if (q - entry) * s > 0 and all(str(q) != x for _, x in out):
            out.append((label, str(q)))
    return out


def tp_keys(p: dict) -> dict:
    rows, row = [], []
    for label, price in tp_options(p):
        row.append({"text": f"{label} → {price}", "callback_data": f"tpv|{p['id']}|{price}"})
        if len(row) == 2:
            rows.append(row)
            row = []
    if row:
        rows.append(row)
    rows.append([{"text": "‹ Back", "callback_data": f"tpb|{p['id']}"}])
    return {"inline_keyboard": rows}


def keypad(pid: str) -> dict:
    d = lambda x: {"text": x, "callback_data": f"pin|{pid}|{x}"}  # noqa: E731
    return {"inline_keyboard": [[d("1"), d("2"), d("3")], [d("4"), d("5"), d("6")], [d("7"), d("8"), d("9")],
                                [{"text": "Cancel", "callback_data": f"slno|{pid}"}, d("0"), {"text": "⌫", "callback_data": f"pin|{pid}|back"}]]}


class Protector:
    def __init__(self, api, token: str, chat: str, path: Path = core.STATE, audit_path: Path = core.AUDIT, reads=None, place=None,
                 alerts_root: Path = store.ROOT, now_ms=core._now_ms, place_tp=None):
        self.api, self.token, self.chat, self.path, self.audit_path = api, token, chat, path, audit_path
        self.reads, self.place, self.alerts_root, self.now_ms, self.place_tp = reads, place, alerts_root, now_ms, place_tp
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
        core.audit(event, self.audit_path, **({k: p.get(k) for k in ("id", "market", "side", "qty", "entry", "stop", "tp", "mode")} if p else {}), **facts)

    # ---- the loop: new proposals ---------------------------------------------------------------------------------------

    def tick(self, views: dict) -> None:
        st = core.load(self.path)
        new = core.propose(st, views, self.now_ms(), self.alerts_root)
        if not new:
            return
        core.save(st, self.path, self.now_ms())  # before sending: a lot is never offered twice
        for p in new:
            out = self.api(self.token, "sendMessage", {"chat_id": self.chat, "text": proposal_text(p), "reply_markup": json.dumps(offer_keys(p))})
            st = core.load(self.path)
            st["proposals"][p["id"]]["message_id"] = ((out or {}).get("result") or {}).get("message_id")
            core.save(st, self.path, self.now_ms())
            self._audit("offered", p, engine=p["engine"], setup=p["setup_key"])

    # ---- Telegram ------------------------------------------------------------------------------------------------------

    def owns(self, data: str) -> bool:
        return data.split("|", 1)[0] in ("sl", "slt", "slno", "pin", "tpc", "tpv", "tpb")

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
        if parts[0] == "tpc" and p["state"] == "offered":
            self._edit(p, proposal_text(p) + "\n\nPick the TP (then your PIN places SL + TP):", tp_keys(p))
            return
        if parts[0] == "tpb" and p["state"] == "offered":
            self._edit(p, proposal_text(p), offer_keys(p))
            return
        if parts[0] == "tpv" and p["state"] == "offered" and len(parts) == 3:
            chosen = dict((price, label) for label, price in tp_options(p))
            if parts[2] not in chosen:
                return
            p["tp"], p["tp_label"] = parts[2], chosen[parts[2]]
            parts = ["slt", p["id"]]
        if parts[0] in ("sl", "slt") and p["state"] == "offered":
            p["state"], p["with_tp"] = "pin", parts[0] == "slt" and bool(p.get("tp"))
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
        what = f"SL {p['stop']} + TP {p['tp']}" if p.get("with_tp") else f"SL {p['stop']}"
        return f"{'DRY RUN · ' if p['mode'] == 'dry' else ''}Enter PIN to place {what} on {p['side'].upper()} {p['label']} {p['qty']}\n{dots}"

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
        tp_why = self._tp_problem(p, positions, orders, prices) if p.get("with_tp") else None
        if p["mode"] == "dry" or st["mode"] == "dry":
            self._audit("dry run passed", p, position=position_id, tp_problem=tp_why)
            return self._finish(st, p, "done", None, dry=True, tp="refused" if tp_why else ("ok" if p.get("with_tp") else None), tp_why=tp_why)
        try:
            reply = (self.place or _place)(position_id, p["stop"])
        except Exception as e:  # noqa: BLE001 - told plainly, never retried by itself
            self._audit("order failed", p, error=str(e)[:300])
            return self._finish(st, p, "failed", str(e)[:200])
        core.count_placed(st, self.now_ms())
        self._audit("placed", p, position=position_id, reply=str(reply)[:500])
        tp = None
        if p.get("with_tp"):
            if tp_why:
                tp = "refused"
                self._audit("tp refused", p, why=tp_why)
            else:
                try:
                    tp_reply = (self.place_tp or _place_tp)(position_id, p["tp"])
                    tp = "ok"
                    self._audit("tp placed", p, position=position_id, reply=str(tp_reply)[:500])
                except Exception as e:  # noqa: BLE001 - the SL stays; the TP failure is told, never retried by itself
                    tp, tp_why = "failed", str(e)[:200]
                    self._audit("tp failed", p, error=str(e)[:300])
        try:
            from bots.tradegenome_sentinel.account import wallets
            row = wallets.find(reads["positions"](p["pair"]), p["pair"], p.get("wallet") or wallets.DEFAULT) or {}
            seen = row.get("stop_loss_trigger")
        except Exception:  # noqa: BLE001
            seen = None
        self._finish(st, p, "done", None, seen=seen, tp=tp, tp_why=tp_why)

    @staticmethod
    def _tp_problem(p: dict, positions: list[dict], orders: list[dict], prices: dict) -> str | None:
        """Why the TP is not sent (the SL still is), on the same fresh read as the SL checks."""
        from bots.tradegenome_sentinel.account import wallets
        from bots.tradegenome_sentinel.protect import close
        from bots.tradegenome_sentinel.protect.orders import TP_TYPES
        row = wallets.find(positions, p["pair"], p.get("wallet") or wallets.DEFAULT) or {}
        if core._d(row.get("take_profit_trigger")):
            return f"the position already has a TP at {row['take_profit_trigger']}"
        tps = [o for o in wallets.orders_of(orders, p["pair"], p.get("wallet") or wallets.DEFAULT) if o.get("order_type") in TP_TYPES]
        if tps:
            return f"a TP order is already open at {tps[0].get('stop_price')}"
        return close.tp_problem(p["side"], core._d(p["tp"]), core._d((prices.get(p["pair"]) or {}).get("last")))

    def _finish(self, st: dict, p: dict, state: str, why: str | None, dry: bool = False, seen=None, tp=None, tp_why=None) -> None:
        st["proposals"][p["id"]] = {**p, "state": state, "why": why}
        core.save(st, self.path, self.now_ms())
        what = f"{p['side'].upper()} {p['label']} {p['qty']}, SL {p['stop']}"
        tp_note = ""
        if tp == "ok":
            what += f" + TP {p['tp']}"
        elif tp in ("refused", "failed"):
            tp_note = f"\n⚠️ TP {p['tp']} NOT placed: {tp_why}. Set it under /trades → 🎯 or in the CoinDCX app."
        if dry:
            text = f"DRY RUN ✅ All checks passed. Would place {what}. Nothing was sent to CoinDCX." + tp_note
        elif state == "done":
            shown = f"CoinDCX now shows SL {seen}." if seen else "Check the CoinDCX app shows it."
            text = f"✅ {'SL + TP' if tp == 'ok' else 'SL'} placed: {what} (the position's own orders). {shown}" + tp_note
        else:
            text = f"⛔ NOT placed: {why}. Place your SL in the CoinDCX app now."
            if state == "refused":
                self._audit("refused", p, why=why)
        self._edit(p, proposal_text(p) + "\n\n" + text.split(". ")[0] + ".")
        self.say(text)
