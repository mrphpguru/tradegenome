"""The Telegram listener (supervisor job "decisions", 60_TRADE_DECISIONS.md): the Left and Took it buttons, reply notes and
/review. It saves notes and sends messages, nothing else: no orders, no rule or setting changes (the one exception: ↩ Undo
cancels a waiting riskier auto-trade change, which only keeps the safer setting in force, doc 98 §6.2), and it never edits a
paper record. It answers only the configured chat, and only on the primary machine (notify.telegram_config).
"""
from __future__ import annotations

import json
import re
import sys
import time
import urllib.error
from datetime import UTC, datetime
from pathlib import Path

from bots.tradegenome_sentinel.alerts import notify, store
from bots.tradegenome_sentinel.decisions import core

REF = re.compile(r"^Ref: (\S+)$", re.M)
HELP = ("Reply to a Sentinel message to save a note on that trade. Press Left or Took it under a setup.\n"
        "Missed a ▶ Place? Reply \"take\" on the setup's card (or tap ↻ Take it late): if the setup is still live, ▶ Place (PIN) comes back.\n"
        "/price shows prices and your trades (/price gold, /trades). /news shows the coming news (/news week, /news gold).\n"
        "/bias shows every market's trend on 1D…15M in one message (/bias gold: every timeframe).\n"
        "/review shows this week, month and quarter. /setups shows your real trades per setup and wallet (/setups help).\n"
        "/tag asks the setup of recent trades that have none.\n"
        "A riskier auto-trade change saved on the panel comes here while it waits: ↩ Undo cancels it.\n"
        "✖ Close under /trades closes a whole position with your PIN (when switched on at home).\n"
        "/restart restarts the charts with your PIN (one at a time); /restart status or /charts shows where they are.\n"
        "/lock turns SL placing and Close off.\n"
        "/stop stops auto trading at once (no PIN): master OFF, waiting changes cancelled; only the T40 can start it again.")
COMMANDS = [{"command": "price", "description": "Prices, your trades, rule trades, next news (add gold, silver, natgas, crude)"},
            {"command": "trades", "description": "Only the open trades: P&L, SL and target distance"},
            {"command": "bias", "description": "Trend on every timeframe, agreement meter, where price sits (add gold, silver…)"},
            {"command": "news", "description": "Coming news: today and tomorrow (add week, gold, silver, natgas, crude, all)"},
            {"command": "review", "description": "Your decisions: this week, month and quarter"},
            {"command": "setups", "description": "Your real trades per setup / wallet (add week, month, all, both, wallet, ema5, usdt, help)"},
            {"command": "tag", "description": "Tag the setup of recent trades that have none"},
            {"command": "restart", "description": "Restart the charts with your PIN (add status to see where they are)"},
            {"command": "lock", "description": "Turn SL placing and Close off"},
            {"command": "stop", "description": "Stop auto trading NOW (no PIN; start again only on the T40)"}]
REVIEW_HOUR = 7  # IST: after the 06:00 archive
SLEEP_ERROR = 2  # a dropped poll: back quickly, a PIN may be waiting
SLOW_S = 2.0


def approve_late(text: str) -> bool:
    from bots.tradegenome_sentinel.auto import approve  # noqa: PLC0415
    return bool(approve.TAKE_RE.match(text))


def log(*a) -> None:
    line = " ".join(str(x) for x in (datetime.now(UTC).isoformat(timespec="seconds"), *a))
    print(line.encode("ascii", "backslashreplace").decode("ascii"), flush=True)


def journal_note(trade_id: str, text: str, ticket=None) -> str:
    """A note on a real trade goes in the journal too. Kept in the decisions file whatever the journal answers."""
    if ticket is None:
        from bots.tradegenome_sentinel.viewer.journal import ticket  # noqa: PLC0415 - only for real trades
    code, out = ticket("POST", f"trades/{trade_id}/note", {"text": text})
    return "saved" if code == 200 else f"failed: {str(out.get('message'))[:120]}"


def describe(market: str, row: dict) -> str:
    kind, _ = core.trade_of(row)
    label = store.MARKETS[market].label if market in store.MARKETS else market
    at = core._ist(row["at_utc"]).strftime("%d-%m-%Y %H:%M") if row.get("at_utc") else ""
    return f"{label} {core.side_of(row)} {core.NAMES.get(kind, kind)}, {at} IST".replace("  ", " ")


