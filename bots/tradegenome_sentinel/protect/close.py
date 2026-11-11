"""Close, Move SL and Target from Telegram (63_CLOSE_FROM_TELEGRAM.md), run inside the decisions listener.

✖ Close, 🛡 SL and 🎯 Target buttons sit under /trades. A tap reads CoinDCX fresh, the PIN approves, the position is read again,
and only then is the one order sent:
- ✖ Close: the full exit (positions/exit: the position id, nothing else);
- 🛡 SL: the position's own stop loss (create_tpsl). CoinDCX moves the existing SL in place (same order, new trigger;
  tested live 07-11-2026), so there is never a moment without one. Tighten only: never wider, never past the price.
- 🎯 Target: the position's own target (create_tpsl take profit; moved in place too, closer or further), or removing it
  (cancelling only that target order), or "At target, trail instead": the target goes and trail C starts at its level.
Same PIN, same lock and same 3-wrong-PINs rule as Place SL, but its own switch (close_mode), set only on the machine.
"""
from __future__ import annotations

import json
import re
import secrets
from decimal import ROUND_DOWN, ROUND_HALF_UP, Decimal
from pathlib import Path

from bots.tradegenome_sentinel.account import wallets
from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.protect import core

EXPIRE_MS = 2 * 60_000  # on a weak network an old tap must never act later
PIN_RE = re.compile(r"^\d{6}$")
PRICE_RE = re.compile(r"^(?:sl\s*)?(\d{1,5}(?:\.\d+)?)$", re.IGNORECASE)
STEP = {"xau": Decimal("5"), "xag": Decimal("0.2"), "natgas": Decimal("0.02"), "cl": Decimal("0.2"), "btc": Decimal("140"),
        "eth": Decimal("5.5")}  # "tighter" button
TIGHTEN = (Decimal("0.25"), Decimal("0.5"))  # of the gap between the SL and the price
LOCK = Decimal("0.5")  # of the open profit
R_STEPS = (Decimal("1"), Decimal("1.5"), Decimal("2"), Decimal("3"))  # target buttons, from entry
MOVE_TP = Decimal("0.25")  # "further / closer": of the gap between the target and the price
BOOK = Decimal("0.5")  # "book 50% at target"
BACKSTOP_R = Decimal("3")  # the backstop target on CoinDCX while Sentinel waits to book (at least 1R past the target)
MIN_ORDER_INR = Decimal("612")  # CoinDCX refused a smaller order (07-11-2026)


def _reads():
    from bots.tradegenome_sentinel.account import client
    return {"positions": lambda pair: client.positions([pair]), "prices": client.prices, "orders": client.orders,
            "inr": client.inr_rate}