def review_text(now: datetime | None = None, root: Path = core.ROOT, alerts_root: Path = store.ROOT) -> str:
    r = core.review(root, alerts_root)
    today = (now or datetime.now(UTC)).astimezone(UTC) + core.IST
    parts = []
    for kind, title in (("week", "This week"), ("month", "This month"), ("quarter", "This quarter")):
        p = next((x for x in r["periods"][kind] if x["period"] == core.period_of(today, kind)), None)
        parts.append(core.summary_text(title, p) if p else f"{title}: no setups yet")
    return "\n\n".join(parts)


def stop_auto(ticket=None, kill_path=None) -> str:
    """/stop (doc 98 §5.4, owner 27 Nov "kill auto execution from now"): the STOP file first (local, instant, works even
    if the panel is down), then the panel: master OFF + every waiting change cancelled. No PIN: it can only stop."""
    from bots.tradegenome_sentinel.auto import kill
    rec = kill.stop("telegram", "/stop", **({"path": kill_path} if kill_path else {}))
    lines = [f"■ Auto trading STOPPED ({rec['at'][11:16] if rec.get('at') else 'now'} UTC). Nothing can be sent."]
    if ticket is None:
        from bots.tradegenome_sentinel.viewer.journal import ticket
    try:
        code, out = ticket("POST", "auto-trade/stop", {})
    except Exception as e:  # noqa: BLE001 - the STOP file already holds
        code, out = 0, {"message": type(e).__name__}
    if code == 200:
        n = int(out.get("cancelled") or 0)
        lines.append(f"Panel: master OFF{' (was ' + str(out.get('master_was')).upper() + ')' if out.get('master_was') not in (None, 'off') else ''}"
                     f"{f', {n} waiting change' + ('s' if n != 1 else '') + ' cancelled' if n else ''}.")
    else:
        lines.append(f"The panel did not answer ({str(out.get('message'))[:80]}); the STOP on the T40 holds anyway. "
                     "Set master OFF on the panel when you can.")
    lines.append("Start again only on the T40: python -m bots.tradegenome_sentinel.auto start")
    return "\n".join(lines)


def core_protect_state(closer) -> dict:
    from bots.tradegenome_sentinel.protect import core as protect_core
    return protect_core.load(closer.path)


class Listener:
    def __init__(self, token: str, chat: str, api, root: Path = core.ROOT, alerts_root: Path = store.ROOT, ticket=None, protector=None,
                 closer=None, tagger=None, changes=None, kill_path=None, approver=None, restarter=None):
        self.token, self.chat, self.api, self.root, self.alerts_root, self.ticket = token, chat, api, root, alerts_root, ticket
        self.protector = protector  # Place SL with the PIN (protect/, 61_PLACE_SL.md)
        self.closer = closer  # Close from Telegram with the same PIN (protect/close.py, 63_CLOSE_FROM_TELEGRAM.md)
        self.approver = approver  # ▶ Place … (PIN) on a strategy card: checks the PIN, the auto job sends (auto/approve.py)
        self.restarter = restarter  # /restart: the chart viewers with the PIN, through the Feed Guard (decisions/restart.py)
        self.tagger = tagger  # which setup a real trade came from (decisions/setup_tag.py, 66_TRADE_SETUP_TAG.md)
        self.changes = changes  # the waiting auto-trade change line + Undo (decisions/auto_changes.py, doc 98 §6.2)
        self.kill_path = kill_path  # the auto job's STOP file (auto/kill.py); None = the real one

    def close_rows(self) -> list:
        if not self.closer:
            return []
        try:
            from bots.tradegenome_sentinel.account import live as account_live
            from bots.tradegenome_sentinel.protect import close
            views, _ = account_live.lot_views()
            return close.buttons(views, core_protect_state(self.closer))
        except Exception:  # noqa: BLE001 - the status answer must never fail for the buttons
            return []

    def say(self, text: str, reply_to: int | None = None, markup: dict | None = None) -> None:
        params = {"chat_id": self.chat, "text": text, "disable_web_page_preview": "true"}
        if reply_to:
            params["reply_to_message_id"] = str(reply_to)
        if markup:
            params["reply_markup"] = json.dumps(markup)
        self.api(self.token, "sendMessage", params)

    def refresh(self, cb: dict) -> None:
        """🔄 under a /price answer: the same message is edited in place (light on a weak network)."""
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        from bots.tradegenome_sentinel.status import now
        query = str(cb.get("data")).partition("|")[2] or "/price"
        self.api(self.token, "editMessageText", {"chat_id": self.chat, "message_id": str(msg.get("message_id")),
                                                 "text": now.text(query, int(time.time() * 1000)),
                                                 "reply_markup": json.dumps(now.keyboard(query, self.close_rows())),
                                                 "disable_web_page_preview": "true"})
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": "Updated"})

    def refresh_bias(self, cb: dict) -> None:
        """🔄 under a /bias answer: the same message is edited in place."""
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        from bots.tradegenome_sentinel.status import bias
        query = str(cb.get("data")).partition("|")[2] or "/bias"
        try:
            self.api(self.token, "editMessageText", {"chat_id": self.chat, "message_id": str(msg.get("message_id")),
                                                     "text": bias.text(query, int(time.time() * 1000)),
                                                     "reply_markup": json.dumps(bias.keyboard(query)),
                                                     "disable_web_page_preview": "true"})
        except urllib.error.HTTPError:
            pass  # 400 "message is not modified": nothing changed since the last refresh
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": "Updated"})

    def press(self, cb: dict) -> None:
        msg = cb.get("message") or {}
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        action, _, row_id = str(cb.get("data")).partition("|")
        if action == "lr":  # ✋ Skip's one-tap reason (owner 9 Dec 2026)
            code, _, row_id = row_id.partition("|")
            found = core.find_row(row_id, self.alerts_root)
            word = dict(core.SKIP_REASONS).get(code, code)
            if found and core.trade_of(found[1]):
                core.record(found[0], found[1], "left", text=f"reason: {word}", root=self.root)
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": f"Saved: skipped · {word}"})
            try:
                self.api(self.token, "editMessageText", {"chat_id": self.chat, "message_id": str(msg["message_id"]),
                                                         "text": f"✋ SKIPPED · {word}"})
            except urllib.error.HTTPError:
                pass
            return
        found = core.find_row(row_id, self.alerts_root) if action in core.ACTIONS else None
        if not found or not core.trade_of(found[1]):
            self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": "Not saved: I could not find that trade."})
            return
        market, row = found
        core.record(market, row, action, root=self.root)
        word = "SKIPPED" if action == "left" else "TOOK"
        self.api(self.token, "answerCallbackQuery", {"callback_query_id": cb["id"], "text": f"Saved: {word}"})
        try:
            kb = core.keyboard(row_id, action)  # the ✓ on the pressed button; the rows under it (📈 Show on chart) stay
            kb["inline_keyboard"] += ((msg.get("reply_markup") or {}).get("inline_keyboard") or [])[1:]
            self.api(self.token, "editMessageReplyMarkup", {"chat_id": self.chat, "message_id": str(msg["message_id"]), "reply_markup": json.dumps(kb)})
        except urllib.error.HTTPError:
            pass  # Telegram answers 400 "message is not modified" when the same button is pressed again; the decision is saved
        if action == "left":  # one tap for the reason; a typed reply still works
            self.say(f"✋ Skipped. Why? (one tap)\nRef: {row_id}", msg["message_id"], core.skip_reasons(row_id))
            return
        self.say(f"Saved: {word}, {describe(market, row)}.\nReply to this message with your reason.\nRef: {row_id}", msg["message_id"])

    def row_for_reply(self, replied: dict) -> tuple[str, dict] | None:
        text = replied.get("text") or ""
        ref = REF.search(text)
        found = (core.find_row(ref.group(1), self.alerts_root) if ref else
                 core.find_by_message(replied.get("message_id"), self.alerts_root) or core.find_by_text(text, self.alerts_root))
        return found if found and core.trade_of(found[1]) else None

    def message(self, msg: dict) -> None:
        if str((msg.get("chat") or {}).get("id")) != self.chat:
            return
        text = (msg.get("text") or "").strip()
        replied = msg.get("reply_to_message")
        if text.lower().split("@")[0] == "/stop" or text.lower().startswith("/stop "):  # first: nothing may swallow a STOP
            if self.approver:
                self.approver.unlocked_until = 0  # the next ▶ Place asks for the PIN again
            self.say(stop_auto(self.ticket, self.kill_path))
            return
        if self.closer and self.closer.typed_pin(msg):
            return
        if self.approver and self.approver.typed_pin(msg):  # ▶ Place: the 6 digits as one message
            return
        if self.restarter and self.restarter.typed_pin(msg):  # /restart: the 6 digits as one message
            return
        if text.lower().split("@")[0] in ("/restart", "/charts") and self.restarter:
            from bots.tradegenome_sentinel.decisions import restart
            if text.lower().split("@")[0] == "/charts" or "status" in text.lower():
                self.say(restart.status_text())
            else:
                self.restarter.start()
            return
        if text.lower().startswith("/lock") and self.protector:
            if self.approver:
                self.approver.unlocked_until = 0
            self.protector.lock()
            return
        if text.lower().startswith("/start"):  # t.me/<bot>?start=sl_xau_INR from the viewer's position card (doc 73)
            arg = text.split(maxsplit=1)[1].strip() if len(text.split()) > 1 else ""
            kind, _, rest = arg.partition("_")
            market, _, wallet = rest.partition("_")
            if kind in ("sl", "tp", "close") and self.closer and market in store.MARKETS:
                self.closer.start(market, kind, wallet or "INR")
                return
            text = "/trades" if arg == "trades" else text
        if text.lower().startswith(("/price", "/now", "/trades")):
            from bots.tradegenome_sentinel.status import now
            self.say(now.text(text, int(time.time() * 1000)), markup=now.keyboard(text, self.close_rows()))
            return
        if text.lower().startswith("/bias"):
            from bots.tradegenome_sentinel.status import bias
            self.say(bias.text(text, int(time.time() * 1000)), markup=bias.keyboard(text))
            return
        if text.lower().startswith(("/news", "/events", "/event")):
            from bots.tradegenome_sentinel.news import board
            self.say(board.text(int(time.time() * 1000), text))
            return
        if text.lower().startswith("/review"):
            from bots.tradegenome_sentinel.decisions import real_results
            today = datetime.now(UTC) + core.IST
            real = ["📊 Your real trades (journal), this week by setup:",
                    *real_results.review_lines("week", core.period_of(today, "week"), self.ticket)[1:],
                    "More: /setups month · /setups all both · /setups help"]
            self.say(review_text(root=self.root, alerts_root=self.alerts_root) + "\n\n" + "\n".join(real))
            return
        if text.lower().startswith("/setups"):
            from bots.tradegenome_sentinel.decisions import real_results
            self.say(real_results.text(text, ticket=self.ticket))
            return
        if text.lower().startswith("/tag") and self.tagger:
            self.say(self.tagger.ask_untagged())
            return
        if replied and self.approver and approve_late(text):  # doc 109: "take" on a setup's card asks for ↻ Take it late
            found = self.row_for_reply(replied)
            if found:
                self.say(self.approver.ask_late(*found), msg["message_id"])
                return
        if not replied:
            self.say(HELP, msg["message_id"])
            return
        if not text:
            self.say("Not saved: I can only save text notes for now.", msg["message_id"])
            return
        found = self.row_for_reply(replied)
        if not found:
            self.say("Not saved: that message is not linked to a trade. Reply to the trade's own message.", msg["message_id"])
            return
        market, row = found
        kind, key = core.trade_of(row)
        journal = journal_note(key, text, self.ticket) if kind == "trade" else None
        core.record(market, row, "note", text, root=self.root, journal=journal)
        decided = any(d["action"] in core.ACTIONS and d["market"] == market and d["engine"] == kind and str(d["key"]) == key for d in core.load(self.root))
        lines = [f"Saved on {describe(market, row)}:", text]
        if journal == "saved":
            lines.append("Also saved in your journal.")
        elif journal:
            lines.append(f"Kept here, but NOT in your journal ({journal}).")
        if kind == "trade" or decided:
            self.say("\n".join(lines), msg["message_id"])
        else:
            lines.append("Did you leave it or take it?")
            self.say("\n".join(lines), msg["message_id"], core.keyboard(row["id"]))

    def handle(self, update: dict) -> None:
        cb = update.get("callback_query")
        if cb and self.approver and self.approver.owns(str(cb.get("data"))):
            self.approver.press(cb)
        elif cb and self.protector and self.protector.owns(str(cb.get("data"))):
            self.protector.press(cb)
        elif cb and self.closer and self.closer.owns(str(cb.get("data"))):
            self.closer.press(cb)
        elif cb and self.tagger and self.tagger.owns(str(cb.get("data"))):
            self.tagger.press(cb)
        elif cb and self.restarter and self.restarter.owns(str(cb.get("data"))):
            self.restarter.press(cb)
        elif cb and self.changes and self.changes.owns(str(cb.get("data"))):
            self.changes.press(cb)
        elif cb and str(cb.get("data")).startswith("now|"):
            self.refresh(cb)
        elif cb and str(cb.get("data")).startswith("bias|"):
            self.refresh_bias(cb)
        elif cb:
            self.press(cb)
        elif update.get("message"):
            self.message(update["message"])

    def due_reviews(self, st: dict, now: datetime) -> None:
        """A review once each finished week (Monday), month and quarter, at 07:00 IST, if that period had a setup."""
        today = now.astimezone(UTC) + core.IST
        sent = st.setdefault("reviews", {})
        if not sent:  # first run: nothing already finished is sent
            sent.update({k: core.last_finished(k, today) for k in ("week", "month", "quarter")})
        if today.hour < REVIEW_HOUR:
            return
        r = None
        for kind, title in (("week", "Weekly review"), ("month", "Monthly review"), ("quarter", "Quarterly review")):
            p = core.last_finished(kind, today)
            if sent.get(kind) == p:
                continue
            r = r or core.review(self.root, self.alerts_root)
            row = next((x for x in r["periods"][kind] if x["period"] == p), None)
            if row:
                from bots.tradegenome_sentinel.decisions import real_results
                real = real_results.review_lines(kind, p, self.ticket)  # your real trades of the same period, from the journal (doc 66)
                self.say(core.summary_text(f"{title}: {p}", row) + "\n\n" + "\n".join(real))  # a failure raises: retried
            sent[kind] = p