def _exit(position_id: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.exit_position(position_id)


def _stop(position_id: str, stop: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_stop(position_id, stop)


def _target(position_id: str, price: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.place_target(position_id, price)


def _cancel(order: dict, pair: str) -> dict:
    from bots.tradegenome_sentinel.protect import orders
    return orders.cancel_target(order, pair)


def rule_target(market: str, side: str, alerts_root: Path = store.ROOT) -> str | None:
    """The fixed target of an open rule trade on this side (EMA5, EMA buy without trail, FVG), from the alerts state."""
    m = store.MARKETS.get(market)
    st = (store.load_state(m, alerts_root) or {}) if m else {}
    for eng in ("ema5", "emabuy", "trend200"):
        for tr in reversed((st.get(eng) or {}).get("trades") or []):
            if tr.get("status") == "open" and tr.get("side") == side and tr.get("target") and not tr.get("trail"):
                return str(tr["target"])
    for x in reversed((st.get("ngfvg") or {}).get("last") or []):
        if x.get("stage") == "open" and ("long" if x.get("s") == 1 else "short") == side and x.get("target"):
            return str(x["target"])
    return None


def buttons(views: dict, st: dict | None = None) -> list[list[dict]]:
    """✖ Close, 🛡 SL and 🎯 Target per open CoinDCX position, only while Close is switched on."""
    st = core.load() if st is None else st
    if not core.close_active(st):
        return []
    out = []
    for key, m in store.MARKETS.items():
        for w in wallets.WALLETS:  # one row per position: a market can hold one per wallet (65_TWO_WALLETS.md)
            if (views.get(wallets.book(m.pair, w)) or {}).get("lots"):
                out.append([{"text": f"✖ Close {m.label} {wallets.tag(w)}", "callback_data": f"cx|{key}|{w}"},
                            {"text": "🛡 SL", "callback_data": f"cs|{key}|{w}"},
                            {"text": "🎯 Target", "callback_data": f"cg|{key}|{w}"}])
    return out


def _position(rows: list[dict], pair: str, wallet: str | None = None) -> dict | None:
    """The open position of `pair` in `wallet`; without a wallet only when exactly one is open (wallets.find)."""
    return wallets.find(rows, pair, wallet)


def _sl(row: dict) -> Decimal | None:
    v = core._d(row.get("stop_loss_trigger"))
    return v if v else None  # CoinDCX shows 0.0 for "no SL"


def _tp(row: dict) -> Decimal | None:
    v = core._d(row.get("take_profit_trigger"))
    return v if v else None  # CoinDCX shows 0.0 for "no target"


def _q(market: str, v: Decimal) -> Decimal:
    return v.quantize(Decimal(1).scaleb(-store.MARKETS[market].dp), rounding=ROUND_HALF_UP)


def stop_problem(side: str, new: Decimal, current: Decimal | None, last: Decimal | None) -> str | None:
    """Why this SL is refused, or None. Tighten only, never past the price, never far from it."""
    if last is None:
        return "no live price to check the SL against"
    if (side == "long" and new >= last) or (side == "short" and new <= last):
        return f"{new} is past the price {last} (it would close at once: use ✖ Close)"
    if current is not None:
        if new == current:
            return f"the SL is already {current}"
        if (side == "long" and new < current) or (side == "short" and new > current):
            return f"{new} is wider than the SL {current}: only tightening is allowed from the phone"
    if abs(last - new) > last * core.MAX_MOVE:
        return f"{new} is more than {int(core.MAX_MOVE * 100)}% from the price {last}: refused as a likely mistake"
    return None


def choices(c: dict) -> list[tuple[str, Decimal]]:
    """The tap-able SLs: entry (break-even) and one step tighter, each only if allowed now."""
    side, last, cur, entry = c["side"], core._d(c["last"]), core._d(c.get("sl")), core._d(c["entry"])
    out = []
    if entry is not None:
        e = _q(c["market"], entry)
        if not stop_problem(side, e, cur, last):
            out.append((f"→ entry {e}", e))
    if cur is not None:
        t = _q(c["market"], cur + STEP[c["market"]] if side == "long" else cur - STEP[c["market"]])
        if not stop_problem(side, t, cur, last) and all(t != v for _, v in out):
            out.append((f"{STEP[c['market']]} tighter → {t}", t))
    if last is not None:
        if cur is not None:
            for f in TIGHTEN:  # that share of the way from the SL towards the price
                t = _q(c["market"], cur + f * (last - cur))
                if not stop_problem(side, t, cur, last) and all(t != v for _, v in out):
                    out.append((f"Tighten {int(f * 100)}% → {t}", t))
        if entry is not None and ((last - entry) if side == "long" else (entry - last)) > 0:
            t = _q(c["market"], entry + LOCK * (last - entry))  # keeps that share of the open profit if hit
            if not stop_problem(side, t, cur, last) and all(t != v for _, v in out):
                out.append((f"Lock {int(LOCK * 100)}% of profit → {t}", t))
    return out


def head(c: dict) -> list[str]:
    entry, last, qty = core._d(c["entry"]), core._d(c["last"]), core._d(c["qty"])
    lines = [f"{c['side'].upper()} {c['label']} {c['qty']} · Entry {entry}"]
    if entry is not None and last is not None:
        pts = (last - entry) if c["side"] == "long" else (entry - last)
        lines.append(f"Now ≈ {last} · {'🟢' if pts >= 0 else '🔴'} {pts:+} pts ≈ {pts * qty:+.2f} USDT before fees")
    return lines


def offer_text(c: dict) -> str:
    if c["kind"] == "close":
        lines = [f"✖ CLOSE {c['side'].upper()} {c['label']} {c['qty']} at market", *head(c)[1:],
                 "The whole position closes. In a fast move the fill can be worse than the price above."]
    elif c["kind"] == "tp":
        lines = ["🎯 TARGET", *head(c), f"SL now: {c.get('sl') or 'none'} · Target now: {c.get('tp') or 'none'}"]
        act = c.get("action")
        if c["state"] == "choose" and c.get("book_menu"):
            from bots.tradegenome_sentinel.trail import styles
            lines += [f"💰 BOOK 50% + TRAIL · trail chosen: {styles.NAMES[c.get('book_style', 'candle')]}",
                      "Tap a trail (✅ = chosen), then the level where half is booked:",
                      "1. At that level Sentinel closes half at market (that half's profit is locked).",
                      "2. The SL of the other half moves to entry: it can no longer lose (before fees).",
                      f"3. {styles.NAMES[c.get('book_style', 'candle')]} then follows that half until it is hit.",
                      "Until then your CoinDCX target sits at a far backstop (3R) in case Sentinel is down."]
        elif c["state"] == "choose":
            lines.append("Tap a target, or send the price as a message. Closer or further are both fine.")
        elif act == "set":
            lines.append(f"New target: {c['target']} (take profit market, it closes only this position)")
        elif act == "remove":
            lines.append(f"Remove the target {c.get('tp')}. The SL stays.")
        elif act == "trail":
            lines.append(f"Remove the target {c.get('tp')}. When the price reaches it, the SL goes to entry and the 15M "
                         "candle trail (C) takes over. If Sentinel stops, the SL stays where it last was.")
        elif act == "book":
            from bots.tradegenome_sentinel.trail import styles
            lines.append(f"💰 At {c.get('at')}: Sentinel books {c['part']} ({int(BOOK * 100)}%) at market, moves the SL of the rest to "
                         f"entry and trails it ({styles.NAMES[c['trail']]}).")
            lines.append(f"Your target on CoinDCX moves to {c['backstop']} ({c['backstop_r']}R) as a backstop, in case Sentinel is "
                         "down at the target; it is removed after the booking.")
    else:
        lines = ["🛡 MOVE SL", *head(c), f"SL now: {c.get('sl') or 'none'}"]
        if c.get("trail_menu"):
            lines.append("📈 Pick a trail. Sentinel then moves the SL on CoinDCX itself, only tighter, on closed candles. "
                         "If Sentinel stops, the SL stays where it last was.")
        elif c["state"] == "choose":
            lines.append("Tap a new SL, or send the price as a message. Tighten only."
                         + ("" if trail_ok(c) else " (A trail needs an SL on the loss side first.)"))
        elif c.get("trail"):
            from bots.tradegenome_sentinel.trail import styles
            lines.append(f"📈 Trail: {styles.NAMES[c['trail']]} from SL {c.get('sl')}")
        else:
            lines.append(f"New SL: {c['stop']} (stop market, it closes only this position)")
    if c["state"] == "pin":
        lines.append(f"Enter your PIN by {core.ist(c['expires_ms'])} IST, or send the 6 digits as one message (I delete it).")
    if c["mode"] == "dry":
        lines.insert(0, "DRY RUN: nothing will be sent to CoinDCX")
    return "\n".join(lines)


def keypad(cid: str) -> dict:
    d = lambda x: {"text": x, "callback_data": f"cxp|{cid}|{x}"}  # noqa: E731
    return {"inline_keyboard": [[d("1"), d("2"), d("3")], [d("4"), d("5"), d("6")], [d("7"), d("8"), d("9")],
                                [{"text": "Cancel", "callback_data": f"cxno|{cid}"}, d("0"), {"text": "⌫", "callback_data": f"cxp|{cid}|back"}]]}


def choice_keys(c: dict) -> dict:
    rows = [[{"text": label, "callback_data": f"cxs|{c['id']}|{v}"}] for label, v in choices(c)]
    if trail_ok(c):
        rows.append([{"text": "📈 Trail (Sentinel moves it)", "callback_data": f"cxt|{c['id']}|menu"}])
    return {"inline_keyboard": [*rows, [{"text": "Cancel", "callback_data": f"cxno|{c['id']}"}]]}


def tp_problem(side: str, new: Decimal, last: Decimal | None) -> str | None:
    """Why this target is refused, or None. Closer or further are both fine; never at or past the price, never far."""
    if last is None:
        return "no live price to check the target against"
    if (side == "long" and new <= last) or (side == "short" and new >= last):
        return f"{new} is at or past the price {last} (it would close at once: use ✖ Close)"
    if abs(new - last) > last * core.MAX_MOVE:
        return f"{new} is more than {int(core.MAX_MOVE * 100)}% from the price {last}: refused as a likely mistake"
    return None


def tp_choices(c: dict) -> list[tuple[str, Decimal]]:
    """1R / 1.5R / 2R / 3R from entry (R = entry to SL), the rule's target, and 25% further / closer."""
    side, last, tp, entry = c["side"], core._d(c["last"]), core._d(c.get("tp")), core._d(c["entry"])
    s = 1 if side == "long" else -1
    cands: list[tuple[str, Decimal]] = []
    if trail_ok(c):
        risk = abs(entry - core._d(c["sl"]))
        for k in R_STEPS:
            cands.append((f"{k:g}R", entry + s * k * risk))
    if c.get("rule_target"):
        cands.append(("Rule target", core._d(c["rule_target"])))
    if tp is not None and last is not None:
        gap = abs(tp - last)
        cands.append(("25% further", tp + s * MOVE_TP * gap))
        cands.append(("25% closer", tp - s * MOVE_TP * gap))
    out = []
    for label, v in cands:
        if v is None:
            continue
        q = _q(c["market"], v)
        if q != tp and not tp_problem(side, q, last) and all(q != x for _, x in out):
            out.append((f"{label} → {q}", q))
    return out


def book_levels(c: dict) -> list[tuple[str, Decimal]]:
    """Where half can be booked: 1R / 1.5R / 2R / 3R, the rule's target, and the current target."""
    side, last, entry = c["side"], core._d(c["last"]), core._d(c["entry"])
    s = 1 if side == "long" else -1
    risk = abs(entry - core._d(c["sl"]))
    cands = [(f"{k:g}R", entry + s * k * risk) for k in R_STEPS]
    if c.get("rule_target"):
        cands.append(("rule target", core._d(c["rule_target"])))
    if c.get("tp"):
        cands.append(("your target", core._d(c["tp"])))
    out = []
    for label, v in cands:
        q = _q(c["market"], v)
        if not tp_problem(side, q, last) and all(q != x for _, x in out):
            out.append((f"💰 at {q} ({label})", q))
    return out


BOOK_STYLE_SHORT = {"candle": "C · 15M candle", "rsteps": "B · R-steps"}


def book_keys(c: dict) -> dict:
    """Two side-by-side trail buttons (✅ on the chosen one), then one button per level, each saying which trail follows."""
    cur = c.get("book_style", "candle")
    pick = [{"text": ("✅ " if s == cur else "") + f"Trail {BOOK_STYLE_SHORT[s]}", "callback_data": f"cxs|{c['id']}|bks_{s}"}
            for s in ("candle", "rsteps")]
    rows = [pick] + [[{"text": f"{label} · then trail {cur == 'candle' and 'C' or 'B'}", "callback_data": f"cxs|{c['id']}|bk_{v}"}]
                     for label, v in book_levels(c)]
    return {"inline_keyboard": [*rows, [{"text": "Cancel", "callback_data": f"cxno|{c['id']}"}]]}


def tp_keys(c: dict) -> dict:
    rows = [[{"text": label, "callback_data": f"cxs|{c['id']}|{v}"}] for label, v in tp_choices(c)]
    if trail_ok(c):
        rows.append([{"text": "💰 Book 50% at a level + trail the rest", "callback_data": f"cxs|{c['id']}|bookmenu"}])
    if c.get("tp"):
        rows.append([{"text": f"🗑 Remove target {c['tp']}", "callback_data": f"cxs|{c['id']}|remove"}])
        if trail_ok(c):
            rows.append([{"text": "📈 At target, trail instead", "callback_data": f"cxs|{c['id']}|trail"}])
    return {"inline_keyboard": [*rows, [{"text": "Cancel", "callback_data": f"cxno|{c['id']}"}]]}


def trail_ok(c: dict) -> bool:
    """A trail needs an SL on the loss side of the entry: that distance is its 1R."""
    sl, entry = core._d(c.get("sl")), core._d(c["entry"])
    return sl is not None and entry is not None and (sl < entry if c["side"] == "long" else sl > entry)


def trail_keys(c: dict) -> dict:
    from bots.tradegenome_sentinel.trail import styles
    rows = [[{"text": styles.NAMES[s] + (" (EMA buy's own)" if s == "rule" else ""), "callback_data": f"cxt|{c['id']}|{s}"}]
            for s in styles.STYLES if s != "rule" or c.get("rule_key")]
    return {"inline_keyboard": [*rows, [{"text": "Cancel", "callback_data": f"cxno|{c['id']}"}]]}


class Closer:
    def __init__(self, api, token: str, chat: str, path: Path = core.STATE, audit_path: Path = core.AUDIT, reads=None, exit_=None,
                 now_ms=core._now_ms, stop_=None, trail_requests: Path | None = None, target_=None, cancel_=None):
        self.api, self.token, self.chat, self.path, self.audit_path = api, token, chat, path, audit_path
        if trail_requests is None:
            from bots.tradegenome_sentinel.trail import live as trail_live
            trail_requests = trail_live.REQUESTS
        self.trail_requests = trail_requests
        self.rule_key = None  # tests set a fake; None = the EMA buy trade from the alerts state
        self.rule_target = None  # tests set a fake; None = the open rule trade's target from the alerts state
        self.target, self.cancel = target_, cancel_
        self.reads, self.exit, self.stop, self.now_ms = reads, exit_, stop_, now_ms
        self.typed: dict[str, str] = {}

    def _call(self, method: str, **params):
        if isinstance(params.get("reply_markup"), dict):
            params["reply_markup"] = json.dumps(params["reply_markup"])
        return self.api(self.token, method, {"chat_id": self.chat, **params} if method != "answerCallbackQuery" else params)

    def say(self, text: str) -> None:
        self._call("sendMessage", text=text, disable_web_page_preview="true")

    def _edit(self, c: dict, text: str, markup: dict | None = None) -> None:
        if not c.get("message_id"):
            return
        params = {"message_id": str(c["message_id"]), "text": text}
        if markup:
            params["reply_markup"] = markup
        try:
            self._call("editMessageText", **params)
        except Exception:  # noqa: BLE001 - "message is not modified": the reply message still goes out
            pass

    def _audit(self, event: str, c: dict | None = None, **facts) -> None:
        keep = ("id", "kind", "market", "side", "qty", "entry", "last", "sl", "stop", "tp", "target", "action", "mode")
        prefix = {"close": "close ", "sl": "move sl ", "tp": "target "}.get((c or {}).get("kind", "close"), "close ")
        core.audit(prefix + event, self.audit_path,
                   **({k: c.get(k) for k in keep if k in c} if c else {}), **facts)

    def owns(self, data: str) -> bool:
        return data.split("|", 1)[0] in ("cx", "cs", "cg", "cxs", "cxt", "cxp", "cxno", "trs")

    def waiting(self, state: str) -> dict | None:
        st = core.load(self.path)
        now = self.now_ms()
        live = [c for c in st["closes"].values() if c["state"] == state and now <= c["expires_ms"]]
        return max(live, key=lambda c: c["at_ms"]) if live else None

    # ---- Telegram ------------------------------------------------------------------------------------------------------

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"]})
        parts = str(cb.get("data")).split("|")
        if parts[0] == "trs" and len(parts) == 2:
            from bots.tradegenome_sentinel.trail import live as trail_live
            trail_live.request("stop", self.trail_requests, id=parts[1])
            self.say("⏹ Stopping the trail. The SL on CoinDCX stays where it is.")
            return
        if parts[0] in ("cx", "cs", "cg") and len(parts) in (2, 3):  # a button from before 09-11-2026 has no wallet: INR
            return self.start(parts[1], {"cx": "close", "cs": "sl", "cg": "tp"}[parts[0]], parts[2] if len(parts) == 3 else wallets.DEFAULT)
        st = core.load(self.path)
        c = st["closes"].get(parts[1]) if len(parts) > 1 else None
        if not c or c["state"] not in ("pin", "choose"):
            return
        if parts[0] == "cxno":
            self.typed.pop(c["id"], None)
            return self._finish(st, c, "dismissed", "you pressed Cancel")
        if parts[0] == "cxs" and c["state"] == "choose" and len(parts) == 3:
            return self.choose(c["id"], parts[2])
        if parts[0] == "cxt" and c["state"] == "choose" and len(parts) == 3 and trail_ok(c):
            return self.pick_trail(st, c, parts[2])
        if parts[0] == "cxp" and c["state"] == "pin" and len(parts) == 3:
            typed = self.typed.get(c["id"], "")
            typed = typed[:-1] if parts[2] == "back" else (typed + parts[2])[:core.PIN_LEN]
            self.typed[c["id"]] = typed
            if len(typed) < core.PIN_LEN:
                self._edit(c, self._pin_text(c, typed), keypad(c["id"]))
                return
            self.typed.pop(c["id"], None)
            self.submit(c["id"], typed)

    def typed_text(self, msg: dict) -> bool:
        """A message for a waiting offer: 6 digits = the PIN (deleted at once), a price = the new SL. False = not for us."""
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return False
        text = (msg.get("text") or "").strip()
        if PIN_RE.match(text):
            c = self.waiting("pin")
            if not c:
                return False
            try:
                self._call("deleteMessage", message_id=str(msg["message_id"]))
            except Exception:  # noqa: BLE001 - told below; the PIN is still checked once
                self.say("I could not delete your PIN message. Delete it yourself.")
            self.typed.pop(c["id"], None)
            self.submit(c["id"], text)
            return True
        m = PRICE_RE.match(text)
        if m:
            c = self.waiting("choose")
            if not c:
                return False
            self.choose(c["id"], m.group(1))
            return True
        return False

    typed_pin = typed_text

    def _pin_text(self, c: dict, typed: str) -> str:
        return offer_text(c) + "\n" + "●" * len(typed) + "○" * (core.PIN_LEN - len(typed))

    # ---- the steps -----------------------------------------------------------------------------------------------------

    def start(self, market: str, kind: str = "close", wallet: str = wallets.DEFAULT) -> None:
        st = core.load(self.path)
        m = store.MARKETS.get(market)
        if m is None:
            return
        if not core.close_active(st):
            return self.say("Close and Move SL from Telegram are OFF. Use the CoinDCX app.")
        if not st.get("pin"):
            return self.say("No PIN is set on the home machine. Use the CoinDCX app.")
        reads = self.reads or _reads()
        try:
            wallet = str(wallet).upper()
            if wallet not in wallets.WALLETS:
                return
            row, prices = _position(reads["positions"](m.pair), m.pair, wallet), reads["prices"]()
        except Exception as e:  # noqa: BLE001
            return self.say(f"CoinDCX could not be read ({type(e).__name__}). Nothing done. Use the CoinDCX app.")
        if row is None:
            return self.say(f"No open {m.label} position in the {wallet} wallet on CoinDCX.")
        size = core._d(row["active_pos"])
        now = self.now_ms()
        for old in st["closes"].values():  # one waiting offer at a time: a new one replaces an older one
            if old["state"] in ("pin", "choose"):
                old["state"], old["why"] = "replaced", "a newer one was started"
        cid = "c" + secrets.token_hex(4)
        sl = _sl(row)
        c = {"id": cid, "kind": kind, "market": market, "pair": m.pair, "wallet": wallet, "label": f"{m.label} {wallets.tag(wallet)}",
             "side": "long" if size > 0 else "short",
             "qty": str(abs(size)), "entry": str(row.get("avg_price")), "last": str((prices.get(m.pair) or {}).get("last") or ""),
             "sl": str(sl) if sl is not None else None, "at_ms": now, "expires_ms": now + EXPIRE_MS,
             "state": "pin" if kind == "close" else "choose", "mode": st["close_mode"]}
        tp = _tp(row)
        c["tp"] = str(tp) if tp is not None else None
        if kind == "tp":
            c["rule_target"] = (self.rule_target or rule_target)(market, c["side"])
        if kind == "sl" and market == "xau":
            from bots.tradegenome_sentinel.trail import live as trail_live
            c["rule_key"] = (self.rule_key or trail_live.rule_key)(market, c["side"])
        st["closes"][cid] = c
        core.save(st, self.path, now)  # before sending: the offer exists before any digit can arrive
        if kind == "close":
            out = self._call("sendMessage", text=self._pin_text(c, ""), reply_markup=keypad(cid))
            self.typed[cid] = ""
        else:
            out = self._call("sendMessage", text=offer_text(c), reply_markup=tp_keys(c) if kind == "tp" else choice_keys(c))
        st = core.load(self.path)
        st["closes"][cid]["message_id"] = ((out or {}).get("result") or {}).get("message_id")
        core.save(st, self.path, self.now_ms())
        self._audit("offered", c)

    def choose(self, cid: str, price: str) -> None:
        """The new SL picked (button or typed): checked now against the read at the tap, then the PIN."""
        st = core.load(self.path)
        c = st["closes"].get(cid)
        if not c or c["state"] != "choose":
            return
        if self.now_ms() > c["expires_ms"]:
            return self._finish(st, c, "refused", "the 2 minutes are over")
        if c["kind"] == "tp":
            return self.choose_tp(st, c, price)
        new = core._d(price)
        if new is None or new <= 0:
            return self.say(f"{price} is not a price. Send it like 4095.5, or tap a button.")
        new = _q(c["market"], new)
        why = stop_problem(c["side"], new, core._d(c.get("sl")), core._d(c["last"]))
        if why:
            self.say(f"Not that SL: {why}. Send another price, tap a button, or Cancel.")
            return
        c["stop"], c["state"] = str(new), "pin"
        core.save(st, self.path, self.now_ms())
        self.typed[cid] = ""
        self._edit(c, self._pin_text(c, ""), keypad(cid))
        if not c.get("message_id"):
            self._call("sendMessage", text=self._pin_text(c, ""), reply_markup=keypad(cid))

    def choose_tp(self, st: dict, c: dict, price: str) -> None:
        if price in ("bookmenu", "bks_candle", "bks_rsteps"):
            if not trail_ok(c):
                return
            c["book_menu"] = True
            if price.startswith("bks_"):
                c["book_style"] = price[4:]
            core.save(st, self.path, self.now_ms())
            self._edit(c, offer_text(c), book_keys(c))
            return
        if price.startswith("bk_"):
            level = core._d(price[3:])
            if level is None or not trail_ok(c):
                return
            why = tp_problem(c["side"], _q(c["market"], level), core._d(c["last"])) or self.book_plan(c, c.get("book_style", "candle"), level)
            if why:
                self.say(f"Not possible: {why}.")
                return
        elif price in ("remove", "trail"):
            if not c.get("tp") or (price == "trail" and not trail_ok(c)):
                return
            c["action"] = price
            c["at"] = c["tp"]
        else:
            new = core._d(price)
            if new is None or new <= 0:
                return self.say(f"{price} is not a price. Send it like 4040.5, or tap a button.")
            new = _q(c["market"], new)
            why = tp_problem(c["side"], new, core._d(c["last"]))
            if not why and core._d(c.get("tp")) == new:
                why = f"the target is already {new}"
            if why:
                self.say(f"Not that target: {why}. Send another price, tap a button, or Cancel.")
                return
            c["action"], c["target"] = "set", str(new)
        c["state"] = "pin"
        core.save(st, self.path, self.now_ms())
        self.typed[c["id"]] = ""
        self._edit(c, self._pin_text(c, ""), keypad(c["id"]))
        if not c.get("message_id"):
            self._call("sendMessage", text=self._pin_text(c, ""), reply_markup=keypad(c["id"]))

    def book_plan(self, c: dict, style: str, level: Decimal) -> str | None:
        """Fills the booking plan (part, backstop) or says why not: half must reach CoinDCX's minimum order."""
        entry, sl, tp, qty = core._d(c["entry"]), core._d(c["sl"]), _q(c["market"], level), core._d(c["qty"])
        s = 1 if c["side"] == "long" else -1
        step = Decimal(1).scaleb(min(0, qty.normalize().as_tuple().exponent))
        part = (qty * BOOK).quantize(step, rounding=ROUND_DOWN)
        try:
            rate = core._d((self.reads or _reads())["inr"]())
        except Exception:  # noqa: BLE001
            return "the CoinDCX INR rate could not be read"
        if part <= 0 or rate is None or part * tp * rate < MIN_ORDER_INR:
            return f"{BOOK * 100:.0f}% of {qty} is {part}, below CoinDCX's {MIN_ORDER_INR} INR minimum order"
        risk = abs(entry - sl)
        back_r = max(BACKSTOP_R, abs(tp - entry) / risk + 1)
        backstop = _q(c["market"], entry + s * back_r * risk)
        if tp_problem(c["side"], backstop, core._d(c["last"])):
            return f"the backstop {backstop} ({back_r:.1f}R) would be too far from the price"
        c.update(action="book", trail=style, at=str(tp), part=str(part), backstop=str(backstop),
                 backstop_r=f"{back_r:.1f}".rstrip("0").rstrip("."))
        c.pop("book_menu", None)
        return None

    def pick_trail(self, st: dict, c: dict, choice: str) -> None:
        from bots.tradegenome_sentinel.trail import styles
        if self.now_ms() > c["expires_ms"]:
            return self._finish(st, c, "refused", "the 2 minutes are over")
        if choice == "menu":
            c["trail_menu"] = True
            core.save(st, self.path, self.now_ms())
            self._edit(c, offer_text(c), trail_keys(c))
            return
        if choice not in styles.STYLES or (choice == "rule" and not c.get("rule_key")):
            return
        c.pop("trail_menu", None)
        c["trail"], c["state"] = choice, "pin"
        core.save(st, self.path, self.now_ms())
        self.typed[c["id"]] = ""
        self._edit(c, self._pin_text(c, ""), keypad(c["id"]))

    def check(self, st: dict, c: dict, rows: list[dict], prices: dict | None = None) -> tuple[str | None, str | None]:
        if not core.close_active(st):
            return "Close and Move SL from Telegram are off", None
        if c.get("state") != "pin":
            return "this was already handled", None
        if self.now_ms() > c["expires_ms"]:
            return "the 2 minutes to approve it are over", None
        row = _position(rows, c["pair"], c.get("wallet") or wallets.DEFAULT)
        if row is None:
            return "the position is already closed", None
        size = core._d(row["active_pos"])
        if (size > 0) != (c["side"] == "long"):
            return "the position is now on the other side", None
        if abs(size) != core._d(c["qty"]):
            return f"the position is now {abs(size)}, not {c['qty']}: start again from /trades", None
        if c["kind"] == "sl":
            last = core._d(((prices or {}).get(c["pair"]) or {}).get("last"))
            now_sl = _sl(row)
            if now_sl != core._d(c.get("sl")):
                return f"the SL changed to {now_sl or 'none'} since you tapped: start again from /trades", None
            why = None if c.get("trail") else stop_problem(c["side"], core._d(c["stop"]), now_sl, last)
            if why:
                return why, None
        if c["kind"] == "tp":
            now_tp = _tp(row)
            if now_tp != core._d(c.get("tp")):
                return f"the target changed to {now_tp or 'none'} since you tapped: start again from /trades", None
            if c.get("action") in ("set", "book"):
                level = c["target"] if c.get("action") == "set" else c["at"]
                why = tp_problem(c["side"], core._d(level), core._d(((prices or {}).get(c["pair"]) or {}).get("last")))
                if why:
                    return why, None
            if c.get("action") in ("trail", "book") and (_sl(row) != core._d(c.get("sl")) or not trail_ok(c)):
                return f"the SL changed to {_sl(row) or 'none'} since you tapped: start again from /trades", None
        if not row.get("id"):
            return "CoinDCX gave no position id", None
        return None, str(row["id"])

    def submit(self, cid: str, pin: str) -> None:
        st = core.load(self.path)
        c = st["closes"].get(cid)
        if not c or c["state"] != "pin":
            return
        if not core.pin_ok(st, pin):
            locked = core.wrong_pin(st)
            core.save(st, self.path, self.now_ms())
            self._audit("wrong pin", c, wrong=st["wrong"])
            if locked:
                self._finish(st, c, "refused", "wrong PIN 3 times")
                self.say("🔒 Wrong PIN 3 times. Close, Move SL and Place SL are OFF and locked. Unlock on the home machine. "
                         "Use the CoinDCX app.")
                return
            self.typed[cid] = ""
            self._edit(c, f"Wrong PIN ({st['wrong']} of {core.MAX_WRONG}).\n" + self._pin_text(c, ""), keypad(cid))
            return
        st["wrong"] = 0
        reads = self.reads or _reads()
        try:
            rows = reads["positions"](c["pair"])
            prices = reads["prices"]() if c["kind"] in ("sl", "tp") else None
            tp_order = None
            if c["kind"] == "tp" and c.get("action") in ("remove", "trail"):
                from bots.tradegenome_sentinel.protect import orders as order_kinds
                tp_order = next((o for o in wallets.orders_of(reads["orders"](), c["pair"], c.get("wallet") or wallets.DEFAULT)
                                 if o.get("status") == "untriggered"
                                 and o.get("order_type") in order_kinds.TP_TYPES), None)
        except Exception as e:  # noqa: BLE001 - any failed read means nothing is sent
            return self._finish(st, c, "refused", f"CoinDCX could not be read ({type(e).__name__})")
        why, position_id = self.check(st, c, rows, prices)
        if not why and c["kind"] == "tp" and c.get("action") in ("remove", "trail") and tp_order is None:
            why = "CoinDCX shows no target order to remove"
        if why:
            return self._finish(st, c, "refused", why)
        c["state"] = "sending"
        core.save(st, self.path, self.now_ms())  # before the order: a second PIN or tap can never send it again
        if c.get("trail") and c["kind"] == "sl":
            from bots.tradegenome_sentinel.trail import live as trail_live
            tid = trail_live.new_id()
            trail_live.request("arm", self.trail_requests, id=tid, market=c["market"], pair=c["pair"], wallet=c.get("wallet") or wallets.DEFAULT,
                               label=c["label"],
                               side=c["side"], qty=c["qty"], entry=c["entry"], sl=str(core._d(c["sl"])), style=c["trail"],
                               rule_key=c.get("rule_key"), position=position_id)
            self._audit("trail armed", c, position=position_id, trail=c["trail"], trail_id=tid)
            return self._finish(st, c, "done", None, seen="armed")
        dry = c["mode"] == "dry" or st["close_mode"] == "dry"
        if c["kind"] == "tp":
            return self.submit_tp(st, c, position_id, tp_order, reads, dry)
        if dry:
            self._audit("dry run passed", c, position=position_id)
            return self._finish(st, c, "done", None, dry=True)
        try:
            if c["kind"] == "close":
                reply = (self.exit or _exit)(position_id)
            else:
                reply = (self.stop or _stop)(position_id, c["stop"])
        except Exception as e:  # noqa: BLE001 - told plainly, never retried by itself
            self._audit("order failed", c, error=str(e)[:300])
            return self._finish(st, c, "failed", str(e)[:200])
        self._audit("sent", c, position=position_id, reply=str(reply)[:500])
        try:
            left = _position(reads["positions"](c["pair"]), c["pair"], c.get("wallet") or wallets.DEFAULT)
            if c["kind"] == "close":
                seen = "closed" if left is None else f"still {abs(core._d(left['active_pos']))} open"
            else:
                seen = "closed" if left is None else str(_sl(left) or "none")
        except Exception:  # noqa: BLE001
            seen = None
        self._finish(st, c, "done", None, seen=seen)

    def submit_tp(self, st: dict, c: dict, position_id: str, tp_order: dict | None, reads: dict, dry: bool) -> None:
        act = c["action"]
        if dry:
            self._audit("dry run passed", c, position=position_id)
            if act in ("trail", "book"):
                self._arm_target_trail(c, position_id)
            return self._finish(st, c, "done", None, dry=True)
        if act == "book":
            try:
                reply = (self.target or _target)(position_id, c["backstop"])
            except Exception as e:  # noqa: BLE001
                self._audit("order failed", c, error=str(e)[:300])
                return self._finish(st, c, "failed", f"the backstop target could not be set ({str(e)[:150]}), so nothing was armed")
            try:
                left = _position(reads["positions"](c["pair"]), c["pair"], c.get("wallet") or wallets.DEFAULT)
                seen = "closed" if left is None else str(_tp(left) or "none")
            except Exception:  # noqa: BLE001
                seen = None
            if seen is None or seen == "closed" or core._d(seen) != core._d(c["backstop"]):
                return self._finish(st, c, "failed", f"the target shows {seen or 'unknown'} instead of the backstop "
                                    f"{c['backstop']}, so nothing was armed")
            self._audit("sent", c, position=position_id, reply=str(reply)[:500])
            self._arm_target_trail(c, position_id)
            return self._finish(st, c, "done", None, seen=seen)
        try:
            if act == "set":
                reply = (self.target or _target)(position_id, c["target"])
            else:
                reply = (self.cancel or _cancel)(tp_order, c["pair"])
        except Exception as e:  # noqa: BLE001 - told plainly, never retried by itself
            self._audit("order failed", c, error=str(e)[:300])
            return self._finish(st, c, "failed", str(e)[:200])
        self._audit("sent", c, position=position_id, reply=str(reply)[:500])
        try:
            left = _position(reads["positions"](c["pair"]), c["pair"], c.get("wallet") or wallets.DEFAULT)
            seen = "closed" if left is None else str(_tp(left) or "none")
        except Exception:  # noqa: BLE001
            seen = None
        if act == "trail":
            if seen != "none":
                return self._finish(st, c, "failed", f"the target still shows {seen or 'unknown'}, so no trail was armed")
            self._arm_target_trail(c, position_id)
        self._finish(st, c, "done", None, seen=seen)

    def _arm_target_trail(self, c: dict, position_id: str) -> None:
        from bots.tradegenome_sentinel.trail import live as trail_live
        entry, sl, tp = core._d(c["entry"]), core._d(c["sl"]), core._d(c["at"])
        start_r = float(abs(tp - entry) / abs(entry - sl))
        tid = trail_live.new_id()
        book = {"at": c["at"], "frac": str(BOOK), "backstop": c["backstop"]} if c["action"] == "book" else None
        trail_live.request("arm", self.trail_requests, id=tid, market=c["market"], pair=c["pair"], wallet=c.get("wallet") or wallets.DEFAULT,
                               label=c["label"],
                           side=c["side"], qty=c["qty"], entry=c["entry"], sl=str(sl), style=c.get("trail") or "candle",
                           rule_key=None, position=position_id, start_r=round(start_r, 4), start_at=c["at"], book=book)
        self._audit("trail armed at target", c, position=position_id, trail_id=tid, start_r=round(start_r, 4))

    def _result(self, c: dict, state: str, why: str | None, dry: bool, seen: str | None) -> str:
        what = f"{c['side'].upper()} {c['label']} {c['qty']}"
        if c["kind"] == "tp":
            return self._result_tp(c, what, state, why, dry, seen)
        if c["kind"] == "close":
            if dry:
                return f"DRY RUN ✅ All checks passed. Would close {what} at market. Nothing was sent to CoinDCX."
            if state == "done" and seen == "closed":
                return f"✅ Closed {what}. CoinDCX now shows no {c['label']} position. /trades for the fill."
            if state == "done":
                return (f"⚠ CoinDCX accepted the exit of {what}, but the position shows {seen}. Check the CoinDCX app." if seen
                        else f"⚠ CoinDCX accepted the exit of {what}, but I could not read it back. Check the CoinDCX app or /trades.")
            if state == "dismissed":
                return f"Not closed: {why}. {what} is still open."
            return f"⛔ NOT closed: {why}. {what} may still be open: close in the CoinDCX app if you need to."
        if c.get("trail") and c["kind"] == "sl":
            from bots.tradegenome_sentinel.trail import styles
            if state == "done":
                return (f"📈 Trail armed: {what}, {styles.NAMES[c['trail']]}, from SL {c.get('sl')}. The trail card follows"
                        + (" (DRY RUN: it only says what it would move)." if c["mode"] == "dry" else "."))
            if state == "dismissed":
                return f"Trail not armed: {why}."
            return f"⛔ Trail NOT armed: {why}. The SL stays {c.get('sl') or 'none'}."
        stop = c.get("stop")
        if dry:
            return f"DRY RUN ✅ All checks passed. Would move the SL of {what} to {stop}. Nothing was sent to CoinDCX."
        if state == "done" and seen is not None and seen != "closed" and core._d(seen) == core._d(stop):
            return f"✅ SL moved: {what}, SL now {seen} on CoinDCX."
        if state == "done" and seen == "closed":
            return f"⚠ CoinDCX accepted SL {stop}, but the position now shows closed (it may have hit). /trades."
        if state == "done":
            return (f"⚠ CoinDCX accepted SL {stop}, but the position shows SL {seen}. Check the CoinDCX app." if seen
                    else f"⚠ CoinDCX accepted SL {stop}, but I could not read it back. Check the CoinDCX app or /trades.")
        keep = f"The SL stays {c.get('sl') or 'none'}."
        if state == "dismissed":
            return f"SL not moved: {why}. {keep}"
        return f"⛔ SL NOT moved: {why}. {keep} Use the CoinDCX app if you need to."

    def _result_tp(self, c: dict, what: str, state: str, why: str | None, dry: bool, seen: str | None) -> str:
        act = c.get("action")
        doing = {"set": f"set the target of {what} to {c.get('target')}", "remove": f"remove the target {c.get('tp')} of {what}",
                 "book": f"set the target of {what} to the backstop {c.get('backstop')} and book {c.get('part')} at {c.get('at')}",
                 "trail": f"remove the target {c.get('tp')} of {what} and trail from it"}.get(act, "change the target")
        if dry:
            return (f"DRY RUN ✅ All checks passed. Would {doing}. Nothing was sent to CoinDCX."
                    + (" The trail card follows (dry run)." if act in ("trail", "book") else ""))
        if state == "done" and seen == "closed":
            return f"⚠ CoinDCX accepted it, but the position now shows closed (it may have hit). /trades."
        if state == "done" and act == "set" and seen is not None and core._d(seen) == core._d(c.get("target")):
            return f"✅ Target set: {what}, target now {seen} on CoinDCX. The SL is unchanged."
        if state == "done" and act == "remove" and seen == "none":
            return f"✅ Target removed: {what} has no target now. The SL is unchanged."
        if state == "done" and act == "book":
            return (f"✅ 💰 Armed: at {c.get('at')} Sentinel books {c.get('part')}, moves the SL of the rest to entry and trails it. "
                    f"Backstop target {c.get('backstop')} is on CoinDCX until then. The trail card follows.")
        if state == "done" and act == "trail":
            return (f"✅ Target {c.get('tp')} removed. 📈 The trail starts when the price reaches it: SL to entry, then the "
                    "15M candle trail. The trail card follows.")
        if state == "done":
            return (f"⚠ CoinDCX accepted it, but the target shows {seen}. Check the CoinDCX app." if seen
                    else "⚠ CoinDCX accepted it, but I could not read it back. Check the CoinDCX app or /trades.")
        keep = f"The target stays {c.get('tp') or 'none'}."
        if state == "dismissed":
            return f"Target not changed: {why}. {keep}"
        return f"⛔ Target NOT changed: {why}. {keep}"

    def _finish(self, st: dict, c: dict, state: str, why: str | None, dry: bool = False, seen: str | None = None) -> None:
        st["closes"][c["id"]] = {**c, "state": state, "why": why}
        core.save(st, self.path, self.now_ms())
        if state == "dismissed":
            self._audit("dismissed", c)
        elif state == "refused":
            self._audit("refused", c, why=why)
        text = self._result(c, state, why, dry, seen)
        self._edit(c, offer_text({**c, "state": state}) + "\n\n" + text)
        self.say(text)