def main() -> int:
    token, chat = notify.telegram_config()
    if not token or not chat:
        log("telegram off here (not the primary machine, or no token): nothing to listen to")
        while True:  # the supervisor would only restart it every 30 s
            time.sleep(3600)
    path = core.ROOT / "listener.json"
    st = json.loads(path.read_text(encoding="utf-8")) if path.exists() else {}
    from bots.tradegenome_sentinel.account import live as account_live
    from bots.tradegenome_sentinel.protect.close import Closer
    from bots.tradegenome_sentinel.protect.flow import Protector
    from bots.tradegenome_sentinel.decisions.auto_changes import ChangeWatch
    from bots.tradegenome_sentinel.decisions.setup_tag import Tagger
    from bots.tradegenome_sentinel.auto.approve import Approver, Approvers
    from bots.tradegenome_sentinel.auto.legs_feed import ROOT as legs_root
    from bots.tradegenome_sentinel.decisions.restart import Restarter
    tg = notify.KeepAlive()  # one kept-open connection: a PIN key is answered in a fraction of a second (7 Dec 2026)
    me = Listener(token, chat, tg, protector=Protector(tg, token, chat), closer=Closer(tg, token, chat),
                  tagger=Tagger(tg, token, chat), changes=ChangeWatch(tg, token, chat, log=log),
                  approver=Approvers(Approver(tg, token, chat, log=log), Approver(tg, token, chat, log=log, offers_path=legs_root / "offers.json", approvals=legs_root / "approvals")), restarter=Restarter(tg, token, chat, log=log))
    try:  # the "/" menu in Telegram
        tg(token, "setMyCommands", {"commands": json.dumps(COMMANDS)})
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        log("command menu not set:", type(e).__name__)
    log("listening")
    while True:
        try:
            out = tg(token, "getUpdates", {"timeout": "10", "offset": str(st.get("offset", 0)), "allowed_updates": '["message","callback_query"]'})
            for u in out.get("result") or []:
                st["offset"] = u["update_id"] + 1
                t0 = time.monotonic()
                try:
                    me.handle(u)
                except Exception as e:  # noqa: BLE001 - one bad update must not stop the next
                    log("update failed:", type(e).__name__, str(e)[:200])
                took = time.monotonic() - t0
                if took > SLOW_S:  # a PIN key must feel instant: say when one was not
                    log(f"slow update: {took:.1f} s", str((u.get("callback_query") or {}).get("data", "message")).split("|")[0])
            try:
                me.due_reviews(st, datetime.now(UTC))
            except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
                log("review not sent, will retry:", type(e).__name__)
            views, stale = {}, "not read"
            try:
                views, stale = account_live.lot_views()
                if not stale:
                    me.protector.tick(views)
            except Exception as e:  # noqa: BLE001 - Place SL must never stop the listener
                log("place SL check failed:", type(e).__name__, str(e)[:200])
            try:
                if not stale:
                    me.tagger.tick(views)
            except Exception as e:  # noqa: BLE001 - the setup question must never stop the listener
                log("setup question failed:", type(e).__name__, str(e)[:200])
            try:
                me.changes.tick()
            except Exception as e:  # noqa: BLE001 - the auto-trade line must never stop the listener
                log("auto-trade change line failed:", type(e).__name__, str(e)[:200])
            core.ROOT.mkdir(parents=True, exist_ok=True)
            path.write_text(json.dumps(st), encoding="utf-8")
        except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:  # the URL holds the token: type only
            log("poll failed:", type(e).__name__)
            time.sleep(SLEEP_ERROR)


if __name__ == "__main__":
    sys.exit(main())
